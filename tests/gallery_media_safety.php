<?php
declare(strict_types=1);

// php -d extension=gd tests/gallery_media_safety.php [extracted-module-directory]
use BookStackGallery\Media\Embedded\Engine;
use BookStackGallery\Media\Embedded\GalleryError;

if (PHP_SAPI !== 'cli') {
    exit;
}
require_once ($argv[1] ?? __DIR__ . '/../module') . '/embedded/Engine.php';

function check(bool $ok, string $reason): void
{
    if (!$ok) {
        throw new RuntimeException($reason);
    }
}

function denied(int $status, callable $request): void
{
    try {
        $request();
    } catch (GalleryError $error) {
        check($error->getCode() === $status, "Expected $status, got $error");
        return;
    }
    throw new RuntimeException("Expected $status");
}

function response(): object
{
    return new class {
        public function stream(callable $send, int $status, array $headers): string
        {
            ob_start();
            try {
                $send();
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            check($status === 200 && (int) $headers['Content-Length'] === strlen($bytes), 'Incomplete response');
            return $bytes;
        }
    };
}

function pngChunk(string $type, string $data): string
{
    return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
}

function jpegSegment(int $marker, string $data): string
{
    return pack('CCn', 255, $marker, strlen($data) + 2) . $data;
}

function videoChecks(Engine $gallery, string $root, array $fields): void
{
    $probe = new ReflectionMethod(Engine::class, 'videoTrack');
    $track = ['codec_type' => 'video', 'codec_name' => 'h264', 'width' => 1280, 'height' => 720];
    $read = fn ($duration, ...$streams) => $probe->invoke($gallery,
        json_encode(['format' => compact('duration'), 'streams' => $streams]), 'MP4');
    check($read('5.000000', $track) === ['h264', 1280, 720], 'Valid video rejected');
    check($read('1', ['height' => 1280, 'width' => 720] + $track)[2] === 1280, 'Portrait rejected');
    denied(415, fn () => $read('N/A', $track));
    denied(415, fn () => $read('2', ['codec_name' => 'hevc'] + $track));
    denied(413, fn () => $read('5.001', $track));
    denied(413, fn () => $read('3', $track, ['codec_type' => 'audio', 'duration' => '6']));
    denied(413, fn () => $read('2', $track, ['width' => 1281] + $track));
    denied(413, fn () => $read('2', ['height' => 721] + $track));
    $file = "$root/video.mp4";
    $video = ['kind' => 'video'] + $fields;
    file_put_contents($file, 'invalid video header');
    denied(415, fn () => $gallery->upload($video, $file));
    if (!$tool = Engine::ffmpegPath()) {
        echo "SKIP live video processing (trusted Linux ffmpeg, ffprobe and prlimit unavailable)\n";
        return;
    }
    $process = proc_open([$tool, '-nostdin', '-loglevel', 'error', '-y', '-f', 'lavfi',
        '-i', 'color=size=160x120:duration=1', '-c:v', 'libx264', '-threads', '1', $file], [], $pipes);
    check(is_resource($process) && proc_close($process) === 0, 'Could not create video fixture');
    clearstatcache(true, $file);
    $id = $gallery->upload($video, $file)['item']['id'];
    check($gallery->serveMedia($id, 'video', [], null, true) === file_get_contents($file), 'Video bytes changed');
    check(getimagesizefromstring($gallery->serveMedia($id, 'thumb', [], null, false))[0] === 160, 'Missing poster');
    check(substr($gallery->serveMedia($id, 'preview', [], null, false), 4, 4) === 'ftyp', 'Missing preview');
    check(!glob("$root/.video-upload-*"), 'Leaked video work directory');
}

function exercise(string $root): void
{
    $actor = [
        'id' => 1, 'name' => 'Admin', 'admin' => true, 'member' => true, 'publish' => true, 'manager' => true,
        'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48, 'video_providers' => ['vimeo'],
        'video_max_seconds' => 5, 'video_max_height' => 720, 'image_max_mp' => 1, 'image_max_mib' => 1,
    ];
    $secret = random_bytes(32);
    $gallery = new Engine($root, $actor, $secret, true);
    $archive = new Engine($root, ['retain_originals' => true] + $actor, $secret);
    $db = new PDO('sqlite:' . $root . '/' . Engine::DATABASE);
    $prefix = function ($id) use ($db, $root) {
        $stmt = $db->prepare('SELECT digest FROM items WHERE id=?');
        $stmt->execute([$id]);
        return "$root/blobs/" . $stmt->fetchColumn();
    };
    $fields = ['title' => 'Scene', 'visibility' => 'member'];
    $image = imagecreatetruecolor(64, 32);
    imagefilledrectangle($image, 0, 0, 31, 31, 0xff0000);
    imagefilledrectangle($image, 32, 0, 63, 31, 0x0000ff);
    $file = "$root/source.jpg";
    imagejpeg($image, $file, 95);
    $tiff = "II*\0" . pack('VvvvVVV', 8, 1, 274, 3, 1, 6, 0);
    $secretText = 'Private camera GPS and author';
    $bytes = substr_replace(file_get_contents($file), jpegSegment(225, "Exif\0\0$tiff$secretText")
        . jpegSegment(254, $secretText) . jpegSegment(226, "ICC_PROFILE\0\x01\x01$secretText"), 2, 0);
    file_put_contents($file, $bytes);
    clearstatcache();

    // Model a pre-upgrade row pointing to the exact same uploaded bytes.
    $old = $gallery->upload($fields, $file)['item']['id'];
    $legacy = hash('sha256', $bytes);
    file_put_contents("$root/blobs/$legacy.original", $bytes);
    $db->prepare('UPDATE items SET digest=? WHERE id=?')->execute([$legacy, $old]);
    $id = $gallery->upload($fields, $file)['item']['id'];
    $clean = $gallery->serveMedia($id, 'image', [], null, true);
    check($gallery->serveMedia($old, 'image', [], null, false) === $bytes, 'Old original changed');
    check($clean === $gallery->serveMedia($id, 'image', [], null, false), 'Inline differs from download');
    check(!glob("$root/blobs/*.raw") && !str_contains($clean, $secretText) && !str_contains($clean, "Exif\0")
        && !str_contains($clean, 'ICC_PROFILE'), 'JPEG metadata retained');
    foreach ([$clean, $gallery->serveMedia($id, 'thumb', [], null, false)] as $surface) {
        $rotated = imagecreatefromstring($surface);
        check(imagesx($rotated) === 32 && imagesy($rotated) === 64 &&
            ((imagecolorat($rotated, 16, 8) >> 16) & 255) > 220, 'Orientation not baked into pixels');
    }
    $saved = $archive->upload($fields, $file)['item']['id'];
    $base = $prefix($saved);
    check($base !== $prefix($id) && file_get_contents("$base.raw") === $bytes, 'Private archive missing');
    check($archive->serveMedia($saved, 'image', [], null, true) === $clean, 'Raw download');
    denied(404, fn () => $archive->serveMedia($saved, 'raw', [], null, true));
    $archive->change('items', $saved, 'lifecycle', ['action' => 'recycle']);
    $db->prepare("UPDATE media_lifecycle SET expires_at='2020-01-01' WHERE item_id=?")->execute([$saved]);
    $archive->housekeeping();
    check(!glob("$base.*") && is_file($prefix($id) . '.original'), 'Archive expiry incorrect');

    $png = "$root/scene.png";
    imagealphablending($image, false);
    imagesavealpha($image, true);
    imagesetpixel($image, 8, 8, 0x600000ff);
    imagepng($image, $png);
    $srgb = pngChunk('sRGB', "\1");
    $src = file_get_contents($png);
    file_put_contents($png, substr_replace($src, $srgb . pngChunk('tEXt', "Author\0$secretText"), 33, 0));
    $item = $gallery->upload($fields, $png)['item']['id'];
    $result = $gallery->serveMedia($item, 'image', [], null, false);
    check(str_contains($result, $srgb) && !str_contains($result, $secretText)
        && imagecolorat(imagecreatefromstring($result), 8, 8) === 0x600000ff, 'PNG color/alpha or privacy');
    if (function_exists('imagewebp')) {
        $webp = "$root/scene.webp";
        imagewebp($image, $webp);
        $item = $gallery->upload($fields, $webp)['item']['id'];
        check(getimagesizefromstring($gallery->serveMedia($item, 'image', [], null, true))[2] === IMAGETYPE_WEBP,
            'WebP output');
    }
    file_put_contents($png, substr_replace($src, pngChunk('acTL', pack('NN', 2, 0)), 33, 0));
    denied(415, fn () => $gallery->upload($fields, $png));
    imagepng(imagecreatetruecolor(1001, 1000), "$root/large.png");
    denied(413, fn () => $gallery->upload($fields, "$root/large.png"));
    file_put_contents("$root/large.bin", str_repeat('a', 1048577));
    denied(413, fn () => $gallery->upload($fields, "$root/large.bin"));
    $linksOff = new Engine($root, ['external_links' => false] + $actor, $secret);
    $link = ['kind' => 'link', 'url' => 'https://vimeo.com/1234'] + $fields;
    denied(403, fn () => $linksOff->upload($link, null));
    denied(400, fn () => $gallery->upload(['url' => 'https://youtu.be/abcdefghijk'] + $link, null));
    $gallery->upload($link, null);
    videoChecks($gallery, $root, $fields);
    check(!glob("$root/blobs/.upload-*"), 'Leaked temporary blob');
}

$root = sys_get_temp_dir() . '/gallery-media-' . bin2hex(random_bytes(16));
check(mkdir($root, 0700), 'Cannot create fixture directory');
try {
    exercise($root);
} finally {
    foreach ([...glob("$root/blobs/*"), ...glob("$root/*")] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir("$root/blobs")) {
        rmdir("$root/blobs");
    }
    rmdir($root);
}
echo "PASS media privacy, orientation, legacy access, raw expiry, image and video limits, link restrictions\n";
