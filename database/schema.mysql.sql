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
