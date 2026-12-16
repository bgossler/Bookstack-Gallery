<?php

declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Tags
{
    private const TAG_COLORS = [
        'grey', 'red', 'orange', 'amber', 'lime', 'green',
        'teal', 'cyan', 'blue', 'indigo', 'violet', 'rose',
    ];

    private static function tagFold(string $value): string
    {
        return mb_convert_case($value, MB_CASE_FOLD, 'UTF-8');
    }

    private function tagText(mixed $value, string $field, int $limit): string
    {
        $value = is_string($value) ? preg_replace('/^[\s\x1c-\x1f]+|[\s\x1c-\x1f]+$/u', '', $value) : null;
        if ($value === null || ($field === 'name' && $value === '') || str_contains($value, "\0")
            || mb_strlen($value, 'UTF-8') > $limit) {
            $this->fail(400, "Invalid tag $field");
        }
        return $value;
    }

    private function tagNames(mixed $values, string $field): array
    {
        if (!is_array($values) || !array_is_list($values) || count($values) > 100) {
            $this->fail(400, "Invalid $field");
        }
        $names = [];
        foreach ($values as $value) {
            $name = $this->tagText($value, 'name', 100);
            $names[self::tagFold($name)] ??= $name;
        }
        return $names;
    }

    private function tagRoles(mixed $values, string $kind): array
    {
        if (!is_array($values) || !array_is_list($values)) {
            $this->fail(400, 'Invalid category roles');
        }
        foreach ($values as $id) {
            if (!is_int($id) || $id < 1) {
                $this->fail(400, 'Invalid category roles');
            }
        }
        if ($kind !== 'category' && $values) {
            $this->fail(400, 'Only official categories can have assignment roles');
        }
        $roles = array_unique($values);
        sort($roles, SORT_NUMERIC);
        return $roles;
    }

    private function tagColor(mixed $value): ?string
    {
        if ($value === 'default') {
            return null;
        }
        if (!in_array($value, self::TAG_COLORS, true)) {
            $this->fail(400, 'Invalid tag color');
        }
        return $value;
    }

    private function tagAssignable(array $row): bool
    {
        return $this->actor['member'] && ($row['kind'] !== 'category'
            || array_intersect($this->actor['roles'], json_decode($row['roles'], true, 512, JSON_THROW_ON_ERROR)));
    }

    private function tagCreate(string $name, string $kind, array $roles = [], array $aliases = [],
        string $description = '', ?string $color = null): int
    {
        $this->run('INSERT INTO tags (kind, creator_id, creator_name, roles, description, color)
                    VALUES (?, ?, ?, ?, ?, ?)', [
            $kind, $this->actor['id'], $this->actor['name'], json_encode($roles), $description, $color,
        ]);
        $id = (int) $this->db->lastInsertId();
        $this->tagSetNames($id, $name, $aliases);
        return $id;
    }

    private function tagSetNames(int $id, string $name, array $aliases): void
    {
        $preferred = self::tagFold($name);
        if (isset($aliases[$preferred])) {
            $this->fail(409, 'An alias matches the preferred tag name');
        }
        $names = [$preferred => $name] + $aliases;
        foreach ($names as $key => $value) {
            if ($this->one('SELECT 1 FROM tag_names WHERE name_key = ? AND tag_id != ?', [(string) $key, $id])) {
                $this->fail(409, 'Tag name or alias is already in use');
            }
        }
        $this->run('DELETE FROM tag_names WHERE tag_id = ?', [$id]);
        foreach ($names as $key => $value) {
            $this->run('INSERT INTO tag_names (name_key, name, tag_id, preferred) VALUES (?, ?, ?, ?)',
                [(string) $key, $value, $id, (int) ((string) $key === $preferred)]);
        }
    }

    private function assignTags(string $itemId, mixed $names): void
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Member access required');
        }
        $names = $this->tagNames($names, 'tags');
        $existing = array_column($this->all('SELECT tags.id, tags.kind, tags.roles FROM tags
            JOIN item_tags ON item_tags.tag_id = tags.id WHERE item_tags.item_id = ?', [$itemId]), null, 'id');
        $selected = [];
        $new = [];
        foreach ($names as $key => $name) {
            $row = $this->one('SELECT tags.* FROM tags JOIN tag_names ON tag_names.tag_id = tags.id
                               WHERE name_key = ?', [(string) $key]);
            if (!$row) {
                $new[] = $name;
                continue;
            }
            if (!isset($existing[$row['id']]) && !$this->tagAssignable($row)) {
                $this->fail(403, 'You cannot assign this official category');
            }
            $selected[$row['id']] = true;
        }
        // A role change may lock an existing assignment. Retaining it is always allowed.
        $removed = array_diff_key($existing, $selected);
        foreach ($removed as $row) {
            if (!$this->tagAssignable($row)) {
                $this->fail(403, 'You cannot remove this official category');
            }
        }
        foreach ($new as $name) {
            $selected[$this->tagCreate($name, $this->actor['admin'] ? 'admin' : 'community')] = true;
        }
        foreach (array_keys($removed) as $id) {
            $this->run('DELETE FROM item_tags WHERE item_id = ? AND tag_id = ?', [$itemId, $id]);
        }
        foreach (array_keys(array_diff_key($selected, $existing)) as $id) {
            $this->run('INSERT INTO item_tags (item_id, tag_id) VALUES (?, ?)', [$itemId, $id]);
        }
    }

    private function tagAliases(int $id): array
    {
        return array_column($this->all('SELECT name_key, name FROM tag_names
            WHERE tag_id = ? AND preferred = 0 ORDER BY name_key', [$id]), 'name', 'name_key');
    }

    private function tagData(array $row, int $count, bool $includeMetadata = false, ?array $aliases = null): array
    {
        $tag = [
            'id' => $row['id'], 'name' => $row['name'], 'kind' => $row['kind'], 'color' => $row['color'],
            'can_assign' => $this->tagAssignable($row), 'count' => $count,
        ];
        if ($this->actor['admin']) {
            $tag['roles'] = json_decode($row['roles'], true, 512, JSON_THROW_ON_ERROR);
            $tag['aliases'] = $aliases ?? array_values($this->tagAliases($row['id']));
            if ($includeMetadata) {
                $tag['creator_name'] = $row['creator_name'];
                $tag['description'] = $row['description'];
            }
        }
        return $tag;
    }

    private function tagsForPage(array $ids): array
    {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $aliases = [];
        if ($this->actor['admin']) {
            $names = $this->all("SELECT tag_id, name FROM tag_names WHERE preferred = 0 AND tag_id IN
                (SELECT tag_id FROM item_tags WHERE item_id IN ($marks)) ORDER BY name_key", $ids);
            foreach ($names as $name) {
                $aliases[$name['tag_id']][] = $name['name'];
            }
        }
        $rows = $this->all("SELECT item_tags.item_id, tags.*, tag_names.name FROM item_tags
            JOIN tags ON tags.id = item_tags.tag_id
            JOIN tag_names ON tag_names.tag_id = tags.id AND tag_names.preferred = 1
            WHERE item_id IN ($marks) ORDER BY tag_names.name_key", $ids);
        $tags = [];
        foreach ($rows as $row) {
            $tags[$row['item_id']][] = $this->tagData($row, 1, false, $aliases[$row['id']] ?? []);
        }
        return $tags;
    }

    private function tagListing(string $query, bool $directory): array
    {
        [$condition, $args] = $this->itemBrowseConditions([], [], 'explore');
        $folded = self::tagFold($query);
        // Count each visible item once even when it appears in several albums.
        $rows = $this->all("SELECT tags.*, preferred.name, (
            SELECT count(*) FROM item_tags t WHERE t.tag_id = tags.id AND EXISTS
                (SELECT 1 FROM active_placements p WHERE p.item_id = t.item_id AND $condition)
        ) AS total FROM tags
        JOIN tag_names preferred ON preferred.tag_id = tags.id AND preferred.preferred = 1
        WHERE ? = '' OR EXISTS (SELECT 1 FROM tag_names WHERE tag_id = tags.id AND instr(name_key, ?))
        ORDER BY preferred.name_key", [...$args, $folded, $folded]);
        $aliases = [];
        if ($this->actor['admin']) {
            foreach (array_chunk(array_column($rows, 'id'), 500) as $ids) {
                $marks = implode(',', array_fill(0, count($ids), '?'));
                foreach ($this->all("SELECT tag_id, name FROM tag_names WHERE preferred = 0
                    AND tag_id IN ($marks) ORDER BY name_key", $ids) as $alias) {
                    $aliases[$alias['tag_id']][] = $alias['name'];
                }
            }
        }
        $tags = [];
        foreach ($rows as $row) {
            if ($row['total'] || ($directory && ($this->actor['admin']
                || ($row['kind'] === 'category' && $this->tagAssignable($row))))) {
                $tags[] = $this->tagData($row, $row['total'], $directory, $aliases[$row['id']] ?? []);
            }
        }
        return $tags;
    }

    private function listTags(array $params): array
    {
        return ['tags' => $this->tagListing($this->text($params, 'q', 200), true)];
    }

    private function tagManaged(mixed $id): array
    {
        if (!is_int($id) || $id < 1) {
            $this->fail(400, 'Invalid tag ID');
        }
        $row = $this->one('SELECT tags.*, tag_names.name FROM tags
            JOIN tag_names ON tag_names.tag_id = tags.id AND tag_names.preferred = 1
            WHERE tags.id = ?', [$id]);
        return $row ?? $this->fail(404, 'Tag not found');
    }

    private function manageTag(array $data): array
    {
        if (!$this->actor['admin']) {
            $this->fail(403, 'Gallery administrator access required');
        }
        $action = $data['action'] ?? null;
        if (!in_array($action, ['create', 'update', 'promote', 'merge', 'delete'], true)) {
            $this->fail(400, 'Invalid tag action');
        }
        if ($action === 'create') {
            $data += ['kind' => 'admin', 'roles' => [], 'aliases' => [], 'description' => '', 'color' => 'default'];
            if (!in_array($data['kind'], ['admin', 'category'], true)) {
                $this->fail(400, 'Invalid tag kind');
            }
            $id = $this->tagCreate(
                $this->tagText($data['name'] ?? null, 'name', 100), $data['kind'],
                $this->tagRoles($data['roles'], $data['kind']), $this->tagNames($data['aliases'], 'aliases'),
                $this->tagText($data['description'], 'description', 500), $this->tagColor($data['color'])
            );
            return ['ok' => true, 'id' => $id];
        }

        $row = $this->tagManaged($data['id'] ?? null);
        $id = $row['id'];
        if ($action === 'merge') {
            $target = $this->tagManaged($data['target_id'] ?? null)['id'];
            if ($id === $target) {
                $this->fail(400, 'Choose a different tag to merge into');
            }
            $this->run('INSERT OR IGNORE INTO item_tags (item_id, tag_id)
                        SELECT item_id, ? FROM item_tags WHERE tag_id = ?', [$target, $id]);
            $this->run('UPDATE tag_names SET tag_id = ?, preferred = 0 WHERE tag_id = ?', [$target, $id]);
        }
        if ($action === 'merge' || $action === 'delete') {
            $this->run('DELETE FROM tags WHERE id = ?', [$id]);
            return ['ok' => true];
        }

        $kind = $row['kind'];
        if ($action === 'promote') {
            if ($kind !== 'community') {
                $this->fail(409, 'Only community tags can be promoted');
            }
            $kind = 'category';
        }
        if (array_key_exists('kind', $data) && $data['kind'] !== $kind) {
            $this->fail(400, 'Invalid tag kind');
        }
        $data += ['roles' => json_decode($row['roles'], true, 512, JSON_THROW_ON_ERROR),
            'description' => $row['description']];
        $roles = $this->tagRoles($data['roles'], $kind);
        $description = $this->tagText($data['description'], 'description', 500);
        $color = array_key_exists('color', $data) ? $this->tagColor($data['color']) : $row['color'];
        if (array_key_exists('name', $data) || array_key_exists('aliases', $data)) {
            $data += ['name' => $row['name']];
            $name = $this->tagText($data['name'], 'name', 100);
            if (array_key_exists('aliases', $data)) {
                $aliases = $this->tagNames($data['aliases'], 'aliases');
            } else {
                $aliases = $this->tagAliases($id);
                unset($aliases[self::tagFold($name)]);
            }
            $this->tagSetNames($id, $name, $aliases);
        }
        $this->run('UPDATE tags SET kind = ?, roles = ?, description = ?, color = ? WHERE id = ?',
            [$kind, json_encode($roles), $description, $color, $id]);
        return ['ok' => true];
    }
}
