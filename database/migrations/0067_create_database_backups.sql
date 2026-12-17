-- Registry of MySQL backups taken from the owner dashboard (or the scheduler).
-- The backup files themselves live in storage/backups/ (outside the web root),
-- gzip-compressed and encrypted with AES-256-GCM. This table only records
-- metadata: never the file contents, never a key, never a credential.
CREATE TABLE IF NOT EXISTS database_backups (
    id INT AUTO_INCREMENT PRIMARY KEY,
    public_id CHAR(36) NOT NULL,
    node_id INT NOT NULL,
    filename VARCHAR(190) NOT NULL,
    status VARCHAR(16) NOT NULL DEFAULT 'RUNNING' COMMENT 'RUNNING, COMPLETED, FAILED',
    trigger_source VARCHAR(16) NOT NULL DEFAULT 'MANUAL' COMMENT 'MANUAL, SCHEDULED',
    size_bytes BIGINT NULL,
    sha256 CHAR(64) NULL,
    error_message VARCHAR(500) NULL,
    created_by INT NULL,
    started_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at TIMESTAMP NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY unique_database_backups_public_id (public_id),
    UNIQUE KEY unique_database_backups_filename (filename),
    KEY idx_database_backups_node_started (node_id, started_at),
    CONSTRAINT fk_database_backups_node FOREIGN KEY (node_id)
        REFERENCES nodes (id) ON DELETE CASCADE,
    CONSTRAINT fk_database_backups_user FOREIGN KEY (created_by)
        REFERENCES users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
