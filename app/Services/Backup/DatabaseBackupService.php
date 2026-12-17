<?php

declare(strict_types=1);

namespace App\Services\Backup;

use App\Core\Config;
use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Uuid;
use App\Repositories\DatabaseBackupRepository;
use App\Services\Security\AuditService;
use RuntimeException;
use Throwable;

/**
 * Takes, verifies, lists, prunes and deletes MySQL backups.
 *
 * A backup is `mysqldump` → gzip → AES-256-GCM (see BackupCipher), written to
 * a directory outside the web root with owner-only permissions. Nothing here
 * ever restores: replacing live data is a deliberate operator action done
 * from a shell (documentation/DASHBOARD-BACKUP.id.md), not a web button.
 *
 * Data-protection choices: session/login tokens and rate-limit counters are
 * left out of the dump (they are credentials, useless after a restore and
 * not worth carrying around); the database password reaches mysqldump
 * through a 0600 temp option file, never on the command line; everything an
 * owner does here lands in the audit log.
 */
final class DatabaseBackupService
{
    public const SOURCE_MANUAL = 'MANUAL';
    public const SOURCE_SCHEDULED = 'SCHEDULED';
    private const STALE_AFTER_SECONDS = 3600;
    private const DEFAULT_EXCLUDED_TABLES = ['auth_tokens', 'visitor_tokens', 'rate_limits'];

    /**
     * @param \Closure(): array<int, string>|null $dumpCommand Replaces the mysqldump command (tests).
     */
    public function __construct(
        private readonly DatabaseBackupRepository $backups,
        private readonly ?AuditService $audit,
        private readonly string $directory,
        private readonly string $secret,
        private readonly int $retentionDays = 14,
        private readonly int $keepAtLeast = 3,
        private readonly ?\Closure $dumpCommand = null,
    ) {
    }

    public static function fromConfig(DatabaseBackupRepository $backups, ?AuditService $audit): self
    {
        $secret = (string) Config::get('BACKUP_ENCRYPTION_KEY', '');
        if ($secret === '') {
            $secret = (string) Config::get('APP_KEY', '');
        }

        return new self(
            $backups,
            $audit,
            (string) (Config::get('BACKUP_DIRECTORY', '') ?: dirname(__DIR__, 3) . '/storage/backups'),
            $secret,
            max(1, (int) Config::get('BACKUP_RETENTION_DAYS', '14')),
            max(1, (int) Config::get('BACKUP_KEEP_MIN', '3')),
        );
    }

    /**
     * What the dashboard shows above the list.
     *
     * @return array<string, mixed>
     */
    public function overview(int $nodeId): array
    {
        $this->backups->failStale($nodeId, gmdate('Y-m-d H:i:s', time() - self::STALE_AFTER_SECONDS));
        $totals = $this->backups->completedTotals($nodeId);
        $free = is_dir($this->directory) ? @disk_free_space($this->directory) : false;

        return [
            'backups' => array_map([$this, 'present'], $this->backups->listByNode($nodeId)),
            'summary' => [
                'completed_count' => $totals['count'],
                'total_bytes' => $totals['bytes'],
                'last_completed_at' => self::iso($this->backups->latestCompletedAt($nodeId)),
                'free_disk_bytes' => $free === false ? null : (int) $free,
            ],
            'settings' => [
                'retention_days' => $this->retentionDays,
                'keep_at_least' => $this->keepAtLeast,
                'automatic' => self::automaticEnabled(),
                'interval_hours' => self::intervalHours(),
                'encryption' => 'AES-256-GCM',
                'key_source' => ((string) Config::get('BACKUP_ENCRYPTION_KEY', '')) !== '' ? 'BACKUP_ENCRYPTION_KEY' : 'APP_KEY',
                'excluded_tables' => $this->excludedTables(),
                'dumper_available' => $this->dumpCommand !== null || self::findBinary('mysqldump') !== null,
            ],
        ];
    }

    /**
     * Runs a backup now and waits for it. Returns the finished record.
     *
     * @param array<string, mixed> $context auth context ('user', 'node'), or just ['node' => ['id' => n]] from the scheduler
     * @return array<string, mixed>
     */
    public function create(array $context, string $source = self::SOURCE_MANUAL): array
    {
        $nodeId = (int) ($context['node']['id'] ?? 0);
        $userId = isset($context['user']['id']) ? (int) $context['user']['id'] : null;
        if ($this->secret === '') {
            throw new RuntimeException('Backups cannot be encrypted: neither BACKUP_ENCRYPTION_KEY nor APP_KEY is set.');
        }
        $this->ensureDirectory();

        // One backup at a time, across containers sharing the volume.
        $lock = fopen($this->directory . '/.lock', 'cb');
        if ($lock !== false) {
            $this->handOverToWebUser($this->directory . '/.lock');
        }
        if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
            if (is_resource($lock)) {
                fclose($lock);
            }
            throw new ConflictException('A backup is already running. Wait for it to finish.');
        }

        $publicId = Uuid::v4();
        $filename = sprintf('fpdp-%s-%s.sql.gz.enc', gmdate('Ymd-His'), substr(str_replace('-', '', $publicId), 0, 8));
        $path = $this->directory . '/' . $filename;
        $partial = $path . '.partial';
        $recordId = 0;

        try {
            $this->backups->failStale($nodeId, gmdate('Y-m-d H:i:s', time() - self::STALE_AFTER_SECONDS));
            $recordId = $this->backups->create($nodeId, $publicId, $filename, $source, $userId);
            $this->audit?->record($context, 'backup.started', 'database_backup', $publicId, ['source' => $source]);

            $this->dumpTo($partial);
            if (!@rename($partial, $path)) {
                throw new RuntimeException('Could not finalise the backup file.');
            }
            @chmod($path, 0600);
            $this->handOverToWebUser($path);
            $size = (int) filesize($path);
            $sha = (string) hash_file('sha256', $path);
            $this->backups->markCompleted($recordId, $size, $sha);
            $this->audit?->record($context, 'backup.completed', 'database_backup', $publicId, ['source' => $source, 'size_bytes' => $size]);
        } catch (Throwable $exception) {
            @unlink($partial);
            @unlink($path);
            $reason = $exception instanceof RuntimeException ? $exception->getMessage() : 'Unexpected error while creating the backup.';
            if ($recordId > 0) {
                $this->backups->markFailed($recordId, $reason);
            }
            error_log('[backup] failed: ' . $exception->getMessage());
            $this->audit?->record($context, 'backup.failed', 'database_backup', $publicId, ['source' => $source, 'reason' => $reason]);
            if ($exception instanceof ConflictException) {
                throw $exception;
            }
            // A failure is a normal, recorded outcome the owner can read in the list.
            $failed = $this->backups->findByPublicId($nodeId, $publicId);

            return $failed === null ? throw new RuntimeException($reason) : $this->present($failed);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        $this->prune($context);
        $row = $this->backups->findByPublicId($nodeId, $publicId);

        return $row === null ? throw new RuntimeException('The backup record disappeared.') : $this->present($row);
    }

    /**
     * Checks a stored backup end to end: file hash against the recorded one,
     * then a full decrypt + decompress, which also proves the key still works.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public function verify(array $context, string $publicId): array
    {
        $row = $this->completedRow((int) $context['node']['id'], $publicId);
        $path = $this->pathFor($row);
        $result = ['id' => $row['public_id'], 'file_hash_matches' => false, 'readable' => false, 'sql_bytes' => 0, 'error' => null];

        try {
            $result['file_hash_matches'] = hash_equals((string) $row['sha256'], (string) hash_file('sha256', $path));
            $inflate = inflate_init(ZLIB_ENCODING_GZIP);
            $bytes = 0;
            $head = '';
            BackupCipher::decryptFile($path, $this->secret, static function (string $plain) use ($inflate, &$bytes, &$head): void {
                $sql = inflate_add($inflate, $plain);
                if ($sql === false) {
                    throw new RuntimeException('The backup is not valid gzip data.');
                }
                if (strlen($head) < 400) {
                    $head .= substr($sql, 0, 400);
                }
                $bytes += strlen($sql);
            });
            $result['readable'] = $bytes > 0 && str_contains($head, 'dump');
            $result['sql_bytes'] = $bytes;
        } catch (Throwable $exception) {
            $result['error'] = $exception instanceof RuntimeException ? $exception->getMessage() : 'The backup could not be read.';
        }

        $ok = $result['file_hash_matches'] && $result['readable'];
        $this->audit?->record($context, $ok ? 'backup.verified' : 'backup.verify_failed', 'database_backup', $publicId);

        return $result + ['ok' => $ok];
    }

    /**
     * Path of a completed backup, for streaming to the owner; audited.
     *
     * @param array<string, mixed> $context
     * @return array{path: string, filename: string, size: int}
     */
    public function prepareDownload(array $context, string $publicId): array
    {
        $row = $this->completedRow((int) $context['node']['id'], $publicId);
        $path = $this->pathFor($row);
        $this->audit?->record($context, 'backup.downloaded', 'database_backup', $publicId);

        return ['path' => $path, 'filename' => (string) $row['filename'], 'size' => (int) filesize($path)];
    }

    /**
     * @param array<string, mixed> $context
     */
    public function delete(array $context, string $publicId): void
    {
        $row = $this->backups->findByPublicId((int) $context['node']['id'], $publicId);
        if ($row === null) {
            throw new NotFoundException('Backup not found.');
        }
        if ((string) $row['status'] === 'RUNNING') {
            throw new ConflictException('This backup is still running.');
        }
        $this->removeFiles($row);
        $this->backups->delete((int) $row['id']);
        $this->audit?->record($context, 'backup.deleted', 'database_backup', $publicId);
    }

    /**
     * Applies the retention policy: removes backups older than the
     * retention window, but always keeps the newest few completed ones so a
     * long outage of the scheduler can never delete the last good backup.
     *
     * @param array<string, mixed> $context
     * @return int how many were removed
     */
    public function prune(array $context): int
    {
        $nodeId = (int) $context['node']['id'];
        $cutoff = gmdate('Y-m-d H:i:s', time() - $this->retentionDays * 86400);
        $protected = [];
        foreach ($this->backups->listByNode($nodeId, 500) as $row) {
            if ((string) $row['status'] === 'COMPLETED' && count($protected) < $this->keepAtLeast) {
                $protected[(int) $row['id']] = true;
            }
        }

        $removed = 0;
        foreach ($this->backups->listFinishedBefore($nodeId, $cutoff) as $row) {
            if (isset($protected[(int) $row['id']])) {
                continue;
            }
            $this->removeFiles($row);
            $this->backups->delete((int) $row['id']);
            $removed++;
        }
        if ($removed > 0) {
            $this->audit?->record($context, 'backup.pruned', 'database_backup', null, ['removed' => $removed, 'retention_days' => $this->retentionDays]);
        }

        return $removed;
    }

    /**
     * Whether the scheduler should take a backup now: automatic backups are
     * on, no good backup exists inside the interval, and a failed scheduled
     * attempt is not retried more than hourly.
     */
    public function isScheduledBackupDue(int $nodeId, ?int $now = null): bool
    {
        if (!self::automaticEnabled()) {
            return false;
        }
        $now ??= time();
        $this->backups->failStale($nodeId, gmdate('Y-m-d H:i:s', $now - self::STALE_AFTER_SECONDS));

        $lastGood = $this->backups->latestCompletedAt($nodeId);
        if ($lastGood !== null && strtotime($lastGood . ' UTC') > $now - self::intervalHours() * 3600) {
            return false;
        }
        $lastAttempt = $this->backups->latestAttemptAt($nodeId, self::SOURCE_SCHEDULED);
        if ($lastAttempt !== null && strtotime($lastAttempt . ' UTC') > $now - 3600) {
            return false;
        }

        return !$this->backups->hasRunning($nodeId);
    }

    public static function automaticEnabled(): bool
    {
        return Config::getBool('BACKUP_AUTO', true);
    }

    public static function intervalHours(): int
    {
        return max(1, (int) Config::get('BACKUP_INTERVAL_HOURS', '24'));
    }

    /**
     * @return array<int, string>
     */
    public function excludedTables(): array
    {
        $configured = Config::get('BACKUP_EXCLUDE_TABLES');
        $names = $configured === null ? self::DEFAULT_EXCLUDED_TABLES : array_map('trim', explode(',', $configured));

        return array_values(array_filter($names, static fn (string $name): bool => preg_match('/^[A-Za-z0-9_]{1,64}$/', $name) === 1));
    }

    // ------------------------------------------------------------------

    private function dumpTo(string $partialPath): void
    {
        $cleanup = null;
        if ($this->dumpCommand !== null) {
            $command = ($this->dumpCommand)();
        } else {
            [$command, $cleanup] = $this->mysqldumpCommand();
        }

        $errorFile = tempnam($this->directory, '.err-');
        if ($errorFile === false) {
            throw new RuntimeException('Could not create a temporary file in the backup directory.');
        }
        $writer = null;
        $process = null;

        try {
            $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $errorFile, 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start mysqldump. Is the MySQL client installed?');
            }
            fclose($pipes[0]);

            $writer = BackupCipher::writer($partialPath, $this->secret);
            $gzip = deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]);
            $rawBytes = 0;
            while (!feof($pipes[1])) {
                $data = fread($pipes[1], 65536);
                if ($data === false || $data === '') {
                    continue;
                }
                $rawBytes += strlen($data);
                $writer->write((string) deflate_add($gzip, $data, ZLIB_NO_FLUSH));
            }
            fclose($pipes[1]);
            $writer->write((string) deflate_add($gzip, '', ZLIB_FINISH));

            $exit = proc_close($process);
            $process = null;
            if ($exit !== 0 || $rawBytes === 0) {
                $writer->abort();
                $writer = null;
                throw new RuntimeException('mysqldump failed' . ($exit !== 0 ? " (exit {$exit})" : ' (empty output)') . self::tail($errorFile));
            }
            $writer->finish();
            $writer = null;
        } finally {
            $writer?->abort();
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
            @unlink($errorFile);
            if ($cleanup !== null) {
                $cleanup();
            }
        }
    }

    /**
     * @return array{0: array<int, string>, 1: \Closure}
     */
    private function mysqldumpCommand(): array
    {
        $binary = self::findBinary('mysqldump');
        if ($binary === null) {
            throw new RuntimeException('mysqldump is not installed in this container.');
        }
        $database = (string) Config::get('DB_DATABASE', 'fpdp');
        $user = (string) Config::get('DB_USERNAME', 'root');
        $password = (string) Config::get('DB_PASSWORD', '');
        $host = (string) Config::get('DB_HOST', '127.0.0.1');
        $port = (string) Config::get('DB_PORT', '3306');
        foreach ([$database, $user, $password, $host, $port] as $value) {
            if (preg_match('/[\r\n\0]/', $value) === 1) {
                throw new RuntimeException('A database setting contains an invalid character.');
            }
        }

        // Credentials go in a 0600 option file (tempnam creates it so), not
        // in the argument list where `ps` would show them.
        $optionFile = tempnam($this->directory, '.my-');
        if ($optionFile === false) {
            throw new RuntimeException('Could not create a temporary option file.');
        }
        $quote = static fn (string $v): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
        file_put_contents($optionFile, "[client]\nuser={$quote($user)}\npassword={$quote($password)}\nhost={$quote($host)}\nport={$quote($port)}\n");
        @chmod($optionFile, 0600);

        $command = [
            $binary,
            '--defaults-extra-file=' . $optionFile,
            '--single-transaction',
            '--quick',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
        ];
        if (!Config::getBool('BACKUP_DB_TLS', false)) {
            $command[] = '--skip-ssl';
        }
        foreach ($this->excludedTables() as $table) {
            $command[] = '--ignore-table=' . $database . '.' . $table;
        }
        $command[] = $database;

        return [$command, static function () use ($optionFile): void {
            @unlink($optionFile);
        }];
    }

    private static function findBinary(string $name): ?string
    {
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $dir) {
            foreach ([$name, $name . '.exe'] as $candidate) {
                $path = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $candidate;
                if ($dir !== '' && is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    private static function tail(string $file): string
    {
        $text = trim((string) @file_get_contents($file, false, null, 0, 4000));
        if ($text === '') {
            return '';
        }
        $text = preg_replace('/\s+/', ' ', $text) ?? '';

        return ': ' . mb_substr($text, -300);
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('The backup directory could not be created.');
        }
        if (!is_writable($this->directory)) {
            throw new RuntimeException('The backup directory is not writable.');
        }
        $this->handOverToWebUser($this->directory);
    }

    /**
     * The scheduler container runs PHP as root while the web server runs as
     * www-data. Files root creates (mode 0600) would be unreadable to the
     * dashboard, so when running as root they are handed to the web user.
     */
    private function handOverToWebUser(string $path): void
    {
        if (!function_exists('posix_geteuid') || posix_geteuid() !== 0) {
            return;
        }
        @chown($path, 'www-data');
        @chgrp($path, 'www-data');
    }

    /**
     * @param array<string, mixed> $row
     */
    private function pathFor(array $row): string
    {
        // The name was generated here; anything else is treated as tampering.
        $name = (string) $row['filename'];
        if (preg_match('/^fpdp-\d{8}-\d{6}-[0-9a-f]{8}\.sql\.gz\.enc$/', $name) !== 1) {
            throw new NotFoundException('Backup file not found.');
        }
        $path = $this->directory . '/' . $name;
        if (!is_file($path)) {
            throw new NotFoundException('The backup file is missing from storage.');
        }

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    private function completedRow(int $nodeId, string $publicId): array
    {
        $row = $this->backups->findByPublicId($nodeId, $publicId);
        if ($row === null || (string) $row['status'] !== 'COMPLETED') {
            throw new NotFoundException('Backup not found.');
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function removeFiles(array $row): void
    {
        $name = (string) $row['filename'];
        if (preg_match('/^fpdp-\d{8}-\d{6}-[0-9a-f]{8}\.sql\.gz\.enc$/', $name) === 1) {
            @unlink($this->directory . '/' . $name);
            @unlink($this->directory . '/' . $name . '.partial');
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $failed = (string) $row['status'] === 'FAILED';

        return [
            'id' => $row['public_id'],
            'filename' => $row['filename'],
            'status' => $row['status'],
            'source' => $row['trigger_source'],
            'size_bytes' => $row['size_bytes'] === null ? null : (int) $row['size_bytes'],
            'sha256' => $row['sha256'],
            'error' => $failed ? $row['error_message'] : null,
            'started_at' => self::iso($row['started_at'] ?? null),
            'completed_at' => self::iso($row['completed_at'] ?? null),
        ];
    }

    private static function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $time = strtotime((string) $value . ' UTC');

        return $time === false ? null : gmdate('c', $time);
    }
}
