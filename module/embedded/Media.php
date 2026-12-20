<?php
declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Media
{
    private const STORAGE_LOW = 'Gallery storage is low. Contact a gallery administrator.';
    private const IMAGE_ERROR = 'Image could not be decoded';

    // Orientation is a single SHORT in the first TIFF directory. Read just this field,
    // including on hosts without ext-exif, and never carry metadata into the poster.
    private function orientation(string $exif): int
    {
        if (str_starts_with($exif, "Exif\0\0")) {
            $exif = substr($exif, 6);
        }
        $little = str_starts_with($exif, "II*\0");
        if (strlen($exif) < 8 || (!$little && !str_starts_with($exif, "MM\0*"))) {
            return 1;
        }
        $short = $little ? 'v' : 'n';
        $long = $little ? 'V' : 'N';
        $offset = unpack($long, $exif, 4)[1];
        if ($offset + 2 > strlen($exif)) {
            return 1;
        }
        $count = unpack($short, $exif, $offset)[1];
        $offset += 2;
        for ($i = 0; $i < $count && $offset + 12 <= strlen($exif); $i++, $offset += 12) {
            if (unpack($short, $exif, $offset)[1] === 274 && unpack($short, $exif, $offset + 2)[1] === 3
                && unpack($long, $exif, $offset + 4)[1] === 1) {
                return unpack($short, $exif, $offset + 8)[1];
            }
        }
        return 1;
    }

    private function imageOrientation(string $raw, string $format, int $width, int $height, string &$srgb): int
    {
        $length = strlen($raw);
        if ($format === 'JPEG') {
            for ($offset = 2; $offset + 4 <= $length && $raw[$offset] === "\xff"; $offset += 2 + $size) {
                $marker = ord($raw[$offset + 1]);
                $size = unpack('n', $raw, $offset + 2)[1];
                if ($marker === 0xda || $size < 2 || $offset + 2 + $size > $length) {
                    break;
                }
                if ($marker === 0xe1 && substr($raw, $offset + 4, 6) === "Exif\0\0") {
                    return $this->orientation(substr($raw, $offset + 4, $size - 2));
                }
            }
            return 1;
        }
        // Inspect chunk boundaries, since GD may silently display only the first frame.
        $png = $format === 'PNG';
        $offset = $png ? 8 : 12;
        $orientation = 1;
        $frame = false;
        $chunks = 0;
        while ($offset + 8 <= $length) {
            $size = unpack($png ? 'N' : 'V', $raw, $offset + ($png ? 0 : 4))[1];
            $type = substr($raw, $offset + ($png ? 4 : 0), 4);
            $offset += 8;
            $next = $offset + $size + ($png ? 4 : ($size % 2));
            if ($next > $length || ++$chunks > 65536) {
                $this->fail(400, self::IMAGE_ERROR);
            }
            if (($png && $type === 'acTL') || (!$png && in_array($type, ['ANIM', 'ANMF'], true))) {
                $this->fail(415, 'Images must contain a single frame');
            }
            if ($type === ($png ? 'eXIf' : 'EXIF')) {
                $orientation = $this->orientation(substr($raw, $offset, min($size, 65536)));
            }
            // Rebuild only the standard PNG sRGB rendering intent. Arbitrary ICC
            // profiles can themselves contain author, device and private tags.
            if ($png && $type === 'sRGB' && $size === 1 && ord($raw[$offset]) <= 3) {
                $chunk = 'sRGB' . $raw[$offset];
                $srgb = pack('N', 1) . $chunk . pack('N', crc32($chunk));
            }
            if (!$png && ($type === 'VP8 ' || $type === 'VP8L')) {
                // A tiny VP8X canvas must not hide an oversized compressed frame.
                if ($frame || $size < ($type === 'VP8 ' ? 10 : 5)) {
                    $this->fail(400, self::IMAGE_ERROR);
                }
                $frame = true;
                if ($type === 'VP8 ') {
                    $w = unpack('v', $raw, $offset + 6)[1] & 0x3fff;
                    $h = unpack('v', $raw, $offset + 8)[1] & 0x3fff;
                } else {
                    $bits = unpack('V', $raw, $offset + 1)[1];
                    $w = ($bits & 0x3fff) + 1;
                    $h = (($bits >> 14) & 0x3fff) + 1;
                }
                if ($width !== $w || $height !== $h) {
                    $this->fail(400, self::IMAGE_ERROR);
                }
            }
            if ($png && $type === 'IEND') {
                return $orientation;
            }
            $offset = $next;
        }
        if ($png || !$frame) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        return $orientation;
    }

    private function processImage(string $path, int $maxBytes): array
    {
        $info = @getimagesize($path);
        [$format, $decode] = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => ['JPEG', 'imagecreatefromjpeg'],
            IMAGETYPE_PNG => ['PNG', 'imagecreatefrompng'],
            IMAGETYPE_WEBP => ['WEBP', 'imagecreatefromwebp'],
            default => $this->fail(415, 'Use a JPEG, PNG, or WebP image'),
        };
        [$width, $height] = $info;
        $mp = max(1, min(40, (int) ($this->actor['image_max_mp'] ?? 24)));
        if ($width * $height > $mp * 1000000 || max($width, $height) > 16383) {
            $this->fail(413, "Image exceeds $mp megapixels or 16,383 pixels on one side.");
        }
        if (!$width || !$height) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        $encoder = 'image' . strtolower($format);
        if (!function_exists($decode) || !function_exists($encoder) || !function_exists('imagepng')) {
            $this->fail(503, "Image processing is unavailable. Ask an administrator to enable PHP GD with $format and PNG support.");
        }
        // Read the bounded header data separately from the (much larger) GD buffers.
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + filesize($path) + 8388608 > $limit) {
            $this->fail(413, 'Image exceeds available processing memory. Try a smaller image.');
        }
        $raw = @file_get_contents($path);
        if (!$raw || strlen($raw) !== filesize($path)) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        $srgb = '';
        $orientation = $this->imageOrientation($raw, $format, $width, $height, $srgb);
        unset($raw);
        $angle = match ($orientation) {
            5, 8 => 90, 6, 7 => -90, default => 0,
        };
        $surfaces = ($angle !== 0 || $format === 'WEBP') ? 2 : 1;
        $needed = $surfaces * (4 * $width * $height + 64 * max($width, $height)) + 16777216;
        if ($limit > 0 && memory_get_usage(true) + $needed > $limit) {
            $this->fail(413, 'Image exceeds available processing memory. Try a smaller image.');
        }
        $source = @$decode($path);
        if (!$source || imagesx($source) !== $width || imagesy($source) !== $height) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        imagealphablending($source, false);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($source, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 3) {
            imageflip($source, IMG_FLIP_BOTH);
        } elseif ($orientation === 4) {
            imageflip($source, IMG_FLIP_VERTICAL);
        }
        if ($angle !== 0) {
            $source = @imagerotate($source, $angle, 0);
            if (!$source) {
                $this->fail(400, self::IMAGE_ERROR);
            }
            [$width, $height] = [$height, $width];
        }
        imagesavealpha($source, true);
        // tmpfile closes and unlinks with the last reference, including exceptions.
        $original = @tmpfile();
        if (!$original) {
            $this->fail(507, self::STORAGE_LOW);
        }
        $quality = max(60, min(100, (int) ($this->actor['image_quality'] ?? 92)));
        $ok = @$encoder($source, $original, $format === 'PNG' ? 6 : $quality);
        $size = ftell($original) + strlen($srgb);
        if (!$ok || !fflush($original) || !rewind($original)
            || array_slice(@getimagesizefromstring(fread($original, 65536)) ?: [], 0, 3) !== [$width, $height, $info[2]]) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        if ($size > $maxBytes) {
            $this->fail(413, 'Re-encoded image exceeds the upload limit. Try a smaller image.');
        }
        $scale = min(1, 480 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        unset($source);
        imagesavealpha($image, true);
        $thumbSuffix = 'thumb.png';
        ob_start();
        try {
            if (!imagepng($image) || !($thumb = ob_get_contents())) {
                $this->fail(400, self::IMAGE_ERROR);
            }
            // Keep the lossless version for graphics that compress better as PNG.
            if (function_exists('imagewebp')) {
                ob_clean();
                if (@imagewebp($image, null, 80) && ($webp = ob_get_contents())
                    && strlen($webp) < strlen($thumb)
                    && (@getimagesizefromstring($webp)[2] ?? null) === IMAGETYPE_WEBP) {
                    $thumb = $webp;
                    $thumbSuffix = 'thumb.webp';
                }
            }
        } finally {
            ob_end_clean();
        }
        return compact('format', 'width', 'height', 'thumb', 'thumbSuffix', 'original', 'size', 'srgb');
    }

    private function requireStorage(int $bytes): void
    {
        if (@disk_free_space($this->root) < 512 * 1048576 + $bytes) {
            $this->fail(507, self::STORAGE_LOW);
        }
    }

    private function prepareMedia(array $data, ?string $path): array
    {
        $kind = $data['kind'] ?? 'image';
        if ($kind === 'link') {
            if (!($this->actor['external_links'] ?? true)) {
                $this->fail(403, 'External video links are disabled.');
            }
            $link = $this->videoLink($this->text($data, 'url', 2048, true));
            return ['link' => $link, 'digest' => hash('sha256', "gallery-link\0" . $link['url']),
                'format' => 'PNG', 'width' => 0, 'height' => 0];
        }
        [$path, $size, $limit] = $this->uploadFile($kind, $path);
        $video = $kind === 'video';
        $retain = !$video && !empty($this->actor['retain_originals']);
        $this->requireStorage($video ? $size + 4 * 1048576 : $limit * 1048576 + ($retain ? $size : 0));
        if ($video || $retain) {
            $digest = hash_file('sha256', $path);
            if (!$digest) {
                $this->fail(400, 'Could not read the uploaded file');
            }
            if ($video) {
                return $this->processVideo($path) + ['digest' => $digest, 'original' => $path, 'size' => $size];
            }
        }
        $media = $this->processImage($path, $limit * 1048576);
        // Separate sanitized images from legacy raw digests and private archives.
        // When keeping the source, two pixel-identical uploads may have different metadata.
        $hash = hash_init('sha256');
        hash_update($hash, "gallery-sanitized-v1\0" . ($retain ? $digest : '') . "\0" . $media['srgb']);
        if (!rewind($media['original']) || hash_update_stream($hash, $media['original']) !== $media['size'] - strlen($media['srgb'])) {
            $this->fail(507, self::STORAGE_LOW);
        }
        $media['digest'] = hash_final($hash);
        if ($retain) {
            $media += ['raw' => $path, 'rawSize' => $size];
        }
        return $media;
    }

    // Write beside the destination, then atomically publish the complete file under the SQLite writer lock.
    private function storeBlob(string $path, mixed $content, ?int $fileSize, string $srgb = ''): bool
    {
        if (is_link($path)) {
            $this->fail(503, 'Unsafe gallery storage path.');
        }
        if (is_file($path)) {
            return false;
        }
        $directory = dirname($path);
        if (!is_dir($directory) && !@mkdir($directory, 0700)) {
            $this->fail(507, self::STORAGE_LOW);
        }
        $temp = $directory . '/.upload-' . bin2hex(random_bytes(16));
        $out = @fopen($temp, 'xb');
        if (!$out) {
            $this->fail(507, self::STORAGE_LOW);
        }
        try {
            if (is_resource($content)) {
                if (!rewind($content)) {
                    $this->fail(507, self::STORAGE_LOW);
                }
                $written = 0;
                if ($srgb !== '') {
                    // A PNG's signature and mandatory IHDR occupy exactly 33 bytes.
                    if (@stream_copy_to_stream($content, $out, 33) !== 33 || @fwrite($out, $srgb) !== strlen($srgb)) {
                        $this->fail(507, self::STORAGE_LOW);
                    }
                    $written = 33 + strlen($srgb);
                }
                $written += @stream_copy_to_stream($content, $out);
            } elseif ($fileSize !== null) {
                $source = @fopen($content, 'rb');
                if (!$source) {
                    $this->fail(400, 'Could not read the uploaded file');
                }
                try {
                    $written = @stream_copy_to_stream($source, $out, $fileSize);
                } finally {
                    fclose($source);
                }
            } else {
                $written = @fwrite($out, $content);
            }
            if ($written !== ($fileSize ?? strlen($content)) || !@fflush($out) || !@fsync($out)) {
                $this->fail(507, self::STORAGE_LOW);
            }
            fclose($out);
            if (!@rename($temp, $path)) {
                $this->fail(507, self::STORAGE_LOW);
            }
            return true;
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
    }

    private function storeUpload(array $data, ?string $tmpPath): array
    {
        $title = $this->text($data, 'title', 255, true);
        $description = $this->text($data, 'description', 2000);
        $this->visibilityMode($data, $this->destination($this->albumIndex(), $data));
        $media = $this->prepareMedia($data, $tmpPath);
        $created = [];
        try {
            return $this->write(function () use ($data, $title, $description, $media, &$created) {
                // Permissions and inherited visibility may have changed during processing.
                $index = $this->albumIndex();
                $album = $this->destination($index, $data);
                [$mode, $visibility] = $this->visibilityMode($data, $album);
                $status = $this->statusFor($visibility);
                $id = bin2hex(random_bytes(16));
                $this->run('INSERT INTO items (id, digest, format, width, height, title, description,
                    owner_id, author, created_at, visibility, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $media['digest'], $media['format'], $media['width'], $media['height'], $title, $description,
                        $this->actor['id'], $this->actor['name'], $this->now(), $visibility, $status]);
                if (isset($media['video_format'])) {
                    $this->run("INSERT INTO item_videos (item_id, kind, format, has_preview) VALUES (?, 'video', ?, ?)",
                        [$id, $media['video_format'], (int) isset($media['preview'])]);
                } elseif (isset($media['link'])) {
                    $link = $media['link'];
                    $this->run("INSERT INTO item_videos (item_id, kind, url, provider, embed_url, thumbnail_url)
                        VALUES (?, 'link', ?, ?, ?, ?)", [$id, $link['url'], $link['provider'], $link['embed_url'], $link['thumbnail_url']]);
                }
                $this->addPlacement($id, $album, $mode, $visibility, $status, true);
                $this->run('INSERT INTO media_lifecycle (item_id, source_album_id) VALUES (?, ?)', [$id, $album['id']]);
                if (array_key_exists('tags', $data)) {
                    $this->assignTags($id, $data['tags']);
                }
                $this->requireStorage(($media['size'] ?? 0) + ($media['rawSize'] ?? 0)
                    + strlen($media['thumb'] ?? '') + strlen($media['preview'] ?? ''));
                $suffixes = ['original' => 'original', 'thumb' => $media['thumbSuffix'] ?? 'thumb.png',
                    'preview' => 'preview.mp4', 'raw' => 'raw'];
                foreach ($suffixes as $key => $suffix) {
                    if (isset($media[$key])) {
                        $path = $this->blobPath($media['digest'], $suffix);
                        $size = match ($key) {
                            'original' => $media['size'], 'raw' => $media['rawSize'], default => null,
                        };
                        if ($this->storeBlob($path, $media[$key], $size, $key === 'original' ? ($media['srgb'] ?? '') : '')) {
                            $created[] = $path;
                        }
                    }
                }
                $this->accountUpload($id, $media);
                $this->audit('Upload', $id, ($data['kind'] ?? 'image') . " · $visibility · $status");
                return ['item' => $this->itemData($this->placementRow($id, $album['id']), $index)];
            });
        } catch (\Throwable $failure) {
            if ($created) {
                // A concurrent upload could have reused these bytes after the rollback.
                try {
                    $this->write(function () use ($created, $media) {
                        if (!$this->one('SELECT 1 FROM items WHERE digest = ? LIMIT 1', [$media['digest']])) {
                            foreach ($created as $path) {
                                @unlink($path);
                            }
                        }
                    });
                } catch (\Throwable) {
                    error_log('Could not clean up unreferenced gallery files after upload failure.');
                }
            }
            throw $failure;
        } finally {
            if (is_resource($media['original'] ?? null)) {
                fclose($media['original']);
            }
        }
    }

    private function byteRange(string $range, int $size): ?array
    {
        if ($size <= 0 || !preg_match('/^bytes=([0-9]{0,20})-([0-9]{0,20})$/iD', trim($range), $m)) {
            return null;
        }
        if ($m[1] === '') {
            $tail = (int) $m[2];
            return $tail ? [max(0, $size - $tail), $size - 1] : null;
        }
        $first = (int) $m[1];
        $last = $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2]);
        return $first <= $last ? [$first, $last] : null;
    }

    public function serveMedia(string $id, string $kind, array $params, ?string $range, bool $download)
    {
        $row = null;
        if (array_key_exists('album', $params)) {
            $album = $params['album'];
            if (!is_string($album) || !preg_match('/\A(?:[a-f0-9]{32}|unsorted)\z/', $album)) {
                $this->fail(400, 'Invalid album');
            }
            $row = $this->placementRow($id, $album);
            if (!$this->canViewAlbum(['visibility' => $row['album_visibility']])) {
                $this->fail(404, 'Album not found');
            }
        } else {
            foreach ($this->itemPlacements($id) as $placement) {
                if ($this->canRead($placement)) {
                    $row = $placement;
                    break;
                }
            }
        }
        if (!$row || !$this->canRead($row) || $row['kind'] === 'link') {
            $this->fail(404, 'Media file not found');
        }
        [$mime, $extension, $suffix] = match (true) {
            $kind === 'thumb' && $row['kind'] === 'image' && is_file($this->blobPath($row['digest'], 'thumb.webp'))
                => ['image/webp', 'webp', 'thumb.webp'],
            $kind === 'thumb' => ['image/png', 'png', 'thumb.png'],
            $kind === 'image' && $row['kind'] === 'image' => match ($row['format']) {
                'JPEG' => ['image/jpeg', 'jpg', 'original'],
                'PNG' => ['image/png', 'png', 'original'],
                'WEBP' => ['image/webp', 'webp', 'original'],
            },
            $kind === 'video' && $row['kind'] === 'video' => match ($row['video_format']) {
                'MP4' => ['video/mp4', 'mp4', 'original'],
                'WEBM' => ['video/webm', 'webm', 'original'],
            },
            $kind === 'preview' && $row['kind'] === 'video' && $row['has_preview'] => ['video/mp4', 'mp4', 'preview.mp4'],
            default => $this->fail(404, 'Media file not found'),
        };
        $path = $this->blobPath($row['digest'], $suffix);
        if (!is_file($path) || is_link($path) || !($stream = @fopen($path, 'rb'))) {
            $this->fail(404, 'Media file not found');
        }
        $size = $length = fstat($stream)['size'];
        $status = 200;
        $headers = [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Cross-Origin-Resource-Policy' => 'same-origin',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ];
        $video = str_starts_with($mime, 'video/');
        if ($video) {
            $headers['Accept-Ranges'] = 'bytes';
            if ($range !== null) {
                $interval = $this->byteRange($range, $size);
                if (!$interval) {
                    fclose($stream);
                    return response('', 416, $headers + ['Content-Range' => "bytes */$size"]);
                }
                [$first, $last] = $interval;
                if (fseek($stream, $first) !== 0) {
                    fclose($stream);
                    $this->fail(404, 'Media file not found');
                }
                $length = $last - $first + 1;
                $headers['Content-Range'] = "bytes $first-$last/$size";
                $status = 206;
            }
        }
        $disposition = $download && in_array($kind, ['image', 'video'], true) ? 'attachment' : 'inline';
        $name = $video ? 'gallery-video' : 'gallery-photo';
        $headers['Content-Disposition'] = "$disposition; filename=\"$name.$extension\"";
        $headers['Content-Length'] = (string) $length;
        $headers['Content-Type'] = $mime;
        return response()->stream(static function () use ($stream, $length): void {
            try {
                while ($length > 0 && !connection_aborted()) {
                    $chunk = fread($stream, min($length, 65536));
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    echo $chunk;
                    $length -= strlen($chunk);
                }
            } finally {
                fclose($stream);
            }
        }, $status, $headers);
    }
}
