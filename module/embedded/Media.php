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

    private function imageOrientation(string $raw, string $format): int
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
        while ($offset + 8 <= $length) {
            $size = unpack($png ? 'N' : 'V', $raw, $offset + ($png ? 0 : 4))[1];
            $type = substr($raw, $offset + ($png ? 4 : 0), 4);
            $offset += 8;
            $next = $offset + $size + ($png ? 4 : ($size % 2));
            if ($next > $length) {
                $this->fail(400, self::IMAGE_ERROR);
            }
            if (($png && $type === 'acTL') || (!$png && in_array($type, ['ANIM', 'ANMF'], true))) {
                $this->fail(415, 'Images must contain a single frame');
            }
            if ($type === ($png ? 'eXIf' : 'EXIF')) {
                $orientation = $this->orientation(substr($raw, $offset, min($size, 65536)));
            }
            if ($png && $type === 'IEND') {
                return $orientation;
            }
            $offset = $next;
        }
        if ($png) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        return $orientation;
    }

    private function processImage(string $path): array
    {
        $info = @getimagesize($path);
        [$format, $decode] = match ($info[2] ?? null) {
            IMAGETYPE_JPEG => ['JPEG', 'imagecreatefromjpeg'],
            IMAGETYPE_PNG => ['PNG', 'imagecreatefrompng'],
            IMAGETYPE_WEBP => ['WEBP', 'imagecreatefromwebp'],
            default => $this->fail(415, 'Use a JPEG, PNG, or WebP image'),
        };
        [$width, $height] = $info;
        if ($width * $height > 20000000) {
            $this->fail(413, 'Image exceeds 20 megapixels');
        }
        if (!$width || !$height) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        if (!function_exists($decode) || !function_exists('imagepng')) {
            $this->fail(503, "Image processing is unavailable. Ask an administrator to enable PHP GD with $format and PNG support.");
        }
        // Allow headroom for GD's row pointers and thumbnail buffers before decoding.
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($limit > 0 && memory_get_usage(true) + $height * (4 * $width + 48) + 16777216 > $limit) {
            $this->fail(413, 'Image exceeds available processing memory. Try a smaller image.');
        }
        $orientation = $this->imageOrientation((string) @file_get_contents($path), $format);
        $source = @$decode($path);
        if (!$source || imagesx($source) !== $width || imagesy($source) !== $height) {
            $this->fail(400, self::IMAGE_ERROR);
        }
        $scale = min(1, 480 / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $width, $height);
        unset($source);
        if (in_array($orientation, [2, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif ($orientation === 4) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180, 5, 8 => 90, 6, 7 => -90, default => 0,
        };
        if ($angle !== 0) {
            $image = imagerotate($image, $angle, 0);
            if (abs($angle) === 90) {
                [$width, $height] = [$height, $width];
            }
        }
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
        return compact('format', 'width', 'height', 'thumb', 'thumbSuffix');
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
            $link = $this->videoLink($this->text($data, 'url', 2048, true));
            return ['link' => $link, 'digest' => hash('sha256', "gallery-link\0" . $link['url']),
                'format' => 'PNG', 'width' => 0, 'height' => 0];
        }
        if (!in_array($kind, ['image', 'video'], true)) {
            $this->fail(400, 'Invalid media kind');
        }
        if (!$path || is_link($path) || !is_file($path) || !($path = realpath($path)) || !($size = filesize($path))) {
            $this->fail(400, 'Choose a non-empty media file');
        }
        $video = $kind === 'video';
        $limit = $video ? min(90, $this->actor['video_max_mib']) : 10;
        if ($size > $limit * 1048576) {
            $this->fail(413, "The file exceeds the $limit MiB limit.");
        }
        $this->requireStorage($size + ($video ? 4 * 1048576 : 0));
        $media = $video ? $this->processVideo($path) : $this->processImage($path);
        $digest = hash_file('sha256', $path);
        if (!$digest) {
            $this->fail(400, 'Could not read the uploaded file');
        }
        return $media + ['digest' => $digest, 'original' => $path, 'size' => $size];
    }

    // Write beside the destination, then atomically publish the complete file under the SQLite writer lock.
    private function storeBlob(string $path, string $content, ?int $fileSize): bool
    {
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
            if ($fileSize !== null) {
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

    public function upload(array $data, ?string $tmpPath): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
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
                $this->requireStorage(($media['size'] ?? 0) + strlen($media['thumb'] ?? '') + strlen($media['preview'] ?? ''));
                $suffixes = ['original' => 'original', 'thumb' => $media['thumbSuffix'] ?? 'thumb.png', 'preview' => 'preview.mp4'];
                foreach ($suffixes as $key => $suffix) {
                    if (isset($media[$key])) {
                        $path = $this->blobPath($media['digest'], $suffix);
                        if ($this->storeBlob($path, $media[$key], $key === 'original' ? $media['size'] : null)) {
                            $created[] = $path;
                        }
                    }
                }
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
