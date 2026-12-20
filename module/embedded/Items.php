<?php

declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Items
{
    private function itemManageable(array $row, array $index): bool
    {
        $album = $index[$row['album_id']];
        return $this->canViewAlbum($album) && $this->canRead($row)
            && ($this->canManage($row) || $this->canManageAlbum($album));
    }

    private function itemPlacements(string $id): array
    {
        return $this->all(self::PLACEMENT_SELECT . ' WHERE i.id = ? ORDER BY p.is_primary DESC, p.album_id', [$id]);
    }

    private function itemMayReuse(array $index, array $placements): bool
    {
        if (!$this->actor['member']) {
            return false;
        }
        foreach ($placements as $row) {
            if ($this->canRead($row) && ($this->canManage($row)
                || ($row['album_id'] === $row['source_album_id'] && $this->itemManageable($row, $index)))) {
                return true;
            }
        }
        return false;
    }

    private function itemMayTag(array $index, array $placements): bool
    {
        return $this->itemMayReuse($index, $placements)
            && ($this->actor['publish'] || !array_filter(array_column($placements, 'has_published')));
    }

    private function itemData(array $row, array $index, ?array $related = null, ?array $tags = null): array
    {
        $item = array_intersect_key($row, array_flip([
            'id', 'title', 'description', 'author', 'created_at', 'width', 'height', 'visibility', 'status', 'kind',
        ]));
        $related ??= $this->itemPlacements($row['id']);
        $visible = $this->canViewAlbum($index[$row['album_id']]);
        $albums = [];
        foreach ($related as $other) {
            if ($this->canRead($other) && $this->canViewAlbum($index[$other['album_id']])) {
                $albums[] = ['id' => $other['album_id'], 'name' => $other['album_name']];
            }
        }
        $item += [
            'album' => $visible ? $row['album_id'] : null,
            'album_name' => $visible ? $row['album_name'] : null,
            'albums' => $albums,
            'inherited' => $visible && $row['visibility_mode'] === 'inherit',
            'contributor_id' => $row['owner_id'],
            'tags' => $tags ?? ($this->tagsForPage([$row['id']])[$row['id']] ?? []),
            'can_manage' => $this->itemManageable($row, $index),
            'can_approve' => $this->canApprove($row),
            'can_place' => $this->itemMayReuse($index, $related),
            'can_tag' => $this->itemMayTag($index, $related),
            'has_preview' => (bool) $row['has_preview'],
        ];
        if ($row['kind'] === 'link') {
            $item += array_intersect_key($row, array_flip(['url', 'provider', 'embed_url', 'thumbnail_url']));
        }
        if ($row['status'] === 'rejected' && ($this->actor['publish']
            || ($this->actor['member'] && $this->actor['id'] === $row['owner_id']))) {
            $item['rejection_reason'] = $row['rejection_reason'];
        }
        return $item + $this->lifecycleMetadata($row, $item['album']);
    }

    private function placementRow(string $itemId, string $albumId): array
    {
        return $this->one(self::PLACEMENT_SELECT . ' WHERE i.id = ? AND p.album_id = ?', [$itemId, $albumId])
            ?? $this->fail(404, 'Image not found');
    }

    private function statusFor(string $visibility): string
    {
        if ($visibility === 'member') {
            return 'member';
        }
        return $this->actor['publish'] && !($this->actor['independent_approval'] ?? false) ? 'published' : 'pending';
    }

    private function canApprove(array $row): bool
    {
        if ($row['status'] !== 'pending' || !$this->actor['publish']) {
            return false;
        }
        // Older catalogs only recorded the uploader, not the requester of each placement.
        return !($this->actor['independent_approval'] ?? false) || ($this->actor['id'] !== $row['owner_id']
            && $this->actor['id'] !== ($row['submitter_id'] ?? $row['owner_id']));
    }

    private function itemNumber(array $params, string $key, int $default, int $min, int $max): int
    {
        $value = ($params + [$key => $default])[$key];
        if ((!is_string($value) && !is_int($value)) || !preg_match('/\A[0-9]{1,19}\z/', (string) $value)
            || (int) $value < $min || (int) $value > $max
            || (strlen((string) $value) === 19 && strcmp((string) $value, (string) PHP_INT_MAX) > 0)) {
            $this->fail(400, "Invalid $key");
        }
        return (int) $value;
    }

    private function itemBrowseConditions(array $index, array $params, string $scope): array
    {
        $member = (int) $this->actor['member'];
        if ($scope === 'explore') {
            $conditions = ["(p.status = 'published' OR (? AND p.status IN ('member', 'rejected')))"];
            $args = [$member];
        } elseif ($scope === 'mine') {
            if (!$member) {
                $this->fail(403, 'Member access required');
            }
            $conditions = ['i.owner_id = ?'];
            $args = [$this->actor['id']];
        } elseif ($scope === 'review') {
            if (!$this->actor['publish']) {
                $this->fail(403, 'Publisher access required');
            }
            $conditions = ["p.status = 'pending'", "(a.visibility = 'public' OR ?)"];
            $args = [$member];
        } else {
            $this->fail(400, 'Invalid scope');
        }
        if (isset($params['kind'])) {
            $conditions[] = match ($params['kind']) {
                'image' => 'v.item_id IS NULL',
                'video' => "v.kind IN ('video', 'link')",
                default => $this->fail(400, 'Invalid media kind'),
            };
        }
        if (isset($params['album'])) {
            $conditions[] = 'p.album_id = ?';
            $args[] = $this->albumRow($index, $params['album'])['id'];
        }
        if (isset($params['contributor'])) {
            $conditions[] = 'i.owner_id = ?';
            $args[] = $this->itemNumber($params, 'contributor', 0, 1, PHP_INT_MAX);
        }
        $tagItems = 'SELECT item_id FROM item_tags WHERE tag_id IN (SELECT tag_id FROM tag_names';
        if (isset($params['tag'])) {
            $conditions[] = "i.id IN ($tagItems WHERE name_key = ?))";
            $args[] = self::tagFold($this->text($params, 'tag', 200, true));
        }
        $query = $this->text($params, 'q', 200);
        if ($query !== '') {
            $this->db->sqliteCreateFunction('gallery_fold', self::tagFold(...), 1, \PDO::SQLITE_DETERMINISTIC);
            $conditions[] = "(instr(gallery_fold(i.title), ?) OR instr(gallery_fold(i.description), ?)
                OR instr(gallery_fold(i.author), ?) OR i.id IN ($tagItems WHERE instr(name_key, ?)))
                OR (v.provider IS NOT NULL AND instr(gallery_fold(v.provider), ?))
                OR p.album_id IN (SELECT id FROM albums WHERE (visibility = 'public' OR ?) AND instr(gallery_fold(name), ?)))";
            $q = self::tagFold($query);
            array_push($args, $q, $q, $q, $q, $q, $member, $q);
        }
        return [implode(' AND ', $conditions), $args];
    }

    private const PLACEMENT_ORDER = "CASE p.status WHEN 'published' THEN 0 WHEN 'member' THEN 1 ELSE 2 END,
        (a.visibility = 'public' OR ?) DESC, p.is_primary DESC, p.album_id";

    // Use the newest-first index and rank only the placements of each candidate.
    // Exact totals need only the covering placement index and the two recycle sets.
    private function newestPage(string $condition, array $args, int $limit, int $offset): array
    {
        $total = $this->one("SELECT count(*) AS total FROM (
            SELECT p.item_id FROM active_placements p WHERE $condition GROUP BY p.item_id)", $args)['total'];
        if ($offset >= $total) {
            return [[], $total];
        }
        // Scan from whichever end is nearer, including short final pages.
        $limit = min($limit, $total - $offset);
        $fromEnd = $total - $offset - $limit;
        $reverse = $fromEnd < $offset;
        $order = $reverse ? 'ASC' : 'DESC';
        $page = $this->all("SELECT i.id, (
            SELECT p.album_id FROM active_placements p JOIN albums a ON a.id = p.album_id
            WHERE p.item_id = i.id AND $condition ORDER BY " . self::PLACEMENT_ORDER . " LIMIT 1
            ) AS selected_album FROM items i WHERE selected_album IS NOT NULL
            ORDER BY i.created_at $order, i.id $order LIMIT ? OFFSET ?",
            [...$args, (int) $this->actor['member'], $limit, $reverse ? $fromEnd : $offset]);
        return [$reverse ? array_reverse($page) : $page, $total];
    }

    private function filteredPage(string $condition, array $args, bool $rank, bool $videos, int $limit, int $offset): array
    {
        // Filter before choosing an album. Mine and Review keep each placement separately.
        $source = $videos ? 'item_videos v CROSS JOIN items i ON i.id = v.item_id'
            : 'items i LEFT JOIN item_videos v ON v.item_id = i.id';
        $from = "FROM $source JOIN active_placements p ON i.id = p.item_id
            JOIN albums a ON a.id = p.album_id WHERE $condition";
        $select = "SELECT i.id, i.created_at, p.album_id AS selected_album";
        if ($rank) {
            $select = "SELECT * FROM ($select, ROW_NUMBER() OVER (PARTITION BY i.id ORDER BY "
                . self::PLACEMENT_ORDER . ") AS position $from) WHERE position = 1";
            array_unshift($args, (int) $this->actor['member']);
        } else {
            $select .= " $from";
        }
        $page = $this->all("SELECT *, count(*) OVER () AS total FROM ($select)
            ORDER BY created_at DESC, id DESC, selected_album LIMIT ? OFFSET ?", [...$args, $limit, $offset]);
        $total = $page[0]['total'] ?? ($offset ? $this->one("SELECT count(*) AS total FROM ($select)", $args)['total'] : 0);
        return [$page, $total];
    }

    private function listItems(array $params): array
    {
        // Keep visibility, selected albums and tags in the same read snapshot.
        $this->db->beginTransaction();
        try {
            return $this->readPage($params);
        } finally {
            $this->db->commit();
        }
    }

    private function readPage(array $params): array
    {
        $scope = $params['scope'] ?? 'explore';
        $offset = $this->itemNumber($params, 'offset', 0, 0, 2147483647);
        $limit = $this->itemNumber($params, 'limit', 60, 1, 60);
        $index = [];
        if (is_string($params['album'] ?? null)) {
            $index = array_column($this->all('SELECT id, visibility FROM active_albums WHERE id = ?',
                [$params['album']]), null, 'id');
        }
        [$condition, $args] = $this->itemBrowseConditions($index, $params, $scope);
        $newest = $scope === 'explore' && ($params['q'] ?? '') === ''
            && !array_intersect(['album', 'tag', 'contributor', 'kind'], array_keys($params));
        [$page, $total] = $newest
            ? $this->newestPage($condition, $args, $limit, $offset)
            : $this->filteredPage($condition, $args, $scope === 'explore' && !isset($params['album']),
                ($params['kind'] ?? '') === 'video', $limit, $offset);
        if (!$page) {
            return ['items' => [], 'total' => $total];
        }
        $ids = array_values(array_unique(array_column($page, 'id')));
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $index = array_column($this->all("SELECT id, visibility, manager_roles, manager_users FROM albums
            WHERE id IN (SELECT album_id FROM active_placements WHERE item_id IN ($marks))", $ids), null, 'id');
        $placements = [];
        foreach ($this->all(self::PLACEMENT_SELECT . " WHERE p.item_id IN ($marks)
            ORDER BY p.is_primary DESC, p.album_id", $ids) as $row) {
            $placements[$row['id']][$row['album_id']] = $row;
        }
        $tags = $this->tagsForPage($ids);
        $items = [];
        foreach ($page as $key) {
            $related = $placements[$key['id']];
            $items[] = $this->itemData($related[$key['selected_album']], $index, $related, $tags[$key['id']] ?? []);
        }
        return compact('items', 'total');
    }

    private function exploreEntities(array $params): array
    {
        $query = $this->text($params, 'q', 200);
        if ($query === '') {
            return ['albums' => [], 'tags' => [], 'contributors' => []];
        }
        $folded = self::tagFold($query);
        $albums = [];
        foreach ($this->listAlbums() as $album) {
            if (str_contains(self::tagFold($album['name']), $folded)) {
                $albums[] = ['id' => $album['id'], 'name' => $album['name'], 'count' => $album['count']];
            }
        }
        [$condition, $args] = $this->itemBrowseConditions([], [], 'explore');
        $this->db->sqliteCreateFunction('gallery_fold', self::tagFold(...), 1, \PDO::SQLITE_DETERMINISTIC);
        $rows = $this->all("SELECT i.owner_id, i.author, count(*) AS total FROM items i
            WHERE instr(gallery_fold(i.author), ?) AND EXISTS
                (SELECT 1 FROM active_placements p WHERE p.item_id = i.id AND $condition)
            GROUP BY i.owner_id, i.author", [$folded, ...$args]);
        $contributors = [];
        foreach ($rows as $row) {
            $owner = $row['owner_id'];
            $contributors[$owner] ??= ['id' => $owner, 'name' => $row['author'], 'count' => 0];
            $contributors[$owner]['count'] += $row['total'];
        }
        usort($contributors, static fn ($a, $b) => strcmp(self::tagFold($a['name']), self::tagFold($b['name'])));
        return ['albums' => $albums, 'tags' => $this->tagListing($query, false), 'contributors' => $contributors];
    }

    private function updateItem(string $id, string $action, array $data): array
    {
        if ($action !== 'visibility' && !$this->actor['publish']) {
            $this->fail(403, 'Publisher access required');
        }
        $index = $this->albumIndex();
        $album = $this->albumRow($index, ($data + ['album' => 'unsorted'])['album']);
        $row = $this->placementRow($id, $album['id']);
        $reason = '';
        if ($action === 'visibility') {
            if (!$this->itemManageable($row, $index)) {
                $this->fail(404, 'Image not found');
            }
            [$mode, $visibility] = $this->visibilityMode($data, $album);
            if ($mode === $row['visibility_mode']) {
                return ['item' => $this->itemData($row, $index)];
            }
            // Switching to inheritance with unchanged visibility preserves the review decision.
            if ($visibility === $row['visibility']) {
                $this->run('UPDATE item_placements SET visibility_mode = ? WHERE item_id = ? AND album_id = ?',
                    [$mode, $id, $album['id']]);
                return ['item' => $this->itemData($this->placementRow($id, $album['id']), $index)];
            }
            if ($visibility === 'public' && !$this->itemMayReuse($index, $this->itemPlacements($id))) {
                $this->fail(403, 'Photo publishing request permission required');
            }
            $status = $this->statusFor($visibility);
            $submitter = $visibility === 'public' ? $this->actor['id'] : null;
            $decided = $status === 'published';
        } else {
            if ($row['status'] !== 'pending') {
                $this->fail(409, 'Image is not pending review');
            }
            $decision = $data['action'] ?? null;
            if ($decision === 'approve') {
                if (!$this->canApprove($row)) {
                    $this->fail(403, 'Approval requires a publisher who did not upload or submit this item.');
                }
                $mode = $row['visibility_mode'];
                $status = 'published';
                $visibility = 'public';
            } elseif ($decision === 'reject') {
                $mode = $visibility = 'member';
                $status = 'rejected';
                $reason = $this->text($data, 'reason', 2000, true);
            } else {
                $this->fail(400, 'Invalid review decision');
            }
            $submitter = $row['submitter_id'];
            $decided = true;
        }
        $this->run('UPDATE item_placements SET status = ?, visibility = ?, visibility_mode = ?,
            rejection_reason = ?, submitter_id = ?, reviewer_id = ?, reviewed_at = ? WHERE item_id = ? AND album_id = ?',
            [$status, $visibility, $mode, $reason, $submitter, $decided ? $this->actor['id'] : null,
                $decided ? $this->now() : null, $id, $album['id']]);
        if ($row['is_primary']) {
            $this->run('UPDATE items SET status = ?, visibility = ?, rejection_reason = ? WHERE id = ?',
                [$status, $visibility, $reason, $id]);
        }
        return ['item' => $this->itemData($this->placementRow($id, $album['id']), $index)];
    }

    private function place(string $id, array $data): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
        $index = $this->albumIndex();
        $album = $this->destination($index, $data);
        [$mode, $visibility] = $this->visibilityMode($data, $album);
        $existing = $this->itemPlacements($id);
        if (!$this->itemMayReuse($index, $existing)) {
            $this->fail(404, 'Image not found');
        }
        $inserted = $this->addPlacement($id, $album, $mode, $visibility, $this->statusFor($visibility));
        $row = $this->placementRow($id, $album['id']);
        if (!$inserted && !$this->canRead($row)) {
            foreach ($existing as $other) {
                if ($this->canRead($other)) {
                    $row = $other;
                    break;
                }
            }
        }
        return ['item' => $this->itemData($row, $index)];
    }

    private function replaceTags(string $id, array $data): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
        $index = $this->albumIndex();
        $existing = $this->itemPlacements($id);
        if (!array_filter($existing, $this->canRead(...))) {
            $this->fail(404, 'Image not found');
        }
        if (!$this->itemMayTag($index, $existing)) {
            $this->fail(403, 'Photo tag editing permission required');
        }
        $this->assignTags($id, $data['tags'] ?? null);
        return ['ok' => true];
    }
}
