<?php
declare(strict_types=1);

namespace BookStackGallery\Media;

use BookStack\Users\Models\User;
use BookStackGallery\Media\Embedded\Engine;
use Illuminate\Http\Request;
use Throwable;

trait Settings
{
    // Keep the original role key so upgrades preserve the site's delegated managers.
    private const ROLE_GROUPS = ['member', 'manager', 'publish', 'create_album', 'create_subalbum', 'delete_album', 'gallery_admin'];
    private const PROVIDERS = ['youtube', 'vimeo', 'twitch', 'medal', 'streamable'];
    private const SECTIONS = [
        'access' => ['member', 'publish', 'manager', 'gallery_admin', 'independent_approval'],
        'albums' => ['create_album', 'create_subalbum', 'delete_album'],
        'images' => ['image_max_mib', 'image_max_mp', 'image_quality', 'retain_originals'],
        'videos' => ['video_max_mib', 'video_max_seconds', 'video_max_height'],
        'external' => ['external_links', 'external_thumbnails', 'external_players', 'video_providers'],
        'limits' => ['uploads_minute', 'uploads_day', 'upload_mib_day', 'storage_mib_user', 'video_jobs',
            'reserve_mib', 'warn_percent', 'stop_percent'],
        'security' => ['scan_uploads', 'audit_days', 'security_alerts'],
        'recovery' => ['grace_hours', 'retention_days', 'warning_hours'],
    ];
    // Default, minimum and maximum. The web form and the engine share these settings.
    private const NUMBERS = [
        'image_max_mib' => [10, 1, 30], 'image_max_mp' => [24, 1, 40], 'image_quality' => [92, 60, 100],
        'video_max_mib' => [64, 1, 90], 'video_max_seconds' => [600, 1, 3600], 'video_max_height' => [1080, 240, 2160],
        'uploads_minute' => [20, 1, 500], 'uploads_day' => [250, 1, 10000], 'upload_mib_day' => [1024, 1, 1048576],
        'storage_mib_user' => [0, 0, 1048576], 'video_jobs' => [2, 1, 8], 'reserve_mib' => [5120, 512, 1048576],
        'warn_percent' => [80, 1, 98], 'stop_percent' => [90, 2, 99], 'audit_days' => [90, 1, 365],
        'grace_hours' => [24, 0, 8760], 'retention_days' => [10, 1, 365], 'warning_hours' => [48, 0, 8759],
    ];
    private const FLAGS = [
        'independent_approval' => false,
        'external_links' => true, 'external_thumbnails' => false, 'external_players' => true,
        'retain_originals' => false, 'scan_uploads' => false, 'security_alerts' => true,
    ];

    private function roleMap(): array
    {
        $saved = json_decode((string) setting(self::ROLE_KEY, '{}'), true);
        $map = [];
        foreach (self::ROLE_GROUPS as $key) {
            $map[$key] = is_array($saved[$key] ?? null) ? array_values(array_filter($saved[$key], 'is_int')) : [];
        }
        foreach (self::NUMBERS as $key => [$default, $min, $max]) {
            $value = $saved[$key] ?? null;
            $map[$key] = is_int($value) && $value >= $min && $value <= $max ? $value : $default;
        }
        foreach (self::FLAGS as $key => $default) {
            $map[$key] = is_bool($saved[$key] ?? null) ? $saved[$key] : $default;
        }
        $providers = $saved['video_providers'] ?? self::PROVIDERS;
        $map['video_providers'] = is_array($providers)
            ? array_values(array_intersect(self::PROVIDERS, array_filter($providers, 'is_string'))) : [];
        return $map;
    }

    private function settingError(string $key, mixed $value, array $validRoles): ?string
    {
        if (isset(self::NUMBERS[$key])) {
            [, $min, $max] = self::NUMBERS[$key];
            if (!is_int($value) || $value < $min || $value > $max) {
                return 'Choose a whole number between ' . $min . ' and ' . $max . ' for ' . str_replace('_', ' ', $key) . '.';
            }
        } elseif (isset(self::FLAGS[$key])) {
            if (!is_bool($value)) {
                return 'Use a checkbox for this option.';
            }
            if ($key === 'scan_uploads' && $value) {
                self::loadEngine();
                if (!Engine::scannerAvailable()) {
                    return 'Install a trusted local ClamAV scanner before enabling file scanning.';
                }
            }
        } elseif ($key === 'video_providers') {
            if (!is_array($value) || !array_is_list($value) || count($value) > count(self::PROVIDERS)
                || array_filter($value, static fn ($p) => !in_array($p, self::PROVIDERS, true))) {
                return 'Choose supported video providers.';
            }
        } elseif (!$this->validIds($value, $validRoles)) {
            return 'Choose a valid list of roles.';
        }
        return null;
    }

    // Use the same calculation for enforcement and the site administrator's overview.
    private function effectiveRights(array $map, array $ids, bool $siteAdmin): array
    {
        $assigned = static fn (string $key): bool => (bool) array_intersect($map[$key], $ids);
        $admin = $siteAdmin || $assigned('gallery_admin');
        $member = $admin || $assigned('member');
        $rights = ['site_admin' => $siteAdmin, 'gallery_admin' => $admin, 'member' => $member,
            'manager' => $member && $assigned('manager'), 'publish' => $member && $assigned('publish')];
        foreach (self::SECTIONS['albums'] as $key) {
            $rights[$key] = $admin || ($member && $assigned($key));
        }
        return $rights;
    }

    private function permissionSummary(User $user, array $map): array
    {
        $roles = [];
        $admins = [];
        foreach ($user->roles as $role) {
            $id = (int) $role->id;
            $isAdmin = $role->hasPermission(self::MANAGE_SETTINGS);
            $roles[] = ['id' => $id, 'name' => $role->display_name, 'is_admin' => $isAdmin];
            if ($isAdmin) {
                $admins[] = $id;
            }
        }
        $ids = array_column($roles, 'id');
        $effective = $this->effectiveRights($map, $ids, (bool) $admins);
        $sources = ['site_admin' => $admins];
        foreach (self::ROLE_GROUPS as $key) {
            $sources[$key] = array_values(array_intersect($ids, $map[$key]));
        }
        $sources['gallery_admin'] = array_values(array_unique([...$admins, ...$sources['gallery_admin']]));
        // Media moderation accepts either the Manage grant or administrative authority.
        $effective['manager'] = $effective['manager'] || $effective['gallery_admin'];
        foreach (['member', 'manager', ...self::SECTIONS['albums']] as $key) {
            $sources[$key] = array_values(array_unique([...$sources[$key], ...$sources['gallery_admin']]));
        }
        return ['id' => (int) $user->id, 'name' => (string) $user->name,
            'roles' => $roles, 'effective' => $effective, 'sources' => $sources];
    }

    public function permissions(Request $request)
    {
        if (self::disabled()) {
            return $this->error('Gallery unavailable.', 404);
        }
        $actor = $this->actor();
        if (!$actor['site_admin']) {
            return $this->denied($actor, 'Effective permissions');
        }
        $query = $request->query('q', '');
        if (!is_string($query) || mb_strlen($query) > 150) {
            return $this->error('Enter a name or user ID of up to 150 characters.', 422);
        }
        $query = trim($query);
        $users = User::query()->with('roles.permissions');
        if (preg_match('/^#?([1-9][0-9]{0,17})$/D', $query, $match)) {
            $users = $users->where('id', (int) $match[1]);
        } elseif ($query !== '') {
            $pattern = '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $users = $users->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
        }
        $map = $this->roleMap();
        // Include one extra slot for BookStack's public account, which never has member rights.
        $matches = $users->orderBy('name')->orderBy('id')->limit(22)->get(['id', 'name', 'system_name'])
            ->reject(fn ($user) => $user->isGuest())->values()->all();
        return response()->json([
            'users' => array_map(fn ($user) => $this->permissionSummary($user, $map), array_slice($matches, 0, 20)),
            'more' => count($matches) > 20,
        ], 200, self::HEADERS);
    }

    private function addsDefaultPrivilege(int $roleId, array $before, array $after): bool
    {
        $newMembership = !in_array($roleId, $before['member'], true) && in_array($roleId, $after['member'], true);
        foreach (['publish', 'manager', 'gallery_admin', ...self::SECTIONS['albums']] as $key) {
            if (in_array($roleId, $after[$key], true) && ($newMembership || !in_array($roleId, $before[$key], true))) {
                return true;
            }
        }
        return false;
    }

    public function settings(Request $request)
    {
        $actor = $this->actor();
        $saving = $request->isMethod('POST');
        if (!$actor['admin'] || ($saving && !$actor['site_admin'])) {
            return $this->denied($actor, 'Gallery settings');
        }
        if (self::disabled()) {
            return $this->error('Gallery unavailable.', 404);
        }
        $defaultRole = (int) setting('registration-role', 0);
        $roles = $this->roles($actor['site_admin'] ? $defaultRole : null);
        if (!$actor['site_admin']) {
            return response()->json(['roles' => $roles], 200, self::HEADERS);
        }
        $valid = array_column($roles, 'id');
        $map = $this->roleMap();
        if ($saving) {
            $section = $request->input('section');
            if (!is_string($section) || !isset(self::SECTIONS[$section])) {
                return $this->error('Choose a valid settings section.', 422);
            }
            $before = $map;
            foreach (self::SECTIONS[$section] as $key) {
                // Preserve the policy when a pre-upgrade page submits an older access form.
                $value = $request->input($key, $key === 'independent_approval' ? $map[$key] : null);
                if ($error = $this->settingError($key, $value, $valid)) {
                    return $this->error($error, 422);
                }
                $map[$key] = is_array($value) ? array_values(array_unique($value)) : $value;
            }
            if ($map['warning_hours'] >= 24 * $map['retention_days']) {
                return $this->error('Set the warning period shorter than recovery or enter 0 to disable it.', 422);
            }
            if ($map['warn_percent'] >= $map['stop_percent']) {
                return $this->error('The storage warning must come before the upload cutoff.', 422);
            }
            if ($defaultRole > 0 && $this->addsDefaultPrivilege($defaultRole, $before, $map)
                && $request->input('confirm_default_role') !== $defaultRole) {
                return $this->error('New accounts receive this role. Reload and confirm the elevated permissions before saving.', 409);
            }
            setting()->put(self::ROLE_KEY, json_encode($map, JSON_THROW_ON_ERROR));
            $this->recordSettings($actor, $section, $before, $map);
        }
        foreach (self::ROLE_GROUPS as $key) {
            $map[$key] = array_values(array_intersect($map[$key], $valid));
        }
        return response()->json(['roles' => $roles] + $map, 200, self::HEADERS);
    }

    private function recordSettings(array $actor, string $section, array $before, array $after): void
    {
        if (setting(self::SYSTEM_KEY, '') === '') {
            return;
        }
        try {
            $this->engine($actor)->auditConfiguration($section, $before, $after);
        } catch (Throwable $error) {
            // BookStack already saved the state. Disabling must work even with a missing catalog.
            report($error);
        }
    }

    private function denied(array $actor, string $area)
    {
        if ($actor['id'] && self::active()) {
            try {
                $this->engine($actor)->auditDenial($area);
            } catch (Throwable $error) {
                report($error);
            }
        }
        return $this->error('You do not have permission for that action.');
    }

    public function activity(Request $request)
    {
        return $this->adminReport('Activity log', $request->integer('before', 0));
    }

    public function usage()
    {
        return $this->adminReport('Storage usage');
    }

    private function adminReport(string $section, ?int $before = null)
    {
        if (self::disabled()) {
            return $this->error('Gallery unavailable.', 404);
        }
        $actor = $this->actor();
        if (!$actor['site_admin']) {
            return $this->denied($actor, $section);
        }
        if (setting(self::SYSTEM_KEY, '') === '') {
            return $this->error('Enable the gallery first.', 409);
        }
        try {
            $engine = $this->engine($actor);
            $data = $before === null ? $engine->usageReport() : $engine->activity($before);
            return response()->json($data, 200, self::HEADERS);
        } catch (Throwable $error) {
            report($error);
            return $this->error('This report is unavailable. Check the gallery storage.', 503);
        }
    }
}
