CREATE TABLE IF NOT EXISTS password_reset_request_limits (
    bucket CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    expires_at DATETIME NOT NULL,
    requests SMALLINT UNSIGNED NOT NULL,
    PRIMARY KEY (bucket),
    INDEX idx_password_reset_request_expiry (expires_at)
) ENGINE=InnoDB;
