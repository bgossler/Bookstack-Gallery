<?php

declare(strict_types=1);

// Run with php tests/embedded.php using pdo_sqlite and mbstring. No BookStack bootstrap is needed.
use BookStackGallery\Media\Embedded\Engine;
use BookStackGallery\Media\Embedded\GalleryError;

require_once __DIR__ . '/../module/embedded/Engine.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function expectUnavailable(callable $open, string $label): void
{
    try {
        $open();
    } catch (GalleryError $error) {
        check($error->getCode() === 503, "$label returned an unexpected status");
        return;
    }
    throw new RuntimeException("$label unexpectedly opened the catalog");
}

function checkAlbumRollback(Engine $engine, PDO $db): string
{
    $parent = $engine->change('albums', null, null, ['name' => 'Parent', 'visibility' => 'member'])['album'];
    $child = $engine->change('albums', null, null, [
        'name' => 'Child', 'visibility' => 'member', 'parent_id' => $parent['id'],
    ])['album'];
    $id = $child['id'];
    $before = $engine->read('albums', []);
    $preview = $engine->change('albums', $id, 'lifecycle', ['action' => 'preview', 'operation' => 'recycle']);
    $apply = ['action' => 'apply', 'operation' => 'recycle', 'token' => $preview['token']];

    // Abort the final insert after the parent and inheritance have changed and a recovery root exists.
    $db->exec("CREATE TRIGGER test_abort_recycle BEFORE INSERT ON recycled_albums
               BEGIN SELECT RAISE(ABORT, 'test recycle interruption'); END");
    try {
        $engine->change('albums', $id, 'lifecycle', $apply);
        throw new RuntimeException('Recycling ignored the injected failure');
    } catch (PDOException $error) {
        check(str_contains($error->getMessage(), 'test recycle interruption'), 'Unexpected recycle exception');
    }
    check($engine->read('albums', []) === $before, 'Failed recycle changed album hierarchy or permissions');
    check((int) $db->query('SELECT count(*) FROM recycled_album_roots')->fetchColumn() === 0,
        'Failed recycle committed a partial recovery record');
    $db->exec('DROP TRIGGER test_abort_recycle');
    $engine->change('albums', $id, 'lifecycle', $apply);
    check(array_column($engine->read('recovery', [])['albums'], 'id') === [$id], 'Retry did not recycle the child');
    $engine->change('albums', $id, 'lifecycle', ['action' => 'restore']);
    check($engine->read('albums', []) === $before, 'Restore did not recover the original hierarchy');
    return $id;
}

function addItem(PDO $db, string $id, string $album, string $digest): void
{
    $db->prepare("INSERT INTO items (id, digest, format, width, height, title, description,
        owner_id, author, created_at, visibility, status)
        VALUES (?, ?, 'PNG', 1, 1, 'Fixture', '', 1, 'Admin', '2020-01-01T00:00:00.000000+00:00', 'member', 'member')")
        ->execute([$id, $digest]);
    $db->prepare("INSERT INTO item_placements (item_id, album_id, visibility_mode, visibility, status, is_primary)
        VALUES (?, ?, 'inherit', 'member', 'member', 1)")->execute([$id, $album]);
    $db->prepare('INSERT INTO media_lifecycle (item_id, source_album_id) VALUES (?, ?)')->execute([$id, $album]);
}

function expireItem(Engine $engine, PDO $db, string $id): void
{
    $engine->change('items', $id, 'lifecycle', ['action' => 'recycle']);
    $engine->housekeeping();
    check(array_column($engine->read('recovery', [])['photos'], 'id') === [$id], 'Fresh recycle expired early');
    $db->prepare("UPDATE media_lifecycle SET expires_at = '2021-01-01T00:00:00.000000+00:00' WHERE item_id = ?")
        ->execute([$id]);
    $engine->housekeeping();
    $query = $db->prepare('SELECT 1 FROM items WHERE id = ?');
    $query->execute([$id]);
    check($query->fetchColumn() === false, 'Expired item remains in the catalog');
    check($db->query('PRAGMA foreign_key_check')->fetch() === false, 'Expiry left dangling references');
}

function exercise(string $root, string $file, string $digest, array $files): void
{
    $actor = [
        'id' => 1, 'name' => 'Admin', 'roles' => [1], 'admin' => true, 'member' => true, 'manager' => true,
        'publish' => true, 'create_album' => true, 'create_subalbum' => true, 'delete_album' => true,
        'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48,
    ];
    $secret = random_bytes(32);
    $open = static fn (bool $install = false) => new Engine($root, $actor, $secret, $install);
    expectUnavailable($open, 'Opening before install');
    check(!file_exists($root), 'A regular open created storage before installation');

    $engine = $open(true);
    check(is_file($file) && is_dir("$root/blobs"), 'Install did not create private storage');
    check(array_column($engine->read('albums', [])['albums'], 'id') === ['unsorted'], 'Missing default album');
    $db = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=ON');
    $version = static fn () => (int) $db->query('PRAGMA user_version')->fetchColumn();
    check($version() === Engine::SCHEMA, 'Unexpected schema version after install');
    $album = checkAlbumRollback($engine, $db);
    $first = bin2hex(random_bytes(16));
    $second = bin2hex(random_bytes(16));
    addItem($db, $first, $album, $digest);
    addItem($db, $second, $album, $digest);
    foreach ($files as $path) {
        check(file_put_contents($path, 'fixture') === 7, 'Could not create blob fixture');
    }
    $catalog = $engine->read('albums', []);
    unset($engine);
    check($open()->read('albums', []) === $catalog, 'Reopening changed the catalog');
    $db->exec('PRAGMA user_version=0');
    $engine = $open();
    check($version() === Engine::SCHEMA, 'Version-zero catalog did not upgrade');
    check($engine->read('albums', []) === $catalog, 'Upgrade changed the populated album list');
    check((int) $db->query('SELECT count(*) FROM item_placements')->fetchColumn() === 2,
        'Upgrade duplicated or removed placements');

    expireItem($engine, $db, $first);
    check(count(array_filter($files, 'is_file')) === count($files), 'Expiry deleted shared blobs');
    expireItem($engine, $db, $second);
    check(!array_filter($files, 'file_exists'), 'Expiry retained unreferenced blobs');
    check((int) $db->query('SELECT count(*) FROM media_blob_cleanup')->fetchColumn() === 0,
        'Blob cleanup left completed work queued');
    unset($engine);

    $future = Engine::SCHEMA + 1;
    $db->exec("PRAGMA user_version=$future");
    expectUnavailable($open, 'Opening a newer catalog');
    check($version() === $future, 'Opening a newer catalog downgraded its schema');
    $db->exec('PRAGMA user_version=' . Engine::SCHEMA);
    unset($version, $db);

    check(rename($file, "$file.saved"), 'Could not set up missing database test');
    expectUnavailable($open, 'Opening without a database');
    check(!file_exists($file), 'A missing database was silently recreated');
    check(rename("$file.saved", $file), 'Could not restore database fixture');
    check(rename("$root/blobs", "$root/blobs.saved"), 'Could not set up missing blob directory test');
    expectUnavailable($open, 'Opening without a blob directory');
    expectUnavailable(fn () => $open(true), 'Reinstalling with missing blobs and an existing database');
    check(!file_exists("$root/blobs"), 'Missing blob directory was silently recreated');
    check(rename("$root/blobs.saved", "$root/blobs"), 'Could not restore blob directory fixture');
    check(count($open()->read('albums', [])['albums']) === 3, 'Storage checks lost existing albums');
}

$temporary = sys_get_temp_dir() . '/gallery-test-' . bin2hex(random_bytes(16));
check(mkdir($temporary, 0700), 'Cannot create a private test directory');
$root = "$temporary/gallery";
$file = $root . '/' . Engine::DATABASE;
$digest = hash('sha256', 'fixture');
$files = ["$root/blobs/$digest.original", "$root/blobs/$digest.thumb.png", "$root/blobs/$digest.preview.mp4"];
try {
    exercise($root, $file, $digest, $files);
} finally {
    // Only remove known test artifacts. Unexpected files are never recursively deleted.
    foreach ([...$files, $file, "$file.saved", "$file-journal", "$file-shm", "$file-wal"] as $path) {
        if (is_file($path)) {
            check(unlink($path), "Cannot remove $path");
        }
    }
    foreach (["$root/blobs", "$root/blobs.saved", $root, $temporary] as $directory) {
        if (is_dir($directory)) {
            check(rmdir($directory), "Cannot remove $directory");
        }
    }
}
echo "PASS install, reopen, transaction rollback, upgrade, shared blob expiry and storage safeguards\n";
