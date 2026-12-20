<?php
declare(strict_types=1);

use BookStackGallery\Media\Embedded\Engine;
use BookStackGallery\Media\Embedded\GalleryError;

if (PHP_SAPI !== 'cli') exit;
require __DIR__ . '/../module/embedded/Engine.php';

function check(bool $expected, string $message): void
{
    if (!$expected) throw new RuntimeException($message);
}

$base = sys_get_temp_dir() . '/gallery-activity-' . bin2hex(random_bytes(12));
$policy = ['member' => true, 'roles' => [], 'manager' => false, 'video_providers' => ['vimeo'],
    'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48, 'stop_percent' => 99, 'reserve_mib' => 512];
$key = random_bytes(32);
$file = "$base/" . Engine::DATABASE;
try {
    $admin = new Engine($base, ['id' => 1, 'name' => 'Reviewer', 'admin' => true, 'site_admin' => true,
        'publish' => true, 'delete_album' => true] + $policy, $key, true);
    $member = new Engine($base, ['id' => 2, 'name' => 'Contributor', 'admin' => false, 'publish' => false] + $policy, $key);
    $album = $admin->change('albums', null, null, ['name' => 'Shared', 'visibility' => 'public'])['album']['id'];
    $media = ['title' => 'Private title', 'kind' => 'link', 'url' => 'https://vimeo.com/12345',
        'album' => $album, 'visibility' => 'inherit'];
    $item = $member->upload($media, null)['item'];
    check($item['status'] === 'pending', 'Public review skipped');
    $id = $item['id'];
    $decision = ['album' => $album, 'action' => 'approve'];
    try {
        $member->change('items', $id, 'decision', $decision);
        throw new RuntimeException('Member could review');
    } catch (GalleryError $error) {
        check($error->getCode() === 403, 'Unexpected review error');
    }
    $admin->change('items', $id, 'decision', $decision);
    $admin->change('items', $id, 'visibility', ['album' => $album, 'visibility' => 'member']);
    $admin->change('items', $id, 'lifecycle', ['action' => 'recycle']);
    $admin->change('items', $id, 'lifecycle', ['action' => 'restore']);
    $admin->change('tags', null, null, ['action' => 'create', 'name' => 'Official']);
    $events = $admin->activity()['events'];
    check(array_column($events, 'action') === ['Tag create', 'Item restore', 'Item recycle', 'Item visibility',
        'Public review approve', 'Upload', 'Album create'], 'Missing or unexpected activity');
    check(str_contains($events[3]['details'], 'public → member') && str_contains($events[4]['details'], 'pending → published'),
        'Missing visibility or review history');
    check($events[5]['actor_id'] === 2 && $events[5]['target'] === $id && $events[4]['actor_id'] === 1,
        'Incorrect audit identity');
    check(!str_contains(json_encode($events), 'vimeo.com') && !str_contains(json_encode($events), 'Private title'),
        'Audit includes private content');

    // Simulate an unavailable log. No catalog change should commit without its activity entry.
    $pdo = new PDO("sqlite:$file");
    $pdo->exec("CREATE TRIGGER fail_activity BEFORE INSERT ON gallery_activity BEGIN SELECT RAISE(ABORT, 'log full'); END");
    try {
        $admin->change('items', $id, 'lifecycle', ['action' => 'recycle']);
        throw new RuntimeException('Unexpected commit without audit');
    } catch (PDOException $error) {
        check(str_contains($error->getMessage(), 'log full'), 'Wrong rollback cause');
    }
    check($admin->read('items', [])['total'] === 1, 'Recycle failed to roll back');
    $pdo->exec('DROP TRIGGER fail_activity');
    $admin->change('items', $id, 'lifecycle', ['action' => 'recycle']);
    $pdo->exec("UPDATE media_lifecycle SET expires_at='2000-01-01' WHERE recycled_at IS NOT NULL");
    $admin->housekeeping();
    $last = $admin->activity()['events'][0];
    check($last['target'] === $id && $last['actor_id'] === 0 && $last['action'] === 'Automatic expiry', 'Missing deletion event');
    echo "PASS public review, visibility, recovery, audit identity, redaction, transactional rollback and expiry\n";
} finally {
    unset($admin, $member, $pdo, $error);
    gc_collect_cycles();
    foreach ([$file, "$file-journal", "$file-shm", "$file-wal"] as $path) {
        if (is_file($path)) unlink($path);
    }
    if (is_dir("$base/blobs")) rmdir("$base/blobs");
    if (is_dir($base)) rmdir($base);
}
