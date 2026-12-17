<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Http\Request;
use App\Core\Router;
use App\Repositories\AuditEventRepository;
use App\Repositories\DatabaseBackupRepository;
use App\Services\Backup\BackupCipher;
use App\Services\Backup\DatabaseBackupService;
use App\Services\Security\AuditService;

function bk_assert(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
}

function bk_rmdir(string $dir): void
{
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $file) {
        if (is_file($file)) {
            @unlink($file);
        }
    }
    @rmdir($dir);
}

$work = sys_get_temp_dir() . '/fpdp-backup-test-' . uniqid();
mkdir($work, 0700, true);
$backupDir = $work . '/backups';
$dbPath = $work . '/test.sqlite';
$envPath = $work . '/test.env';
$appKey = bin2hex(random_bytes(32));
file_put_contents($envPath, "APP_ENV=testing\nDB_CONNECTION=sqlite\nDB_DATABASE={$dbPath}\nNODE_DOMAIN=kukuhtw.com\nAUTH_TOKEN_TTL=3600\nAPP_KEY={$appKey}\nBACKUP_DIRECTORY={$backupDir}\nBACKUP_AUTO=true\nBACKUP_INTERVAL_HOURS=24\n");
Config::load($envPath);
Database::reset();
$db = Database::connection();
foreach ([
    'CREATE TABLE nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE, domain TEXT UNIQUE, name TEXT, default_locale TEXT, enabled_locales TEXT, timezone TEXT, status TEXT DEFAULT "ACTIVE", active_gateway TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE, node_id INTEGER, email TEXT UNIQUE, password_hash TEXT, role TEXT DEFAULT "OWNER", status TEXT DEFAULT "ACTIVE", created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE profiles (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE, user_id INTEGER UNIQUE, handle TEXT UNIQUE, display_name TEXT, bio TEXT, avatar_url TEXT, visibility TEXT DEFAULT "PUBLIC", links TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE auth_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE, user_id INTEGER, token_hash TEXT UNIQUE, token_type TEXT DEFAULT "ACCESS", scopes TEXT, user_agent TEXT, ip_hint TEXT, expires_at TIMESTAMP, revoked_at TIMESTAMP, last_used_at TIMESTAMP, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE rate_limits (id INTEGER PRIMARY KEY AUTOINCREMENT, rate_key TEXT UNIQUE, attempts INTEGER DEFAULT 1, window_started_at TIMESTAMP, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE audit_events (id INTEGER PRIMARY KEY AUTOINCREMENT, node_id INTEGER NOT NULL, actor_user_id INTEGER, action TEXT NOT NULL, subject_type TEXT, subject_public_id TEXT, metadata TEXT, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
    'CREATE TABLE database_backups (id INTEGER PRIMARY KEY AUTOINCREMENT, public_id TEXT UNIQUE, node_id INTEGER NOT NULL, filename TEXT UNIQUE, status TEXT DEFAULT "RUNNING", trigger_source TEXT DEFAULT "MANUAL", size_bytes INTEGER, sha256 TEXT, error_message TEXT, created_by INTEGER, started_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, completed_at TIMESTAMP, created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP)',
] as $sql) {
    $db->exec($sql);
}

// ---- 1. The cipher: round trip across chunk boundaries, and tamper detection ----
$secret = str_repeat('k', 40);
$payload = random_bytes(BackupCipher::CHUNK_SIZE * 2 + 12345);
$file = $work . '/cipher.enc';
$writer = BackupCipher::writer($file, $secret);
foreach (str_split($payload, 70000) as $piece) {
    $writer->write($piece);
}
$writer->finish();
$out = '';
BackupCipher::decryptFile($file, $secret, static function (string $p) use (&$out): void {
    $out .= $p;
});
bk_assert($out === $payload, 'a multi-chunk payload decrypts back to the original');
bk_assert(!str_contains((string) file_get_contents($file), substr($payload, 0, 32)), 'plaintext does not appear in the encrypted file');

$fails = static function (callable $fn): bool {
    try {
        $fn();
    } catch (RuntimeException) {
        return true;
    }

    return false;
};
$decrypt = static fn (string $path, string $key) => BackupCipher::decryptFile($path, $key, static function (string $p): void {
});
bk_assert($fails(static fn () => $decrypt($file, str_repeat('x', 40))), 'a wrong key is rejected');

$bytes = (string) file_get_contents($file);
$flipped = $work . '/flipped.enc';
file_put_contents($flipped, substr_replace($bytes, chr(ord($bytes[100]) ^ 1), 100, 1));
bk_assert($fails(static fn () => $decrypt($flipped, $secret)), 'a flipped bit is detected');

$truncated = $work . '/truncated.enc';
file_put_contents($truncated, substr($bytes, 0, strlen($bytes) - 40));
bk_assert($fails(static fn () => $decrypt($truncated, $secret)), 'a truncated file is detected');

// Dropping the whole final chunk (a clean cut at a chunk boundary) must not pass as complete.
$header = 8 + 16;
$firstChunkLength = 5 + (int) unpack('N', substr($bytes, $header + 1, 4))[1] + 16;
$cutClean = $work . '/cutclean.enc';
file_put_contents($cutClean, substr($bytes, 0, $header + $firstChunkLength));
bk_assert($fails(static fn () => $decrypt($cutClean, $secret)), 'a file cut cleanly between chunks is detected');

$appended = $work . '/appended.enc';
file_put_contents($appended, $bytes . 'x');
bk_assert($fails(static fn () => $decrypt($appended, $secret)), 'trailing data is detected');
bk_assert($fails(static fn () => BackupCipher::writer($work . '/short.enc', 'too-short')), 'a short secret is refused');

// ---- 2. The service, with a fake mysqldump that is a real subprocess ----
$fakeDump = static fn (): array => [PHP_BINARY, '-r', 'echo "-- MySQL dump 10.13\nCREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n";'];
$failingDump = static fn (): array => [PHP_BINARY, '-r', 'fwrite(STDERR, "mysqldump: Access denied for user"); exit(2);'];
$emptyDump = static fn (): array => [PHP_BINARY, '-r', 'exit(0);'];

$repo = new DatabaseBackupRepository($db);
$audit = new AuditService(new AuditEventRepository($db));
$make = static fn (?Closure $dump, int $days = 14, int $keep = 3): DatabaseBackupService => new DatabaseBackupService($repo, $audit, $backupDir, $appKey, $days, $keep, $dump);
$context = ['node' => ['id' => 1], 'user' => ['id' => 1]];

$service = $make($fakeDump);
$backup = $service->create($context);
bk_assert($backup['status'] === 'COMPLETED', 'a backup completes: ' . json_encode($backup));
bk_assert($backup['size_bytes'] > 0 && strlen((string) $backup['sha256']) === 64, 'size and hash are recorded');
bk_assert(str_ends_with($backup['filename'], '.sql.gz.enc'), 'the file name is generated, not user-supplied');
$path = $backupDir . '/' . $backup['filename'];
bk_assert(is_file($path) && hash_file('sha256', $path) === $backup['sha256'], 'the stored file matches the recorded hash');
if (DIRECTORY_SEPARATOR === '/') {
    bk_assert((fileperms($path) & 0777) === 0600, 'the backup file is owner-only');
}
bk_assert(glob($backupDir . '/.err-*') === [] && glob($backupDir . '/*.partial') === [], 'no temp or partial files are left behind');
$plain = '';
BackupCipher::decryptFile($path, $appKey, static function (string $p) use (&$plain): void {
    $plain .= $p;
});
bk_assert(str_contains((string) gzdecode($plain), 'INSERT INTO t VALUES (1)'), 'the decrypted file is the gzip-compressed dump');
bk_assert(!str_contains((string) file_get_contents($path), 'INSERT INTO'), 'the dump is not readable in the stored file');

$actions = $db->query('SELECT action FROM audit_events ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
bk_assert(in_array('backup.started', $actions, true) && in_array('backup.completed', $actions, true), 'creating a backup is audited: ' . json_encode($actions));

$verified = $service->verify($context, $backup['id']);
bk_assert($verified['ok'] === true && $verified['file_hash_matches'] && $verified['sql_bytes'] > 0, 'verify passes on a good backup: ' . json_encode($verified));

$download = $service->prepareDownload($context, $backup['id']);
bk_assert($download['path'] === $path && $download['filename'] === $backup['filename'], 'download resolves to the stored file');
bk_assert(in_array('backup.downloaded', $db->query('SELECT action FROM audit_events')->fetchAll(PDO::FETCH_COLUMN), true), 'a download is audited');

// Another node cannot see it.
$other = ['node' => ['id' => 2], 'user' => ['id' => 2]];
$crossNode = false;
try {
    $service->prepareDownload($other, $backup['id']);
} catch (NotFoundException) {
    $crossNode = true;
}
bk_assert($crossNode, "one node cannot download another node's backup");

// Tampering is caught by verify.
$good = (string) file_get_contents($path);
file_put_contents($path, substr_replace($good, chr(ord($good[60]) ^ 1), 60, 1));
$bad = $service->verify($context, $backup['id']);
bk_assert($bad['ok'] === false && $bad['file_hash_matches'] === false, 'verify flags a modified file');
file_put_contents($path, $good);

// A record whose file name was tampered with is never turned into a path.
$db->exec("UPDATE database_backups SET filename = '../../etc/passwd' WHERE public_id = '{$backup['id']}'");
$traversal = false;
try {
    $service->prepareDownload($context, $backup['id']);
} catch (NotFoundException) {
    $traversal = true;
}
bk_assert($traversal, 'a path-traversal file name is rejected');
$db->exec("UPDATE database_backups SET filename = '{$backup['filename']}' WHERE public_id = '{$backup['id']}'");

// ---- 3. Failures are recorded, leave nothing behind, and do not block the next backup ----
$failed = $make($failingDump)->create($context);
bk_assert($failed['status'] === 'FAILED' && str_contains((string) $failed['error'], 'Access denied'), 'a failing dump is recorded as FAILED with the reason: ' . json_encode($failed));
bk_assert(glob($backupDir . '/*.partial') === [] && count(glob($backupDir . '/fpdp-*.enc') ?: []) === 1, 'a failed backup leaves no file');
$empty = $make($emptyDump)->create($context);
bk_assert($empty['status'] === 'FAILED', 'an empty dump is a failure, not a backup');
bk_assert($make($fakeDump)->create($context)['status'] === 'COMPLETED', 'a backup works after failures');

// ---- 4. One backup at a time ----
$lock = fopen($backupDir . '/.lock', 'cb');
flock($lock, LOCK_EX | LOCK_NB);
$conflict = false;
try {
    $service->create($context);
} catch (ConflictException) {
    $conflict = true;
}
flock($lock, LOCK_UN);
fclose($lock);
bk_assert($conflict, 'a second concurrent backup is refused');

// ---- 5. Retention keeps the newest few, even when everything is old ----
$old = gmdate('Y-m-d H:i:s', time() - 40 * 86400);
$db->exec("UPDATE database_backups SET started_at = '{$old}'");
$completedBefore = (int) $db->query("SELECT COUNT(*) FROM database_backups WHERE status = 'COMPLETED'")->fetchColumn();
bk_assert($completedBefore >= 2, 'there are old completed backups to prune');
$removed = $make($fakeDump, 14, 1)->prune($context);
$left = $db->query("SELECT COUNT(*) FROM database_backups WHERE status = 'COMPLETED'")->fetchColumn();
bk_assert((int) $left === 1, "retention keeps the newest completed backup even if it is past the window (left {$left})");
bk_assert($removed >= 1 && (int) $db->query("SELECT COUNT(*) FROM database_backups WHERE status = 'FAILED'")->fetchColumn() === 0, 'old failed rows are cleaned up too');
$keptFile = (string) $db->query("SELECT filename FROM database_backups WHERE status = 'COMPLETED'")->fetchColumn();
bk_assert(is_file($backupDir . '/' . $keptFile) && count(glob($backupDir . '/fpdp-*.enc') ?: []) === 1, 'only the kept backup remains on disk');

// ---- 6. Deleting ----
$service->delete($context, (string) $db->query("SELECT public_id FROM database_backups WHERE status = 'COMPLETED'")->fetchColumn());
bk_assert(glob($backupDir . '/fpdp-*.enc') === [] && (int) $db->query('SELECT COUNT(*) FROM database_backups')->fetchColumn() === 0, 'deleting removes the file and the record');

// ---- 7. When the scheduler should run ----
$svc = $make($fakeDump);
bk_assert($svc->isScheduledBackupDue(1) === true, 'a backup is due when none exists');
$svc->create($context, 'SCHEDULED');
bk_assert($svc->isScheduledBackupDue(1) === false, 'not due right after a backup');
bk_assert($svc->isScheduledBackupDue(1, time() + 25 * 3600) === true, 'due again after the interval');
$db->exec("DELETE FROM database_backups");
$make($failingDump)->create($context, 'SCHEDULED');
bk_assert($svc->isScheduledBackupDue(1) === false, 'a failed scheduled attempt is not retried within the hour');
bk_assert($svc->isScheduledBackupDue(1, time() + 3700) === true, 'but is retried after it');

// ---- 8. The endpoints ----
Database::reset();
$db = Database::connection();
$db->exec('DELETE FROM database_backups');
foreach (glob($backupDir . '/fpdp-*.enc') ?: [] as $leftover) {
    unlink($leftover); // files from section 7, whose rows the test just wiped
}
/** @var Router $router */
$router = require __DIR__ . '/../app/routes.php';
$call = static function (string $method, string $path, ?array $body = null, ?string $token = null) use ($router): array {
    $headers = ['user-agent' => 'Mozilla/5.0 Chrome/129'];
    if ($token !== null) {
        $headers['authorization'] = 'Bearer ' . $token;
    }
    $response = $router->dispatch(new Request($method, $path, [], $body === null ? null : json_encode($body), $headers, '198.51.100.1'));

    return ['status' => $response->status, 'body' => json_decode($response->body, true), 'response' => $response];
};
$registered = $call('POST', '/api/v1/auth/register', ['email' => 'owner@test.local', 'password' => 'correct horse battery', 'handle' => 'owner', 'display_name' => 'Owner']);
bk_assert($registered['status'] === 201, 'registering the owner failed: ' . json_encode($registered['body']));
$token = $registered['body']['data']['token']['access_token'];

foreach ([['GET', '/api/v1/me/backups'], ['POST', '/api/v1/me/backups'], ['GET', '/api/v1/me/backups/x/download'], ['POST', '/api/v1/me/backups/x/verify'], ['DELETE', '/api/v1/me/backups/x']] as [$method, $route]) {
    bk_assert($call($method, $route)['status'] === 401, "{$method} {$route} needs a login");
}
$list = $call('GET', '/api/v1/me/backups', null, $token);
bk_assert($list['status'] === 200 && $list['body']['data']['backups'] === [] && $list['body']['data']['settings']['encryption'] === 'AES-256-GCM', 'the owner gets the (empty) list and settings: ' . json_encode($list['body']));
bk_assert($list['body']['data']['settings']['key_source'] === 'APP_KEY' && in_array('auth_tokens', $list['body']['data']['settings']['excluded_tables'], true), 'settings report the key source and the excluded credential tables');
bk_assert($call('GET', '/api/v1/me/backups/unknown/download', null, $token)['status'] === 404, 'an unknown backup is a 404 on download');
bk_assert($call('POST', '/api/v1/me/backups/unknown/verify', null, $token)['status'] === 404, 'an unknown backup is a 404 on verify');
bk_assert($call('DELETE', '/api/v1/me/backups/unknown', null, $token)['status'] === 404, 'an unknown backup is a 404 on delete');

// Seed a completed backup through the service and exercise download + delete over HTTP.
$ownerNodeId = (int) $db->query('SELECT id FROM nodes ORDER BY id DESC LIMIT 1')->fetchColumn();
$seeded = (new DatabaseBackupService(new DatabaseBackupRepository($db), null, $backupDir, $appKey, 14, 3, $fakeDump))->create(['node' => ['id' => $ownerNodeId]]);
bk_assert($seeded['status'] === 'COMPLETED', 'seeded a backup for the endpoint test');
$dl = $call('GET', "/api/v1/me/backups/{$seeded['id']}/download", null, $token);
$res = $dl['response'];
bk_assert($dl['status'] === 200 && $res->filePath === $backupDir . '/' . $seeded['filename'], 'download streams the stored file from disk');
bk_assert(($res->headers['Cache-Control'] ?? '') === 'no-store' && ($res->headers['Content-Length'] ?? '') === (string) filesize($res->filePath), 'the download is never cached and has its size');
bk_assert(str_contains($res->headers['Content-Disposition'] ?? '', $seeded['filename']), 'the download is named after the backup');
bk_assert($call('POST', "/api/v1/me/backups/{$seeded['id']}/verify", null, $token)['body']['data']['ok'] === true, 'verify works over HTTP');
bk_assert($call('DELETE', "/api/v1/me/backups/{$seeded['id']}", null, $token)['status'] === 204 && glob($backupDir . '/fpdp-*.enc') === [], 'delete works over HTTP');

bk_rmdir($backupDir);
bk_rmdir($work);
fwrite(STDOUT, "DatabaseBackupTest passed\n");
