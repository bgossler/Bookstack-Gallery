<?php
declare(strict_types=1);

// Exercise the extracted release's real controller and storage using in-memory host adapters.
namespace Illuminate\Http {
    final class Request
    {
        public function __construct(private array $values = []) {}
        public function isMethod(string $method): bool { return $method === (isset($this->values['action']) ? 'POST' : 'GET'); }
        public function input(string $name): mixed { return $this->values[$name] ?? null; }
        public function query(string $name, mixed $default = null): mixed { return $this->values[$name] ?? $default; }
        public function integer(string $name, int $default): int { return (int) $this->query($name, $default); }
    }
}

namespace {
    use BookStackGallery\Media\Gallery;
    use Illuminate\Http\Request;

    if (PHP_SAPI !== 'cli' || !isset($argv[1])) {
        exit(1);
    }
    $module = realpath($argv[1]);
    if (!$module || !is_file("$module/readme.md")) {
        throw new RuntimeException('Pass the extracted release directory');
    }
    require "$module/Gallery.php";
    function check(bool $ok, string $message): void {
        if (!$ok) throw new RuntimeException($message);
    }
    function report(Throwable $error): never { throw $error; }
    function base_path(string $part): string { return $GLOBALS['root'] . '/' . $part; }
    function storage_path(string $part): string { return base_path("storage/$part"); }
    function config(string $key): string { return $GLOBALS['key']; }
    function setting(?string $name = null, mixed $fallback = null): mixed {
        static $store;
        $store ??= new class {
            public array $values = [];
            public function put(string $name, string $value): void { $this->values[$name] = $value; }
        };
        return $name === null ? $store : ($store->values[$name] ?? $fallback);
    }
    function user(): object {
        static $actor;
        return $actor ??= new class {
            public int $id = 1;
            public string $name = 'Host user';
            public bool $admin = true;
            public object $roles;
            public function __construct() { $this->roles = $this; }
            public function isGuest(): bool { return false; }
            public function hasSystemRole(string $name): bool { return $this->admin && $name === 'admin'; }
            public function pluck(string $field): self { return $this; }
            public function all(): array { return [$this->admin ? 1 : 2]; }
        };
    }
    function response(?string $body = null, int $status = 200, array $headers = []): mixed {
        if ($body !== null) return compact('body', 'status', 'headers');
        return new class {
            public function json(array $data, int $status, array $headers): array { return compact('data', 'status', 'headers'); }
            public function view(string $name, array $data, int $status, array $headers): array {
                return compact('name', 'data', 'status', 'headers');
            }
        };
    }
    function abort_unless(bool $ok, int $status): void { check($ok, "Unexpected status $status"); }

    $root = sys_get_temp_dir() . '/gallery-release-' . bin2hex(random_bytes(16));
    $key = random_bytes(32);
    $dir = storage_path('app/media-gallery');
    $db = "$dir/gallery.sqlite3";
    try {
        check(mkdir(storage_path('app'), 0700, true), 'Missing host storage');
        setting()->put('unrelated-module-embedded', 'enabled');
        setting()->put('unrelated-module-role-map', '{"member":[2],"gallery_admin":[2],"publish":[2]}');
        $gallery = new Gallery();
        $request = new Request();
        $state = $gallery->system($request)['data'];
        check(!Gallery::active() && !$state['existing'] && !$state['initialized'] && $state['can_enable']
            && $state['path'] === $dir && !file_exists($dir), 'Fresh install expected');
        $settings = $gallery->settingsPage();
        check(is_file("$module/views/{$settings['name']}.blade.php"), 'Missing settings view');
        check($gallery->system(new Request(['action' => 'enable']))['data']['enabled'], 'Enable failed');
        check(is_dir("$dir/blobs") && is_file($db), 'Gallery storage missing');
        $page = $gallery->index();
        check(is_file("$module/views/{$page['name']}.blade.php"), 'Missing gallery view');
        check(!$page['data']['actor']['publish'], 'Default publishing grant');
        foreach (['js', 'css'] as $kind) {
            $version = $page['data'][$kind.'Version'];
            $asset = $gallery->asset(new Request(['v' => $version]), $kind);
            check($asset['body'] === file_get_contents("$module/assets/gallery.$kind")
                && str_contains($asset['headers']['Cache-Control'], 'immutable'), "Invalid versioned $kind");
            check(!str_contains($gallery->asset($request, $kind)['headers']['Cache-Control'], 'immutable'), 'Stale asset risk');
        }
        user()->admin = false;
        $actor = $gallery->index()['data']['actor'];
        check(!$actor['admin'] && !$actor['member'] && !$actor['publish'] && !$actor['manager'], 'Inherited role mapping');
        check($gallery->system($request)['status'] === 403, 'Unmapped user gained setup access');
        $response = $gallery->items($request);
        check($response['data'] === ['items' => [], 'total' => 0], 'Expected empty gallery');
        $pdo = new PDO("sqlite:$db");
        foreach (['items', 'tags', 'item_placements', 'item_videos', 'media_lifecycle'] as $table) {
            check(!$pdo->query("SELECT count(*) FROM $table")->fetchColumn(), "Unexpected data in $table");
        }
        check($pdo->query('SELECT id FROM albums')->fetchAll(PDO::FETCH_COLUMN) === ['unsorted'], 'Unexpected seed albums');
        echo "PASS isolated setup, empty catalog, host permission defaults, views and versioned assets\n";
    } finally {
        unset($pdo);
        foreach ([$db, "$db-journal", "$db-wal", "$db-shm"] as $file) {
            if (is_file($file)) unlink($file);
        }
        foreach (["$dir/blobs", $dir, storage_path('app'), base_path('storage'), $root] as $path) {
            if (is_dir($path)) rmdir($path);
        }
    }
}
