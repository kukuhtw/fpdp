#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Forgotten password: give the owner a new random password, print it once,
 * and sign every device out. Passwords are stored as hashes, so the old one
 * cannot be shown. Needs shell access to the server, which is the proof of
 * ownership here. Two-factor authentication stays as it is (see
 * disable-2fa.php). Written to the audit trail as user.password_changed
 * (via: cli), without the password.
 *
 * Usage:  php scripts/reset-owner-password.php                            lists the accounts
 *         php scripts/reset-owner-password.php --email=owner@example.com  resets that one
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Repositories\AuditEventRepository;
use App\Repositories\AuthTokenRepository;
use App\Repositories\UserRepository;
use App\Services\Security\AuditService;

Config::load(dirname(__DIR__) . '/.env');

$options = getopt('', ['email:']);
$email = strtolower(trim((string) ($options['email'] ?? '')));
$connection = Database::connection();

if ($email === '') {
    fwrite(STDOUT, "Accounts:\n");
    foreach ($connection->query('SELECT email, role, status FROM users ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        fwrite(STDOUT, "  {$row['email']}  ({$row['role']}, {$row['status']})\n");
    }
    fwrite(STDOUT, "Nothing changed. To reset a password: php scripts/reset-owner-password.php --email=owner@example.com\n");
    exit(0);
}

$users = new UserRepository($connection);
$user = $users->findByEmail($email);
if ($user === null) {
    fwrite(STDERR, "No account with that email. Run without --email to list the accounts.\n");
    exit(1);
}

$password = bin2hex(random_bytes(10));
$users->updatePasswordHash((int) $user['id'], password_hash($password, PASSWORD_DEFAULT));
// No session to keep: '' matches no token hash.
$revoked = (new AuthTokenRepository($connection))->revokeAllExcept((int) $user['id'], '', date('Y-m-d H:i:s'));
(new AuditService(new AuditEventRepository($connection)))->record(
    ['user' => $user, 'node' => ['id' => $user['node_id']]],
    'user.password_changed',
    'user',
    (string) $user['public_id'],
    ['via' => 'cli', 'other_sessions_revoked' => $revoked],
);

fwrite(STDOUT, "New password for {$email}: {$password}\n");
fwrite(STDOUT, "Signed out {$revoked} device(s). Sign in with it, then choose your own password under Settings.\n");
if (($user['totp_enabled_at'] ?? null) !== null) {
    fwrite(STDOUT, "Two-factor authentication is still on: you also need a code from your authenticator app or a recovery code.\n");
}
