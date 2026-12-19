-- 004_social_phase1.sql
PRAGMA foreign_keys = ON;

-- post edits / history
ALTER TABLE objects ADD COLUMN edited_at TEXT;
CREATE TABLE IF NOT EXISTS object_revisions (
  id TEXT PRIMARY KEY,
  object_id TEXT NOT NULL,
  revision_no INTEGER NOT NULL,
  editor_handle TEXT NOT NULL,
  content_json TEXT NOT NULL,
  visibility TEXT NOT NULL,
  created_at TEXT NOT NULL,
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_object_revisions_object ON object_revisions(object_id, revision_no DESC);

-- quotes (note content.quote_of = object id) and pins
CREATE TABLE IF NOT EXISTS pinned_posts (
  user_id TEXT NOT NULL,
  object_id TEXT NOT NULL,
  position INTEGER NOT NULL DEFAULT 0,
  created_at TEXT NOT NULL,
  PRIMARY KEY(user_id, object_id),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_pinned_posts_user ON pinned_posts(user_id, position DESC, created_at DESC);

-- favorites (private)
CREATE TABLE IF NOT EXISTS favorites (
  user_id TEXT NOT NULL,
  object_id TEXT NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY(user_id, object_id),
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_favorites_user ON favorites(user_id, created_at DESC);

-- bookmarks / collections (private)
CREATE TABLE IF NOT EXISTS bookmark_collections (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL,
  name TEXT NOT NULL,
  created_at TEXT NOT NULL,
  updated_at TEXT NOT NULL,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_bookmark_collections_user ON bookmark_collections(user_id, created_at DESC);
CREATE TABLE IF NOT EXISTS bookmark_items (
  collection_id TEXT NOT NULL,
  object_id TEXT NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY(collection_id, object_id),
  FOREIGN KEY(collection_id) REFERENCES bookmark_collections(id) ON DELETE CASCADE,
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_bookmark_items_collection ON bookmark_items(collection_id, created_at DESC);

-- mentions / hashtags
CREATE TABLE IF NOT EXISTS post_mentions (
  object_id TEXT NOT NULL,
  handle TEXT NOT NULL,
  handle_norm TEXT NOT NULL,
  PRIMARY KEY(object_id, handle_norm),
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_post_mentions_handle ON post_mentions(handle_norm);
CREATE TABLE IF NOT EXISTS post_hashtags (
  object_id TEXT NOT NULL,
  tag TEXT NOT NULL,
  tag_norm TEXT NOT NULL,
  PRIMARY KEY(object_id, tag_norm),
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_post_hashtags_tag ON post_hashtags(tag_norm, object_id);

-- drafts (private)
CREATE TABLE IF NOT EXISTS drafts (
  id TEXT PRIMARY KEY,
  user_id TEXT NOT NULL,
  content_json TEXT NOT NULL,
  visibility TEXT NOT NULL DEFAULT 'public',
  updated_at TEXT NOT NULL,
  created_at TEXT NOT NULL,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_drafts_user ON drafts(user_id, updated_at DESC);

-- polls
CREATE TABLE IF NOT EXISTS polls (
  object_id TEXT PRIMARY KEY,
  options_json TEXT NOT NULL,
  closes_at TEXT,
  results_public INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE
);
CREATE TABLE IF NOT EXISTS poll_votes (
  object_id TEXT NOT NULL,
  user_id TEXT NOT NULL,
  option_index INTEGER NOT NULL,
  created_at TEXT NOT NULL,
  PRIMARY KEY(object_id, user_id),
  FOREIGN KEY(object_id) REFERENCES objects(id) ON DELETE CASCADE,
  FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_poll_votes_object ON poll_votes(object_id);
