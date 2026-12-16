<?php

declare(strict_types=1);

// php tests/gallery_benchmark.php [module-directory] [samples-per-case] [max-images]
// For older catalogs with slow placement lookups use 3 samples and 10000 max images.
// CLI only, with pdo_sqlite and mbstring. No BookStack, GD, HTTP, or live catalog.
if (PHP_SAPI !== 'cli') {
    exit;
}
$module = $argv[1] ?? __DIR__ . '/../module';
$samples = filter_var($argv[2] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$maxImages = filter_var($argv[3] ?? 50000, FILTER_VALIDATE_INT);
if (!$samples || !is_file("$module/embedded/Engine.php") || !in_array($maxImages, [100, 10000, 50000], true)) {
    throw new InvalidArgumentException('Expected a module directory, positive sample count and 100, 10000 or 50000 max images');
}
require_once "$module/embedded/Engine.php";
$engine = BookStackGallery\Media\Embedded\Engine::class;

// Minimal stand-in for the framework's streamed response. Verify a real file open and read.
function response(): object
{
    return new class {
        public function stream(callable $send, int $status, array $headers): void
        {
            ob_start();
            try {
                $send();
                if ($status !== 200 || $headers['Content-Type'] !== 'image/png' || ob_get_contents() !== 'fixture') {
                    throw new RuntimeException('Unexpected thumbnail response');
                }
            } finally {
                ob_end_clean();
            }
        }
    };
}

function seedGallery(string $file, int $size): void
{
    $db = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA foreign_keys=ON');
    $db->beginTransaction();
    $album = $db->prepare("INSERT INTO albums (id, name, visibility, contribution) VALUES (?, ?, ?, 'members')");
    for ($i = 0; $i < 10; $i++) {
        $album->execute([md5("album$i"), "Collection $i", $i === 0 ? 'public' : 'member']);
    }
    $tag = $db->prepare("INSERT INTO tags (id, kind, creator_id, creator_name) VALUES (?, 'community', 1, 'Member 1')");
    $name = $db->prepare('INSERT INTO tag_names (tag_id, name, name_key, preferred) VALUES (?, ?, ?, 1)');
    for ($i = 1; $i <= 20; $i++) {
        $tag->execute([$i]);
        $label = $i === 1 ? 'Dawn' : "Subject $i";
        $name->execute([$i, $label, strtolower($label)]);
    }
    $item = $db->prepare('INSERT INTO items (id, digest, format, width, height, title, description,
        owner_id, author, created_at, visibility, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $placement = $db->prepare("INSERT INTO item_placements
        (item_id, album_id, visibility_mode, visibility, status, is_primary) VALUES (?, ?, 'inherit', ?, ?, ?)");
    $life = $db->prepare('INSERT INTO media_lifecycle (item_id, source_album_id) VALUES (?, ?)');
    $assign = $db->prepare('INSERT INTO item_tags (item_id, tag_id) VALUES (?, ?)');
    for ($i = 0; $i < $size; $i++) {
        $id = md5("image$i");
        $primary = md5('album' . ($i % 10));
        [$visibility, $status] = $i % 10 === 0 ? ['public', 'published'] : ['member', 'member'];
        $title = ($i % 10 === 0 ? 'Dawn' : 'Daylight') . " scene $i";
        $owner = 1 + $i % 37;
        $item->execute([$id, hash('sha256', $id), ['JPEG', 'PNG', 'WEBP'][$i % 3], 1920 + $i % 3, 1080,
            $title, "Local landscape photograph number $i", $owner, "Member $owner",
            gmdate('Y-m-d\TH:i:s.000000+00:00', 1600000000 + $i), $visibility, $status]);
        $placement->execute([$id, $primary, $visibility, $status, 1]);
        if ($i % 10 === 0) {
            $placement->execute([$id, 'unsorted', 'member', 'member', 0]);
        }
        $life->execute([$id, $primary]);
        $assign->execute([$id, 1 + $i % 20]);
    }
    $db->commit();
}

function benchmarkGallery(string $engine, string $root, string $thumb, int $size, int $samples): void
{
    $actor = [
        'id' => 2, 'name' => 'Member 2', 'roles' => [2], 'admin' => false, 'member' => true,
        'manager' => false, 'publish' => false, 'create_album' => false, 'create_subalbum' => false,
        'delete_album' => false, 'grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48,
    ];
    $secret = random_bytes(32);
    $start = hrtime(true);
    new $engine($root, $actor, $secret, true);
    seedGallery("$root/" . $engine::DATABASE, $size);
    if (file_put_contents($thumb, 'fixture') !== 7) {
        throw new RuntimeException('Could not create thumbnail fixture');
    }
    $offset = intdiv($size * 9, 600) * 60;
    printf("\n%d images, fixture %.1f ms, later offset %d\n", $size, (hrtime(true) - $start) / 1e6, $offset);
    printf("%-18s %9s %9s %8s %8s %10s\n", 'request', 'p50_ms', 'p95_ms', 'returned', 'total', 'json_bytes');
    $album = ['album' => md5('album1')];
    $preview = ['q' => 'dawn', 'limit' => 6];
    $cases = [
        'first' => ['items', [], $size],
        'later' => ['items', ['offset' => $offset], $size],
        'album' => ['items', $album, intdiv($size, 10)],
        'albums' => ['albums', [], 11],
        'search-images' => ['items', $preview + ['kind' => 'image'], intdiv($size, 10)],
        'search-videos' => ['items', $preview + ['kind' => 'video'], 0],
        'search-entities' => ['search', ['q' => 'dawn'], 1],
        'thumb' => ['thumb', $album, 1],
    ];
    foreach ($cases as $label => [$section, $params, $expected]) {
        $times = [];
        for ($i = 0; $i <= $samples; $i++) {
            $start = hrtime(true);
            $gallery = new $engine($root, $actor, $secret);
            $gallery->housekeeping();
            if ($section === 'thumb') {
                $gallery->serveMedia(md5('image1'), 'thumb', $params, null, false);
                $bytes = 0;
                $returned = $total = 1;
            } else {
                $result = $gallery->read($section, $params);
                $bytes = strlen(json_encode($result, JSON_THROW_ON_ERROR));
                $returned = isset($result['items']) ? count($result['items']) : array_sum(array_map('count', $result));
                $total = $result['total'] ?? $returned;
            }
            unset($gallery);
            if ($i > 0) { // Discard the first run of each case.
                $times[] = (hrtime(true) - $start) / 1e6;
            }
            if ($total !== $expected || $returned !== min($params['limit'] ?? 60, $expected - ($params['offset'] ?? 0))) {
                throw new RuntimeException("Unexpected result count for $label");
            }
        }
        sort($times);
        printf("%-18s %9.2f %9.2f %8d %8d %10d\n", $label, $times[(int) ceil(.5 * $samples) - 1],
            $times[(int) ceil(.95 * $samples) - 1], $returned, $total, $bytes);
    }
}

printf("PHP %s, SQLite %s, schema %d, %d samples after one warmup, nearest-rank percentiles\n",
    PHP_VERSION, (new PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn(), $engine::SCHEMA, $samples);
foreach ([100, 10000, 50000] as $size) {
    if ($size > $maxImages) {
        break;
    }
    $root = sys_get_temp_dir() . '/gallery-benchmark-' . bin2hex(random_bytes(16));
    if (!mkdir($root, 0700)) {
        throw new RuntimeException('Could not create temporary gallery');
    }
    $file = "$root/" . $engine::DATABASE;
    $thumb = "$root/blobs/" . hash('sha256', md5('image1')) . '.thumb.png';
    try {
        benchmarkGallery($engine, $root, $thumb, $size, $samples);
    } finally {
        foreach ([$thumb, $file, "$file-journal", "$file-shm", "$file-wal"] as $path) {
            if (is_file($path) && !unlink($path)) {
                throw new RuntimeException('Could not remove benchmark artifact');
            }
        }
        foreach (["$root/blobs", $root] as $dir) {
            if (is_dir($dir) && !rmdir($dir)) {
                throw new RuntimeException('Could not remove benchmark directory');
            }
        }
    }
}
