CREATE DATABASE IF NOT EXISTS mpesa_stk_push
    CHARACTER SET utf8mb4
    COLLATE utf8mb4_unicode_ci;

USE mpesa_stk_push;

CREATE TABLE IF NOT EXISTS payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    public_id CHAR(36) NOT NULL UNIQUE,
    merchant_request_id VARCHAR(100) NULL,
    checkout_request_id VARCHAR(100) NULL UNIQUE,
    phone_number VARCHAR(20) NOT NULL,
    amount DECIMAL(12, 2) NOT NULL,
    account_reference VARCHAR(100) NULL,
    mpesa_receipt_number VARCHAR(30) NULL UNIQUE,
    transaction_date DATETIME NULL,
    result_code INT NULL,
    result_description VARCHAR(255) NULL,
    status ENUM('pending', 'processing', 'successful', 'failed', 'cancelled', 'expired')
        NOT NULL DEFAULT 'pending',
    idempotency_key VARCHAR(128) NULL UNIQUE,
    request_fingerprint CHAR(64) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_payments_phone (phone_number),
    INDEX idx_payments_status_created (status, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS callback_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_hash CHAR(64) NOT NULL UNIQUE,
    checkout_request_id VARCHAR(100) NULL,
    payload JSON NOT NULL,
    processed_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_callback_checkout (checkout_request_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS rate_limits (
    bucket CHAR(64) NOT NULL,
    window_start INT UNSIGNED NOT NULL,
    hits INT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (bucket, window_start),
    INDEX idx_rate_limits_window (window_start)
) ENGINE=InnoDB;
