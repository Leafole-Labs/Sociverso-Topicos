-- Sociverso migration 002: replies support indexes, likes, reposts
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS likes (
    id TEXT PRIMARY KEY,
    actor_handle TEXT NOT NULL,
    object_id TEXT NOT NULL,
    activity_id TEXT,
    created_at TEXT NOT NULL,
    UNIQUE(actor_handle, object_id),
    FOREIGN KEY (object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_likes_object ON likes(object_id);
CREATE INDEX IF NOT EXISTS idx_likes_actor ON likes(actor_handle);

CREATE TABLE IF NOT EXISTS reposts (
    id TEXT PRIMARY KEY,
    actor_handle TEXT NOT NULL,
    object_id TEXT NOT NULL,
    activity_id TEXT,
    created_at TEXT NOT NULL,
    UNIQUE(actor_handle, object_id),
    FOREIGN KEY (object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_reposts_object ON reposts(object_id);
CREATE INDEX IF NOT EXISTS idx_reposts_actor ON reposts(actor_handle);

-- helpful index for replies (json_extract)
CREATE INDEX IF NOT EXISTS idx_objects_reply_to ON objects(json_extract(content_json, '$.in_reply_to'));
