#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Lift the "Too many login attempts" block right away instead of waiting for
 * the window to end. Clears the login and 2FA-code counters of every IP
 * address; the limit itself stays on and counts again from zero. Needs shell
 * access to the server.
 *
 * Prints the addresses it cleared: a proxy address (172.x, 10.x) there means
 * all visitors share one counter.
 *
 * Usage:  php scripts/unblock-login.php
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;

Config::load(dirname(__DIR__) . '/.env');

$connection = Database::connection();
$cleared = 0;
$delete = $connection->prepare('DELETE FROM rate_limits WHERE rate_key = :rate_key');
$rows = $connection->query('SELECT rate_key, attempts, window_started_at FROM rate_limits ORDER BY window_started_at')->fetchAll(PDO::FETCH_ASSOC);
foreach ($rows as $row) {
    // "<action>:<ip>:<window>"; the IP itself may contain colons (IPv6).
    if (preg_match('/^(auth_login|auth_login_verify):(.+):\d+$/', (string) $row['rate_key'], $match) !== 1) {
        continue;
    }
    $delete->execute(['rate_key' => $row['rate_key']]);
    $cleared += $delete->rowCount();
    fwrite(STDOUT, sprintf("%s  %-17s  %s  %d attempt(s)\n", $row['window_started_at'], $match[1], $match[2], $row['attempts']));
}

fwrite(STDOUT, $cleared === 0
    ? "No login attempts were being counted; nothing to unblock.\n"
    : "Cleared {$cleared} login counter(s). You can sign in again now.\n");
