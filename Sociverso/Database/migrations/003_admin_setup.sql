-- Sociverso migration 003: setup/admin/moderation/audit
PRAGMA foreign_keys = ON;

CREATE TABLE IF NOT EXISTS instance_config (
  id INTEGER PRIMARY KEY CHECK (id = 1),
  configured INTEGER NOT NULL DEFAULT 0,
  configured_at TEXT,
  configured_by_user_id TEXT,
  instance_name TEXT,
  instance_description TEXT,
  instance_domain TEXT,
  base_url TEXT,
  default_language TEXT,
  timezone TEXT,
  public_registration INTEGER NOT NULL DEFAULT 1,
  federation_enabled INTEGER NOT NULL DEFAULT 1,
  public_instance INTEGER NOT NULL DEFAULT 1,
  show_public_stats INTEGER NOT NULL DEFAULT 1,
  max_post_chars INTEGER NOT NULL DEFAULT 5000,
  require_login_for_public_timeline INTEGER NOT NULL DEFAULT 0,
  setup_locked_at TEXT,
  updated_at TEXT,
  FOREIGN KEY (configured_by_user_id) REFERENCES users(id) ON DELETE SET NULL
);

INSERT OR IGNORE INTO instance_config(id, configured) VALUES(1, 0);

CREATE TABLE IF NOT EXISTS user_roles (
  user_id TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('owner','admin','moderator')),
  granted_by TEXT,
  granted_at TEXT NOT NULL,
  PRIMARY KEY (user_id, role),
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
  FOREIGN KEY (granted_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_user_roles_role ON user_roles(role);

CREATE TABLE IF NOT EXISTS moderation_reports (
  id TEXT PRIMARY KEY,
  reporter_user_id TEXT,
  target_type TEXT NOT NULL CHECK (target_type IN ('post','user')),
  target_id TEXT NOT NULL,
  target_handle TEXT,
  reason TEXT NOT NULL,
  details TEXT,
  status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','reviewed','resolved','rejected')),
  created_at TEXT NOT NULL,
  reviewed_at TEXT,
  reviewed_by TEXT,
  resolution_note TEXT,
  FOREIGN KEY (reporter_user_id) REFERENCES users(id) ON DELETE SET NULL,
  FOREIGN KEY (reviewed_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_reports_status ON moderation_reports(status, created_at DESC);
CREATE INDEX IF NOT EXISTS idx_reports_target ON moderation_reports(target_type, target_id);

CREATE TABLE IF NOT EXISTS moderation_actions (
  id TEXT PRIMARY KEY,
  report_id TEXT,
  actor_user_id TEXT NOT NULL,
  action_type TEXT NOT NULL,
  target_type TEXT NOT NULL,
  target_id TEXT,
  target_handle TEXT,
  reason TEXT,
  created_at TEXT NOT NULL,
  FOREIGN KEY (report_id) REFERENCES moderation_reports(id) ON DELETE SET NULL,
  FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE CASCADE
);
CREATE INDEX IF NOT EXISTS idx_mod_actions_created ON moderation_actions(created_at DESC);

CREATE TABLE IF NOT EXISTS admin_audit_log (
  id TEXT PRIMARY KEY,
  actor_user_id TEXT,
  actor_handle TEXT,
  action TEXT NOT NULL,
  target_type TEXT,
  target_id TEXT,
  target_handle TEXT,
  details_json TEXT NOT NULL DEFAULT '{}',
  ip TEXT,
  ok INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL,
  FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_audit_created ON admin_audit_log(created_at DESC);
CREATE INDEX IF NOT EXISTS idx_audit_actor ON admin_audit_log(actor_user_id, created_at DESC);
