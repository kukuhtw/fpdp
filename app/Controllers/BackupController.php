<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Http\JsonEnvelope;
use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Services\Auth\AuthService;
use App\Services\Backup\DatabaseBackupService;
use App\Services\Security\RateLimiter;

/**
 * Owner-only management of MySQL backups. Every action needs a valid owner
 * token (so a two-factor login when enabled), and is audited by the service.
 */
final class BackupController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly DatabaseBackupService $backups,
        private readonly ?RateLimiter $rateLimiter = null,
    ) {
    }

    /**
     * GET /api/v1/me/backups
     */
    public function index(Request $request): Response
    {
        $context = $this->auth->authenticate($request->bearerToken());

        return JsonEnvelope::success($this->backups->overview((int) $context['node']['id']));
    }

    /**
     * POST /api/v1/me/backups — takes a backup now (the call waits for it).
     */
    public function create(Request $request): Response
    {
        $context = $this->auth->authenticate($request->bearerToken());
        // A dump is heavy; a stuck client or script must not be able to spam it.
        $this->rateLimiter?->hit('backup_create', (string) $context['user']['id'], 6, 3600);

        return JsonEnvelope::success($this->backups->create($context), 201);
    }

    /**
     * GET /api/v1/me/backups/{backupId}/download — the encrypted file.
     *
     * @param array<string, string> $params
     */
    public function download(Request $request, array $params): Response
    {
        $context = $this->auth->authenticate($request->bearerToken());
        $this->rateLimiter?->hit('backup_download', (string) $context['user']['id'], 20, 3600);
        $file = $this->backups->prepareDownload($context, (string) $params['backupId']);

        return Response::file($file['path'], 'application/octet-stream', $file['filename']);
    }

    /**
     * POST /api/v1/me/backups/{backupId}/verify
     *
     * @param array<string, string> $params
     */
    public function verify(Request $request, array $params): Response
    {
        $context = $this->auth->authenticate($request->bearerToken());
        $this->rateLimiter?->hit('backup_verify', (string) $context['user']['id'], 30, 3600);

        return JsonEnvelope::success($this->backups->verify($context, (string) $params['backupId']));
    }

    /**
     * DELETE /api/v1/me/backups/{backupId}
     *
     * @param array<string, string> $params
     */
    public function delete(Request $request, array $params): Response
    {
        $context = $this->auth->authenticate($request->bearerToken());
        $this->backups->delete($context, (string) $params['backupId']);

        return Response::noContent();
    }
}
