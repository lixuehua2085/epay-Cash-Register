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
