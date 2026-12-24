<?php
declare(strict_types=1);

// Exercise the extracted release's real controller and storage using in-memory host adapters.
namespace Illuminate\Http {
    final class Request
    {
        public function __construct(private array $values = [], private string $method = 'GET') {}
        public function isMethod(string $method): bool { return $method === $this->method; }
        public function input(string $name, mixed $default = null): mixed { return $this->values[$name] ?? $default; }
        public function only(array $fields): array { return array_intersect_key($this->values, array_flip($fields)); }
        public function file(string $name): mixed { return null; }
        public function query(string $name, mixed $default = null): mixed { return $this->values[$name] ?? $default; }
        public function integer(string $name, int $default): int { return (int) $this->query($name, $default); }
    }
}

namespace BookStack\Users\Models {
    final class Role
    {
        private function __construct(public int $id, public string $display_name, public string $system_name,
            public array $permissions = []) {}
        public function hasPermission(string $name): bool { return in_array($name, $this->permissions, true); }
        public static function fixtures(): array {
            static $roles;
            return $roles ??= [
                1 => new self(1, 'Administrators', 'admin', ['settings-manage']),
                2 => new self(2, 'Curators', '', ['users-manage']),
                3 => new self(3, 'Public', 'public'),
                4 => new self(4, 'Members', ''),
                5 => new self(5, 'Site maintainers', '', ['settings-manage']),
            ];
        }
        public static function query(): Rows { return new Rows(array_values(self::fixtures())); }
    }

    final class User
    {
        public Rows $roles;
        private function __construct(public int $id, public string $name, array $roles, private bool $guest = false) {
            $this->roles = new Rows($roles);
        }
        public function isGuest(): bool { return $this->guest; }
        public function can(string $permission): bool {
            foreach ($this->roles as $role) {
                if ($role->hasPermission($permission)) return true;
            }
            return false;
        }
        public static function query(): Rows {
            $roles = Role::fixtures();
            $data = [new self(0, 'Public', [$roles[3]], true), new self(1, 'Owner', [$roles[1]]),
                new self(2, 'Curator', [$roles[2]]), new self(3, 'Maintainer', [$roles[5]]),
                new self(5, 'Combined', [$roles[4], $roles[2]])];
            foreach (range(6, 30) as $id) $data[] = new self($id, "Reader $id", [$roles[4]]);
            return new Rows($data);
        }
    }

    // Only the query and collection operations exercised by the controller.
    final class Rows implements \IteratorAggregate
    {
        public function __construct(private array $rows) {}
        public function getIterator(): \Traversable { yield from $this->rows; }
        public function with(string $relation): self {
            \check($relation === ($this->rows[0] instanceof User ? 'roles.permissions' : 'permissions'),
                'Unexpected permission relation');
            return $this;
        }
        public function orderBy(string $key): self { return $this; }
        public function where(string $field, int $id): self { return $this->reject(fn ($u) => $u->id !== $id); }
        public function whereHas(string $relation, callable $filter): self {
            \check($relation === 'roles', 'Unexpected directory relation');
            return $this->reject(fn ($u) => !$filter($u->roles)->all());
        }
        public function whereIn(string $field, array $ids): self {
            \check($field === 'roles.id', 'Unexpected directory role key');
            return $this->reject(fn ($role) => !in_array($role->id, $ids, true));
        }
        public function whereRaw(string $sql, array $bindings): self {
            $term = strtr(substr($bindings[0], 1, -1), ['!!' => '!', '!%' => '%', '!_' => '_']);
            return $this->reject(fn ($u) => stripos($u->name, $term) === false);
        }
        public function limit(int $count): self { return new self(array_slice($this->rows, 0, $count)); }
        public function get(array $columns = []): self { return $this; }
        public function pluck(string $key): self { return new self(array_column($this->rows, $key)); }
        public function reject(callable $test): self { return new self(array_filter($this->rows, fn ($u) => !$test($u))); }
        public function map(callable $transform): self { return new self(array_map($transform, $this->rows)); }
        public function values(): self { return new self(array_values($this->rows)); }
        public function all(): array { return $this->rows; }
    }
}

namespace {
    use BookStack\Users\Models\Role;
    use BookStack\Users\Models\User;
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
    function user(): User { return $GLOBALS['currentUser']; }
    function response(?string $body = null, int $status = 200, array $headers = []): mixed {
        if ($body !== null) return compact('body', 'status', 'headers');
        return new class {
            public function json(array $data, int $status, array $headers): array { return compact('data', 'status', 'headers'); }
            public function view(string $name, array $data, int $status, array $headers): array {
                return compact('name', 'data', 'status', 'headers');
            }
        };
    }
    final class HttpAbort extends RuntimeException {}
    function abort_unless(bool $ok, int $status): void {
        if (!$ok) throw new HttpAbort("Unexpected status $status", $status);
    }
    function httpStatus(callable $request): int {
        try {
            return $request()['status'];
        } catch (HttpAbort $error) {
            return $error->getCode();
        }
    }

    function signIn(int $id): void {
        $GLOBALS['currentUser'] = User::query()->where('id', $id)->values()->all()[0];
    }

    function exerciseHostPermission(Gallery $gallery): void {
        $get = new Request();
        $actor = $gallery->index()['data']['actor'];
        check($actor['site_admin'] && $actor['admin'] && $actor['member'] && !$actor['publish'],
            'Settings permission must grant administration without publishing');
        $settings = $gallery->settings($get)['data'];
        check(!$settings['member'] && !$settings['gallery_admin'] && !$settings['publish']
            && array_column($settings['roles'], 'is_admin', 'id') === [1 => true, 2 => false, 4 => false, 5 => true],
            'Incorrect setup defaults or BookStack permission flags');
        $maintainer = static fn () => $gallery->permissions(new Request(['q' => '#3']))['data']['users'][0];
        $summary = $maintainer();
        check($summary['roles'][0]['is_admin'] && !$summary['effective']['publish']
            && $summary['sources']['publish'] === [], 'Settings role incorrectly reported');
        foreach (['site_admin', 'gallery_admin', 'member', 'manager', 'create_album', 'create_subalbum', 'delete_album'] as $key) {
            check($summary['effective'][$key] && $summary['sources'][$key] === [5], "Missing settings source for $key");
        }
        $eligible = static fn () => array_column($gallery->directory()['data']['users'], 'id');
        check($eligible() === [1, 3], 'Settings holders missing from album directory');
        check($gallery->activity($get)['status'] === 200 && $gallery->usage()['status'] === 200,
            'Settings holder cannot read reports');

        Role::fixtures()[5]->permissions = [];
        $actor = $gallery->index()['data']['actor'];
        check(!Gallery::canManageSettings() && !$actor['site_admin'] && !$actor['admin'] && !$actor['member']
            && $gallery->settingsPage()['status'] === 403 && $gallery->settings($get)['status'] === 403
            && $gallery->system(new Request(['action' => 'pause'], 'POST'))['status'] === 403 && Gallery::active(),
            'Revoked BookStack permission retained settings access');
        signIn(1);
        $summary = $maintainer();
        check(!$summary['roles'][0]['is_admin'] && !$summary['effective']['site_admin']
            && !$summary['effective']['gallery_admin'] && !$summary['sources']['site_admin']
            && !$summary['sources']['gallery_admin'] && $eligible() === [1], 'Revoked role still shown as admin');
        Role::fixtures()[5]->permissions = ['settings-manage'];
    }

    function exerciseDisable(Gallery $gallery, array $saved, array $access): void {
        $get = new Request();
        $system = static fn (string $action) => $gallery->system(new Request(['action' => $action], 'POST'));
        $album = new Request(['name' => 'Keep this album', 'visibility' => 'member', 'manager_users' => [3]], 'POST');
        check($gallery->editCollection($album, 'albums')['status'] === 201, 'Could not seed the gallery catalog');
        $catalog = $gallery->discover($get, 'albums')['data']['albums'];
        check(in_array('Keep this album', array_column($catalog, 'name'), true), 'Catalog fixture missing');

        foreach ([0, 2, 6] as $id) {
            signIn($id);
            check($system('disable')['status'] === 403 && Gallery::active(), "User $id disabled the gallery");
        }
        signIn(1);
        foreach (['disable', 'pause'] as $action) {
            $result = $system($action);
            check($result['status'] === 200 && !$result['data']['enabled'] && !Gallery::active()
                && setting('media-gallery-embedded') === 'disabled',
                "Site admin could not $action the gallery");
            // Also exercise a stored pre-upgrade value, even if the old action now writes 'disabled'.
            if ($action === 'pause') setting()->put('media-gallery-embedded', 'paused');
            $state = $gallery->system($get)['data'];
            check(!$state['enabled'] && $state['initialized'] && $state['existing'] && $state['can_enable']
                && $gallery->settingsPage()['status'] === 200, 'Site admin lost the re-enable controls');
            foreach (['js', 'css'] as $kind) {
                check($gallery->asset($get, $kind)['status'] === 200, "Missing $kind while disabled");
            }
            $revoke = new Request(['section' => 'access'] + $access, 'POST');
            foreach ([
                'settings read' => fn () => $gallery->settings($get),
                'settings write' => fn () => $gallery->settings($revoke),
                'permissions' => fn () => $gallery->permissions($get),
                'activity' => fn () => $gallery->activity($get),
                'usage' => fn () => $gallery->usage(),
                'gallery' => fn () => $gallery->index(),
                'directory' => fn () => $gallery->directory(),
                'items' => fn () => $gallery->items($get),
                'image' => fn () => $gallery->file($get, str_repeat('a', 32), 'image'),
                'albums' => fn () => $gallery->discover($get, 'albums'),
                'album write' => fn () => $gallery->editCollection($album, 'albums'),
                'recovery' => fn () => $gallery->recovery(),
                'upload' => fn () => $gallery->upload(new Request([], 'POST')),
            ] as $route => $request) {
                check(httpStatus($request) === 404, "$route did not return 404 after $action");
            }
            foreach ([0, 2, 6] as $id) {
                signIn($id);
                check($gallery->settingsPage()['status'] === 403 && $gallery->system($get)['status'] === 403
                    && $system('enable')['status'] === 403 && !Gallery::active(), "User $id gained recovery access");
                check($gallery->asset($get, 'js')['status'] === 404 && $gallery->asset($get, 'css')['status'] === 404
                    && $gallery->items($get)['status'] === 404, "User $id accessed disabled gallery resources");
            }
            signIn(1);
            check($system('enable')['data']['enabled'] && Gallery::active(), "Re-enable failed after $action");
            check($gallery->settings($get)['data'] === $saved && $gallery->discover($get, 'albums')['data']['albums'] === $catalog,
                "Settings or catalog changed across $action and re-enable");
        }
        echo "PASS disable, legacy pause, admin recovery, disabled routes, catalog and settings preservation\n";
    }

    function exerciseSettings(Gallery $gallery): void {
        signIn(1);
        $get = new Request();
        $save = static fn (string $section, array $input) =>
            $gallery->settings(new Request(['section' => $section] + $input, 'POST'));
        $defaults = $gallery->settings($get)['data'];
        check(array_column($defaults['roles'], 'id') === [1, 2, 4, 5] && $defaults['roles'][0]['is_admin'],
            'Wrong selectable BookStack roles');
        $access = ['member' => [], 'manager' => [], 'publish' => [], 'gallery_admin' => []];
        foreach ([[3], [999], ['2']] as $invalid) {
            check($save('access', ['gallery_admin' => $invalid] + $access)['status'] === 422, 'Invalid role saved');
        }
        $grant = ['gallery_admin' => [2]] + $access;
        check($save('access', $grant)['status'] === 200, 'Unable to delegate gallery management');
        check((new Gallery())->settings($get)['data']['gallery_admin'] === [2], 'Delegation did not persist');

        $limits = ['uploads_minute' => 3, 'uploads_day' => 12, 'upload_mib_day' => 45, 'storage_mib_user' => 128,
            'video_jobs' => 1, 'reserve_mib' => 1024, 'warn_percent' => 70, 'stop_percent' => 85];
        check($save('limits', $limits)['status'] === 200, 'Valid limits rejected');
        foreach (['uploads_minute' => 0, 'uploads_day' => 10001, 'upload_mib_day' => '45', 'storage_mib_user' => -1,
            'video_jobs' => 9, 'reserve_mib' => 511, 'warn_percent' => 85, 'stop_percent' => 69] as $key => $bad) {
            check($save('limits', [$key => $bad] + $limits)['status'] === 422, "Invalid $key accepted");
        }
        $external = ['external_links' => false, 'external_thumbnails' => false, 'external_players' => false,
            'video_providers' => []];
        check($save('external', $external)['status'] === 200, 'Cannot disable external media');
        check($save('external', ['external_links' => 'false'] + $external)['status'] === 422, 'Non-boolean flag');
        check($save('external', ['video_providers' => ['unknown']] + $external)['status'] === 422, 'Unknown provider');
        $security = ['scan_uploads' => false, 'audit_days' => 7, 'security_alerts' => true];
        check($defaults['security_alerts'] && $save('security', ['security_alerts' => false] + $security)['status'] === 200
            && !$gallery->settings($get)['data']['security_alerts'], 'Could not disable security alerts');
        check($save('security', $security)['status'] === 200, 'Could not save retention and restore alerts');
        check($save('security', ['audit_days' => 0] + $security)['status'] === 422, 'Invalid retention accepted');
        if (!$gallery->system($get)['data']['scanner']) {
            check($save('security', ['scan_uploads' => true] + $security)['status'] === 422, 'Missing scanner accepted');
        }
        $saved = $gallery->settings($get)['data'];
        foreach ($limits + $external + $security + $grant as $key => $value) {
            check($saved[$key] === $value, "Incorrect persisted setting $key");
        }
        check($gallery->upload(new Request(['url' => 'https://youtu.be/0123456789a',
            'visibility' => 'member'], 'POST'))['status'] === 403, 'Disabled external upload accepted');

        signIn(2);
        $actor = $gallery->index()['data']['actor'];
        check($actor['admin'] && $actor['member'] && !$actor['site_admin'] && !$actor['manager'] && !$actor['publish'],
            'Delegated gallery manager received incorrect authority');
        check(!array_intersect_key($actor, $limits + $security) && !$actor['external_links']
            && !$actor['external_players'] && !$actor['external_thumbnails'], 'Page disclosed private settings or lost flags');
        check($gallery->settingsPage()['status'] === 200, 'Delegated settings page unavailable');
        $publicRoles = array_map(fn ($role) => array_diff_key($role, ['is_default' => true]), $defaults['roles']);
        check($gallery->settings($get)['data'] === ['roles' => $publicRoles], 'Delegated settings disclosure');
        check($gallery->permissions($get)['status'] === 403, 'Delegated manager could inspect other accounts');
        check($gallery->system($get)['data'] === ['enabled' => true, 'initialized' => true, 'existing' => true],
            'Delegated diagnostics disclosure');
        check($save('access', $access)['status'] === 403 && $save('limits', $limits)['status'] === 403,
            'Delegated manager saved settings');
        check($gallery->system(new Request(['action' => 'pause'], 'POST'))['status'] === 403 && Gallery::active(),
            'Delegated manager paused gallery');
        check($gallery->usage()['status'] === 403 && $gallery->activity($get)['status'] === 403,
            'Delegated manager accessed private reports');
        check($gallery->activity($get)['status'] === 403, 'Repeated report denial bypassed');

        signIn(1);
        check($gallery->settings($get)['data'] === $saved, 'Denied operation modified settings');
        exerciseDisable($gallery, $saved, $access);
        check($save('access', $access)['status'] === 200, 'Cannot revoke delegation after re-enable');
        signIn(2);
        check($gallery->settingsPage()['status'] === 403 && $gallery->settings($get)['status'] === 403
            && $gallery->system($get)['status'] === 403, 'Revoked role still had management access');
        check($gallery->system(new Request(['action' => 'disable'], 'POST'))['status'] === 403 && Gallery::active(),
            'Revoked manager disabled gallery');
        $actor = $gallery->index()['data']['actor'];
        check(!$actor['admin'] && !$actor['member'], 'Role survived revocation');
        signIn(1);
        check($save('access', $grant)['status'] === 200, 'Could not restore gallery manager');
        signIn(2);
        check($gallery->index()['data']['actor']['admin'], 'Restored delegation did not apply immediately');
        signIn(1);
        check($save('access', $access)['status'] === 200, 'Could not reset role mapping');
    }

    function exercisePermissions(Gallery $gallery): void {
        signIn(1);
        setting()->put('registration-role', '2');
        $defaults = $gallery->settings(new Request())['data'];
        check(!$defaults['independent_approval'] && $defaults['roles'][1]['is_default'], 'Default approval or registration role');
        $save = static fn (array $values, string $section = 'access') =>
            $gallery->settings(new Request(['section' => $section] + $values, 'POST'));
        $base = ['member' => [4], 'manager' => [], 'publish' => [], 'gallery_admin' => [], 'independent_approval' => true];
        check($save(['independent_approval' => 'false'] + $base)['status'] === 422, 'Accepted a non-boolean approval flag');
        check($save($base)['status'] === 200 && $gallery->index()['data']['actor']['independent_approval'], 'Approval switch not saved');
        foreach (['publish', 'manager', 'gallery_admin'] as $key) {
            check($save([$key => [2]] + $base)['status'] === 409, "Missing default-role warning for $key");
        }
        $albums = ['create_album' => [], 'create_subalbum' => [], 'delete_album' => []];
        foreach (array_keys($albums) as $key) {
            check($save([$key => [2]] + $albums, 'albums')['status'] === 409, "Missing default-role warning for $key");
        }
        $grant = ['publish' => [2]] + $base;
        check($save(['confirm_default_role' => 4] + $grant)['status'] === 409, 'Stale confirmation accepted');
        check(!$gallery->settings(new Request())['data']['publish'], 'Rejected save mutated roles');
        check($save(['confirm_default_role' => 2] + $grant)['status'] === 200, 'Explicit confirmation failed');
        check($save($grant)['status'] === 200, 'Unchanged permissions warned again');
        check($save(['member' => [2, 4]] + $grant)['status'] === 409, 'Membership silently activated publishing');
        $find = static fn ($q) => $gallery->permissions(new Request(['q' => $q]))['data']['users'];
        $summary = $gallery->permissions(new Request());
        check(count($summary['data']['users']) === 20 && $summary['data']['more']
            && !in_array(0, array_column($summary['data']['users'], 'id'), true), 'Directory limit or guest exclusion');
        $combined = $find('ombin')[0];
        check($combined['effective']['member'] && $combined['effective']['publish'] && !$combined['effective']['site_admin']
            && $combined['sources']['publish'] === [2] && $combined['sources']['member'] === [4], 'Combined role resolution');
        signIn(5);
        $publisher = $gallery->index()['data']['actor'];
        check($publisher['publish'] && !$publisher['admin'] && !Gallery::canManageSettings()
            && $gallery->settingsPage()['status'] === 403, 'Publisher gained settings access');
        signIn(1);
        check(!$find('#2')[0]['effective']['publish'] && $find('#2')[0]['sources']['publish'] === [2], 'Publisher gate');
        check($find('1')[0]['effective']['site_admin'] && !$find('1')[0]['effective']['publish'], 'Implicit publisher grant');
        check($find('%') === [] && $gallery->permissions(new Request(['q' => []]))['status'] === 422, 'Query validation');
        check($save(['gallery_admin' => [2], 'confirm_default_role' => 2] + $base)['status'] === 200, 'Manager grant');
        $curator = $find('#2')[0];
        check($curator['effective']['manager'] && $curator['effective']['delete_album']
            && !$curator['effective']['site_admin'] && !$curator['effective']['publish'], 'Manager authority');
        check($save(['independent_approval' => false] + $base)['status'] === 200, 'Could not opt out');
        setting()->put('registration-role', '0');
    }

    function exerciseReports(Gallery $gallery, PDO $pdo): void {
        $usage = $gallery->usage();
        check($usage['status'] === 200 && $usage['headers']['Cache-Control'] === 'private, no-store'
            && $usage['data']['users'] === [] && $usage['data']['disk']['total_bytes'] > 0
            && $usage['data']['totals'] === ['items' => 0, 'bytes' => 0, 'recycled_bytes' => 0], 'Usage report');
        $log = $gallery->activity(new Request());
        check($log['status'] === 200 && !$log['data']['more'] && $log['headers']['Cache-Control'] === 'private, no-store',
            'Activity response');
        $events = $log['data']['events'];
        $changes = array_filter($events, static fn ($e) => $e['action'] === 'Settings changed' && $e['actor_id'] === 1);
        foreach (['access', 'limits', 'external', 'security', 'system'] as $section) {
            check(in_array($section, array_column($changes, 'target'), true), "Missing $section audit event");
        }
        $denied = array_filter($events, static fn ($e) => $e['action'] === 'Access denied' && $e['actor_id'] === 2
            && $e['actor_name'] === 'Curator' && $e['details'] === 'HTTP 403');
        $targets = array_count_values(array_column($denied, 'target'));
        check(($targets['Activity log'] ?? 0) === 1 && isset($targets['Storage usage'], $targets['Gallery settings'],
            $targets['System settings']), 'Missing or duplicate denial events');
        $blocks = array_filter($events, static fn ($e) => in_array($e['action'], ['Access denied', 'Upload blocked'], true));
        check($gallery->system(new Request())['data']['recent_blocks'] === count($blocks),
            'System diagnostics did not match recent denials');

        // Seed enough recent records to cross a page, plus an old record newer by ID.
        $insert = $pdo->prepare("INSERT INTO gallery_activity(created_at,actor_id,actor_name,action,target,details)
            VALUES (?,1,'Host user','Test',?,'')");
        $pdo->beginTransaction();
        for ($i = 0; $i < 51; $i++) {
            $insert->execute([gmdate('c', time() - 6 * 86400), "recent-$i"]);
        }
        $insert->execute([gmdate('c', time() - 8 * 86400), 'expired']);
        $pdo->commit();
        $first = $gallery->activity(new Request())['data'];
        check(count($first['events']) === 50 && $first['more'] && $first['events'][0]['target'] === 'recent-50',
            'Wrong first page or expired record visible');
        $second = $gallery->activity(new Request(['before' => $first['events'][49]['id']]))['data'];
        $ids = array_column([...$first['events'], ...$second['events']], 'id');
        check(!$second['more'] && count($ids) === 51 + count($events) && $ids === $pdo->query(
            'SELECT id FROM gallery_activity ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN), 'Activity cursor or expiry');
    }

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
        // Even a misconfigured public role must not expose setup to guests.
        Role::fixtures()[3]->permissions = ['settings-manage'];
        foreach ([0, 2] as $id) {
            signIn($id);
            check(!Gallery::canManageSettings() && $gallery->settingsPage()['status'] === 403
                && $gallery->system(new Request(['action' => 'enable'], 'POST'))['status'] === 403,
                'Guest or unrelated permission gained setup access');
        }
        Role::fixtures()[3]->permissions = [];
        signIn(3);
        check(Gallery::canManageSettings(), 'Custom settings role cannot discover Gallery before setup');
        $state = $gallery->system($request)['data'];
        check(!Gallery::active() && !$state['existing'] && !$state['initialized'] && $state['can_enable']
            && $state['path'] === $dir && !file_exists($dir), 'Fresh install expected');
        check($gallery->usage()['status'] === 409 && $gallery->activity($request)['status'] === 409,
            'Reports should require initialization');
        $settings = $gallery->settingsPage();
        check(is_file("$module/views/{$settings['name']}.blade.php"), 'Missing settings view');
        check($gallery->system(new Request(['action' => 'enable'], 'POST'))['data']['enabled'], 'Enable failed');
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
        exerciseHostPermission($gallery);
        echo "PASS custom BookStack settings permission, setup, effective sources, directory and revocation\n";
        signIn(2);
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
        exerciseSettings($gallery);
        exercisePermissions($gallery);
        exerciseReports($gallery, $pdo);
        echo "PASS manager delegation and revocation, settings validation, report permissions, activity paging and retention\n";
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
