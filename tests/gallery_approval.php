<?php
declare(strict_types=1);

use BookStackGallery\Media\Embedded\Engine;
use BookStackGallery\Media\Embedded\GalleryError;

if (PHP_SAPI !== 'cli') exit;
$module = $argv[1] ?? __DIR__ . '/../module';
require "$module/embedded/Engine.php";

function check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function cannotApprove(Engine $actor, string $id, string $album = 'unsorted'): void
{
    try {
        $actor->change('items', $id, 'decision', ['action' => 'approve', 'album' => $album, 'submitter_id' => 99]);
        throw new RuntimeException('Unauthorized approval succeeded');
    } catch (GalleryError $error) {
        check($error->getCode() === 403, 'Expected forbidden approval, got ' . $error->getMessage());
    }
}

function exercise(string $root, string $file): void
{
    $key = random_bytes(32);
    $policy = ['member' => true, 'manager' => true, 'admin' => true, 'site_admin' => true, 'publish' => true,
        'roles' => [], 'delete_album' => true, 'video_providers' => ['vimeo'], 'grace_hours' => 24,
        'retention_days' => 10, 'warning_hours' => 48, 'stop_percent' => 99, 'reserve_mib' => 512];
    $open = static fn (int $id, array $options = [], bool $install = false) =>
        new Engine($root, ['id' => $id, 'name' => "User $id"] + $options + $policy, $key, $install);
    $media = ['kind' => 'link', 'title' => 'Review fixture', 'url' => 'https://vimeo.com/12345'];
    $approve = ['action' => 'approve'];
    $strict = ['independent_approval' => true];
    $public = ['visibility' => 'public'];
    $member = ['visibility' => 'member'];

    // Start with actual pending and published data and remove the new column to reproduce a v3 catalog.
    $legacy = $open(1, [], true);
    $published = $legacy->upload($media + $public, null)['item'];
    check($published['status'] === 'published' && !$published['can_approve'], 'Default publishing changed');
    $pending = $open(1, ['publish' => false])->upload($media + $public, null)['item'];
    check($pending['status'] === 'pending' && !$pending['can_approve'], 'Non-publisher skipped review');
    unset($legacy);
    $db = new PDO("sqlite:$file");
    $db->exec('ALTER TABLE item_placements DROP COLUMN submitter_id; PRAGMA user_version=3');
    $owner = $open(1, $strict);
    $submitter = $open(2, $strict);
    $reviewer = $open(3, $strict + ['admin' => false, 'site_admin' => false, 'manager' => false]);
    $guest = $open(0, $strict + ['admin' => false, 'site_admin' => false, 'manager' => false,
        'member' => false, 'publish' => false]);
    check((int) $db->query('PRAGMA user_version')->fetchColumn() === 4, 'Migration failed');
    check(array_column($guest->read('items', [])['items'], 'id') === [$published['id']], 'Migration changed visibility');
    $queue = ['scope' => 'review'];
    check($owner->read('items', $queue)['items'][0]['can_approve'] === false, 'Legacy owner can approve');
    cannotApprove($owner, $pending['id']);
    check($reviewer->read('items', $queue)['items'][0]['can_approve'] === true, 'Independent reviewer blocked');
    $reviewer->change('items', $pending['id'], 'decision', $approve);

    $album = $owner->change('albums', null, null, ['name' => 'Showcase'] + $public)['album']['id'];
    $inherited = ['album' => $album, 'visibility' => 'inherit'];
    $item = $owner->upload($media + $inherited, null)['item'];
    $id = $item['id'];
    check($item['inherited'] && $item['status'] === 'pending' && !$item['can_approve'], 'Inherited upload published');
    check($guest->read('items', ['album' => $album])['total'] === 0, 'Pending upload visible');
    cannotApprove($owner, $id, $album);
    $reject = ['album' => $album, 'action' => 'reject', 'reason' => 'Needs changes'];
    check($owner->change('items', $id, 'decision', $reject)['item']['status'] === 'rejected', 'Rejection blocked');

    // A fresh request on someone else's media requires a third person. A mode-only change and
    // a duplicate placement must keep the actual submitter, even if made by an eligible reviewer.
    $resubmitted = $submitter->change('items', $id, 'visibility', $inherited)['item'];
    check($resubmitted['status'] === 'pending' && !$resubmitted['can_approve'], 'Resubmission published');
    $explicit = ['album' => $album] + $public;
    check($owner->change('items', $id, 'visibility', $explicit)['item']['status'] === 'pending', 'Mode change published');
    $duplicate = $owner->change('items', $id, 'place', $inherited)['item'];
    check(!$duplicate['can_approve'], 'Uploader can approve another submission of own media');
    cannotApprove($owner, $id, $album);
    cannotApprove($submitter, $id, $album);
    $owner->change('items', $id, 'lifecycle', ['action' => 'recycle']);
    $owner->change('items', $id, 'lifecycle', ['action' => 'restore']);
    $owner->change('items', $id, 'lifecycle', ['action' => 'unlink', 'album' => $album]);
    cannotApprove($submitter, $id);
    $approved = $reviewer->change('items', $id, 'decision', $approve)['item'];
    check($approved['status'] === 'published' && !$approved['can_approve'], 'Independent approval failed after recovery');
    $event = $owner->activity()['events'][0];
    check($event['action'] === 'Public review approve' && $event['actor_id'] === 3 && $event['target'] === $id
        && str_contains($event['details'], 'pending → published'), 'Missing approval audit');

    foreach ([$inherited, $explicit] as $placement) {
        $item = $owner->upload($media + $member, null)['item'];
        check($item['status'] === 'member', 'Member upload changed');
        $id = $item['id'];
        $placed = $submitter->change('items', $id, 'place', $placement)['item'];
        check($placed['status'] === 'pending' && !$placed['can_approve'], 'Public placement published');
        cannotApprove($submitter, $id, $album);
        cannotApprove($owner, $id, $album);
        $reviewer->change('items', $id, 'decision', $approve + ['album' => $album]);
        $primary = $submitter->change('items', $id, 'visibility', $public)['item'];
        check($primary['status'] === 'pending', 'Public visibility change published');
        cannotApprove($submitter, $id);
        $reviewer->change('items', $id, 'decision', $approve);
    }

    // Turning the setting on later still blocks a newly promoted submitter. Turning it off restores
    // the original ability to approve one's own pending request and auto-publish new placements.
    $off = $open(2, ['independent_approval' => false]);
    $id = $owner->upload($media + $member, null)['item']['id'];
    $open(2, ['publish' => false])->change('items', $id, 'visibility', $public);
    cannotApprove($submitter, $id);
    check($off->read('items', $queue)['items'][0]['can_approve'], 'Disabled setting still blocks submitter');
    $off->change('items', $id, 'decision', $approve);
    check($off->change('items', $id, 'place', $inherited)['item']['status'] === 'published', 'Auto-publish failed');
    $id = $owner->upload($media + $public, null)['item']['id'];
    cannotApprove($owner, $id);
    $open(1)->change('items', $id, 'decision', $approve);
    check($owner->read('items', $queue)['total'] === 0, 'Unexpected pending items');
    check(!$db->query('PRAGMA foreign_key_check')->fetch(), 'Damaged references');
}

$root = sys_get_temp_dir() . '/gallery-approval-' . bin2hex(random_bytes(12));
$file = "$root/" . Engine::DATABASE;
try {
    exercise($root, $file);
    echo "PASS independent approval, migration, inherited visibility, placement recovery, audit and default behavior\n";
} finally {
    gc_collect_cycles();
    foreach ([$file, "$file-journal", "$file-shm", "$file-wal"] as $path) {
        if (is_file($path)) unlink($path);
    }
    if (is_dir("$root/blobs")) rmdir("$root/blobs");
    if (is_dir($root)) rmdir($root);
}
