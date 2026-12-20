<?php

declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

use DateTimeImmutable;

trait Lifecycle
{
    private const LIFECYCLE_SELECT = <<<'SQL'
        SELECT i.id, i.title, i.author, i.owner_id, i.created_at, i.visibility,
               COALESCE(v.kind, 'image') AS kind, v.thumbnail_url,
               m.source_album_id, m.protected, m.recycled_at, m.expires_at, m.warns_at,
               m.self_recycled, m.requested_at, m.request_reason,
               EXISTS (SELECT 1 FROM item_placements p JOIN active_albums a ON a.id = p.album_id
                       WHERE p.item_id = i.id AND p.status = 'published') AS will_publish,
               EXISTS (SELECT 1 FROM item_placements p JOIN active_albums a ON a.id = p.album_id
                       WHERE p.item_id = i.id) AS has_active_placement
        FROM items i JOIN media_lifecycle m ON m.item_id = i.id
        LEFT JOIN item_videos v ON v.item_id = i.id
        SQL;

    private const LIFECYCLE_DATE = 'Y-m-d\TH:i:s.uP';

    private function lifecycleManager(): bool
    {
        return $this->actor['admin'] || ($this->actor['member'] && $this->actor['manager']);
    }

    private function lifecycleMetadata(array $row, ?string $albumId, ?string $now = null): array
    {
        $owner = $this->actor['member'] && $this->actor['id'] === $row['owner_id'];
        $manager = $this->lifecycleManager();
        $protected = (bool) $row['protected'];
        $pending = $row['requested_at'] !== null;
        $deadline = $owner
            ? (new DateTimeImmutable($row['created_at']))->modify("+{$this->actor['grace_hours']} hours")
            : null;
        $canDelete = $manager || ($deadline && !$protected && new DateTimeImmutable($now ?? $this->now()) < $deadline);
        return [
            'can_delete' => $canDelete,
            'can_request' => $owner && !$canDelete && !$pending,
            'can_protect' => $manager,
            'protected' => ($owner || $manager) && $protected,
            'removal_pending' => ($owner || $manager) && $pending,
            'can_unlink' => $manager && $albumId !== null && $albumId !== 'unsorted',
            'delete_until' => $deadline?->format(self::LIFECYCLE_DATE),
        ];
    }

    private function lifecycleReadable(string $id, ?string $albumId = null): ?array
    {
        $rows = $this->all("SELECT p.*, i.owner_id FROM item_placements p
            JOIN active_items i ON i.id = p.item_id JOIN active_albums a ON a.id = p.album_id
            WHERE p.item_id = ? AND (? IS NULL OR p.album_id = ?)
            AND (a.visibility = 'public' OR ?)", [$id, $albumId, $albumId, (int) $this->actor['member']]);
        foreach ($rows as $row) {
            if ($this->canRead($row)) {
                return $row;
            }
        }
        return null;
    }

    private function lifecycleCanRestore(array $row): bool
    {
        return $this->lifecycleManager() ||
            ($this->actor['member'] && $this->actor['id'] === $row['owner_id'] && $row['self_recycled']);
    }

    private function lifecycleDeadlines(string $now): array
    {
        $expires = (new DateTimeImmutable($now))->modify("+{$this->actor['retention_days']} days");
        $hours = $this->actor['warning_hours'];
        $warning = $hours ? $expires->modify("-$hours hours") : null;
        return [$expires->format(self::LIFECYCLE_DATE), $warning?->format(self::LIFECYCLE_DATE)];
    }

    private function lifecycleRecycle(string $id, bool $self, string $now): void
    {
        [$expires, $warning] = $this->lifecycleDeadlines($now);
        $this->run("UPDATE media_lifecycle SET recycled_at = ?, expires_at = ?, warns_at = ?, self_recycled = ?,
            requested_at = NULL, request_reason = '' WHERE item_id = ?", [$now, $expires, $warning, (int) $self, $id]);
    }

    private function mutateLifecycle(string $id, array $data): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
        $action = $data['action'] ?? null;
        if (!in_array($action, ['recycle', 'request', 'approve', 'deny', 'protect', 'unprotect', 'restore', 'unlink'], true)) {
            $this->fail(400, 'Invalid photo lifecycle action');
        }
        $now = $this->now();
        $row = $this->one(self::LIFECYCLE_SELECT . ' WHERE i.id = ?', [$id]);
        if ($row === null) {
            $this->fail(404, 'Photo not found');
        }
        if ($action === 'restore') {
            if ($row['recycled_at'] === null || !$this->lifecycleCanRestore($row)) {
                $this->fail(404, 'Recycled photo not found');
            }
            if ($row['expires_at'] <= $now) {
                $this->fail(409, 'Photo recovery deadline has passed');
            }
            $this->run('UPDATE media_lifecycle SET recycled_at = NULL, expires_at = NULL, warns_at = NULL,
                self_recycled = 0 WHERE item_id = ?', [$id]);
            return ['ok' => true];
        }
        if ($row['recycled_at'] !== null) {
            $this->fail(404, 'Photo not found');
        }
        $manager = $this->lifecycleManager();
        if (in_array($action, ['approve', 'deny', 'unlink'], true) && !$manager) {
            $this->fail(403, 'Photo manager access required');
        }
        if ($action === 'approve' || $action === 'deny') {
            if ($row['requested_at'] === null || !$row['has_active_placement']) {
                $this->fail(404, 'Removal request not found');
            }
            if ($action === 'approve') {
                $this->lifecycleRecycle($id, false, $now);
            } else {
                $this->run("UPDATE media_lifecycle SET requested_at = NULL, request_reason = '' WHERE item_id = ?", [$id]);
            }
            return ['ok' => true];
        }
        if ($action === 'unlink') {
            $album = $data['album'] ?? null;
            if (!is_string($album) || !preg_match('/\A[a-f0-9]{32}\z/', $album)) {
                $this->fail(400, 'Choose a gallery album to unlink');
            }
            $placement = $this->lifecycleReadable($id, $album);
            if (!$placement) {
                $this->fail(404, 'Photo placement not found');
            }
            $this->albumRemovePlacements([$placement]);
            return ['ok' => true];
        }
        if (!$this->lifecycleReadable($id)) {
            $this->fail(404, 'Photo not found');
        }
        $flags = $this->lifecycleMetadata($row, null, $now);
        $owner = $this->actor['id'] === $row['owner_id'];
        if ($action === 'recycle') {
            if (!$flags['can_delete']) {
                $this->fail(403, 'Photo needs an authorized removal request');
            }
            $this->lifecycleRecycle($id, $owner, $now);
        } elseif ($action === 'request') {
            if ($owner && $row['requested_at'] !== null) {
                return ['ok' => true];
            }
            if (!$flags['can_request']) {
                $this->fail(403, 'Removal request permission required');
            }
            $this->run('UPDATE media_lifecycle SET requested_at = ?, request_reason = ? WHERE item_id = ?',
                [$now, $this->text($data, 'reason', 2000), $id]);
        } else {
            if (!$manager) {
                $this->fail(403, 'Photo manager access required');
            }
            $this->run('UPDATE media_lifecycle SET protected = ? WHERE item_id = ?', [(int) ($action === 'protect'), $id]);
        }
        return ['ok' => true];
    }

    private function recovery(): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
        $now = $this->now();
        $manager = $this->lifecycleManager();
        $photos = [];
        $rows = $this->all(self::LIFECYCLE_SELECT . ' WHERE m.recycled_at IS NOT NULL AND m.expires_at > ?
            AND (? OR i.owner_id = ?) ORDER BY m.expires_at, i.id', [$now, (int) $manager, $this->actor['id']]);
        foreach ($rows as $row) {
            $photos[] = [
                'id' => $row['id'], 'title' => $row['title'], 'author' => $row['author'], 'kind' => $row['kind'],
                'deleted_at' => $row['recycled_at'], 'expires_at' => $row['expires_at'],
                'visibility' => $row['will_publish'] ? 'public' : 'member',
                'can_restore' => $this->lifecycleCanRestore($row), 'will_publish' => (bool) $row['will_publish'],
                'warning' => $manager && $row['warns_at'] !== null && $row['warns_at'] <= $now,
            ];
        }
        $requests = $manager ? $this->all('SELECT id, title, author, kind, thumbnail_url, request_reason AS reason,
            requested_at FROM (' . self::LIFECYCLE_SELECT . ') WHERE requested_at IS NOT NULL
            AND recycled_at IS NULL AND has_active_placement ORDER BY requested_at, id') : [];
        return ['photos' => $photos, 'requests' => $requests];
    }

    private function expireItems(): void
    {
        $due = $this->all('SELECT i.id, i.digest, v.kind FROM media_lifecycle m JOIN items i ON i.id = m.item_id
            LEFT JOIN item_videos v ON v.item_id = i.id WHERE m.recycled_at IS NOT NULL AND m.expires_at <= ?
            ORDER BY m.expires_at, m.item_id LIMIT 100', [$this->now()]);
        foreach ($due as $row) {
            $this->run('DELETE FROM item_placements WHERE item_id = ?', [$row['id']]);
            $this->run('DELETE FROM items WHERE id = ?', [$row['id']]);
            $this->audit('Automatic expiry', $row['id'], ($row['kind'] ?? 'image') . ' · Media permanently deleted', true);
            if ($row['kind'] !== 'link') {
                $this->run('INSERT OR IGNORE INTO media_blob_cleanup(digest) VALUES (?)', [$row['digest']]);
            }
        }
    }

    // Run under a fresh write lock after metadata expiry has committed.
    private function collectBlobs(): void
    {
        foreach ($this->all('SELECT digest FROM media_blob_cleanup LIMIT 100') as $row) {
            $digest = $row['digest'];
            if (!$this->one('SELECT 1 FROM items WHERE digest = ? LIMIT 1', [$digest])) {
                foreach (['original', 'thumb.png', 'thumb.webp', 'preview.mp4', 'raw'] as $suffix) {
                    $path = $this->blobPath($digest, $suffix);
                    if ((file_exists($path) || is_link($path)) && !@unlink($path)) {
                        error_log('Unable to remove expired gallery files');
                        continue 2;
                    }
                }
            }
            $this->run('DELETE FROM media_blob_cleanup WHERE digest = ?', [$digest]);
        }
    }
}
