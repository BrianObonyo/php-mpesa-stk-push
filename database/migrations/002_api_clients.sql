-- Adds API authentication and makes idempotency keys unique PER CLIENT.
-- Requires 001_idempotency_and_rate_limits.sql to have been applied first.
-- Fresh installs already get this from schema.sql. Run ONCE:
--   mysql -u <user> -p < database/migrations/002_api_clients.sql

USE mpesa_stk_push;

CREATE TABLE IF NOT EXISTS api_clients (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    key_prefix CHAR(8) NOT NULL UNIQUE,
    key_hash CHAR(64) NOT NULL,
    status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    revoked_at TIMESTAMP NULL,
    last_used_at TIMESTAMP NULL
) ENGINE=InnoDB;

ALTER TABLE payments
    ADD COLUMN client_id BIGINT UNSIGNED NULL AFTER public_id,
    ADD INDEX idx_payments_client (client_id);

-- Replace the global UNIQUE(idempotency_key) with a per-client one.
-- Existing rows keep working: they have no client, so their scope is "0:<key>".
ALTER TABLE payments
    DROP INDEX idempotency_key,
    ADD COLUMN idempotency_scope VARCHAR(170) GENERATED ALWAYS AS (
        IF(idempotency_key IS NULL, NULL, CONCAT(IFNULL(client_id, 0), ':', idempotency_key))
    ) STORED,
    ADD UNIQUE INDEX uq_payments_idempotency_scope (idempotency_scope);
