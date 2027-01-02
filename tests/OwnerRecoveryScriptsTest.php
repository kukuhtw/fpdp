<?php

declare(strict_types=1);

// Runs scripts/unblock-login.php and scripts/reset-owner-password.php as real
// processes. DB_* environment variables override .env, so only the temporary
// database is touched.

$dbPath = sys_get_temp_dir() . '/fpdp-owner-recovery-test-' . uniqid() . '.sqlite';
putenv('APP_ENV=testing');
putenv('DB_CONNECTION=sqlite');
putenv('DB_DATABASE=' . $dbPath);

function ors_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, $message . "\n");
        exit(1);
    }
}

/** @return array{0: int, 1: string} */
function ors_run(string $script, string ...$arguments): array
{
    $command = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/scripts/' . $script);
    foreach ($arguments as $argument) {
        $command .= ' ' . escapeshellarg($argument);
    }
    exec($command . ' 2>&1', $lines, $code);

    return [$code, implode("\n", $lines)];
}

$db = new PDO('sqlite:' . $dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE rate_limits (rate_key TEXT UNIQUE, attempts INTEGER, window_started_at TEXT)');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, public_id TEXT, node_id INTEGER, email TEXT, password_hash TEXT, role TEXT, status TEXT, totp_enabled_at TEXT)');
$db->exec('CREATE TABLE auth_tokens (user_id INTEGER, token_hash TEXT, expires_at TEXT, revoked_at TEXT)');
$db->exec('CREATE TABLE audit_events (id INTEGER PRIMARY KEY, node_id INTEGER, actor_user_id INTEGER, action TEXT, subject_type TEXT, subject_public_id TEXT, metadata TEXT, created_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$db->exec("INSERT INTO rate_limits VALUES ('auth_login:203.0.113.5:9', 6, '2026-01-01 00:00:00'), ('auth_login_verify:2001:db8::1:9', 11, '2026-01-01 00:00:00'), ('auth_register:203.0.113.5:9', 2, '2026-01-01 00:00:00')");
$oldHash = password_hash('old password here', PASSWORD_DEFAULT);
$insert = $db->prepare("INSERT INTO users VALUES (?, ?, 1, ?, ?, 'OWNER', 'ACTIVE', NULL)");
$insert->execute([1, 'user-1', 'owner@example.com', $oldHash]);
$insert->execute([2, 'user-2', 'other@example.com', $oldHash]);
$db->exec("INSERT INTO auth_tokens VALUES (1, 'a', '2999-01-01 00:00:00', NULL), (2, 'b', '2999-01-01 00:00:00', NULL)");

$hashOf = static fn (int $id): string => (string) $db->query("SELECT password_hash FROM users WHERE id = {$id}")->fetchColumn();

// Unblock: only the login counters go, and the addresses are reported.
[$code, $output] = ors_run('unblock-login.php');
ors_assert($code === 0 && str_contains($output, '203.0.113.5') && str_contains($output, '2001:db8::1') && str_contains($output, 'Cleared 2'), "unblock-login: {$output}");
ors_assert($db->query('SELECT rate_key FROM rate_limits')->fetchAll(PDO::FETCH_COLUMN) === ['auth_register:203.0.113.5:9'], 'unblock-login must leave the other counters alone');
[$code, $output] = ors_run('unblock-login.php');
ors_assert($code === 0 && str_contains($output, 'nothing to unblock'), "unblock-login twice: {$output}");

// Without --email, or with an unknown one, nothing changes.
[$code, $output] = ors_run('reset-owner-password.php');
ors_assert($code === 0 && str_contains($output, 'owner@example.com') && $hashOf(1) === $oldHash, "listing accounts: {$output}");
[$code] = ors_run('reset-owner-password.php', '--email=nobody@example.com');
ors_assert($code === 1 && $hashOf(1) === $oldHash, 'an unknown email must fail without changes');

// Reset: the printed password works, only that account is affected, and the audit trail never holds the password.
[$code, $output] = ors_run('reset-owner-password.php', '--email=Owner@Example.com');
ors_assert($code === 0 && preg_match('/^New password for owner@example\.com: (\S{12,})$/m', $output, $match) === 1, "reset: {$output}");
ors_assert(password_verify($match[1], $hashOf(1)) && $hashOf(2) === $oldHash, 'the printed password must work, for that account only');
ors_assert($db->query('SELECT user_id FROM auth_tokens WHERE revoked_at IS NOT NULL')->fetchAll(PDO::FETCH_COLUMN) == [1], 'only that account must be signed out');
$audit = $db->query('SELECT action, metadata FROM audit_events')->fetchAll(PDO::FETCH_ASSOC);
ors_assert(count($audit) === 1 && $audit[0]['action'] === 'user.password_changed' && !str_contains((string) $audit[0]['metadata'], $match[1]), 'audit: ' . json_encode($audit));

$insert = null;
$db = null;
@unlink($dbPath);

fwrite(STDOUT, "Owner recovery scripts test passed\n");
