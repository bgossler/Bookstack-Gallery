<?php
declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Video
{
    private const VIDEO_ERROR = 'Use an MP4 with H.264 video or a WebM with VP8 or VP9 video.';
    private const VIDEO_NAMES = [
        'youtube' => 'YouTube', 'vimeo' => 'Vimeo', 'twitch' => 'Twitch',
        'medal' => 'Medal.tv', 'streamable' => 'Streamable',
    ];

    // Only store URLs reconstructed from validated IDs. Never fetch a submitted URL.
    private function videoLink(string $url): array
    {
        $enabled = array_intersect_key(self::VIDEO_NAMES, array_flip($this->actor['video_providers']));
        $available = 'Enabled providers are ' . (implode(', ', $enabled) ?: 'none') . '.';
        $invalid = 'Enter a supported HTTPS video link. ' . $available;
        $url = trim($url, ' ');
        if (strlen($url) > 2048 || str_contains($url, '\\') || preg_match('/[^\x21-\x7e]/', $url)
            || !preg_match('~^https://([a-z0-9.-]+)(/[^?#]*)?(?:\?([^#]*))?(?:#.*)?$~iD', $url, $parts)) {
            $this->fail(400, $invalid);
        }
        $host = strtolower($parts[1]);
        $path = substr($parts[2] ?? '', 1);
        if (str_ends_with($path, '/')) {
            $path = substr($path, 0, -1);
        }
        $fields = explode('&', $parts[3] ?? '');
        if (count($fields) > 32) {
            $this->fail(400, $invalid);
        }
        // Preserve duplicates so a repeated ID cannot silently select a different video.
        $query = [];
        foreach ($fields as $field) {
            [$key, $value] = array_pad(explode('=', $field, 2), 2, '');
            $key = urldecode($key);
            $query[$key] = isset($query[$key]) ? '' : urldecode($value);
        }
        $embed = $thumbnail = $canonical = null;
        if (in_array($host, ['youtube.com', 'www.youtube.com', 'm.youtube.com', 'youtu.be',
            'youtube-nocookie.com', 'www.youtube-nocookie.com'], true)) {
            $provider = 'youtube';
            $id = match (true) {
                $host === 'youtu.be' => $path,
                str_starts_with($path, 'embed/') => substr($path, 6),
                str_ends_with($host, 'youtube-nocookie.com') => '',
                $path === 'watch' => $query['v'] ?? '',
                (bool) preg_match('~^(?:shorts|live)/(.+)$~D', $path, $m) => $m[1],
                default => '',
            };
            if (preg_match('/^[a-zA-Z0-9_-]{11}$/D', $id)) {
                $canonical = "https://www.youtube.com/watch?v=$id";
                $embed = "https://www.youtube-nocookie.com/embed/$id";
                $thumbnail = "https://i.ytimg.com/vi/$id/hqdefault.jpg";
            }
        } elseif (in_array($host, ['vimeo.com', 'www.vimeo.com', 'player.vimeo.com'], true)) {
            $provider = 'vimeo';
            $pattern = $host === 'player.vimeo.com'
                ? '~^video/([1-9][0-9]{0,19})$~D'
                : (str_starts_with($path, 'channels/')
                    ? '~^channels/[a-zA-Z0-9_-]{1,100}/([1-9][0-9]{0,19})$~D'
                    : '~^([1-9][0-9]{0,19})(?:/([a-fA-F0-9]{10}))?$~D');
            if (preg_match($pattern, $path, $m) && (!isset($query['h'])
                || (preg_match('/^[a-fA-F0-9]{10}$/D', $query['h']) && ($m[2] ?? $query['h']) === $query['h']))) {
                $hash = $m[2] ?? $query['h'] ?? '';
                $canonical = "https://vimeo.com/$m[1]" . ($hash ? "/$hash" : '');
                $embed = "https://player.vimeo.com/video/$m[1]" . ($hash ? "?h=$hash" : '');
            }
        } elseif (in_array($host, ['twitch.tv', 'www.twitch.tv', 'm.twitch.tv', 'clips.twitch.tv', 'player.twitch.tv'], true)) {
            $provider = 'twitch';
            $video = $clip = '';
            if ($host === 'clips.twitch.tv') {
                $clip = $path === 'embed' ? ($query['clip'] ?? '') : $path;
            } elseif ($host === 'player.twitch.tv') {
                $video = $path === '' ? preg_replace('/^v/', '', $query['video'] ?? '') : '';
            } elseif (str_starts_with($path, 'videos/')) {
                $video = substr($path, 7);
            } elseif (preg_match('~^[a-zA-Z0-9_]{1,25}/clip/(.+)$~D', $path, $m)) {
                $clip = $m[1];
            }
            if (preg_match('/^[1-9][0-9]{0,19}$/D', $video)) {
                $canonical = "https://www.twitch.tv/videos/$video";
            } elseif (preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $clip)) {
                $canonical = "https://clips.twitch.tv/$clip";
            }
        } elseif (in_array($host, ['medal.tv', 'www.medal.tv'], true)
            && preg_match('~^(?:games/[a-z0-9][a-z0-9-]{0,99}/clips|clips?)(?:/[a-zA-Z0-9_-]{1,128}){1,2}$~D', $path)) {
            $provider = 'medal';
            $canonical = "https://medal.tv/$path";
        } elseif (in_array($host, ['streamable.com', 'www.streamable.com'], true)
            && preg_match('~^(?:e/)?([a-zA-Z0-9]{3,16})$~D', $path, $m)) {
            $provider = 'streamable';
            $canonical = "https://streamable.com/$m[1]";
        }
        if ($canonical === null) {
            $this->fail(400, $invalid);
        }
        if (!isset($enabled[$provider])) {
            $this->fail(400, self::VIDEO_NAMES[$provider] . ' is disabled. ' . $available);
        }
        return ['url' => $canonical, 'provider' => $provider, 'embed_url' => $embed, 'thumbnail_url' => $thumbnail];
    }

    public static function ffmpegPath(): ?string
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }
        foreach (['/usr/bin/ffmpeg', '/usr/local/bin/ffmpeg'] as $path) {
            if (@is_file($path) && @is_executable($path) && @fileowner($path) === 0 && !(@fileperms($path) & 0022)) {
                return $path;
            }
        }
        return null;
    }

    private function ebmlNumber(string $header, int &$offset, bool $id = false): int
    {
        $first = ord($header[$offset] ?? "\0");
        $mask = 128;
        $length = 1;
        while ($mask && !($first & $mask)) {
            $mask >>= 1;
            $length++;
        }
        if (!$mask || ($id && $length > 4) || $offset + $length > strlen($header)) {
            $this->fail(415, self::VIDEO_ERROR);
        }
        $number = $id ? $first : ($first & ($mask - 1));
        $offset++;
        for ($i = 1; $i < $length; $i++) {
            $number = ($number << 8) | ord($header[$offset++]);
        }
        return $number;
    }

    // Require an explicit WebM document type or an MP4 file type box before invoking FFmpeg.
    private function videoContainer(string $header): string
    {
        if (str_starts_with($header, "\x1a\x45\xdf\xa3")) {
            $offset = 4;
            $length = $this->ebmlNumber($header, $offset);
            $end = $offset + $length;
            $types = [];
            while ($offset < $end && $end <= strlen($header)) {
                $id = $this->ebmlNumber($header, $offset, true);
                $size = $this->ebmlNumber($header, $offset);
                if ($id === 0x4282) {
                    $types[] = substr($header, $offset, $size);
                }
                $offset += $size;
            }
            if ($offset === $end && $types === ['webm']) {
                return 'WEBM';
            }
        } else {
            for ($offset = 0; $offset + 8 <= strlen($header); $offset += $size) {
                $size = unpack('N', $header, $offset)[1];
                $type = substr($header, $offset + 4, 4);
                $start = $offset + 8;
                if ($size === 1 && $start + 8 <= strlen($header)) {
                    $size = unpack('J', $header, $start)[1];
                    $start += 8;
                }
                if ($size < $start - $offset || $offset + $size > strlen($header)) {
                    break;
                }
                if ($type === 'ftyp' && $offset + $size >= $start + 8
                    && preg_match('/^(?:isom|iso[1-9]|mp4[12]|avc1|dash|M4V |MSNV|cmfc|cmfs)$/D', substr($header, $start, 4))) {
                    return 'MP4';
                }
                if (!in_array($type, ['free', 'skip', 'wide'], true)) {
                    break;
                }
            }
        }
        $this->fail(415, self::VIDEO_ERROR);
    }

    private function runVideoCommand(array $args, string $directory, string $name, int $timeout): ?string
    {
        $limit = 2 * 1048576;
        $path = $directory . '/' . $name;
        $null = ['file', '/dev/null', 'w'];
        $process = @proc_open([...$args, '-fs', (string) $limit, $name],
            [['file', '/dev/null', 'r'], $null, $null], $pipes, $directory, ['LC_ALL' => 'C']);
        if (!is_resource($process)) {
            return null;
        }
        try {
            $deadline = hrtime(true) + $timeout * 1000000000;
            while (($state = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    return null;
                }
                usleep(20000);
            }
            if ($state['exitcode'] !== 0 || !is_file($path) || filesize($path) > $limit) {
                return null;
            }
            return @file_get_contents($path) ?: null;
        } finally {
            proc_close($process);
            @unlink($path);
        }
    }

    private function videoTrack(string $probe, string $format): array
    {
        preg_match_all('/^#codec_id (\d+): ([a-z0-9_]+)\r?$/m', $probe, $codecs, PREG_SET_ORDER);
        preg_match_all('/^#dimensions (\d+): (\d+)x(\d+)\r?$/m', $probe, $sizes, PREG_SET_ORDER);
        $allowed = $format === 'MP4' ? ['h264'] : ['vp8', 'vp9'];
        if (!$codecs || count($codecs) !== count($sizes) || !preg_match('/^0,/m', $probe)) {
            $this->fail(415, self::VIDEO_ERROR);
        }
        foreach ($codecs as $index => [, $track, $codec]) {
            [, $id, $width, $height] = $sizes[$index];
            if ((int) $track !== $index || $id !== $track || !in_array($codec, $allowed, true)) {
                $this->fail(415, self::VIDEO_ERROR);
            }
            if (min($width, $height) < 2 || max($width, $height) > 4096 || $width * $height > 4096 * 2160) {
                $this->fail(415, 'Video dimensions exceed the processing limits.');
            }
        }
        return [$codecs[0][2], (int) $sizes[0][2], (int) $sizes[0][3]];
    }

    private function processVideo(string $path): array
    {
        $format = $this->videoContainer((string) @file_get_contents($path, false, null, 0, 4096));
        $executable = self::ffmpegPath();
        if (!$executable) {
            $this->fail(503, 'Video processing is unavailable. Contact a gallery administrator.');
        }
        $directory = $this->root . '/.video-upload-' . bin2hex(random_bytes(16));
        if (!@mkdir($directory, 0700)) {
            $this->fail(507, 'Could not create temporary storage for video processing.');
        }
        try {
            // Force a demuxer, local file protocol and fixed argv. Never allow external movie references.
            $args = [$executable, '-hide_banner', '-nostdin', '-loglevel', 'error', '-xerror',
                '-max_alloc', '67108864', '-filter_threads', '1', '-filter_complex_threads', '1',
                '-nofind_stream_info', '-threads', '1', '-max_streams', '16', '-protocol_whitelist', 'file',
                '-f', $format === 'MP4' ? 'mov' : 'matroska'];
            if ($format === 'MP4') {
                array_push($args, '-enable_drefs', '0', '-use_absolute_path', '0');
            }
            $input = ['-i', 'file:' . $path, '-an', '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1'];
            $probe = $this->runVideoCommand([...$args, ...$input, '-map', '0:V', '-c:v', 'copy',
                '-frames:v', '1', '-f', 'framecrc'], $directory, 'frame.txt', 5);
            [$codec, $width, $height] = $this->videoTrack($probe ?? '', $format);
            $decode = [...$args, '-codec_whitelist', $codec, '-max_pixels', '8847360',
                ...$input, '-map', '0:V:0', '-threads', '1'];
            $scale = static fn(int $side): string => "scale=w='min($side,iw)':h='min($side,ih)':"
                . 'force_original_aspect_ratio=decrease:force_divisible_by=2,setsar=1';
            $thumb = $this->runVideoCommand([...$decode, '-vf', $scale(480), '-frames:v', '1',
                '-c:v', 'png', '-update', '1'], $directory, 'thumb.png', 10);
            if (!str_starts_with($thumb ?? '', "\x89PNG\r\n\x1a\n")) {
                $this->fail(415, self::VIDEO_ERROR);
            }
            $preview = $this->runVideoCommand([...$decode, '-vf', $scale(320) . ',fps=12',
                '-t', '3', '-frames:v', '36', '-pix_fmt', 'yuv420p', '-c:v', 'libx264',
                '-preset', 'ultrafast', '-b:v', '300k', '-maxrate', '400k', '-bufsize', '600k',
                '-movflags', '+faststart'], $directory, 'preview.mp4', 12);
            if (substr($preview ?? '', 4, 4) !== 'ftyp' || !str_contains($preview, 'mdat')) {
                $preview = null;
            }
            return ['format' => 'PNG', 'video_format' => $format] + compact('width', 'height', 'thumb', 'preview');
        } finally {
            @rmdir($directory);
        }
    }
}
