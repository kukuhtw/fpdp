<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Core\Config;

/**
 * Starts scripts/build-purchased-pdf.php in the background for a paid order,
 * so the buyer's watermarked PDF is ready before they press Download. Never
 * blocks or fails the caller: if it cannot start, the PDF is simply built on
 * the first download instead.
 */
final class PurchasePdfDispatcher
{
    public static function dispatch(string $orderPublicId): void
    {
        if (PHP_OS_FAMILY === 'Windows' || Config::get('APP_ENV', 'production') === 'testing' || !function_exists('proc_open')) {
            return;
        }
        $script = dirname(__DIR__, 3) . '/scripts/build-purchased-pdf.php';
        if (!is_file($script)) {
            return;
        }

        // The trailing & lets the shell return at once; the child outlives this request.
        $command = sprintf('nohup %s %s %s >> /dev/null 2>&1 &', escapeshellarg(PHP_BINARY), escapeshellarg($script), escapeshellarg($orderPublicId));
        try {
            $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
            if (is_resource($process)) {
                proc_close($process);
            }
        } catch (\Throwable $e) {
            error_log('[purchase-pdf] could not start background build: ' . $e->getMessage());
        }
    }
}
