CREATE TABLE IF NOT EXISTS items (
    id TEXT PRIMARY KEY,
    digest TEXT NOT NULL,
    format TEXT NOT NULL CHECK(format IN ('JPEG', 'PNG', 'WEBP')),
    width INTEGER NOT NULL,
    height INTEGER NOT NULL,
    title TEXT NOT NULL,
    description TEXT NOT NULL,
    owner_id INTEGER NOT NULL,
    author TEXT NOT NULL,
    created_at TEXT NOT NULL,
    visibility TEXT NOT NULL CHECK(visibility IN ('public', 'member')),
    status TEXT NOT NULL CHECK(status IN ('published', 'pending', 'member', 'rejected')),
    rejection_reason TEXT NOT NULL DEFAULT '',
    CHECK((visibility = 'public' AND status IN ('published', 'pending')) OR
          (visibility = 'member' AND status IN ('member', 'rejected')))
);
CREATE INDEX IF NOT EXISTS items_status_created ON items (status, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS items_owner_created ON items (owner_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS items_digest ON items (digest);
CREATE TABLE IF NOT EXISTS item_videos (
    item_id TEXT PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
    kind TEXT NOT NULL CHECK(kind IN ('video', 'link')),
    format TEXT CHECK(format IN ('MP4', 'WEBM')),
    has_preview INTEGER NOT NULL DEFAULT 0 CHECK(has_preview IN (0, 1)),
    url TEXT,
    provider TEXT,
    embed_url TEXT,
    thumbnail_url TEXT
);
CREATE TABLE IF NOT EXISTS albums (
    id TEXT PRIMARY KEY,
    parent_id TEXT REFERENCES albums(id),
    name TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    visibility TEXT NOT NULL CHECK(visibility IN ('public', 'member')),
    contribution TEXT NOT NULL CHECK(contribution IN ('members', 'selected', 'managers', 'inherit')),
    contributor_roles TEXT NOT NULL DEFAULT '[]',
    contributor_users TEXT NOT NULL DEFAULT '[]',
    manager_roles TEXT NOT NULL DEFAULT '[]',
    manager_users TEXT NOT NULL DEFAULT '[]'
);
CREATE TABLE IF NOT EXISTS item_placements (
    item_id TEXT NOT NULL REFERENCES items(id),
    album_id TEXT NOT NULL REFERENCES albums(id),
    visibility_mode TEXT NOT NULL CHECK(visibility_mode IN ('public', 'member', 'inherit')),
    visibility TEXT NOT NULL CHECK(visibility IN ('public', 'member')),
    status TEXT NOT NULL CHECK(status IN ('published', 'pending', 'member', 'rejected')),
    rejection_reason TEXT NOT NULL DEFAULT '',
    reviewer_id INTEGER,
    reviewed_at TEXT,
    is_primary INTEGER NOT NULL DEFAULT 0 CHECK(is_primary IN (0, 1)),
    PRIMARY KEY (item_id, album_id),
    CHECK((visibility = 'public' AND status IN ('published', 'pending')) OR
          (visibility = 'member' AND status IN ('member', 'rejected')))
);
CREATE UNIQUE INDEX IF NOT EXISTS items_primary_placement ON item_placements (item_id) WHERE is_primary = 1;
CREATE INDEX IF NOT EXISTS placements_album_status ON item_placements (album_id, status);
CREATE INDEX IF NOT EXISTS placements_status ON item_placements (status);
CREATE TABLE IF NOT EXISTS gallery_migrations (name TEXT PRIMARY KEY);
CREATE TABLE IF NOT EXISTS album_manager_contribution (
    album_id TEXT PRIMARY KEY REFERENCES albums(id) ON DELETE CASCADE,
    roles TEXT NOT NULL,
    users TEXT NOT NULL
);
CREATE VIEW IF NOT EXISTS album_permissions AS
    SELECT a.*, g.roles AS contribution_manager_roles, g.users AS contribution_manager_users
    FROM albums a LEFT JOIN album_manager_contribution g ON a.id = g.album_id;
CREATE TABLE IF NOT EXISTS media_lifecycle (
    item_id TEXT PRIMARY KEY REFERENCES items(id) ON DELETE CASCADE,
    source_album_id TEXT,
    protected INTEGER NOT NULL DEFAULT 0 CHECK(protected IN (0, 1)),
    recycled_at TEXT,
    expires_at TEXT,
    warns_at TEXT,
    self_recycled INTEGER NOT NULL DEFAULT 0 CHECK(self_recycled IN (0, 1)),
    requested_at TEXT,
    request_reason TEXT NOT NULL DEFAULT ''
);
CREATE INDEX IF NOT EXISTS media_expiry ON media_lifecycle (expires_at) WHERE recycled_at IS NOT NULL;
CREATE TABLE IF NOT EXISTS media_blob_cleanup (digest TEXT PRIMARY KEY);
CREATE VIEW IF NOT EXISTS active_items AS
    SELECT i.* FROM items i LEFT JOIN media_lifecycle m ON m.item_id = i.id WHERE m.recycled_at IS NULL;
CREATE TABLE IF NOT EXISTS recycled_album_roots (
    id TEXT PRIMARY KEY REFERENCES albums(id),
    original_parent_id TEXT,
    inherited INTEGER NOT NULL CHECK(inherited IN (0, 1)),
    deleted_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    warning_at TEXT
);
CREATE INDEX IF NOT EXISTS recycled_albums_expiring ON recycled_album_roots (expires_at);
CREATE TABLE IF NOT EXISTS recycled_albums (
    album_id TEXT PRIMARY KEY REFERENCES albums(id),
    root_id TEXT NOT NULL REFERENCES recycled_album_roots(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS recycled_albums_by_root ON recycled_albums (root_id, album_id);
CREATE VIEW IF NOT EXISTS active_albums AS
    SELECT * FROM album_permissions a
    WHERE NOT EXISTS (SELECT 1 FROM recycled_albums r WHERE r.album_id = a.id);
CREATE TABLE IF NOT EXISTS tags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    kind TEXT NOT NULL CHECK(kind IN ('community', 'admin', 'category')),
    creator_id INTEGER NOT NULL,
    creator_name TEXT NOT NULL,
    roles TEXT NOT NULL DEFAULT '[]',
    description TEXT NOT NULL DEFAULT '',
    color TEXT
);
CREATE TABLE IF NOT EXISTS tag_names (
    name_key TEXT PRIMARY KEY NOT NULL,
    name TEXT NOT NULL,
    tag_id INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
    preferred INTEGER NOT NULL CHECK(preferred IN (0, 1))
);
CREATE UNIQUE INDEX IF NOT EXISTS tag_preferred_name ON tag_names (tag_id) WHERE preferred = 1;
CREATE INDEX IF NOT EXISTS tag_names_by_tag ON tag_names (tag_id, name_key);
CREATE TABLE IF NOT EXISTS item_tags (
    item_id TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    tag_id INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
    PRIMARY KEY (item_id, tag_id)
);
CREATE INDEX IF NOT EXISTS tagged_items_by_tag ON item_tags (tag_id, item_id);
