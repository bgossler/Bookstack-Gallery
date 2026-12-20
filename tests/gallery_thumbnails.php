<?php

declare(strict_types=1);

// php -d extension=gd tests/gallery_thumbnails.php [extracted-module-directory]
if (PHP_SAPI !== 'cli') {
    exit;
}
$module = $argv[1] ?? __DIR__ . '/../module';
require_once "$module/embedded/Engine.php";
$engine = BookStackGallery\Media\Embedded\Engine::class;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

// Read through the real streaming callback without a BookStack installation.
function response(): object
{
    return new class {
        public function stream(callable $send, int $status, array $headers): array
        {
            ob_start();
            try {
                $send();
                $bytes = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            check($status === 200 && (int) $headers['Content-Length'] === strlen($bytes), 'Incomplete stream');
            check($headers['Cache-Control'] === 'private, no-store', 'Unexpected cache policy');
            return [$headers, $bytes];
        }
    };
}

function expectDenied(callable $request, int $status): void
{
    try {
        $request();
    } catch (BookStackGallery\Media\Embedded\GalleryError $error) {
        check($error->getCode() === $status, "Expected HTTP $status, got {$error->getCode()}");
        return;
    }
    throw new RuntimeException("Expected HTTP $status, got media");
}

function screenshot(string $path): string
{
    // Deterministic sky, distant hills, textured grass and an on-screen status panel.
    $scene = imagecreatetruecolor(1280, 720);
    for ($y = 0; $y < 420; ++$y) {
        imageline($scene, 0, $y, 1279, $y, 0x497cad + intdiv($y, 6) * 0x010101);
    }
    $random = new Random\Randomizer(new Random\Engine\Mt19937(7));
    for ($x = 0; $x < 1280; ++$x) {
        $ridge = (int) (330 + 52 * sin($x / 83) + 17 * cos($x / 29));
        imageline($scene, $x, $ridge, $x, 719, 0x394e3b + $random->getInt(0, 32) * 0x010101);
        for ($y = 435; $y < 720; ++$y) {
            imagesetpixel($scene, $x, $y, 0x374920 + $random->getInt(0, 95) * 0x010101);
        }
    }
    imagefilledrectangle($scene, 26, 28, 308, 67, 0x17202a);
    imagestring($scene, 5, 42, 40, 'VALLEY  /  12:34  /  60 FPS', 0xf0f2f5);
    check(imagepng($scene, $path), 'Cannot write screenshot');
    $thumb = imagecreatetruecolor(480, 270);
    imagealphablending($thumb, false);
    imagecopyresampled($thumb, $scene, 0, 0, 0, 0, 480, 270, 1280, 720);
    imagesavealpha($thumb, true);
    ob_start();
    imagepng($thumb);
    return ob_get_clean();
}

function exercise(string $engine, string $root): void
{
    $actor = [
        'id' => 1, 'name' => 'Admin', 'roles' => [1], 'admin' => true, 'member' => true, 'manager' => true,
        'publish' => true, 'create_album' => true, 'create_subalbum' => true, 'delete_album' => true,
        'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48,
    ];
    $secret = random_bytes(32);
    $admin = new $engine($root, $actor, $secret, true);
    $guest = new $engine($root, ['id' => 0, 'member' => false, 'publish' => false], $secret);
    $db = new PDO('sqlite:' . $root . '/' . $engine::DATABASE);
    $album = $admin->change('albums', null, null, ['name' => 'Private', 'visibility' => 'member'])['album'];
    $scope = ['album' => $album['id']];
    $path = "$root/screen.png";
    $png = screenshot($path);
    $id = $admin->upload($scope + ['title' => 'Landscape', 'visibility' => 'public'], $path)['item']['id'];
    $prefix = "$root/blobs/" . $db->query('SELECT digest FROM items')->fetchColumn();
    $ext = function_exists('imagewebp') ? 'webp' : 'png';
    [$headers, $bytes] = $admin->serveMedia($id, 'thumb', $scope, null, false);
    check($headers['Content-Type'] === "image/$ext" && str_ends_with($headers['Content-Disposition'], ".$ext\""),
        'Incorrect thumbnail headers');
    check($bytes === file_get_contents("$prefix.thumb.$ext"), 'Wrong thumbnail file');
    $info = getimagesizefromstring($bytes);
    check($info[0] === 480 && $info[1] === 270 && $info['mime'] === "image/$ext", 'Wrong thumbnail encoding');
    check($ext === 'webp' ? strlen($bytes) < strlen($png) && !file_exists("$prefix.thumb.png") : $bytes === $png,
        'Unexpected thumbnail size or duplicate file');
    printf("Screenshot thumbnail: PNG %d bytes, selected %s %d bytes\n", strlen($png), $ext, strlen($bytes));
    [$download, $original] = $admin->serveMedia($id, 'image', $scope, null, true);
    check($original === file_get_contents("$prefix.original")
        && getimagesizefromstring($original)[0] === 1280 && str_starts_with($download['Content-Disposition'], 'attachment'),
        'Expected the full-size re-encoded download');

    // A public placement may be viewed directly without revealing its private album.
    expectDenied(fn () => $guest->serveMedia($id, 'thumb', $scope, null, false), 404);
    check($guest->serveMedia($id, 'thumb', [], null, false)[1] === $bytes, 'Published media unavailable');
    expectDenied(fn () => $admin->serveMedia($id, 'thumb', ['album' => []], null, false), 400);
    expectDenied(fn () => $admin->serveMedia($id, 'thumb', ['album' => 'unsorted'], null, false), 404);

    // An existing PNG-only catalog remains usable even on a WebP-capable host.
    if ($ext === 'webp') {
        unlink("$prefix.thumb.webp");
        file_put_contents("$prefix.thumb.png", $png);
        check($admin->serveMedia($id, 'thumb', $scope, null, false)[1] === $png, 'Legacy PNG unavailable');
        file_put_contents("$prefix.thumb.webp", $bytes);
    }
    // Simulate a video poster with both suffixes present, without requiring FFmpeg.
    $public = $admin->change('albums', null, null, ['name' => 'Public', 'visibility' => 'public'])['album'];
    $openScope = ['album' => $public['id']];
    $video = $admin->upload($openScope + ['title' => 'Poster', 'visibility' => 'member'], $path)['item']['id'];
    $db->prepare("INSERT INTO item_videos (item_id, kind, format) VALUES (?, 'video', 'MP4')")->execute([$video]);
    [$posterHeaders, $poster] = $admin->serveMedia($video, 'thumb', $openScope, null, false);
    check($posterHeaders['Content-Type'] === 'image/png' && $poster === $png, 'Video poster changed');
    expectDenied(fn () => $guest->serveMedia($video, 'thumb', $openScope, null, false), 404);

    $stripes = imagecreatetruecolor(480, 270);
    for ($x = 0; $x < 480; ++$x) {
        imageline($stripes, $x, 0, $x, 269, $x % 3 === 0 ? 0x001134 : 0xffcc99);
    }
    imagepng($stripes, "$root/stripes.png");
    $other = $admin->upload(['title' => 'Pattern', 'visibility' => 'member'], "$root/stripes.png")['item']['id'];
    $unsorted = ['album' => 'unsorted'];
    [$headers, $graphic] = $admin->serveMedia($other, 'thumb', $unsorted, null, false);
    check($headers['Content-Type'] === 'image/png' && getimagesizefromstring($graphic)[2] === IMAGETYPE_PNG,
        'Expected a lossless PNG for the striped graphic');
    expectDenied(fn () => $guest->serveMedia($other, 'thumb', [], null, false), 404);

    $admin->change('items', $id, 'lifecycle', ['action' => 'recycle']);
    expectDenied(fn () => $admin->serveMedia($id, 'thumb', $scope, null, false), 404);
    $expire = $db->prepare("UPDATE media_lifecycle SET expires_at='2020-01-01T00:00:00.000000+00:00' WHERE item_id=?");
    $expire->execute([$id]);
    $admin->housekeeping();
    check(is_file("$prefix.original") && is_file("$prefix.thumb.png") && is_file("$prefix.thumb.$ext"),
        'Removed shared blobs before the last reference expired');
    $admin->change('items', $video, 'lifecycle', ['action' => 'recycle']);
    $expire->execute([$video]);
    $admin->housekeeping();
    check(!glob("$prefix.*"), 'Expired original or thumbnail retained');
}

$root = sys_get_temp_dir() . '/gallery-thumbs-' . bin2hex(random_bytes(16));
check(mkdir($root, 0700), 'Cannot create fixture directory');
try {
    exercise($engine, $root);
} finally {
    foreach ([...glob("$root/blobs/*"), ...glob("$root/*")] as $path) {
        if (is_file($path)) {
            check(unlink($path), "Cannot remove $path");
        }
    }
    if (is_dir("$root/blobs")) {
        rmdir("$root/blobs");
    }
    rmdir($root);
}
echo "PASS thumbnail selection, legacy PNG, video poster, sanitized download, access and shared blob expiry\n";
