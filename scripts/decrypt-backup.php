#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Decrypts an FPDP backup (fpdp-*.sql.gz.enc) into a plain gzip file you can
 * restore from. The key is read from BACKUP_ENCRYPTION_KEY, or APP_KEY, in the
 * environment / .env of the node that made the backup.
 *
 * Usage:  php scripts/decrypt-backup.php <backup.sql.gz.enc> <output.sql.gz>
 * Then:   gunzip -c output.sql.gz | mysql -u USER -p DATABASE
 *
 * The output is NOT encrypted and contains personal data: restore it, then
 * delete it (shred it if you can).
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Services\Backup\BackupCipher;

if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/decrypt-backup.php <backup.sql.gz.enc> <output.sql.gz>\n");
    exit(2);
}

[, $input, $output] = $argv;
if (is_file($output)) {
    fwrite(STDERR, "Refusing to overwrite existing file: {$output}\n");
    exit(2);
}

Config::load(dirname(__DIR__) . '/.env');
$secret = (string) Config::get('BACKUP_ENCRYPTION_KEY', '');
if ($secret === '') {
    $secret = (string) Config::get('APP_KEY', '');
}

$handle = @fopen($output, 'xb');
if ($handle === false) {
    fwrite(STDERR, "Cannot create {$output}\n");
    exit(1);
}
@chmod($output, 0600);

try {
    BackupCipher::decryptFile($input, $secret, static function (string $plain) use ($handle): void {
        fwrite($handle, $plain);
    });
    fclose($handle);
} catch (Throwable $exception) {
    fclose($handle);
    @unlink($output);
    fwrite(STDERR, 'Failed: ' . $exception->getMessage() . "\n");
    exit(1);
}

fwrite(STDOUT, "Decrypted to {$output}\n");
