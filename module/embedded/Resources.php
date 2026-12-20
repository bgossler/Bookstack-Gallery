<?php
declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

trait Resources
{
    private const MIB = 1048576;
    private const SCAN_ERROR = 'Virus scanning is unavailable. Contact a gallery administrator.';
    private ?int $uploadTicket = null;

    private function installResources(): void
    {
        $this->db->exec('CREATE TABLE IF NOT EXISTS gallery_item_bytes (
                item_id TEXT PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
                bytes INTEGER NOT NULL CHECK(bytes >= 0)
            );
            CREATE TABLE IF NOT EXISTS gallery_uploads (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                owner_id INTEGER NOT NULL,
                started INTEGER NOT NULL,
                bytes INTEGER NOT NULL,
                video INTEGER NOT NULL,
                reserved INTEGER NOT NULL,
                active_until INTEGER NOT NULL
            );
            CREATE INDEX IF NOT EXISTS gallery_upload_owner ON gallery_uploads(owner_id, started);
            CREATE INDEX IF NOT EXISTS gallery_upload_expiry ON gallery_uploads(started);
            CREATE INDEX IF NOT EXISTS gallery_upload_active ON gallery_uploads(active_until) WHERE active_until > 0');

        // Populate existing catalogs once, including recycled items. Multiple placements
        // are free; duplicate uploads each count against their respective owner's quota.
        $rows = $this->run('SELECT i.id, i.digest FROM items i
            LEFT JOIN gallery_item_bytes b ON b.item_id=i.id WHERE b.item_id IS NULL');
        $insert = $this->db->prepare('INSERT INTO gallery_item_bytes(item_id, bytes) VALUES (?, ?)');
        foreach ($rows as $row) {
            $insert->execute([$row['id'], $this->blobBytes($row['digest'])]);
        }
    }

    private function blobBytes(string $digest): int
    {
        $bytes = 0;
        foreach (['original', 'thumb.png', 'thumb.webp', 'preview.mp4', 'raw'] as $suffix) {
            $path = $this->blobPath($digest, $suffix);
            if (is_file($path) && !is_link($path)) {
                $bytes += (int) @filesize($path);
            }
        }
        return $bytes;
    }

    private function diskStatus(int $reserved): array
    {
        $total = (int) @disk_total_space($this->root);
        $free = (int) @disk_free_space($this->root);
        $used = $total > 0 ? 100 * (1 - $free / $total) : 100;
        $remaining = $free - $reserved;
        $stopped = $total <= 0 || $remaining < ($this->actor['reserve_mib'] ?? 5120) * self::MIB
            || ($total - $remaining) * 100 >= $total * ($this->actor['stop_percent'] ?? 90);
        return [
            'total_bytes' => $total, 'free_bytes' => $free, 'used_percent' => round($used, 2),
            'reserved_bytes' => $reserved, 'stopped' => $stopped,
            'warning' => $stopped || ($total - $remaining) * 100 >= $total * ($this->actor['warn_percent'] ?? 80),
        ];
    }

    private function reservations(int $now): array
    {
        return $this->one('SELECT COALESCE(SUM(reserved), 0) AS disk, COALESCE(SUM(video), 0) AS videos,
                COALESCE(SUM(CASE WHEN owner_id=? THEN bytes ELSE 0 END), 0) AS personal
            FROM gallery_uploads WHERE active_until > 0 AND active_until > ?', [$this->actor['id'], $now]);
    }

    /** Disk values describe the filesystem. Per-user and total bytes are logical item sizes. */
    public function usageReport(): array
    {
        if (empty($this->actor['site_admin'])) {
            $this->fail(403, 'Site administrator required.');
        }
        $disk = $this->diskStatus($this->reservations(time())['disk']);
        $users = $this->all('SELECT i.owner_id,
                (SELECT author FROM items WHERE owner_id=i.owner_id ORDER BY created_at DESC, id DESC LIMIT 1) AS author,
                COUNT(*) AS items, COALESCE(SUM(b.bytes), 0) AS bytes,
                COALESCE(SUM(CASE WHEN m.recycled_at IS NOT NULL THEN b.bytes ELSE 0 END), 0) AS recycled_bytes
            FROM items i LEFT JOIN gallery_item_bytes b ON b.item_id=i.id
            LEFT JOIN media_lifecycle m ON m.item_id=i.id
            GROUP BY i.owner_id ORDER BY bytes DESC, i.owner_id');
        $totals = [];
        foreach (['items', 'bytes', 'recycled_bytes'] as $key) {
            $totals[$key] = array_sum(array_column($users, $key));
        }
        return compact('disk', 'users', 'totals');
    }

    private function checkCapacity(array $active, int $bytes, int $disk): void
    {
        if ($this->diskStatus($active['disk'] + $disk)['stopped']) {
            $this->fail(507, self::STORAGE_LOW);
        }
        $limit = ($this->actor['storage_mib_user'] ?? 0) * self::MIB;
        if ($limit > 0 && $bytes > 0) {
            $usage = $this->one('SELECT COALESCE(SUM(b.bytes), 0) AS bytes FROM items i
                JOIN gallery_item_bytes b ON b.item_id=i.id WHERE i.owner_id=?', [$this->actor['id']]);
            if ($usage['bytes'] + $active['personal'] + $bytes > $limit) {
                $this->fail(507, 'Your gallery storage quota is full. Recycled media still counts until it expires.');
            }
        }
    }

    // Called inside the final catalog transaction after writing the blobs. Replace
    // the reservation with the actual size, including generated and retained files.
    private function accountUpload(string $id, array $media): void
    {
        $now = time();
        $updated = $this->run('UPDATE gallery_uploads SET active_until=0 WHERE id=? AND active_until>?',
            [$this->uploadTicket, $now]);
        if (!$updated->rowCount()) {
            $this->fail(503, 'Upload timed out. Please try again.');
        }
        $bytes = $this->blobBytes($media['digest']);
        $this->checkCapacity($this->reservations($now), $bytes, 0);
        $this->run('INSERT INTO gallery_item_bytes(item_id, bytes) VALUES (?, ?)', [$id, $bytes]);
    }

    private function reserveUpload(string $kind, int $bytes): int
    {
        $now = time();
        $owner = $this->actor['id'];
        $this->run('DELETE FROM gallery_uploads WHERE started <= ?', [$now - 86400]);
        $rates = $this->one('SELECT COUNT(*) AS day, COALESCE(SUM(started > ?), 0) AS minute,
                COALESCE(SUM(bytes), 0) AS bytes FROM gallery_uploads WHERE owner_id=?',
            [$now - 60, $owner]);
        if ($rates['minute'] >= ($this->actor['uploads_minute'] ?? 20)) {
            $this->fail(429, 'Upload limit reached. Please wait a minute and try again.');
        }
        if ($rates['day'] >= ($this->actor['uploads_day'] ?? 250)
            || $rates['bytes'] + $bytes > ($this->actor['upload_mib_day'] ?? 1024) * self::MIB) {
            $this->fail(429, 'Your upload limit for the last 24 hours has been reached.');
        }
        $active = $this->reservations($now);
        if ($kind === 'video' && $active['videos'] >= ($this->actor['video_jobs'] ?? 2)) {
            $this->fail(429, 'Video processing is busy. Please try again shortly.');
        }
        $disk = match ($kind) {
            'link' => 0,
            'video' => $bytes + 4 * self::MIB,
            // Allow room for the temporary and stored encoded image, thumbnail and optional archive.
            default => (1 + 2 * ($this->actor['image_max_mib'] ?? 10)) * self::MIB
                + (!empty($this->actor['retain_originals']) ? $bytes : 0),
        };
        $this->checkCapacity($active, $bytes, $disk);
        $this->run('INSERT INTO gallery_uploads(owner_id, started, bytes, video, reserved, active_until)
            VALUES (?, ?, ?, ?, ?, ?)', [$owner, $now, $bytes, $kind === 'video', $disk, $now + 300]);
        return (int) $this->db->lastInsertId();
    }

    private function uploadFile(string $kind, ?string $path): array
    {
        if (!$path || is_link($path) || !is_file($path) || !($path = realpath($path)) || !($bytes = filesize($path))) {
            $this->fail(400, 'Choose a non-empty media file');
        }
        $limit = $kind === 'video' ? min(90, (int) ($this->actor['video_max_mib'] ?? 64))
            : min(30, (int) ($this->actor['image_max_mib'] ?? 10));
        if ($bytes > $limit * self::MIB) {
            $this->fail(413, "The file exceeds the $limit MiB limit.");
        }
        return [$path, $bytes, $limit];
    }

    private function guardedUpload(array $data, ?string $path, callable $store): array
    {
        $kind = $data['kind'] ?? 'image';
        if (!in_array($kind, ['image', 'video', 'link'], true)) {
            $this->fail(400, 'Invalid media kind');
        }
        $bytes = 0;
        if ($kind !== 'link') {
            [$path, $bytes] = $this->uploadFile($kind, $path);
        }

        // Keep the attempt even on failure, but never hold the writer lock during scanning or decoding.
        $this->uploadTicket = $this->write(fn () => $this->reserveUpload($kind, $bytes));
        try {
            if ($bytes && !empty($this->actor['scan_uploads'])) {
                $this->scanUpload($path);
            }
            return $store();
        } catch (\Throwable $error) {
            $this->run('UPDATE gallery_uploads SET active_until=0 WHERE id=?', [$this->uploadTicket]);
            throw $error;
        } finally {
            $this->uploadTicket = null;
        }
    }

    public static function scannerAvailable(): bool
    {
        return self::scannerPath() !== null;
    }

    private static function scannerPath(): ?string
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) {
                return null;
            }
        }
        foreach (['/usr/bin/clamscan', '/usr/local/bin/clamscan'] as $path) {
            if (@is_file($path) && @is_executable($path) && @realpath($path) === $path
                && @fileowner($path) === 0 && (($mode = @fileperms($path)) !== false) && !($mode & 0022)) {
                return $path;
            }
        }
        return null;
    }

    private function scanUpload(string $path): void
    {
        $scanner = self::scannerPath() ?? $this->fail(503, self::SCAN_ERROR);
        $process = @proc_open([$scanner, '--no-summary', '--stdout', '--max-filesize=100M',
            '--max-scansize=200M', '--alert-exceeds-max=yes', '--', $path],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', '/dev/null', 'w']], $pipes, '/', ['LC_ALL' => 'C']);
        if (!is_resource($process)) {
            $this->fail(503, self::SCAN_ERROR);
        }
        try {
            $deadline = hrtime(true) + 30000000000;
            while (($state = proc_get_status($process))['running']) {
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    $this->fail(503, self::SCAN_ERROR);
                }
                usleep(20000);
            }
            $this->requireCleanScan($path, $state['exitcode'], (string) stream_get_contents($pipes[1], 8192));
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
    }

    private function requireCleanScan(string $path, int $status, string $output): void
    {
        if ($status === 1) {
            $this->fail(415, 'The virus scanner rejected this file.');
        }
        // Do not accept skipped scans or unexpected output even on exit status zero.
        if ($status !== 0 || trim($output) !== "$path: OK") {
            $this->fail(503, self::SCAN_ERROR);
        }
    }
}
