CREATE TABLE IF NOT EXISTS orders (
  id TEXT NOT NULL PRIMARY KEY,
  app_id TEXT NOT NULL,
  merchant_order_no TEXT NOT NULL,
  idempotency_key TEXT NOT NULL,
  request_hash TEXT NOT NULL,
  name TEXT NOT NULL,
  amount_minor INTEGER NOT NULL,
  currency TEXT NOT NULL,
  status TEXT NOT NULL,
  payment_method TEXT NULL,
  provider_trade_no TEXT NULL UNIQUE,
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL,
  paid_at INTEGER NULL,
  UNIQUE (app_id, merchant_order_no),
  UNIQUE (app_id, idempotency_key)
);
CREATE INDEX IF NOT EXISTS ix_pending ON orders (status, created_at);
CREATE INDEX IF NOT EXISTS ix_orders_created_app ON orders (created_at, app_id);
CREATE INDEX IF NOT EXISTS ix_orders_paid_app ON orders (paid_at, app_id);
CREATE TABLE IF NOT EXISTS request_nonces (
  app_id TEXT NOT NULL,
  nonce TEXT NOT NULL,
  expires_at INTEGER NOT NULL,
  PRIMARY KEY (app_id, nonce)
);
CREATE INDEX IF NOT EXISTS ix_nonce_expiry ON request_nonces (expires_at);
CREATE TABLE IF NOT EXISTS outbox (
  event_id TEXT NOT NULL PRIMARY KEY,
  order_id TEXT NOT NULL,
  app_id TEXT NOT NULL,
  event_type TEXT NOT NULL,
  payload TEXT NOT NULL,
  state TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  next_attempt_at INTEGER NOT NULL,
  lease_token TEXT NULL,
  lease_until INTEGER NULL,
  delivered_at INTEGER NULL,
  UNIQUE (order_id, event_type),
  FOREIGN KEY (order_id) REFERENCES orders(id)
);
CREATE INDEX IF NOT EXISTS ix_outbox_due ON outbox (state, next_attempt_at);
CREATE TABLE IF NOT EXISTS audit_log (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  order_id TEXT NOT NULL,
  action TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  FOREIGN KEY (order_id) REFERENCES orders(id)
);
CREATE INDEX IF NOT EXISTS ix_audit_order ON audit_log (order_id, created_at);
CREATE TABLE IF NOT EXISTS admin_users (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  username TEXT NOT NULL UNIQUE,
  password_hash TEXT NOT NULL,
  enabled INTEGER NOT NULL DEFAULT 1,
  created_at INTEGER NOT NULL,
  updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS admin_sessions (
  token_hash TEXT PRIMARY KEY,
  user_id INTEGER NOT NULL REFERENCES admin_users(id),
  csrf TEXT NOT NULL,
  created_at INTEGER NOT NULL,
  last_seen INTEGER NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_admin_session_user ON admin_sessions (user_id);
CREATE INDEX IF NOT EXISTS ix_admin_session_expiry ON admin_sessions (expires_at);
CREATE TABLE IF NOT EXISTS admin_limits (
  rate_key TEXT PRIMARY KEY,
  failures INTEGER NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_admin_limit_expiry ON admin_limits (expires_at);
CREATE TABLE IF NOT EXISTS admin_settings_head (
  id INTEGER PRIMARY KEY,
  revision INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS admin_settings_history (
  revision INTEGER PRIMARY KEY,
  ciphertext TEXT NOT NULL,
  actor_id INTEGER NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS order_settings (
  order_id TEXT PRIMARY KEY REFERENCES orders(id),
  revision INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS epay_orders (
  order_id TEXT PRIMARY KEY REFERENCES orders(id),
  pid TEXT NOT NULL,
  notify_url TEXT NOT NULL,
  return_url TEXT NOT NULL,
  param TEXT NOT NULL
);
CREATE TABLE IF NOT EXISTS payment_qr (
  order_id TEXT PRIMARY KEY REFERENCES orders(id),
  state TEXT NOT NULL,
  reason TEXT NOT NULL,
  payload TEXT NULL,
  created_at INTEGER NOT NULL,
  expires_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS payment_reconcile (
  order_id TEXT PRIMARY KEY REFERENCES orders(id),
  next_check_at INTEGER NOT NULL,
  lease_token TEXT NULL,
  lease_until INTEGER NULL,
  failures INTEGER NOT NULL DEFAULT 0,
  last_result TEXT NOT NULL,
  last_checked_at INTEGER NULL
);
CREATE INDEX IF NOT EXISTS ix_payment_reconcile_due ON payment_reconcile (next_check_at);
CREATE TABLE IF NOT EXISTS alert_settings (
  id INTEGER PRIMARY KEY,
  revision INTEGER NOT NULL,
  settings TEXT NULL,
  last_scan_at INTEGER NULL
);
INSERT OR IGNORE INTO alert_settings (id, revision) VALUES (1, 0);
CREATE TABLE IF NOT EXISTS alert_states (
  alert_key TEXT PRIMARY KEY,
  active INTEGER NOT NULL,
  metric_value INTEGER NOT NULL,
  threshold_value INTEGER NOT NULL,
  clear_samples INTEGER NOT NULL,
  opened_at INTEGER NULL,
  updated_at INTEGER NOT NULL
);
CREATE TABLE IF NOT EXISTS alert_events (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  event_id TEXT NOT NULL UNIQUE,
  alert_key TEXT NOT NULL,
  payload TEXT NOT NULL,
  state TEXT NOT NULL,
  attempts INTEGER NOT NULL DEFAULT 0,
  next_attempt_at INTEGER NOT NULL,
  lease_token TEXT NULL,
  lease_until INTEGER NULL,
  created_at INTEGER NOT NULL,
  delivered_at INTEGER NULL
);
CREATE INDEX IF NOT EXISTS ix_alert_events_due ON alert_events (state, next_attempt_at);
CREATE INDEX IF NOT EXISTS ix_alert_events_key ON alert_events (alert_key, id);
CREATE TABLE IF NOT EXISTS admin_audit (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  actor_id INTEGER NOT NULL,
  action TEXT NOT NULL,
  subject TEXT NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_admin_audit_time ON admin_audit (created_at);
CREATE TABLE IF NOT EXISTS statement_scopes (
  bill_date TEXT NOT NULL,
  provider_pid TEXT NOT NULL,
  active_batch_id INTEGER NULL,
  latest_report_id INTEGER NULL,
  PRIMARY KEY (bill_date, provider_pid)
);
CREATE TABLE IF NOT EXISTS statement_batches (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  bill_date TEXT NOT NULL,
  provider_pid TEXT NOT NULL,
  file_hash TEXT NOT NULL,
  row_count INTEGER NOT NULL,
  amount_minor INTEGER NOT NULL,
  imported_at INTEGER NOT NULL,
  actor_id INTEGER NULL
);
CREATE INDEX IF NOT EXISTS ix_statement_batch_scope ON statement_batches (bill_date, provider_pid, id);
CREATE TABLE IF NOT EXISTS statement_lines (
  batch_id INTEGER NOT NULL REFERENCES statement_batches(id),
  line_no INTEGER NOT NULL,
  order_id TEXT NOT NULL,
  trade_no TEXT NOT NULL,
  amount_minor INTEGER NOT NULL,
  PRIMARY KEY (batch_id, line_no)
);
CREATE TABLE IF NOT EXISTS statement_reports (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  bill_date TEXT NOT NULL,
  provider_pid TEXT NOT NULL,
  batch_id INTEGER NULL,
  fingerprint TEXT NOT NULL,
  status TEXT NOT NULL,
  local_count INTEGER NOT NULL,
  local_amount INTEGER NOT NULL,
  upstream_count INTEGER NOT NULL,
  upstream_amount INTEGER NOT NULL,
  matched_count INTEGER NOT NULL,
  issue_count INTEGER NOT NULL,
  created_at INTEGER NOT NULL
);
CREATE INDEX IF NOT EXISTS ix_statement_report_scope ON statement_reports (bill_date, provider_pid, id);
CREATE TABLE IF NOT EXISTS statement_issues (
  id INTEGER PRIMARY KEY AUTOINCREMENT,
  report_id INTEGER NOT NULL REFERENCES statement_reports(id),
  issue_key TEXT NOT NULL,
  kind TEXT NOT NULL,
  order_id TEXT NULL,
  trade_no TEXT NULL,
  local_amount INTEGER NULL,
  upstream_amount INTEGER NULL,
  review_status TEXT NOT NULL DEFAULT 'open',
  review_note TEXT NULL,
  reviewed_by INTEGER NULL,
  reviewed_at INTEGER NULL,
  UNIQUE (report_id, issue_key)
);
