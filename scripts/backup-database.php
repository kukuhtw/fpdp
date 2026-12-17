#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * FPDP scheduled MySQL backup. Safe to run often: it only takes a backup
 * when one is actually due (automatic backups on, no completed backup within
 * BACKUP_INTERVAL_HOURS, no scheduled attempt in the last hour), then
 * applies the retention policy. The Dokploy `scheduler` service runs it
 * every cycle.
 *
 * Usage:  php scripts/backup-database.php          (only if due)
 *         php scripts/backup-database.php --force  (now, even if not due)
 *
 * Settings (all optional): BACKUP_AUTO, BACKUP_INTERVAL_HOURS,
 * BACKUP_RETENTION_DAYS, BACKUP_KEEP_MIN, BACKUP_ENCRYPTION_KEY,
 * BACKUP_EXCLUDE_TABLES, BACKUP_DIRECTORY.
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Repositories\AuditEventRepository;
use App\Repositories\DatabaseBackupRepository;
use App\Repositories\NodeRepository;
use App\Services\Backup\DatabaseBackupService;
use App\Services\Security\AuditService;

Config::load(dirname(__DIR__) . '/.env');
$force = in_array('--force', $argv, true);

$connection = Database::connection();
$node = (new NodeRepository($connection))->findFirst();
if ($node === null) {
    fwrite(STDOUT, "[backup] no node configured yet; nothing to back up\n");
    exit(0);
}

$service = DatabaseBackupService::fromConfig(
    new DatabaseBackupRepository($connection),
    new AuditService(new AuditEventRepository($connection)),
);
$context = ['node' => ['id' => (int) $node['id']]];

if (!$force && !$service->isScheduledBackupDue((int) $node['id'])) {
    exit(0);
}

$result = $service->create($context, DatabaseBackupService::SOURCE_SCHEDULED);
if ($result['status'] !== 'COMPLETED') {
    fwrite(STDERR, sprintf("[backup] %s FAILED: %s\n", gmdate('Y-m-d H:i:s'), (string) ($result['error'] ?? 'unknown error')));
    exit(1);
}

fwrite(STDOUT, sprintf("[backup] %s created %s (%d bytes)\n", gmdate('Y-m-d H:i:s'), $result['filename'], (int) $result['size_bytes']));
