<?php

declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Albums
{
    private const ALBUM_GRANTS = ['contributor_roles', 'contributor_users', 'manager_roles', 'manager_users'];

    private function albumIndex(): array
    {
        return array_column($this->all('SELECT * FROM active_albums ORDER BY name COLLATE NOCASE, id'), null, 'id');
    }

    private function canViewAlbum(array $album): bool
    {
        return $album['visibility'] === 'public' || $this->actor['member'];
    }

    private function albumRow(array $index, mixed $id): array
    {
        if (!is_string($id) || !preg_match('/\A(?:[a-f0-9]{32}|unsorted)\z/', $id)) {
            $this->fail(400, 'Invalid album');
        }
        if (!isset($index[$id]) || !$this->canViewAlbum($index[$id])) {
            $this->fail(404, 'Album not found');
        }
        return $index[$id];
    }

    private function albumHasGrant(array $roles, array $users): bool
    {
        return in_array($this->actor['id'], $users, true) || array_intersect($this->actor['roles'], $roles);
    }

    private function canManageAlbum(array $album): bool
    {
        return $album['id'] !== 'unsorted' && ($this->actor['admin'] ||
            ($this->actor['member'] && $this->albumHasGrant(
                json_decode($album['manager_roles']), json_decode($album['manager_users'])
            )));
    }

    private function albumCanDelete(array $album): bool
    {
        return $this->canManageAlbum($album) && ($this->actor['admin'] || $this->actor['delete_album']);
    }

    /** Effective contribution policy. A moved album may retain the previous parent's contributors. */
    private function albumPolicy(array $index, array $album): array
    {
        while ($album['contribution'] === 'inherit') {
            $album = $index[$album['parent_id']];
        }
        return match ($album['contribution']) {
            'members' => ['members', [], []],
            'managers' => [
                'managers',
                json_decode($album['contribution_manager_roles'] ?? $album['manager_roles']),
                json_decode($album['contribution_manager_users'] ?? $album['manager_users']),
            ],
            'selected' => ['selected', json_decode($album['contributor_roles']), json_decode($album['contributor_users'])],
        };
    }

    private function albumCanContribute(array $index, array $album): bool
    {
        if (!$this->actor['member']) {
            return false;
        }
        [$kind, $roles, $users] = $this->albumPolicy($index, $album);
        return $kind === 'members' || ($kind === 'managers' && $this->actor['admin']) ||
            $this->albumHasGrant($roles, $users);
    }

    private function albumResponse(array $index, array $album, int $count): array
    {
        $result = array_intersect_key($album, array_flip(['id', 'name', 'description', 'parent_id', 'visibility']));
        if ($result['parent_id'] !== null && !$this->canViewAlbum($index[$result['parent_id']])) {
            $result['parent_id'] = null;
        }
        $result['count'] = $count;
        $result['can_manage'] = $result['can_move'] = $this->canManageAlbum($album);
        $result['can_delete'] = $this->albumCanDelete($album);
        $result['can_contribute'] = $this->albumCanContribute($index, $album);
        if ($result['can_manage']) {
            $result['contribution'] = $album['contribution'];
            foreach (self::ALBUM_GRANTS as $field) {
                $result[$field] = json_decode($album[$field]);
            }
            if ($album['contribution_manager_roles'] !== null) {
                $result['preserved_manager_contribution'] = [
                    'roles' => json_decode($album['contribution_manager_roles']),
                    'users' => json_decode($album['contribution_manager_users']),
                ];
            }
        }
        return $result;
    }

    private function albumCounts(): array
    {
        [$condition, $args] = $this->itemBrowseConditions([], [], 'explore');
        $rows = $this->all("SELECT p.album_id, count(*) AS total FROM active_placements p
            WHERE $condition GROUP BY p.album_id", $args);
        return array_column($rows, 'total', 'album_id');
    }

    private function listAlbums(): array
    {
        $index = $this->albumIndex();
        $counts = $this->albumCounts();
        $albums = [];
        foreach ($index as $id => $album) {
            if ($this->canViewAlbum($album)) {
                $albums[] = $this->albumResponse($index, $album, (int) ($counts[$id] ?? 0));
            }
        }
        return $albums;
    }

    private function albumGrantIds(mixed $value, string $field): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > 500) {
            $this->fail(400, "Invalid $field");
        }
        foreach ($value as $entry) {
            if (!is_int($entry) || $entry <= 0) {
                $this->fail(400, "Invalid $field");
            }
        }
        $ids = array_unique($value);
        sort($ids);
        return $ids;
    }

    private function albumNew(array $index, array $data): array
    {
        $parentId = $data['parent_id'] ?? null;
        $permission = $parentId === null ? 'create_album' : 'create_subalbum';
        if (!$this->actor['admin'] && !$this->actor[$permission]) {
            $this->fail(403, 'Album creation permission required');
        }
        if ($parentId !== null && $this->albumRow($index, $parentId)['id'] === 'unsorted') {
            $this->fail(400, 'Unsorted cannot contain albums');
        }
        $visibility = $data['visibility'] ?? null;
        if (!in_array($visibility, ['public', 'member'], true)) {
            $this->fail(400, 'Invalid visibility');
        }
        if ($visibility === 'public' && !$this->actor['publish']) {
            $this->fail(403, 'Publisher access required to create a public album');
        }
        $uuid = random_bytes(16);
        $uuid[6] = chr((ord($uuid[6]) & 0x0f) | 0x40);
        $uuid[8] = chr((ord($uuid[8]) & 0x3f) | 0x80);
        return [
            'id' => bin2hex($uuid), 'parent_id' => $parentId, 'visibility' => $visibility,
            'contribution' => $parentId === null ? 'members' : 'inherit',
            'contribution_manager_roles' => null, 'contribution_manager_users' => null,
        ] + array_fill_keys(self::ALBUM_GRANTS, '[]');
    }

    private function mutateAlbum(?string $id, array $data): array
    {
        if (!$this->actor['member'] && !$this->actor['admin']) {
            $this->fail(403, 'Member access required');
        }
        $creating = $id === null;
        $allowed = array_merge(['name', 'description', 'contribution'], self::ALBUM_GRANTS,
            $creating ? ['parent_id', 'visibility'] : ['reset_manager_contribution']);
        if (array_diff(array_keys($data), $allowed)) {
            $this->fail(400, 'Invalid album fields');
        }
        $index = $this->albumIndex();
        $album = $creating ? $this->albumNew($index, $data) : $this->albumRow($index, $id);
        if (!$creating && !$this->canManageAlbum($album)) {
            $this->fail(403, 'Album management permission required');
        }
        foreach (['name' => 120, 'description' => 2000] as $field => $limit) {
            if ($creating || array_key_exists($field, $data)) {
                $album[$field] = $this->text($data, $field, $limit, $field === 'name');
            }
        }
        $kind = array_key_exists('contribution', $data) ? $data['contribution'] : $album['contribution'];
        if (!in_array($kind, ['members', 'selected', 'managers', 'inherit'], true) ||
            ($kind === 'inherit' && $album['parent_id'] === null)) {
            $this->fail(400, 'Invalid contribution settings');
        }
        $reset = ($data + ['reset_manager_contribution' => false])['reset_manager_contribution'];
        if (!is_bool($reset) || ($reset && $kind !== 'managers')) {
            $this->fail(400, 'Resetting preserved grants requires managers-only contribution');
        }
        $album['contribution'] = $kind;
        foreach (self::ALBUM_GRANTS as $field) {
            if (!array_key_exists($field, $data)) {
                continue;
            }
            $grant = $this->albumGrantIds($data[$field], $field);
            if (str_starts_with($field, 'manager_') && !$this->actor['admin'] && $grant !== json_decode($album[$field])) {
                $this->fail(403, 'Administrator access required to assign album managers');
            }
            $album[$field] = json_encode($grant, JSON_THROW_ON_ERROR);
        }
        $id = $album['id'];
        if ($creating) {
            $users = array_unique([...json_decode($album['manager_users']), $this->actor['id']]);
            sort($users);
            $album['manager_users'] = json_encode($users, JSON_THROW_ON_ERROR);
            $this->run('INSERT INTO albums (id, parent_id, name, description, visibility, contribution,
                contributor_roles, contributor_users, manager_roles, manager_users) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$id, $album['parent_id'], $album['name'], $album['description'], $album['visibility'], $kind,
                    $album['contributor_roles'], $album['contributor_users'], $album['manager_roles'], $album['manager_users']]);
        } else {
            $this->run('UPDATE albums SET name = ?, description = ?, contribution = ?, contributor_roles = ?,
                contributor_users = ?, manager_roles = ?, manager_users = ? WHERE id = ?',
                [$album['name'], $album['description'], $kind, $album['contributor_roles'], $album['contributor_users'],
                    $album['manager_roles'], $album['manager_users'], $id]);
            if (($kind !== 'managers' || $reset) && $album['contribution_manager_roles'] !== null) {
                $this->run('DELETE FROM album_manager_contribution WHERE album_id = ?', [$id]);
                $album['contribution_manager_roles'] = $album['contribution_manager_users'] = null;
            }
        }
        $index[$id] = $album;
        return $this->albumResponse($index, $album, (int) ($this->albumCounts()[$id] ?? 0));
    }

    private function destination(array $index, array $data): array
    {
        $album = $this->albumRow($index, ($data + ['album' => 'unsorted'])['album']);
        if (!$this->albumCanContribute($index, $album)) {
            $this->fail(403, 'Contribution permission required');
        }
        return $album;
    }

    private function visibilityMode(array $data, array $album): array
    {
        $mode = $data['visibility'] ?? null;
        if ($mode === 'inherit' && $album['id'] !== 'unsorted') {
            return [$mode, $album['visibility']];
        }
        if (!in_array($mode, ['member', 'public'], true)) {
            $this->fail(400, 'Invalid visibility');
        }
        return [$mode, $mode];
    }

    private function addPlacement(string $id, array $album, string $mode, string $visibility, string $status, bool $primary = false): bool
    {
        $published = $status === 'published';
        return $this->run('INSERT INTO item_placements
            (item_id, album_id, visibility_mode, visibility, status, is_primary, submitter_id, reviewer_id, reviewed_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(item_id, album_id) DO NOTHING',
            [$id, $album['id'], $mode, $visibility, $status, (int) $primary,
                $visibility === 'public' ? $this->actor['id'] : null,
                $published ? $this->actor['id'] : null, $published ? $this->now() : null])->rowCount() > 0;
    }
}
