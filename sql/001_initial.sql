CREATE TABLE IF NOT EXISTS dh_settings (
    name VARCHAR(48) PRIMARY KEY,
    value TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_groups (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(96) NOT NULL,
    monitor_ids TEXT NOT NULL,
    payment_ids TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_services (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    group_id INT UNSIGNED NULL,
    route_ids TEXT NULL,
    factors TEXT NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 1,
    maintenance_until BIGINT NULL,
    interval_min SMALLINT UNSIGNED NOT NULL DEFAULT 5,
    repeat_min SMALLINT UNSIGNED NOT NULL DEFAULT 180,
    state VARCHAR(12) NOT NULL DEFAULT 'new',
    revision BIGINT NOT NULL DEFAULT 1,
    next_at BIGINT NOT NULL,
    last_checked_at BIGINT NULL,
    first_bad_at BIGINT NULL,
    last_notice_at BIGINT NULL,
    last_report MEDIUMTEXT NULL,
    warnings_hash CHAR(64) NULL,
    agent_hash CHAR(64) NULL,
    last_signal_at BIGINT NULL,
    metrics TEXT NULL,
    UNIQUE KEY service_agent (agent_hash),
    KEY services_schedule (enabled,next_at),
    FOREIGN KEY (group_id) REFERENCES dh_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_probes (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_id INT UNSIGNED NOT NULL,
    checked_at BIGINT NOT NULL,
    result VARCHAR(8) NOT NULL,
    latency_ms INT UNSIGNED NULL,
    summary TEXT NOT NULL,
    KEY probe_service_time (service_id,checked_at),
    KEY probe_cleanup (checked_at),
    FOREIGN KEY (service_id) REFERENCES dh_services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_incidents (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    service_id INT UNSIGNED NOT NULL,
    started_at BIGINT NOT NULL,
    confirmed_at BIGINT NOT NULL,
    recovered_at BIGINT NULL,
    reason TEXT NOT NULL,
    KEY incident_open (service_id,recovered_at),
    FOREIGN KEY (service_id) REFERENCES dh_services(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_bills (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(120) NOT NULL,
    service_id INT UNSIGNED NULL,
    group_id INT UNSIGNED NULL,
    route_ids TEXT NULL,
    href VARCHAR(1500) NOT NULL DEFAULT '',
    amount DECIMAL(14,2) NULL,
    currency CHAR(3) NULL,
    due_on DATE NOT NULL,
    period_months SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    anchor_day TINYINT UNSIGNED NOT NULL,
    offsets TEXT NOT NULL,
    notice_hour TINYINT UNSIGNED NOT NULL DEFAULT 10,
    overdue_repeat TINYINT NOT NULL DEFAULT 1,
    notes VARCHAR(1500) NOT NULL DEFAULT '',
    closed TINYINT NOT NULL DEFAULT 0,
    KEY due_bills (closed,due_on),
    FOREIGN KEY (service_id) REFERENCES dh_services(id) ON DELETE SET NULL,
    FOREIGN KEY (group_id) REFERENCES dh_groups(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_payments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bill_id INT UNSIGNED NULL,
    name VARCHAR(120) NOT NULL,
    due_on DATE NOT NULL,
    paid_at BIGINT NOT NULL,
    amount DECIMAL(14,2) NULL,
    currency CHAR(3) NULL,
    UNIQUE KEY payment_once (bill_id,due_on),
    FOREIGN KEY (bill_id) REFERENCES dh_bills(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_bots (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(96) NOT NULL,
    provider VARCHAR(12) NOT NULL,
    secret TEXT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_recipients (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    bot_id INT UNSIGNED NOT NULL,
    name VARCHAR(96) NOT NULL,
    address_type VARCHAR(8) NOT NULL,
    address VARCHAR(30) NOT NULL,
    UNIQUE KEY unique_recipient (bot_id,address_type,address),
    FOREIGN KEY (bot_id) REFERENCES dh_bots(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_devices (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    label VARCHAR(96) NOT NULL,
    platform VARCHAR(12) NOT NULL,
    token_hash CHAR(64) NOT NULL UNIQUE,
    push_platform VARCHAR(8) NULL,
    push_secret MEDIUMTEXT NULL,
    push_identity CHAR(64) NULL UNIQUE,
    created_at BIGINT NOT NULL,
    seen_at BIGINT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_pairings (
    code_hash CHAR(64) PRIMARY KEY,
    expires_at BIGINT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY pairing_expiry (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_key VARCHAR(150) NOT NULL UNIQUE,
    category VARCHAR(12) NOT NULL,
    kind VARCHAR(16) NOT NULL,
    ref_id INT UNSIGNED NULL,
    title VARCHAR(180) NOT NULL,
    message TEXT NOT NULL,
    created_at BIGINT NOT NULL,
    KEY events_cleanup (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_deliveries (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    event_id BIGINT UNSIGNED NOT NULL,
    channel VARCHAR(8) NOT NULL,
    receiver_id INT UNSIGNED NOT NULL,
    state VARCHAR(8) NOT NULL DEFAULT 'pending',
    attempts SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_at BIGINT NOT NULL,
    detail VARCHAR(200) NULL,
    UNIQUE KEY only_once (event_id,channel,receiver_id),
    KEY delivery_ready (state,next_at),
    FOREIGN KEY (event_id) REFERENCES dh_events(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_rate (
    bucket VARCHAR(80) PRIMARY KEY,
    count_used INT UNSIGNED NOT NULL,
    expires_at BIGINT NOT NULL,
    KEY rate_cleanup (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dh_cache (
    cache_key VARCHAR(96) PRIMARY KEY,
    payload MEDIUMTEXT NOT NULL,
    expires_at BIGINT NOT NULL,
    KEY cache_cleanup (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO dh_settings (name,value) VALUES ('schema_version','1');
