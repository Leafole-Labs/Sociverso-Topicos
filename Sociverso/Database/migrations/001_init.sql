-- Sociverso MVP initial schema
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS users (
    id TEXT PRIMARY KEY,
    username TEXT NOT NULL,
    username_norm TEXT NOT NULL,
    domain TEXT NOT NULL,
    domain_norm TEXT NOT NULL,
    display_name TEXT NOT NULL,
    summary TEXT NOT NULL DEFAULT '',
    avatar_url TEXT,
    password_hash TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(username_norm, domain_norm)
);

CREATE INDEX IF NOT EXISTS idx_users_handle ON users(username_norm, domain_norm);

CREATE TABLE IF NOT EXISTS sessions (
    id TEXT PRIMARY KEY,
    user_id TEXT NOT NULL,
    token_hash TEXT NOT NULL UNIQUE,
    client_name TEXT,
    client_version TEXT,
    created_at TEXT NOT NULL,
    last_used_at TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    revoked_at TEXT,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_sessions_user ON sessions(user_id);
CREATE INDEX IF NOT EXISTS idx_sessions_token_hash ON sessions(token_hash);

CREATE TABLE IF NOT EXISTS objects (
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    actor_id TEXT NOT NULL,
    actor_handle TEXT NOT NULL,
    created_at TEXT NOT NULL,
    updated_at TEXT,
    visibility TEXT NOT NULL,
    to_json TEXT NOT NULL DEFAULT '[]',
    cc_json TEXT NOT NULL DEFAULT '[]',
    content_json TEXT NOT NULL DEFAULT '{}',
    local INTEGER NOT NULL DEFAULT 1,
    deleted_at TEXT,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS idx_objects_actor ON objects(actor_id, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_objects_type ON objects(type, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_objects_visibility ON objects(visibility, created_at DESC);

CREATE TABLE IF NOT EXISTS activities (
    id TEXT PRIMARY KEY,
    type TEXT NOT NULL,
    actor_id TEXT,
    actor_handle TEXT NOT NULL,
    published TEXT NOT NULL,
    to_json TEXT NOT NULL DEFAULT '[]',
    cc_json TEXT NOT NULL DEFAULT '[]',
    object_id TEXT,
    object_type TEXT,
    object_json TEXT NOT NULL,
    target TEXT,
    local INTEGER NOT NULL DEFAULT 1,
    processed_at TEXT,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE SET NULL
);

CREATE INDEX IF NOT EXISTS idx_activities_actor ON activities(actor_handle, published DESC);
CREATE INDEX IF NOT EXISTS idx_activities_object ON activities(object_id);

CREATE TABLE IF NOT EXISTS follows (
    id TEXT PRIMARY KEY,
    actor_handle TEXT NOT NULL,
    target_handle TEXT NOT NULL,
    status TEXT NOT NULL,
    activity_id TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    UNIQUE(actor_handle, target_handle)
);

CREATE INDEX IF NOT EXISTS idx_follows_actor ON follows(actor_handle);
CREATE INDEX IF NOT EXISTS idx_follows_target ON follows(target_handle);

CREATE TABLE IF NOT EXISTS server_keys (
    id TEXT PRIMARY KEY,
    key_id TEXT NOT NULL UNIQUE,
    algorithm TEXT NOT NULL,
    public_key_pem TEXT NOT NULL,
    private_key_pem TEXT NOT NULL,
    status TEXT NOT NULL,
    created_at TEXT NOT NULL,
    revoked_at TEXT
);

CREATE TABLE IF NOT EXISTS remote_actors (
    handle TEXT PRIMARY KEY,
    actor_id TEXT,
    domain TEXT NOT NULL,
    inbox_url TEXT,
    profile_json TEXT,
    public_keys_json TEXT,
    fetched_at TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS federation_inbox_log (
    activity_id TEXT PRIMARY KEY,
    actor_handle TEXT NOT NULL,
    received_at TEXT NOT NULL,
    status TEXT NOT NULL,
    error_code TEXT
);

CREATE TABLE IF NOT EXISTS federation_outbox_queue (
    id TEXT PRIMARY KEY,
    activity_id TEXT NOT NULL,
    target_inbox TEXT NOT NULL,
    payload_json TEXT NOT NULL,
    status TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TEXT NOT NULL,
    last_error TEXT,
    created_at TEXT NOT NULL,
    updated_at TEXT NOT NULL
);

CREATE INDEX IF NOT EXISTS idx_outbox_status ON federation_outbox_queue(status, next_attempt_at);
