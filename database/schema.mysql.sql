CREATE TABLE IF NOT EXISTS orders (
  id CHAR(32) NOT NULL PRIMARY KEY,
  app_id VARCHAR(64) NOT NULL,
  merchant_order_no VARCHAR(128) NOT NULL,
  idempotency_key VARCHAR(128) NOT NULL,
  request_hash CHAR(64) NOT NULL,
  name VARCHAR(180) NOT NULL,
  amount_minor BIGINT NOT NULL,
  currency CHAR(3) NOT NULL,
  status VARCHAR(16) NOT NULL,
  payment_method VARCHAR(32) NULL,
  provider_trade_no VARCHAR(128) NULL,
  created_at BIGINT NOT NULL,
  expires_at BIGINT NOT NULL,
  paid_at BIGINT NULL,
  UNIQUE KEY uq_app_order (app_id, merchant_order_no),
  UNIQUE KEY uq_app_idempotency (app_id, idempotency_key),
  UNIQUE KEY uq_provider_trade (provider_trade_no),
  KEY ix_pending (status, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS request_nonces (
  app_id VARCHAR(64) NOT NULL,
  nonce VARCHAR(96) NOT NULL,
  expires_at BIGINT NOT NULL,
  PRIMARY KEY (app_id, nonce),
  KEY ix_nonce_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS outbox (
  event_id CHAR(32) NOT NULL PRIMARY KEY,
  order_id CHAR(32) NOT NULL,
  app_id VARCHAR(64) NOT NULL,
  event_type VARCHAR(32) NOT NULL,
  payload TEXT NOT NULL,
  state VARCHAR(16) NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at BIGINT NOT NULL,
  lease_token CHAR(32) NULL,
  lease_until BIGINT NULL,
  delivered_at BIGINT NULL,
  UNIQUE KEY uq_order_event (order_id, event_type),
  KEY ix_outbox_due (state, next_attempt_at),
  CONSTRAINT fk_outbox_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS audit_log (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  order_id CHAR(32) NOT NULL,
  action VARCHAR(32) NOT NULL,
  created_at BIGINT NOT NULL,
  KEY ix_audit_order (order_id, created_at),
  CONSTRAINT fk_audit_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_users (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  username VARCHAR(64) NOT NULL UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  enabled TINYINT NOT NULL DEFAULT 1,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_sessions (
  token_hash CHAR(64) NOT NULL PRIMARY KEY,
  user_id BIGINT NOT NULL,
  csrf CHAR(64) NOT NULL,
  created_at BIGINT NOT NULL,
  last_seen BIGINT NOT NULL,
  expires_at BIGINT NOT NULL,
  KEY ix_admin_session_user (user_id),
  KEY ix_admin_session_expiry (expires_at),
  CONSTRAINT fk_admin_session_user FOREIGN KEY (user_id) REFERENCES admin_users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_limits (
  rate_key CHAR(64) NOT NULL PRIMARY KEY,
  failures INT NOT NULL,
  expires_at BIGINT NOT NULL,
  KEY ix_admin_limit_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_settings_head (
  id INT NOT NULL PRIMARY KEY,
  revision BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_settings_history (
  revision BIGINT NOT NULL PRIMARY KEY,
  ciphertext MEDIUMTEXT NOT NULL,
  actor_id BIGINT NOT NULL,
  created_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS order_settings (
  order_id CHAR(32) NOT NULL PRIMARY KEY,
  revision BIGINT NOT NULL,
  CONSTRAINT fk_order_settings_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS epay_orders (
  order_id CHAR(32) NOT NULL PRIMARY KEY,
  pid VARCHAR(16) NOT NULL,
  notify_url VARCHAR(2048) NOT NULL,
  return_url VARCHAR(2048) NOT NULL,
  param VARCHAR(256) NOT NULL,
  CONSTRAINT fk_epay_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS payment_qr (
  order_id CHAR(32) NOT NULL PRIMARY KEY,
  state VARCHAR(16) NOT NULL,
  reason VARCHAR(32) NOT NULL,
  payload TEXT NULL,
  created_at BIGINT NOT NULL,
  expires_at BIGINT NOT NULL,
  CONSTRAINT fk_payment_qr_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS payment_reconcile (
  order_id CHAR(32) NOT NULL PRIMARY KEY,
  next_check_at BIGINT NOT NULL,
  lease_token CHAR(32) NULL,
  lease_until BIGINT NULL,
  failures INT NOT NULL DEFAULT 0,
  last_result VARCHAR(16) NOT NULL,
  last_checked_at BIGINT NULL,
  KEY ix_payment_reconcile_due (next_check_at),
  CONSTRAINT fk_payment_reconcile_order FOREIGN KEY (order_id) REFERENCES orders(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS alert_settings (
  id INT NOT NULL PRIMARY KEY,
  revision BIGINT NOT NULL,
  settings TEXT NULL,
  last_scan_at BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
INSERT IGNORE INTO alert_settings (id, revision) VALUES (1, 0);
CREATE TABLE IF NOT EXISTS alert_states (
  alert_key VARCHAR(32) NOT NULL PRIMARY KEY,
  active TINYINT NOT NULL,
  metric_value BIGINT NOT NULL,
  threshold_value BIGINT NOT NULL,
  clear_samples INT NOT NULL,
  opened_at BIGINT NULL,
  updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS alert_events (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  event_id CHAR(32) NOT NULL UNIQUE,
  alert_key VARCHAR(32) NOT NULL,
  payload TEXT NOT NULL,
  state VARCHAR(16) NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  next_attempt_at BIGINT NOT NULL,
  lease_token CHAR(32) NULL,
  lease_until BIGINT NULL,
  created_at BIGINT NOT NULL,
  delivered_at BIGINT NULL,
  KEY ix_alert_events_due (state, next_attempt_at),
  KEY ix_alert_events_key (alert_key, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS admin_audit (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  actor_id BIGINT NOT NULL,
  action VARCHAR(48) NOT NULL,
  subject VARCHAR(128) NOT NULL,
  created_at BIGINT NOT NULL,
  KEY ix_admin_audit_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS statement_scopes (
  bill_date CHAR(10) NOT NULL,
  provider_pid VARCHAR(32) NOT NULL,
  active_batch_id BIGINT NULL,
  latest_report_id BIGINT NULL,
  PRIMARY KEY (bill_date, provider_pid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS statement_batches (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bill_date CHAR(10) NOT NULL,
  provider_pid VARCHAR(32) NOT NULL,
  file_hash CHAR(64) NOT NULL,
  row_count INT NOT NULL,
  amount_minor BIGINT NOT NULL,
  imported_at BIGINT NOT NULL,
  actor_id BIGINT NULL,
  KEY ix_statement_batch_scope (bill_date, provider_pid, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS statement_lines (
  batch_id BIGINT NOT NULL,
  line_no INT NOT NULL,
  order_id CHAR(32) NOT NULL,
  trade_no VARCHAR(128) NOT NULL,
  amount_minor BIGINT NOT NULL,
  PRIMARY KEY (batch_id, line_no),
  CONSTRAINT fk_statement_line_batch FOREIGN KEY (batch_id) REFERENCES statement_batches(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS statement_reports (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  bill_date CHAR(10) NOT NULL,
  provider_pid VARCHAR(32) NOT NULL,
  batch_id BIGINT NULL,
  fingerprint CHAR(64) NOT NULL,
  status VARCHAR(16) NOT NULL,
  local_count INT NOT NULL,
  local_amount BIGINT NOT NULL,
  upstream_count INT NOT NULL,
  upstream_amount BIGINT NOT NULL,
  matched_count INT NOT NULL,
  issue_count INT NOT NULL,
  created_at BIGINT NOT NULL,
  KEY ix_statement_report_scope (bill_date, provider_pid, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
CREATE TABLE IF NOT EXISTS statement_issues (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  report_id BIGINT NOT NULL,
  issue_key CHAR(64) NOT NULL,
  kind VARCHAR(32) NOT NULL,
  order_id VARCHAR(32) NULL,
  trade_no VARCHAR(128) NULL,
  local_amount BIGINT NULL,
  upstream_amount BIGINT NULL,
  review_status VARCHAR(16) NOT NULL DEFAULT 'open',
  review_note VARCHAR(500) NULL,
  reviewed_by BIGINT NULL,
  reviewed_at BIGINT NULL,
  UNIQUE KEY uq_statement_issue (report_id, issue_key),
  CONSTRAINT fk_statement_issue_report FOREIGN KEY (report_id) REFERENCES statement_reports(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
