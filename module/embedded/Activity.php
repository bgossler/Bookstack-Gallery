<?php
declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Activity
{
    private function installActivity(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS gallery_activity (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            created_at TEXT NOT NULL, actor_id INTEGER NOT NULL, actor_name TEXT NOT NULL,
            action TEXT NOT NULL, target TEXT NOT NULL, details TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS activity_expiry ON gallery_activity(created_at);
        CREATE INDEX IF NOT EXISTS activity_actor ON gallery_activity(actor_id, action, created_at)');
    }

    // Never store request bodies, filenames, external URLs, removal reasons or session data.
    private function audit(string $action, string $target, string $details = '', bool $automatic = false): void
    {
        $this->run('INSERT INTO gallery_activity(created_at,actor_id,actor_name,action,target,details)
                    VALUES (?,?,?,?,?,?)', [
            $this->now(), $automatic ? 0 : ($this->actor['id'] ?? 0),
            $automatic ? 'System' : mb_substr($this->actor['name'] ?? '', 0, 180),
            $action, $target, mb_substr($details, 0, 1024),
        ]);
    }

    public function auditConfiguration(string $section, array $before, array $after): void
    {
        if (empty($this->actor['site_admin'])) {
            $this->fail(403, 'Site administrator required.');
        }
        $changes = [];
        foreach ($after as $key => $value) {
            if (($before[$key] ?? null) !== $value) {
                $changes[] = str_replace('_', ' ', $key) . ' ' . json_encode($before[$key] ?? null)
                    . ' → ' . json_encode($value);
            }
        }
        if ($changes) {
            $this->audit('Settings changed', $section, implode(' · ', $changes));
        }
    }

    public function auditDenial(string $area, int $status = 403): void
    {
        $actor = $this->actor['id'] ?? 0;
        if (!$actor) {
            return;
        }
        // Keep repeated failures visible without writing one event per rejected request.
        $since = gmdate('Y-m-d\TH:i:s.000000+00:00', time() - 60);
        $action = $status === 403 ? 'Access denied' : 'Upload blocked';
        if (!$this->one('SELECT 1 FROM gallery_activity WHERE actor_id=? AND action=? AND created_at>=?
                AND target=? LIMIT 1', [$actor, $action, $since, $area])) {
            $this->audit($action, $area, "HTTP $status");
        }
    }

    private function auditCutoff(): string
    {
        $days = max(1, min(365, $this->actor['audit_days'] ?? 90));
        return gmdate('Y-m-d\TH:i:s.000000+00:00', time() - $days * 86400);
    }

    private function trimActivity(): void
    {
        $cutoff = $this->auditCutoff();
        if ($this->one('SELECT 1 FROM gallery_activity WHERE created_at < ? LIMIT 1', [$cutoff])) {
            $this->run('DELETE FROM gallery_activity WHERE id IN
                (SELECT id FROM gallery_activity WHERE created_at < ? ORDER BY created_at LIMIT 500)', [$cutoff]);
        }
    }

    public function activity(int $before = 0): array
    {
        if (empty($this->actor['site_admin'])) {
            $this->fail(403, 'Site administrator required.');
        }
        $this->trimActivity();
        $events = $this->all('SELECT * FROM gallery_activity WHERE id < ? AND created_at >= ? ORDER BY id DESC LIMIT 51',
            [$before > 0 ? $before : PHP_INT_MAX, $this->auditCutoff()]);
        return ['events' => array_slice($events, 0, 50), 'more' => count($events) > 50];
    }

    private function auditChange(string $section, ?string $id, ?string $action, array $data, array $result, ?array $old): void
    {
        $verb = match ($action) {
            'lifecycle' => $data['action'] === 'apply' ? $data['operation'] : $data['action'],
            'decision' => $data['action'],
            default => $section === 'tags' ? $data['action'] : ($action ?? ($id ? 'update' : 'create')),
        };
        if ($verb === 'preview') {
            return;
        }
        $row = $result['item'] ?? $result['album'] ?? [];
        $target = $id ?? $row['id'] ?? $result['id'] ?? $data['id'] ?? '';
        $details = [];
        foreach (['visibility', 'status', 'contribution'] as $field) {
            if (isset($row[$field]) && ($old[$field] ?? null) !== $row[$field]) {
                $details[] = "$field " . (isset($old[$field]) ? $old[$field] . ' → ' : '') . $row[$field];
            }
        }
        if (isset($row['album'])) {
            $details[] = 'Album ' . $row['album'];
        }
        $subject = match (true) {
            $action === 'decision' => 'Public review',
            $section === 'items' && in_array($verb, ['approve', 'deny', 'request'], true) => 'Removal request',
            default => ucfirst(rtrim($section, 's')),
        };
        $this->audit($subject . ' ' . $verb, (string) $target, implode(' · ', $details));
    }
}
