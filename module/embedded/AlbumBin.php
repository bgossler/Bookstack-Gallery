<?php

declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait AlbumBin
{
    private function albumSubtree(array $index, array $root): array
    {
        $children = [];
        foreach ($index as $album) {
            $children[$album['parent_id']][] = $album;
        }
        $tree = [$root];
        for ($i = 0; $i < count($tree); ++$i) {
            foreach ($children[$tree[$i]['id']] ?? [] as $child) {
                $tree[] = $child;
            }
        }
        return $tree;
    }

    private function albumBinPlacements(array $albumIds): iterable
    {
        foreach (array_chunk($albumIds, 500) as $ids) {
            $slots = implode(',', array_fill(0, count($ids), '?'));
            yield from $this->all("SELECT p.*, i.owner_id, i.title, i.author, active.id IS NOT NULL AS item_active,
                COALESCE(v.kind, 'image') AS kind, v.thumbnail_url
                FROM item_placements p JOIN items i ON i.id = p.item_id
                LEFT JOIN active_items active ON active.id = i.id
                LEFT JOIN item_videos v ON v.item_id = i.id
                WHERE p.album_id IN ($slots) ORDER BY p.album_id, p.item_id", $ids);
        }
    }

    // Freeze inherited contributors separately from the album's actual management grants.
    private function albumFreezePolicy(array $index, array $album): array
    {
        [$kind, $roles, $users] = $this->albumPolicy($index, $album);
        $album['contribution'] = $kind;
        if ($kind !== 'members') {
            $prefix = $kind === 'selected' ? 'contributor' : 'contribution_manager';
            $album[$prefix . '_roles'] = json_encode($roles, JSON_THROW_ON_ERROR);
            $album[$prefix . '_users'] = json_encode($users, JSON_THROW_ON_ERROR);
        }
        return $album;
    }

    private function albumWriteLocation(array $album): void
    {
        $this->run('UPDATE albums SET parent_id = ?, contribution = ?, contributor_roles = ?, contributor_users = ?
            WHERE id = ?', [$album['parent_id'], $album['contribution'], $album['contributor_roles'],
                $album['contributor_users'], $album['id']]);
        if ($album['contribution_manager_roles'] === null) {
            $this->run('DELETE FROM album_manager_contribution WHERE album_id = ?', [$album['id']]);
        } else {
            $this->run('INSERT INTO album_manager_contribution (album_id, roles, users) VALUES (?, ?, ?)
                ON CONFLICT(album_id) DO UPDATE SET roles = excluded.roles, users = excluded.users',
                [$album['id'], $album['contribution_manager_roles'], $album['contribution_manager_users']]);
        }
    }

    private function albumGainsAccess(array $before, array $after): bool
    {
        [$old, $oldRoles, $oldUsers] = $before;
        [$new, $newRoles, $newUsers] = $after;
        return $old !== 'members' && ($new === 'members' || array_diff($newRoles, $oldRoles) ||
            array_diff($newUsers, $oldUsers) || ($new === 'managers' && $old !== 'managers'));
    }

    private function albumPlan(string $id, array $data): array
    {
        $operation = $data['operation'] ?? null;
        if (!in_array($operation, ['move', 'recycle', 'relocate'], true)) {
            $this->fail(400, 'Invalid album operation');
        }
        $inherit = ($data + ['inherit' => false])['inherit'];
        $destinationId = $data['destination'] ?? null;
        if (!is_bool($inherit) || ($inherit && $destinationId === null)) {
            $this->fail(400, 'Choose a destination album to inherit its contribution settings');
        }
        if ($operation === 'recycle' && $destinationId !== null) {
            $this->fail(400, 'Recycling a hierarchy cannot specify a destination');
        }
        $index = $this->albumIndex();
        $root = $this->albumRow($index, $id);
        $tree = $this->albumSubtree($index, $root);
        [$moved, $recycled] = match ($operation) {
            'move' => [[$root], []],
            'recycle' => [[], $tree],
            'relocate' => [array_filter($tree, fn ($album) => $album['parent_id'] === $id), [$root]],
        };
        foreach ($recycled as $album) {
            if (!$this->albumCanDelete($album)) {
                $this->fail(403, 'Album deletion permission required for every album being recycled');
            }
        }
        foreach ($moved as $album) {
            if (!$this->canManageAlbum($album)) {
                $this->fail(403, 'Album management permission required for each album being moved');
            }
        }
        $related = array_column($tree, null, 'id');
        $destination = null;
        if ($destinationId !== null) {
            $destination = $this->albumRow($index, $destinationId);
            if ($destinationId === 'unsorted' || isset($related[$destinationId])) {
                $this->fail(400, 'Choose a destination outside this album hierarchy');
            }
            if (!$this->canManageAlbum($destination)) {
                $this->fail(403, 'Album management permission required for the destination');
            }
        }
        $after = $index;
        $changes = $recycled ? ['Recycled albums and their photo references are hidden from gallery browsing.'] : [];
        foreach ($moved as $key => $album) {
            if ($album['contribution'] === 'inherit' && !$inherit && $album['parent_id'] !== $destinationId) {
                $album = $this->albumFreezePolicy($index, $album);
            }
            $album['parent_id'] = $destinationId;
            $after[$album['id']] = $moved[$key] = $album;
        }
        $managers = [];
        foreach ($tree as $album) {
            foreach (['manager_users', 'manager_roles'] as $field) {
                foreach (json_decode($album[$field]) as $grant) {
                    $managers[$field . $grant] = true;
                }
            }
            if (!$moved || ($operation === 'relocate' && $album['id'] === $id)) {
                continue;
            }
            $old = $this->albumPolicy($index, $album);
            $new = $this->albumPolicy($after, $after[$album['id']]);
            $gains = $this->albumGainsAccess($old, $new);
            $losses = $this->albumGainsAccess($new, $old);
            if (($gains || $losses) && !$this->canManageAlbum($album)) {
                $this->fail(403, 'Album management permission required for each album whose access changes');
            }
            if ($gains) {
                $changes[] = "Contribution access increases in {$album['name']}.";
            }
            if ($losses) {
                $changes[] = "Contribution access decreases in {$album['name']}.";
            }
        }

        $photos = $placements = [];
        foreach ($this->albumBinPlacements(array_keys($related)) as $row) {
            $placements[] = $row;
            if ($row['item_active'] && $this->canRead($row)) {
                $photos[$row['item_id']] = true;
            }
        }
        foreach ([$root, $destination] as $ancestor) {
            while ($ancestor !== null) {
                $related[$ancestor['id']] = $ancestor;
                $ancestor = $index[$ancestor['parent_id']] ?? null;
            }
        }
        $actor = $this->actor;
        $roles = $actor['roles'];
        sort($roles);
        $snapshot = [
            'operation' => $operation, 'root' => $id, 'destination' => $destinationId, 'inherit' => $inherit,
            'albums' => $related, 'placements' => $placements,
            'actor' => [$actor['id'], $actor['member'], $actor['admin'], $actor['publish'], $actor['delete_album'], $roles],
            'retention' => [$actor['retention_days'], $actor['warning_hours']],
        ];
        $preview = [
            'token' => hash_hmac('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR), $this->secret),
            'albums' => count($tree), 'photos' => count($photos), 'managers' => count($managers), 'changes' => $changes,
        ];
        return [$preview, $moved, $recycled, $index];
    }

    private function albumRecycle(array $group, array $index, string $now): void
    {
        $root = $group[0];
        $inherited = $root['contribution'] === 'inherit';
        $detached = $inherited ? $this->albumFreezePolicy($index, $root) : $root;
        $detached['parent_id'] = null;
        $this->albumWriteLocation($detached);
        [$expires, $warning] = $this->lifecycleDeadlines($now);
        $this->run('INSERT INTO recycled_album_roots
            (id, original_parent_id, inherited, deleted_at, expires_at, warning_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$root['id'], $root['parent_id'], (int) $inherited, $now, $expires, $warning]);
        foreach ($group as $album) {
            $this->run('INSERT INTO recycled_albums (album_id, root_id) VALUES (?, ?)', [$album['id'], $root['id']]);
        }
    }

    private function albumBinGroup(string $id): array
    {
        return array_column($this->all('SELECT a.* FROM album_permissions a
            JOIN recycled_albums r ON r.album_id = a.id WHERE r.root_id = ? ORDER BY a.name COLLATE NOCASE, a.id',
            [$id]), null, 'id');
    }

    private function albumRestore(array $entry): void
    {
        $group = $this->albumBinGroup($entry['id']);
        foreach ($group as $album) {
            if (!$this->canManageAlbum($album)) {
                $this->fail(403, 'Album management permission required for every album being restored');
            }
        }
        $index = $this->albumIndex();
        $root = $group[$entry['id']];
        $parent = $index[$entry['original_parent_id']] ?? null;
        if ($parent !== null) {
            $root['parent_id'] = $parent['id'];
            if ($entry['inherited'] && $this->albumPolicy($index, $root) === $this->albumPolicy($index, $parent)) {
                $root['contribution'] = 'inherit';
                $root['contribution_manager_roles'] = $root['contribution_manager_users'] = null;
            }
            $this->albumWriteLocation($root);
        }
        $this->run('DELETE FROM recycled_album_roots WHERE id = ?', [$entry['id']]);
    }

    private function albumFallbackRank(array $row): array
    {
        $priority = ['pending' => 0, 'rejected' => 1, 'member' => 2, 'published' => 3];
        return [$priority[$row['status']], $row['visibility_mode'] === 'member', $row['is_primary'], $row['album_id']];
    }

    // Process every affected placement together so simultaneous expirations share one fallback decision.
    private function albumRemovePlacements(iterable $rows): void
    {
        $fallbacks = [];
        foreach ($rows as $row) {
            $id = $row['item_id'];
            if (!isset($fallbacks[$id]) || $this->albumFallbackRank($row) > $this->albumFallbackRank($fallbacks[$id])) {
                $fallbacks[$id] = $row;
            }
            $this->run('DELETE FROM item_placements WHERE item_id = ? AND album_id = ?', [$id, $row['album_id']]);
        }
        foreach ($fallbacks as $id => $fallback) {
            $primary = $this->one('SELECT * FROM item_placements WHERE item_id = ?
                ORDER BY is_primary DESC, (album_id IN (SELECT id FROM active_albums)) DESC, album_id LIMIT 1', [$id]);
            if (!$primary) {
                $primary = $fallback;
                $this->run("INSERT INTO item_placements (item_id, album_id, visibility_mode, visibility, status,
                    rejection_reason, submitter_id, reviewer_id, reviewed_at, is_primary)
                    VALUES (?, 'unsorted', ?, ?, ?, ?, ?, ?, ?, 1)",
                    [$id, $primary['visibility'], $primary['visibility'], $primary['status'], $primary['rejection_reason'],
                        $primary['submitter_id'], $primary['reviewer_id'], $primary['reviewed_at']]);
            } elseif (!$primary['is_primary']) {
                $this->run('UPDATE item_placements SET is_primary = 1 WHERE item_id = ? AND album_id = ?',
                    [$id, $primary['album_id']]);
            }
            $this->run('UPDATE items SET visibility = ?, status = ?, rejection_reason = ? WHERE id = ?',
                [$primary['visibility'], $primary['status'], $primary['rejection_reason'], $id]);
        }
    }

    private function albumPurge(array $rootIds): void
    {
        $ids = [];
        foreach ($rootIds as $root) {
            foreach ($this->all('SELECT album_id FROM recycled_albums WHERE root_id = ?', [$root]) as $row) {
                $ids[] = $row['album_id'];
            }
        }
        $this->albumRemovePlacements($this->albumBinPlacements($ids));
        foreach ($ids as $id) {
            $this->run('UPDATE albums SET parent_id = NULL WHERE id = ?', [$id]);
        }
        foreach ($rootIds as $root) {
            $this->run('DELETE FROM recycled_album_roots WHERE id = ?', [$root]);
        }
        foreach ($ids as $id) {
            $this->run('DELETE FROM albums WHERE id = ?', [$id]);
        }
    }

    private function mutateAlbumBin(string $id, array $data): array
    {
        if (!$this->actor['member'] && !$this->actor['admin']) {
            $this->fail(403, 'Member access required');
        }
        $now = $this->now();
        $action = $data['action'] ?? null;
        if ($action === 'preview' || $action === 'apply') {
            [$preview, $moved, $recycled, $index] = $this->albumPlan($id, $data);
            if ($action === 'preview') {
                return $preview;
            }
            $token = $data['token'] ?? null;
            if (!is_string($token) || !hash_equals($preview['token'], $token)) {
                $this->fail(409, 'Album preview expired or changed. Review the operation again.');
            }
            foreach ($moved as $album) {
                $this->albumWriteLocation($album);
            }
            if ($recycled) {
                $this->albumRecycle($recycled, $index, $now);
            }
        } elseif ($action === 'restore' || $action === 'purge') {
            if ($action === 'purge' && !$this->actor['admin']) {
                $this->fail(403, 'Administrator access required to permanently remove an album');
            }
            $entry = $this->one('SELECT * FROM recycled_album_roots WHERE id = ?', [$id]);
            if (!$entry) {
                $this->fail(404, 'Recycled album not found');
            }
            if ($action === 'purge') {
                $this->albumPurge([$id]);
            } elseif ($entry['expires_at'] <= $now) {
                $this->fail(409, 'The album recovery deadline has passed');
            } else {
                $this->albumRestore($entry);
            }
        } else {
            $this->fail(400, 'Invalid album lifecycle action');
        }
        return ['ok' => true];
    }

    private function albumRecovery(): array
    {
        $now = $this->now();
        $albums = $warnings = [];
        $rows = $this->all('SELECT * FROM recycled_album_roots WHERE expires_at > ? ORDER BY expires_at, id', [$now]);
        foreach ($rows as $entry) {
            $group = $this->albumBinGroup($entry['id']);
            $visible = array_filter($group, fn ($album) => $this->canManageAlbum($album));
            if (!$visible) {
                continue;
            }
            $contents = [];
            foreach ($this->albumBinPlacements(array_keys($visible)) as $row) {
                $id = $row['item_id'];
                if (!isset($contents[$id]) && $row['item_active'] && $this->canRead($row)) {
                    $contents[$id] = [
                        'id' => $id, 'title' => $row['title'], 'author' => $row['author'],
                        'kind' => $row['kind'], 'thumbnail_url' => $row['thumbnail_url'],
                        'previewable' => $this->lifecycleReadable($id) !== null,
                    ];
                }
            }
            $warning = $entry['warning_at'] !== null && $entry['warning_at'] <= $now;
            $root = $group[$entry['id']];
            $summary = ['id' => $root['id'], 'name' => $root['name'], 'expires_at' => $entry['expires_at']];
            $albums[] = $summary + [
                'deleted_at' => $entry['deleted_at'], 'warning' => $warning, 'can_purge' => $this->actor['admin'],
                'can_restore' => count($visible) === count($group), 'albums' => count($visible),
                'photos' => count($contents), 'contents' => array_values($contents),
            ];
            if ($warning) {
                $warnings[] = $summary;
            }
        }
        return ['albums' => $albums, 'warnings' => $warnings];
    }

    private function expireAlbums(): void
    {
        $due = $this->all('SELECT id FROM recycled_album_roots WHERE expires_at <= ? ORDER BY expires_at, id', [$this->now()]);
        if ($due) {
            $this->albumPurge(array_column($due, 'id'));
            foreach ($due as $album) {
                $this->audit('Automatic expiry', $album['id'], 'Album permanently deleted', true);
            }
        }
    }
}
