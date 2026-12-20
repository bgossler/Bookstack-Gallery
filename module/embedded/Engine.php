<?php
declare(strict_types=1);

namespace BookStackGallery\Media\Embedded;

use PDO;
use PDOStatement;
use Throwable;

foreach (['Albums', 'AlbumBin', 'Lifecycle', 'Items', 'Tags', 'Media', 'Video', 'Resources', 'Activity'] as $trait) {
    require_once __DIR__ . "/$trait.php";
}

final class GalleryError extends \RuntimeException {}

final class Engine
{
    use Albums, AlbumBin, Lifecycle, Items, Tags, Media, Video, Resources, Activity;

    public const SCHEMA = 4;
    public const DATABASE = 'gallery.sqlite3';
    private const PLACEMENT_SELECT = <<<'SQL'
SELECT i.id, i.digest, i.format, i.width, i.height, i.title, i.description,
                            i.owner_id, i.author, i.created_at, p.album_id, p.visibility_mode,
                            p.visibility, p.status, p.rejection_reason, p.is_primary, p.submitter_id,
                            a.name AS album_name, a.visibility AS album_visibility,
                            m.source_album_id, m.protected, m.requested_at,
                            COALESCE(v.kind, 'image') AS kind, v.format AS video_format,
                            v.has_preview, v.url, v.provider, v.embed_url, v.thumbnail_url,
                            EXISTS (SELECT 1 FROM item_placements prior
                                    WHERE prior.item_id = i.id AND prior.status = 'published') AS has_published
                     FROM item_placements p JOIN active_items i ON i.id = p.item_id
                     JOIN active_albums a ON a.id = p.album_id
                     JOIN media_lifecycle m ON m.item_id = p.item_id
                     LEFT JOIN item_videos v ON v.item_id = i.id
SQL;
    private PDO $db;

    public function __construct(
        private readonly string $root,
        private readonly array $actor,
        private readonly string $secret,
        bool $install = false,
    ) {
        $file = $root . '/' . self::DATABASE;
        $blobs = $root . '/blobs';
        foreach ([$root, $blobs, $file] as $path) {
            if (is_link($path)) {
                $this->fail(503, 'Gallery storage must use private directories and regular files.');
            }
        }
        if ($install && !is_file($file)) {
            foreach ([$root, $blobs] as $dir) {
                if (!is_dir($dir) && !@mkdir($dir, 0700) && !is_dir($dir)) {
                    $this->fail(503, 'BookStack cannot create the gallery storage directory.');
                }
            }
            if ($handle = @fopen($file, 'xb')) {
                fclose($handle);
                chmod($file, 0600);
            }
        }
        if (!is_file($file) || !is_dir($blobs) || (!$install && !filesize($file))) {
            $this->fail(503, 'Catalog or media folder missing. Restore the gallery data before resuming.');
        }
        $this->db = new PDO("sqlite:$file", null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $this->db->exec('PRAGMA foreign_keys=ON');
        $version = $this->version();
        if ($version > self::SCHEMA) {
            $this->fail(503, 'This catalog requires a newer gallery module.');
        }
        if ($version < self::SCHEMA) {
            $this->write(fn () => $this->migrate());
        }
        if ($install && (!$this->one("SELECT id FROM albums WHERE id='unsorted'")
            || $this->db->query('PRAGMA quick_check')->fetchColumn() !== 'ok'
            || $this->one('PRAGMA foreign_key_check'))) {
            $this->fail(503, 'Catalog integrity check failed. Check the gallery backup.');
        }
    }

    private function version(): int
    {
        return (int) $this->db->query('PRAGMA user_version')->fetchColumn();
    }

    // Recheck after taking the write lock.
    private function migrate(): void
    {
        if ($this->version() === 0) {
            $this->installCatalog();
        }
        if ($this->version() === 1) {
            $this->db->exec("CREATE INDEX IF NOT EXISTS gallery_newest ON items(created_at DESC, id DESC);
                CREATE INDEX IF NOT EXISTS gallery_visible ON item_placements(item_id, status, album_id);
                CREATE INDEX IF NOT EXISTS gallery_album_items ON item_placements(album_id, status, item_id);
                DROP INDEX IF EXISTS placements_album_status;
                CREATE INDEX IF NOT EXISTS gallery_recycled ON media_lifecycle(item_id) WHERE recycled_at IS NOT NULL;
                CREATE VIEW IF NOT EXISTS active_placements AS SELECT * FROM item_placements
                    WHERE item_id NOT IN (SELECT item_id FROM media_lifecycle WHERE recycled_at IS NOT NULL AND item_id IS NOT NULL)
                    AND album_id NOT IN (SELECT album_id FROM recycled_albums WHERE album_id IS NOT NULL);
                PRAGMA user_version=2");
        }
        if ($this->version() === 2) {
            $this->installActivity();
            $this->installResources();
            $this->db->exec('PRAGMA user_version=3');
        }
        if ($this->version() === 3) {
            if (!in_array('submitter_id', array_column($this->all('PRAGMA table_info(item_placements)'), 'name'), true)) {
                $this->db->exec('ALTER TABLE item_placements ADD COLUMN submitter_id INTEGER');
            }
            $this->db->exec('PRAGMA user_version=4');
        }
    }

    private function installCatalog(): void
    {
        if ($this->one("SELECT 1 FROM sqlite_master WHERE type='table'")
            && !$this->one("SELECT 1 FROM sqlite_master WHERE type='table' AND name='items'")) {
            $this->fail(503, 'The existing database is not a gallery catalog.');
        }
        $this->db->exec(file_get_contents(__DIR__ . '/schema.sql'));
        if (!$this->one("SELECT 1 FROM gallery_migrations WHERE name='initial_placements'")) {
            $this->db->exec("INSERT OR IGNORE INTO albums (id, name, visibility, contribution)
                    VALUES ('unsorted','Unsorted','member','members');
                INSERT INTO item_placements (item_id, album_id, visibility_mode, visibility, status, rejection_reason, is_primary)
                    SELECT id, 'unsorted', visibility, visibility, status, rejection_reason, 1 FROM items;
                INSERT INTO gallery_migrations(name) VALUES ('initial_placements')");
        }
        if (!$this->one("SELECT 1 FROM gallery_migrations WHERE name='media_lifecycle'")) {
            $this->db->exec("INSERT OR IGNORE INTO media_lifecycle(item_id, source_album_id)
                    SELECT i.id, p.album_id FROM items i LEFT JOIN item_placements p
                    ON p.item_id=i.id AND p.is_primary=1;
                INSERT INTO gallery_migrations(name) VALUES ('media_lifecycle')");
        }
        $columns = array_column($this->all('PRAGMA table_info(tags)'), 'name');
        if (!in_array('description', $columns, true)) {
            $this->db->exec("ALTER TABLE tags ADD COLUMN description TEXT NOT NULL DEFAULT ''");
        }
        if (!in_array('color', $columns, true)) {
            $this->db->exec('ALTER TABLE tags ADD COLUMN color TEXT');
        }
        $this->db->exec('PRAGMA user_version=1');
    }

    private function run(string $sql, array $args = []): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        foreach (array_values($args) as $i => $value) {
            $type = match (true) {
                is_int($value), is_bool($value) => PDO::PARAM_INT,
                $value === null => PDO::PARAM_NULL,
                default => PDO::PARAM_STR,
            };
            $stmt->bindValue($i + 1, $value, $type);
        }
        $stmt->execute();
        return $stmt;
    }

    private function all(string $sql, array $args = []): array
    {
        return $this->run($sql, $args)->fetchAll();
    }

    private function one(string $sql, array $args = []): ?array
    {
        return $this->run($sql, $args)->fetch() ?: null;
    }

    private function write(callable $operation): mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result = $operation();
            $this->db->exec('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function now(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.uP');
    }

    private function fail(int $status, string $message): never
    {
        throw new GalleryError($message, $status);
    }

    private function canRead(array $row): bool
    {
        return match ($row['status']) {
            'published' => true,
            'pending' => $this->actor['publish'] || ($this->actor['member'] && $row['owner_id'] === $this->actor['id']),
            default => $this->actor['member'],
        };
    }

    private function canManage(array $row): bool
    {
        return $this->actor['admin'] || ($this->actor['member'] && ($row['owner_id'] === $this->actor['id']
            || ($this->actor['manager'] && $this->canRead($row))));
    }

    private function blobPath(string $digest, string $suffix): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $digest) || !in_array($suffix, ['original', 'raw', 'thumb.png', 'thumb.webp', 'preview.mp4'], true)) {
            $this->fail(404, 'Media file not found');
        }
        return "$this->root/blobs/$digest.$suffix";
    }

    private function text(array $data, string $key, int $max, bool $required = false): string
    {
        $value = array_key_exists($key, $data) ? $data[$key] : '';
        if (!is_string($value) || str_contains($value, "\0") || !mb_check_encoding($value, 'UTF-8')
            || mb_strlen(trim($value)) > $max || ($required && trim($value) === '')) {
            $this->fail(400, "Invalid $key");
        }
        return trim($value);
    }

    public function housekeeping(): void
    {
        $this->trimActivity();
        $now = $this->now();
        if ($this->one('SELECT 1 FROM recycled_album_roots WHERE expires_at <= ? LIMIT 1', [$now])
            || $this->one('SELECT 1 FROM media_lifecycle WHERE recycled_at IS NOT NULL AND expires_at <= ? LIMIT 1', [$now])) {
            $this->write(function () {
                $this->expireAlbums();
                $this->expireItems();
            });
        }
        if ($this->one('SELECT 1 FROM media_blob_cleanup LIMIT 1')) {
            $this->write(fn () => $this->collectBlobs());
        }
    }

    public function read(string $section, array $params): array
    {
        return match ($section) {
            'items' => $this->listItems($params),
            'search' => $this->exploreEntities($params),
            'albums' => ['albums' => $this->listAlbums()],
            'tags' => $this->listTags($params),
            'recovery' => $this->recovery() + $this->albumRecovery(),
            default => $this->fail(404, 'Unknown gallery section'),
        };
    }

    public function upload(array $data, ?string $tmpPath): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Gallery membership required');
        }
        return $this->guardedUpload($data, $tmpPath, fn () => $this->storeUpload($data, $tmpPath));
    }

    public function change(string $section, ?string $id, ?string $action, array $data): array
    {
        if (!$this->actor['member']) {
            $this->fail(403, 'Gallery membership required');
        }
        return $this->write(function () use ($section, $id, $action, $data) {
            $old = null;
            if ($section === 'albums' && $id && $action === null) {
                $old = $this->one('SELECT visibility, contribution FROM albums WHERE id = ?', [$id]);
            } elseif ($section === 'items' && in_array($action, ['decision', 'visibility'], true)
                && is_string($data['album'] ?? 'unsorted')) {
                $old = $this->one('SELECT visibility, status FROM item_placements WHERE item_id=? AND album_id=?',
                    [$id, $data['album'] ?? 'unsorted']);
            }
            $result = $this->applyChange($section, $id, $action, $data);
            $this->auditChange($section, $id, $action, $data, $result, $old);
            return $result;
        });
    }

    private function applyChange(string $section, ?string $id, ?string $action, array $data): array
    {
        return match ($section) {
            'albums' => $action === 'lifecycle' ? $this->mutateAlbumBin($id, $data)
                : ['album' => $this->mutateAlbum($id, $data)],
            'tags' => $this->manageTag($data),
            'items' => match ($action) {
                'decision', 'visibility' => $this->updateItem($id, $action, $data),
                'tags' => $this->replaceTags($id, $data),
                'place' => $this->place($id, $data),
                'lifecycle' => $this->mutateLifecycle($id, $data),
                default => $this->fail(404, 'Unknown gallery action'),
            },
            default => $this->fail(404, 'Unknown gallery section'),
        };
    }
}
