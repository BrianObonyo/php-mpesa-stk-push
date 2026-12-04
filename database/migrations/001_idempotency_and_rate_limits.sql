-- Upgrade for databases created before idempotency keys and rate limiting.
-- Fresh installs already get this from schema.sql. Run ONCE:
--   mysql -u <user> -p mpesa_stk_push < database/migrations/001_idempotency_and_rate_limits.sql

USE mpesa_stk_push;

ALTER TABLE payments
    ADD COLUMN idempotency_key VARCHAR(128) NULL UNIQUE AFTER status,
    ADD COLUMN request_fingerprint CHAR(64) NULL AFTER idempotency_key;

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket CHAR(64) NOT NULL,
    window_start INT UNSIGNED NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start),
    INDEX idx_rate_limits_window (window_start)
) ENGINE=InnoDB;
