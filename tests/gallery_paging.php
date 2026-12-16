<?php

declare(strict_types=1);

// php tests/gallery_paging.php [extracted-module-directory] (pdo_sqlite, mbstring)
if (PHP_SAPI !== 'cli') {
    exit;
}
$module = $argv[1] ?? __DIR__ . '/../module';
require_once "$module/embedded/Engine.php";
$engine = BookStackGallery\Media\Embedded\Engine::class;

const OPEN_ALBUM = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
const HIDDEN_ALBUM = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

function same(mixed $expected, mixed $actual, string $label): void
{
    if ($actual !== $expected) {
        throw new RuntimeException("$label expected " . json_encode($expected) . ', got ' . json_encode($actual));
    }
}

function denied(object $reader, array $params, int $status): void
{
    try {
        $reader->read('items', $params);
    } catch (BookStackGallery\Media\Embedded\GalleryError $error) {
        same($status, $error->getCode(), 'Access error for ' . json_encode($params));
        return;
    }
    throw new RuntimeException('Unexpected access to ' . json_encode($params));
}

function photoId(int $number): string
{
    return sprintf('%032x', $number);
}

function seed(PDO $db): void
{
    $db->exec('PRAGMA foreign_keys=ON');
    $album = $db->prepare("INSERT INTO albums(id, name, visibility, contribution) VALUES (?,?,?,'members')");
    $album->execute([OPEN_ALBUM, 'Coast', 'public']);
    $album->execute([HIDDEN_ALBUM, 'Cabin', 'member']);
    $db->exec("INSERT INTO tags(id, kind, creator_id, creator_name) VALUES (1, 'admin', 1, 'Admin');
        INSERT INTO tag_names(name_key, name, tag_id, preferred)
        VALUES ('forest','Forest',1,1), ('woods','Woods',1,0), ('trees','Trees',1,0)");

    // The first placement is primary. Identical timestamps force the id and album tie-breakers.
    $rows = [
        1 => [2, [HIDDEN_ALBUM => 'published', OPEN_ALBUM => 'published']],
        2 => [2, [HIDDEN_ALBUM => 'published']],
        3 => [2, [HIDDEN_ALBUM => 'member', OPEN_ALBUM => 'published']],
        4 => [3, [HIDDEN_ALBUM => 'member']],
        5 => [2, [OPEN_ALBUM => 'pending', HIDDEN_ALBUM => 'pending']],
        6 => [3, [HIDDEN_ALBUM => 'rejected']],
        7 => [3, [OPEN_ALBUM => 'published']],
    ];
    $item = $db->prepare("INSERT INTO items(id, digest, format, width, height, title, description,
        owner_id, author, created_at, visibility, status)
        VALUES (?, ?, 'PNG', 1, 1, ?, '', ?, ?, '2020-01-01T00:00:00.000000+00:00', ?, ?)");
    $life = $db->prepare('INSERT INTO media_lifecycle(item_id, source_album_id) VALUES (?, ?)');
    $place = $db->prepare('INSERT INTO item_placements(item_id, album_id, visibility_mode, visibility,
        status, is_primary, rejection_reason) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $tag = $db->prepare('INSERT INTO item_tags(item_id, tag_id) VALUES (?, 1)');
    foreach ($rows as $number => [$owner, $placements]) {
        $id = photoId($number);
        foreach ($placements as $albumId => $status) {
            $primary = $albumId === array_key_first($placements);
            $visibility = in_array($status, ['published', 'pending'], true) ? 'public' : 'member';
            if ($primary) {
                $item->execute([$id, hash('sha256', $id), "Scene $number", $owner,
                    $owner === 2 ? 'Mira' : 'Niko', $visibility, $status]);
                $life->execute([$id, $albumId]);
                if ($number <= 5) {
                    $tag->execute([$id]);
                }
            }
            $place->execute([$id, $albumId, $visibility, $visibility, $status, (int) $primary,
                $status === 'rejected' ? 'Needs edits' : '']);
        }
    }
    $db->prepare("INSERT INTO item_videos(item_id, kind, format) VALUES (?, 'video', 'MP4')")->execute([photoId(7)]);
}

function page(object $reader, array $params, array $numbers, ?int $total = null): array
{
    $result = $reader->read('items', $params);
    $label = json_encode($params);
    same($total ?? count($numbers), $result['total'], "Total for $label");
    same(array_map('photoId', $numbers), array_column($result['items'], 'id'), "Page for $label");
    return $result['items'];
}

function counts(array $rows): array
{
    return array_column($rows, 'count', 'name');
}

function exercise(string $engine, string $root, string $file): void
{
    $secret = random_bytes(32);
    $open = static fn (int $id, bool $publish = false, bool $admin = false) => new $engine($root, [
        'id' => $id, 'name' => 'Reader', 'roles' => [], 'admin' => $admin, 'member' => $id !== 0,
        'manager' => $admin, 'publish' => $publish, 'delete_album' => $admin,
        'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48,
    ], $secret, $admin);
    $admin = $open(1, true, true);
    seed(new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    $guest = $open(0);
    $member = $open(2);
    $publisher = $open(4, true);

    $public = page($guest, [], [7, 3, 2, 1]);
    same([OPEN_ALBUM, OPEN_ALBUM, null, OPEN_ALBUM], array_column($public, 'album'), 'Guest ranking');
    same(null, $public[2]['album_name'], 'Published file in a private album');
    same([], $public[2]['albums'], 'Hidden album list');
    same(false, str_contains(json_encode($public), HIDDEN_ALBUM), 'Hidden album identifier leak');
    same(false, str_contains(json_encode($public), 'Cabin'), 'Hidden album name leak');
    denied($guest, ['album' => HIDDEN_ALBUM], 404);
    denied($guest, ['scope' => 'mine'], 403);
    denied($member, ['scope' => 'review'], 403);

    $all = page($member, [], [7, 6, 4, 3, 2, 1]);
    same(OPEN_ALBUM, $all[3]['album'], 'Published placement outranks member primary');
    same(HIDDEN_ALBUM, $all[5]['album'], 'Member prefers primary when both published');
    same([HIDDEN_ALBUM, OPEN_ALBUM], array_column($all[5]['albums'], 'id'), 'Related album order');
    same(false, isset($all[1]['rejection_reason']), 'Rejection reason visible to unrelated member');
    same([], $all[0]['tags'], 'Tags leaked across page');
    same(['Forest'], array_column($all[2]['tags'], 'name'), 'Preferred tag name');
    same(false, isset($all[2]['tags'][0]['aliases']), 'Admin aliases leaked');
    same(['Trees', 'Woods'], page($admin, ['tag' => 'woods'], [4, 3, 2, 1])[0]['tags'][0]['aliases'], 'Admin aliases');
    page($member, ['limit' => 2, 'offset' => 2], [4, 3], 6);
    page($member, ['limit' => 2, 'offset' => 3], [3, 2], 6);
    page($member, ['limit' => 4, 'offset' => 4], [2, 1], 6);
    page($member, ['offset' => 12], [], 6);
    page($member, ['tag' => 'WOODS', 'offset' => 12], [], 4);
    page($member, ['kind' => 'video', 'q' => 'scene'], [7]);
    page($guest, ['kind' => 'image'], [3, 2, 1]);
    page($member, ['contributor' => 3], [7, 6, 4]);

    $mine = page($member, ['scope' => 'mine'], [5, 5, 3, 3, 2, 1, 1]);
    same(['pending', 'pending', 'published', 'member', 'published', 'published', 'published'],
        array_column($mine, 'status'), 'Mine retains placements');
    $review = page($publisher, ['scope' => 'review'], [5, 5]);
    same([OPEN_ALBUM, HIDDEN_ALBUM], array_column($review, 'album'), 'Review retains pending placements');
    page($publisher, [], [7, 6, 4, 3, 2, 1]);
    $filtered = page($member, ['album' => HIDDEN_ALBUM], [6, 4, 3, 2, 1]);
    same('member', $filtered[2]['status'], 'Album filter must precede ranking');
    same($filtered, page($member, ['q' => 'CABIN'], [6, 4, 3, 2, 1]), 'Album search must precede ranking');
    page($guest, ['q' => 'Cabin'], []);
    page($guest, ['q' => 'wOoD'], [3, 2, 1]);
    page($member, ['tag' => 'Woods'], [4, 3, 2, 1]);
    same(['Coast' => 3], counts($guest->read('albums', [])['albums']), 'Guest album counts');
    same(['Cabin' => 5, 'Coast' => 3, 'Unsorted' => 0], counts($member->read('albums', [])['albums']), 'Album counts');
    same([], $guest->read('search', ['q' => 'Cabin'])['albums'], 'Private album in guest search');
    same(['Cabin' => 5], counts($member->read('search', ['q' => 'cab'])['albums']), 'Album search count');
    same(['Forest' => 3], counts($guest->read('tags', [])['tags']), 'Guest tag count');
    same(['Forest' => 4], counts($member->read('search', ['q' => 'trees'])['tags']), 'Alias count');
    same(['Mira' => 3, 'Niko' => 1], counts($guest->read('search', ['q' => 'i'])['contributors']), 'Guest contributors');
    same(['Mira' => 3, 'Niko' => 3], counts($member->read('search', ['q' => 'i'])['contributors']), 'Member contributors');

    $admin->change('items', photoId(2), 'lifecycle', ['action' => 'recycle']);
    page($guest, [], [7, 3, 1]);
    page($member, ['q' => 'Woods'], [4, 3, 1]);
    $preview = $admin->change('albums', OPEN_ALBUM, 'lifecycle', ['action' => 'preview', 'operation' => 'recycle']);
    $admin->change('albums', OPEN_ALBUM, 'lifecycle', [
        'action' => 'apply', 'operation' => 'recycle', 'token' => $preview['token'],
    ]);
    denied($member, ['album' => OPEN_ALBUM], 404);
    same(null, page($guest, [], [1])[0]['album'], 'Guest fallback after album recycling');
    same('member', page($member, [], [6, 4, 3, 1])[2]['status'], 'Member fallback after album recycling');
    page($publisher, ['scope' => 'review'], [5]);
    page($member, ['kind' => 'video'], []);
    same(['Forest' => 1], counts($guest->read('tags', [])['tags']), 'Tag count after recycling');
    same(['Mira' => 1], counts($guest->read('search', ['q' => 'i'])['contributors']), 'Contributor count after recycling');
    same(['Cabin' => 4, 'Unsorted' => 0], counts($member->read('albums', [])['albums']), 'Albums after recycling');
}

$root = sys_get_temp_dir() . '/gallery-paging-' . bin2hex(random_bytes(16));
if (!mkdir($root, 0700)) {
    throw new RuntimeException('Cannot create private paging fixture');
}
$file = "$root/" . $engine::DATABASE;
try {
    exercise($engine, $root, $file);
} finally {
    foreach ([$file, "$file-journal", "$file-shm", "$file-wal"] as $path) {
        if (is_file($path)) {
            same(true, unlink($path), 'Remove paging fixture');
        }
    }
    foreach (["$root/blobs", $root] as $dir) {
        if (is_dir($dir)) {
            same(true, rmdir($dir), 'Remove paging directory');
        }
    }
}
echo "PASS gallery paging, access, ranking, search, counts and recycling\n";
