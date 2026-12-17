<?php

declare(strict_types=1);

namespace App\Services\Document;

use App\Core\Config;
use RuntimeException;

/**
 * DOCX -> PDF through headless LibreOffice (`soffice`, set LIBREOFFICE_BIN
 * when it is not on PATH). Runs without a shell, in a throwaway working
 * directory and profile, with a hard timeout.
 */
class DocxToPdfConverter
{
    public function __construct(private readonly ?string $binary = null, private readonly int $timeoutSeconds = 120)
    {
    }

    /**
     * Whether the converter can run on this server (for the owner dashboard).
     *
     * @return array{available: bool, detail: string}
     */
    public function status(): array
    {
        $binary = $this->binary ?? (string) Config::get('LIBREOFFICE_BIN', 'soffice');
        if (!function_exists('proc_open')) {
            return ['available' => false, 'detail' => 'PHP proc_open is disabled on this server.'];
        }
        $process = @proc_open([$binary, '--version'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            return ['available' => false, 'detail' => "LibreOffice ({$binary}) was not found. Rebuild the image with libreoffice-writer installed."];
        }
        $deadline = time() + 20;
        $output = '';
        while (true) {
            $output .= (string) stream_get_contents($pipes[1]);
            if (!proc_get_status($process)['running'] || time() >= $deadline) {
                break;
            }
            usleep(100000);
        }
        $running = proc_get_status($process)['running'];
        if ($running) {
            proc_terminate($process, 9);
        }
        $code = proc_close($process);
        $output = trim($output);

        return $output !== '' && !$running && $code === 0
            ? ['available' => true, 'detail' => $output]
            : ['available' => false, 'detail' => "LibreOffice ({$binary}) did not start (exit {$code})."];
    }

    public function convert(string $docxBytes): string
    {
        $binary = $this->binary ?? (string) Config::get('LIBREOFFICE_BIN', 'soffice');
        $work = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'fpdp-convert-' . bin2hex(random_bytes(8));
        if (!mkdir($work, 0700, true) && !is_dir($work)) {
            throw new RuntimeException('Unable to create a conversion working directory.');
        }

        try {
            $input = $work . DIRECTORY_SEPARATOR . 'document.docx';
            $profile = $work . DIRECTORY_SEPARATOR . 'profile';
            file_put_contents($input, $docxBytes);

            $command = [
                $binary, '--headless', '--norestore', '--nolockcheck', '--nodefault', '--nofirststartwizard',
                '-env:UserInstallation=' . self::fileUri($profile),
                '--convert-to', 'pdf:writer_pdf_Export',
                '--outdir', $work,
                $input,
            ];
            // A web-server user often has no writable HOME; LibreOffice needs one.
            $environment = [
                'HOME' => $work,
                'PATH' => (string) (getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'),
                'LANG' => 'C.UTF-8',
                'TMPDIR' => $work,
            ];
            $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $work, $environment);
            if (!is_resource($process)) {
                throw new RuntimeException("Unable to start the DOCX converter ({$binary}). Is LibreOffice installed?");
            }
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            $deadline = time() + $this->timeoutSeconds;
            $stderr = '';
            $exitCode = -1;
            while (true) {
                $stderr .= (string) stream_get_contents($pipes[2]);
                stream_get_contents($pipes[1]);
                $status = proc_get_status($process);
                if (!$status['running']) {
                    $exitCode = (int) $status['exitcode'];
                    break;
                }
                if (time() >= $deadline) {
                    proc_terminate($process, 9);
                    proc_close($process);
                    throw new RuntimeException('DOCX conversion timed out.');
                }
                usleep(100000);
            }
            proc_close($process);

            $output = $work . DIRECTORY_SEPARATOR . 'document.pdf';
            $pdf = is_file($output) ? file_get_contents($output) : false;
            if ($pdf === false || !str_starts_with($pdf, '%PDF')) {
                throw new RuntimeException("DOCX conversion failed (exit {$exitCode}): " . trim(substr($stderr, 0, 300)));
            }

            return $pdf;
        } finally {
            self::removeDirectory($work);
        }
    }

    private static function fileUri(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        return 'file://' . (str_starts_with($path, '/') ? '' : '/') . $path;
    }

    private static function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($directory);
    }
}
