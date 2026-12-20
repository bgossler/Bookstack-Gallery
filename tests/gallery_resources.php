<?php
declare(strict_types=1);

// php -d extension=gd tests/gallery_resources.php [extracted-module-directory]
namespace BookStackGallery\Media\Embedded;

use PDO;
use ReflectionMethod;
use RuntimeException;

if (PHP_SAPI !== 'cli') {
    exit;
}
$module = $argv[1] ?? __DIR__ . '/../module';
require "$module/embedded/Engine.php";

// Exercise projected thresholds without depending on the test machine's disk.
const MIB = 1048576;
function disk_total_space(string $path): int { return 100000 * MIB; }
function disk_free_space(string $path): int { return $GLOBALS['free'] * MIB; }

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function denied(int $status, callable $request, string $reason): void
{
    try {
        $request();
    } catch (GalleryError $error) {
        check($error->getCode() === $status, "$reason returned {$error->getCode()} ({$error->getMessage()})");
        return;
    }
    throw new RuntimeException("$reason unexpectedly allowed");
}

function exercise(string $root, string $file): void
{
    global $free;
    $free = 50000;
    $secret = random_bytes(32);
    $actor = [
        'id' => 1, 'name' => 'Owner', 'member' => true, 'admin' => true, 'site_admin' => true,
        'publish' => true, 'manager' => true, 'roles' => [1], 'video_providers' => ['youtube'],
        'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48,
    ];
    $open = static fn (array $settings = []) => new Engine($root, $settings + $actor, $secret);
    $engine = new Engine($root, $actor, $secret, true);
    $db = new PDO("sqlite:$file");
    $data = ['title' => 'Test', 'visibility' => 'member'];
    $link = ['kind' => 'link', 'url' => 'https://youtu.be/0123456789a'] + $data;
    $bad = "$root/bad";
    $photo = "$root/photo.png";
    file_put_contents($bad, str_repeat('x', 600000));
    check(imagepng(imagecreatetruecolor(24, 24), $photo), 'Could not write PNG');

    denied(403, fn () => $open(['site_admin' => false])->usageReport(), 'Delegated admin usage report');
    check(!$engine->usageReport()['disk']['warning'], 'Unexpected warning at 50%');
    $free = 20000;
    check($engine->usageReport()['disk']['warning'] && !$engine->usageReport()['disk']['stopped'], '80% warning');
    $free = 10001;
    denied(507, fn () => $engine->upload($data, $bad), 'Projected stop threshold');
    $free = 10000;
    check($engine->usageReport()['disk']['stopped'], '90% cutoff');
    denied(507, fn () => $engine->upload($link, null), 'Disk cutoff');
    $free = 50000;
    denied(507, fn () => $open(['reserve_mib' => 49999])->upload($data, $bad), 'Free space reserve');

    $minute = $open(['uploads_minute' => 1]);
    denied(415, fn () => $minute->upload($data, $bad), 'Bad image');
    denied(429, fn () => $minute->upload($link, null), 'Bad image counted toward minute limit');
    $db->exec('UPDATE gallery_uploads SET started=started-61');
    denied(429, fn () => $open(['uploads_day' => 1])->upload($link, null), 'Day limit');
    denied(429, fn () => $open(['upload_mib_day' => 1])->upload($data, $bad), 'Daily bytes');
    $db->exec('UPDATE gallery_uploads SET started=started-86400');
    $minute->upload($link, null);
    check((int) $db->query('SELECT COUNT(*) FROM gallery_uploads')->fetchColumn() === 1, 'Expired history');
    $open(['id' => 2, 'uploads_minute' => 1, 'scan_uploads' => true])->upload($link, null);
    check($engine->usageReport()['totals']['bytes'] === 0, 'Links used blob storage');
    if (!Engine::scannerAvailable()) {
        denied(503, fn () => $open(['scan_uploads' => true])->upload($data, $bad), 'Missing scanner before decode');
    }
    $scan = new ReflectionMethod(Engine::class, 'requireCleanScan');
    $scan->invoke($engine, $photo, 0, "$photo: OK\n");
    denied(415, fn () => $scan->invoke($engine, $photo, 1, "$photo: FOUND"), 'Infected file');
    denied(503, fn () => $scan->invoke($engine, $photo, 2, "$photo: OK"), 'Scanner error');
    denied(503, fn () => $scan->invoke($engine, $photo, 0, ''), 'Skipped scan');
    denied(503, fn () => $scan->invoke($engine, $photo, 0, "$bad: OK"), 'Unexpected scan target');
    check($engine->usageReport()['disk']['reserved_bytes'] === 0, 'Leaked reservation after failure');

    // Pause the first request between its two writer transactions. A second
    // connection must be able to write, while observing the first reservation.
    $guard = new ReflectionMethod(Engine::class, 'guardedUpload');
    $video = ['kind' => 'video'] + $data;
    $other = $open(['id' => 2, 'video_jobs' => 1]);
    $quota = $open(['storage_mib_user' => 1]);
    $overlap = function () use ($engine, $quota, $other, $bad, $video, $data, $db) {
        global $free;
        check($engine->usageReport()['disk']['reserved_bytes'] === filesize($bad) + 4 * MIB, 'Video reservation');
        denied(429, fn () => $other->upload($video, $bad), 'Shared video slot');
        denied(507, fn () => $quota->upload($data, $bad), 'Concurrent owner quota');
        $free = 10023;
        denied(507, fn () => $other->upload($data, $bad), 'Concurrent disk reservation');
        $free = 50000;
        $db->exec('UPDATE gallery_uploads SET active_until=1 WHERE active_until>0');
        denied(415, fn () => $other->upload($video, $bad), 'Expired slot available to malformed clip');
        throw new GalleryError('Simulated failure', 400);
    };
    denied(400, fn () => $guard->invoke($engine, $video, $bad, $overlap), 'Interrupted upload');
    check($engine->usageReport()['disk']['reserved_bytes'] === 0, 'Expired or failed job kept its slot');

    $owner = $open(['retain_originals' => true]);
    $first = $owner->upload($data, $photo)['item']['id'];
    $files = glob("$root/blobs/*");
    $bytes = array_sum(array_map('filesize', $files));
    check(count($files) === 3 && $bytes > filesize($photo), 'Retained image and thumbnail missing');
    $open(['id' => 2, 'name' => 'Second', 'retain_originals' => true])->upload($data, $photo);
    $engine->change('items', $first, 'lifecycle', ['action' => 'recycle']);
    $report = $engine->usageReport();
    check($report['totals'] === ['items' => 4, 'bytes' => 2 * $bytes, 'recycled_bytes' => $bytes],
        'Shared or recycled files counted incorrectly');
    check(array_column($report['users'], 'bytes', 'owner_id') === [1 => $bytes, 2 => $bytes], 'Owner allocation');
    check($report['disk']['reserved_bytes'] === 0, 'Successful upload kept its slot');

    // Reopen a populated schema-2 catalog without the accounting tables.
    $db->exec('DROP TABLE gallery_uploads; DROP TABLE gallery_item_bytes; PRAGMA user_version=2');
    $engine = $open();
    check($engine->usageReport() === $report, 'Upgrade lost existing usage');
    // Leave space for the input but not its generated files. The transaction must
    // roll back the new item and its distinct (non-archived) blob set.
    $db->prepare('UPDATE gallery_item_bytes SET bytes=? WHERE item_id=?')->execute([MIB - filesize($photo), $first]);
    denied(507, fn () => $quota->upload($data, $photo), 'Encoded storage quota');
    check(glob("$root/blobs/*") === $files && $engine->usageReport()['totals']['items'] === 4, 'Quota rollback');
    denied(507, fn () => $quota->upload($data, $bad), 'Recycled usage before decoding');
    $db->exec("UPDATE media_lifecycle SET expires_at='2000-01-01' WHERE recycled_at IS NOT NULL");
    $engine->housekeeping();
    check($engine->usageReport()['totals'] === ['items' => 3, 'bytes' => $bytes, 'recycled_bytes' => 0],
        'Permanent expiry did not release storage');
    $quota->upload($data, $photo);
}

$root = sys_get_temp_dir() . '/gallery-resources-' . bin2hex(random_bytes(16));
$file = $root . '/' . Engine::DATABASE;
try {
    exercise($root, $file);
} finally {
    foreach (glob("$root/blobs/*") as $blob) {
        if (preg_match('/^[a-f0-9]{64}\.(original|raw|thumb\.(png|webp))$/D', basename($blob))) {
            unlink($blob);
        }
    }
    foreach (["$root/bad", "$root/photo.png", $file, "$file-journal", "$file-wal", "$file-shm"] as $path) {
        if (is_file($path)) unlink($path);
    }
    if (is_dir("$root/blobs")) rmdir("$root/blobs");
    if (is_dir($root)) rmdir($root);
}
echo "PASS upload rates, disk and owner limits, shared reservations, usage reports and migration\n";
