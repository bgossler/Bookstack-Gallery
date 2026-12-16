<?php
declare(strict_types=1);

namespace BookStackGallery\Media;

use BookStack\Users\Models\Role;
use BookStack\Users\Models\User;
use Illuminate\Http\Request;
use BookStackGallery\Media\Embedded\Engine;
use BookStackGallery\Media\Embedded\GalleryError;
use Throwable;

final class Gallery
{
    private const SYSTEM_KEY = 'media-gallery-embedded';
    private const ROLE_KEY = 'media-gallery-role-map';
    private const ROLE_GROUPS = ['member', 'manager', 'publish', 'create_album', 'create_subalbum', 'delete_album', 'gallery_admin'];
    private const RECOVERY_DEFAULTS = ['grace_hours' => 24, 'retention_days' => 10, 'warning_hours' => 48];
    private const MAX_BYTES = 10485760;
    private const PROVIDERS = ['youtube', 'vimeo', 'twitch', 'medal', 'streamable'];
    private const VIDEO_DEFAULTS = ['video_providers' => self::PROVIDERS, 'video_max_mib' => 64];
    private const SETTINGS_SECTIONS = [
        'access' => ['member', 'publish', 'manager'],
        'albums' => ['create_album', 'create_subalbum', 'delete_album'],
        'videos' => ['video_max_mib', 'video_providers'],
        'recovery' => ['grace_hours', 'retention_days', 'warning_hours'],
    ];
    private const HEADERS = [
        'Cache-Control' => 'private, no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Cross-Origin-Resource-Policy' => 'same-origin',
    ];

    private function roleMap(): array
    {
        $map = json_decode((string) setting(self::ROLE_KEY, '{}'), true);
        $roles = [];
        foreach (self::ROLE_GROUPS as $key) {
            $roles[$key] = is_array($map[$key] ?? null) ? $map[$key] : [];
        }
        foreach (self::RECOVERY_DEFAULTS as $key => $default) {
            $roles[$key] = is_int($map[$key] ?? null) ? $map[$key] : $default;
        }
        return $roles + array_intersect_key(is_array($map) ? $map : [], self::VIDEO_DEFAULTS) + self::VIDEO_DEFAULTS;
    }

    private function actor(): array
    {
        $user = user();
        if ($user->isGuest()) {
            return ['id' => 0, 'name' => '', 'member' => false, 'manager' => false, 'publish' => false,
                'admin' => false, 'roles' => [], 'create_album' => false, 'create_subalbum' => false,
                'delete_album' => false] + self::RECOVERY_DEFAULTS;
        }
        $map = $this->roleMap();
        $ids = array_map('intval', $user->roles->pluck('id')->all());
        $siteAdmin = $user->hasSystemRole('admin');
        $admin = $siteAdmin || (bool) array_intersect($map['gallery_admin'], $ids);
        $member = $admin || (bool) array_intersect($map['member'], $ids);

        return [
            'id' => (int) $user->id, 'name' => (string) $user->name, 'member' => $member,
            'manager' => $member && (bool) array_intersect($map['manager'], $ids),
            'publish' => $member && (bool) array_intersect($map['publish'], $ids),
            'admin' => $admin, 'site_admin' => $siteAdmin, 'roles' => $member ? $ids : [],
            'create_album' => $admin || ($member && (bool) array_intersect($map['create_album'], $ids)),
            'create_subalbum' => $admin || ($member && (bool) array_intersect($map['create_subalbum'], $ids)),
            'delete_album' => $admin || ($member && (bool) array_intersect($map['delete_album'], $ids)),
        ] + array_intersect_key($map, self::RECOVERY_DEFAULTS + self::VIDEO_DEFAULTS);
    }

    public function index()
    {
        abort_unless(self::active(), 404);
        $actor = $this->actor();
        self::loadEngine();
        $actor['video_uploads'] = Engine::ffmpegPath() !== null;
        return $this->page('media-gallery', 'Media', $actor);
    }

    public function settingsPage()
    {
        $actor = $this->actor();
        abort_unless($actor['admin'], 403);

        return $this->page('media-gallery-settings', 'Gallery Settings', $actor);
    }

    private function page(string $view, string $title, array $actor)
    {
        return response()->view($view, [
            'pageTitle' => $title, 'actor' => $actor,
            'jsVersion' => substr(hash_file('sha256', __DIR__.'/assets/gallery.js'), 0, 24),
            'cssVersion' => substr(hash_file('sha256', __DIR__.'/assets/gallery.css'), 0, 24),
        ], 200, self::HEADERS);
    }

    public function asset(Request $request, string $kind)
    {
        $type = $kind === 'js' ? 'text/javascript' : 'text/css';
        $content = file_get_contents(__DIR__ . "/assets/gallery.$kind");
        return response($content, 200, [
            'Content-Type' => $type . '; charset=UTF-8',
            'Cache-Control' => $request->query('v') === substr(hash('sha256', $content), 0, 24)
                ? 'private, max-age=31536000, immutable' : 'private, no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function error(string $message, int $status = 403)
    {
        return response()->json(['error' => $message], $status, self::HEADERS);
    }

    private function roles(): array
    {
        return Role::query()->orderBy('display_name')->get()
            ->reject(fn ($r) => $r->system_name === 'public')
            ->map(fn ($r) => ['id' => (int) $r->id, 'name' => $r->display_name,
                'is_admin' => $r->system_name === 'admin'])->values()->all();
    }

    private function eligibleUsers(): array
    {
        $map = $this->roleMap();
        $memberRoles = array_merge($map['member'], $map['gallery_admin']);
        return User::query()->whereHas('roles', static function ($roles) use ($memberRoles) {
            $roles->where(static function ($query) use ($memberRoles) {
                $query->whereIn('roles.id', $memberRoles)->orWhere('roles.system_name', 'admin');
            });
        })->orderBy('name')->get(['id', 'name', 'system_name'])
            ->reject(fn ($user) => $user->isGuest())
            ->map(fn ($user) => ['id' => (int) $user->id, 'name' => $user->name])->values()->all();
    }

    public function directory()
    {
        abort_unless(self::active(), 404);
        $actor = $this->actor();
        if (!$actor['member']) {
            return $this->error('A gallery membership is required.');
        }
        if (!$actor['create_album'] && !$actor['create_subalbum']) {
            $response = $this->call($actor, 'albums');
            if (!$response->isSuccessful()) {
                return $response;
            }
            if (!in_array(true, array_column($response->getData(true)['albums'], 'can_manage'), true)) {
                return $this->error('Album management permission is required.');
            }
        }
        return response()->json(['roles' => $this->roles(), 'users' => $this->eligibleUsers()], 200, self::HEADERS);
    }

    private function validIds($ids, array $valid): bool
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > count($valid)) {
            return false;
        }
        foreach ($ids as $id) {
            if (!is_int($id) || !in_array($id, $valid, true)) {
                return false;
            }
        }
        return true;
    }

    public function settings(Request $request)
    {
        $actor = $this->actor();
        if (!$actor['admin']) {
            return $this->error('Gallery settings require a gallery administrator.');
        }
        $roles = $this->roles();
        $valid = array_column($roles, 'id');
        $map = $this->roleMap();
        if ($request->isMethod('POST')) {
            // The settings tab sends one section.
            $input = $request->only(array_keys($map));
            $roleKeys = self::ROLE_GROUPS;
            if ($request->has('section')) {
                $section = $request->input('section');
                if (!is_string($section) || !isset(self::SETTINGS_SECTIONS[$section])) {
                    return $this->error('Unknown gallery settings section.', 422);
                }
                $keys = self::SETTINGS_SECTIONS[$section];
                if ($section === 'access' && array_key_exists('gallery_admin', $input)) {
                    $keys[] = 'gallery_admin';
                }
                if (array_diff($keys, array_keys($input))) {
                    return $this->error('Some settings are missing. Reload the page and try again.', 422);
                }
                $input = array_intersect_key($input, array_flip($keys));
                $roleKeys = array_intersect(self::ROLE_GROUPS, $keys);
            }
            foreach ($roleKeys as $key) {
                if (in_array($key, ['delete_album', 'gallery_admin'], true) && !array_key_exists($key, $input)) {
                    continue;
                }
                if ($key === 'gallery_admin' && !$actor['site_admin']) {
                    return $this->error('Only BookStack administrators can delegate gallery administration.');
                }
                $ids = $input[$key] ?? null;
                if (!$this->validIds($ids, $valid)) {
                    return $this->error('Choose a valid list of roles.', 422);
                }
                $map[$key] = array_values(array_unique($ids));
            }
            $input += $map;
            foreach (array_keys(self::RECOVERY_DEFAULTS) as $key) {
                $value = $input[$key];
                if (!is_int($value)) {
                    return $this->error('Enter whole numbers for the recovery periods.', 422);
                }
                $map[$key] = $value;
            }
            if ($map['grace_hours'] < 0 || $map['grace_hours'] > 8760
                || $map['retention_days'] < 1 || $map['retention_days'] > 365) {
                return $this->error('Use 0–8760 hours for uploader deletion and 1–365 days for recovery.', 422);
            }
            if ($map['warning_hours'] < 0 || $map['warning_hours'] >= 24 * $map['retention_days']) {
                return $this->error('Set the warning period shorter than recovery or enter 0 to disable it.', 422);
            }
            $providers = $input['video_providers'];
            $limit = $input['video_max_mib'];
            if (!is_int($limit) || $limit < 1 || $limit > 90) {
                return $this->error('Choose a video size from 1 to 90 MiB.', 422);
            }
            if (!is_array($providers) || !array_is_list($providers)
                || count($providers) > count(self::PROVIDERS)
                || array_filter($providers, static fn ($p) => !in_array($p, self::PROVIDERS, true))) {
                return $this->error('Choose supported video providers.', 422);
            }
            $map['video_providers'] = array_values(array_intersect(self::PROVIDERS, $providers));
            $map['video_max_mib'] = $limit;
            setting()->put(self::ROLE_KEY, json_encode($map, JSON_THROW_ON_ERROR));
        }
        foreach (self::ROLE_GROUPS as $key) {
            $map[$key] = array_values(array_intersect($map[$key], $valid));
        }
        return response()->json(['roles' => $roles] + $map, 200, self::HEADERS);
    }

    public function recovery()
    {
        $actor = $this->actor();
        if (!$actor['member']) {
            return $this->error('A gallery membership is required.');
        }
        return $this->call($actor, 'recovery');
    }

    public function lifecycle(Request $request, string $section, string $id)
    {
        $actor = $this->actor();
        $action = $request->input('action');
        if (!$actor['member']) {
            return $this->error('A gallery membership is required.');
        }
        if ($section === 'albums') {
            if ($action === 'purge' && !$actor['admin']) {
                return $this->error('Permanent album removal requires an administrator.');
            }
            $fields = ['action', 'operation', 'destination', 'inherit', 'token'];
        } else {
            if (in_array($action, ['approve', 'deny', 'protect', 'unprotect'], true)
                && !$actor['admin'] && !$actor['manager']) {
                return $this->error('Media manager permission is required.');
            }
            $fields = ['action', 'reason', 'album'];
        }
        $input = $request->only($fields);
        if (array_key_exists('reason', $input) && $input['reason'] === null) {
            $input['reason'] = '';
        }
        return $this->call($actor, $section, $id, 'lifecycle', $input);
    }

    public function discover(Request $request, string $section)
    {
        $q = $request->query('q', '');
        if (!is_string($q) || mb_strlen($q) > 200) {
            return $this->error('Use a shorter search term.', 422);
        }
        return $this->call($this->actor(), $section, params: ['q' => $q]);
    }

    public function editCollection(Request $request, string $section, ?string $id = null)
    {
        $actor = $this->actor();
        if (!$actor['member'] || ($section === 'tags' && !$actor['admin'])) {
            return $this->error('You do not have permission for that action.');
        }
        $fields = $section === 'tags'
            ? ['action', 'name', 'description', 'kind', 'color', 'id', 'target_id', 'aliases', 'roles']
            : ['name', 'description', 'visibility', 'parent_id', 'contribution', 'contributor_roles',
                'contributor_users', 'manager_roles', 'manager_users', 'reset_manager_contribution'];
        $data = $request->only($fields);
        if (array_key_exists('description', $data) && $data['description'] === null) {
            $data['description'] = '';
        }
        $roleIds = $userIds = null;
        foreach (['roles', 'contributor_roles', 'manager_roles', 'contributor_users', 'manager_users'] as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $valid = str_ends_with($key, '_users')
                ? ($userIds ??= array_column($this->eligibleUsers(), 'id'))
                : ($roleIds ??= array_column($this->roles(), 'id'));
            if (!$this->validIds($data[$key], $valid)) {
                return $this->error('A user or role is unavailable. Refresh the list.', 422);
            }
        }
        return $this->call($actor, $section, $id, data: $data);
    }

    public function items(Request $request)
    {
        $actor = $this->actor();
        $scope = $request->query('scope', 'explore');
        if (!in_array($scope, ['explore', 'mine', 'review'], true)) {
            return $this->error('Unknown gallery section.', 400);
        }
        if (($scope === 'review' && !$actor['publish']) || ($scope === 'mine' && !$actor['member'])) {
            return $this->error('This gallery section is unavailable.');
        }
        $query = $request->query('q', '');
        if (!is_string($query) || mb_strlen($query) > 200) {
            return $this->error('Use a shorter search term.', 422);
        }
        $filters = [];
        foreach (['album', 'tag', 'contributor', 'kind'] as $key) {
            $value = $request->query($key);
            if ($value !== null && $value !== '') {
                if (!is_string($value) || mb_strlen($value) > 200) {
                    return $this->error('Invalid gallery filter.', 422);
                }
                $filters[$key] = $value;
            }
        }
        return $this->call($actor, 'items', params: $filters + [
            'scope' => $scope, 'q' => $query,
            'offset' => max(0, $request->integer('offset', 0)),
            'limit' => min(60, max(1, $request->integer('limit', 60))),
        ]);
    }

    public function upload(Request $request)
    {
        $actor = $this->actor();
        if (!$actor['member']) {
            return $this->error('A member account is required for uploads.');
        }
        $image = $request->file('image');
        $video = $request->file('video');
        $url = $request->input('url');
        if ((int) ($image !== null) + (int) ($video !== null) + (int) ($url !== null) !== 1) {
            return $this->error('Choose one image, video file or video link.', 422);
        }
        $kind = $url !== null ? 'link' : ($video !== null ? 'video' : 'image');
        $file = $image ?? $video;
        if ($kind === 'link') {
            if (!is_string($url) || $url === '' || strlen($url) > 2048) {
                return $this->error('Enter a video URL up to 2,048 characters.', 422);
            }
        } else {
            if (!$file instanceof \Illuminate\Http\UploadedFile || !$file->isValid()) {
                return $this->error('The media upload failed. Check the file size.', 422);
            }
            $limit = $kind === 'video' ? $actor['video_max_mib'] * 1048576 : self::MAX_BYTES;
            if ($file->getSize() > $limit) {
                return $this->error('The file exceeds the ' . ($limit / 1048576) . ' MiB limit.', 413);
            }
        }
        $visibility = $request->input('visibility');
        if (!in_array($visibility, ['member', 'public', 'inherit'], true)) {
            return $this->error('Choose visibility before uploading.', 422);
        }
        $album = $request->input('album') ?? 'unsorted';
        $tags = $request->input('tags', '[]');
        if (is_string($tags)) {
            $tags = json_decode($tags, false, 4);
        }
        if (!is_string($album) || !preg_match('/^(unsorted|[a-f0-9]{32})$/D', $album)
            || !is_array($tags) || !array_is_list($tags) || count(array_filter($tags, 'is_string')) !== count($tags)) {
            return $this->error('Choose a valid album and list of tags.', 422);
        }
        $title = $request->input('title') ?: ($file ? pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME) : 'Linked video');
        $description = $request->input('description') ?? '';
        if (!is_string($title) || !is_string($description) || mb_strlen($title) > 180 || mb_strlen($description) > 2000) {
            return $this->error('Use a title of up to 180 characters and a description of up to 2,000.', 422);
        }
        $input = compact('visibility', 'title', 'description', 'album', 'tags', 'kind');
        if ($kind === 'link') {
            $input['url'] = $url;
            return $this->call($actor, 'items', data: $input);
        }
        return $this->call($actor, 'items', data: $input, tempPath: $file->getRealPath());
    }

    public function change(Request $request, string $id, string $action)
    {
        $actor = $this->actor();
        if (!$actor['member'] || ($action === 'decision' && !$actor['publish'])) {
            return $this->error('You do not have permission for that action.');
        }
        $input = $request->only(match ($action) {
            'decision' => ['album', 'action', 'reason'],
            'tags' => ['tags'],
            default => ['album', 'visibility'],
        });
        return $this->call($actor, 'items', $id, $action, $input);
    }

    public function file(Request $request, string $id, string $kind)
    {
        $download = in_array($kind, ['image', 'video'], true) && $request->boolean('download');
        $query = $download ? ['download' => 1] : [];
        $album = $request->query('album');
        if ($album !== null) {
            if (!is_string($album) || !preg_match('/^(unsorted|[a-f0-9]{32})$/D', $album)) {
                return $this->error('Album not found.', 404);
            }
            $query['album'] = $album;
        }
        $range = in_array($kind, ['video', 'preview'], true) ? $request->header('Range') : null;
        if ($range !== null && (strlen($range) > 64 || !preg_match('/^bytes=[0-9]*-[0-9]*$/D', $range))) {
            return $this->error('Only single byte ranges are supported.', 416);
        }
        return $this->call($this->actor(), 'items', $id, $kind, params: $query, download: $download, range: $range);
    }

    private static function loadEngine(): void
    {
        require_once __DIR__ . '/embedded/Engine.php';
    }

    public static function active(): bool
    {
        return setting(self::SYSTEM_KEY, '') === 'enabled';
    }

    private function storage(): string
    {
        // LinuxServer persists /config. Its default Laravel storage/app is in the image layer.
        return realpath(base_path('themes')) === '/config/www/themes'
            ? '/config/media-gallery-data'
            : storage_path('app/media-gallery');
    }

    private function engine(array $actor, bool $install = false): Engine
    {
        self::loadEngine();
        return new Engine($this->storage(), $actor,
            hash_hmac('sha256', 'media-gallery', (string) config('app.key')), $install);
    }

    private function diagnostics(): array
    {
        self::loadEngine();
        $state = setting(self::SYSTEM_KEY, '');
        $path = $this->storage();
        $file = $path . '/' . Engine::DATABASE;
        clearstatcache();
        $existing = is_file($file);
        $dir = is_dir($path) ? $path : dirname($path);
        $sqlite = extension_loaded('pdo_sqlite');
        $gd = function_exists('imagecreatefromjpeg') && function_exists('imagecreatefrompng') && function_exists('imagepng');
        $free = @disk_free_space($dir);
        $limits = array_filter(array_map(static fn ($key) => ini_parse_quantity(ini_get($key)),
            ['upload_max_filesize', 'post_max_size']), static fn ($n) => $n > 0);
        $manifest = json_decode(file_get_contents(__DIR__.'/bookstack-module.json'), true, 8, JSON_THROW_ON_ERROR);
        $error = match (true) {
            !$sqlite => 'The BookStack PHP runtime needs PDO SQLite (pdo_sqlite).',
            !$gd => 'The BookStack PHP runtime needs GD with JPEG and PNG support.',
            $state !== '' && (!$existing || !filesize($file)) => 'The saved gallery catalog is missing or empty. Restore the data folder to resume.',
            is_link($path) || is_link($file) || is_link("$path/blobs") => 'Gallery storage cannot contain symbolic links.',
            !is_writable($dir) || ($existing && (!is_writable($file) || !is_writable("$path/blobs"))) =>
                'Check that the catalog and media folder are present and writable by BookStack.',
            default => null,
        };
        if (!$error && $existing) {
            try {
                $db = new \PDO("sqlite:$file", null, null, [\PDO::ATTR_TIMEOUT => 2]);
                $version = (int) $db->query('PRAGMA user_version')->fetchColumn();
                if ($version > Engine::SCHEMA) {
                    $error = 'The catalog requires a newer gallery module.';
                } elseif (!$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='items'")->fetchColumn()) {
                    $error = 'This file is not a gallery catalog. Check the backup before resuming.';
                }
            } catch (Throwable $e) {
                $error = 'The gallery catalog could not be read. Check storage and restore the backup if needed.';
            }
        }
        return [
            'enabled' => $state === 'enabled', 'initialized' => $state !== '', 'existing' => $existing,
            'can_enable' => $error === null, 'error' => $error, 'version' => $manifest['version'],
            'schema' => Engine::SCHEMA, 'path' => $path, 'sqlite' => $sqlite, 'gd' => $gd,
            'ffmpeg' => Engine::ffmpegPath() !== null,
            'free_mib' => $free === false ? null : (int) floor($free / 1048576),
            'upload_mib' => $limits ? intdiv(min($limits), 1048576) : null,
        ];
    }

    public function system(Request $request)
    {
        $actor = $this->actor();
        if (!$actor['admin']) {
            return $this->error('Gallery setup requires a gallery administrator.');
        }
        try {
            if ($request->isMethod('POST')) {
                $action = $request->input('action');
                if ($action === 'enable') {
                    $status = $this->diagnostics();
                    if (!$status['can_enable']) {
                        return $this->error($status['error'], 503);
                    }
                    $this->engine($actor, true);
                    setting()->put(self::SYSTEM_KEY, 'enabled');
                } elseif ($action === 'pause' && self::active()) {
                    setting()->put(self::SYSTEM_KEY, 'paused');
                } else {
                    return $this->error('Unknown or unavailable gallery action.', 422);
                }
            }
            return response()->json($this->diagnostics(), 200, self::HEADERS);
        } catch (GalleryError $e) {
            return $this->error($e->getMessage(), $e->getCode());
        } catch (Throwable $e) {
            report($e);
            return $this->error('Gallery setup failed. Check the module files, data folder and BookStack log.', 503);
        }
    }

    private function call(array $actor, string $section, ?string $id = null, ?string $action = null,
        ?array $data = null, array $params = [], ?string $tempPath = null, bool $download = false, ?string $range = null)
    {
        if (!self::active()) {
            return $this->error('Gallery unavailable.', 404);
        }
        try {
            $engine = $this->engine($actor);
            if ($data === null && $id !== null) {
                return $engine->serveMedia($id, $action, $params, $range, $download);
            }
            // File streams already exclude recycled rows. Keep cleanup off the thumbnail and range paths.
            $engine->housekeeping();
            $result = match (true) {
                $data === null => $engine->read($section, $params),
                $section === 'items' && $id === null => $engine->upload($data, $tempPath),
                default => $engine->change($section, $id, $action, $data),
            };
            $created = $data !== null && $id === null && in_array($section, ['items', 'albums'], true);
            return response()->json($result, $created ? 201 : 200, self::HEADERS);
        } catch (GalleryError $e) {
            return $this->error($e->getMessage(), $e->getCode());
        } catch (Throwable $e) {
            report($e);
            return $this->error('Gallery unavailable. An administrator can check System & storage in Gallery settings.', 503);
        }
    }
}
