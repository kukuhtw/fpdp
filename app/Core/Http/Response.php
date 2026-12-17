<?php

declare(strict_types=1);

namespace App\Core\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
        public readonly ?string $filePath = null,
    ) {
    }

    public static function html(string $body, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'text/html; charset=utf-8'], $body);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function json(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self($status, ['Content-Type' => 'application/json'], $body === false ? '{}' : $body);
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function activityJson(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self($status, ['Content-Type' => 'application/activity+json'], $body === false ? '{}' : $body);
    }

    /**
     * WebFinger's JRD document — no {data,meta} envelope, per spec.
     *
     * @param array<string, mixed> $data
     */
    public static function jrdJson(array $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return new self($status, ['Content-Type' => 'application/jrd+json'], $body === false ? '{}' : $body);
    }

    public static function noContent(): self
    {
        return new self(204, [], '');
    }

    public static function redirect(string $url, int $status = 302): self
    {
        return new self($status, ['Location' => $url], '');
    }

    public static function binary(string $content, string $contentType, string $filename): self
    {
        return new self(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . (preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $filename) ?? 'download') . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length' => (string) strlen($content),
        ], $content);
    }

    /**
     * A private file streamed from disk instead of loaded into memory (for
     * large downloads such as database backups). Never cacheable, never
     * sniffed.
     */
    public static function file(string $path, string $contentType, string $filename): self
    {
        $size = (int) filesize($path);

        return new self(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . (preg_replace('/[^\x20-\x7E]|["\\\\]/', '_', $filename) ?? 'download') . '"; filename*=UTF-8\'\'' . rawurlencode($filename),
            'Content-Length' => (string) $size,
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
        ], '', $path);
    }

    /**
     * Publicly embeddable content (e.g. uploaded post media) served inline
     * rather than force-downloaded, with `nosniff` so the browser never
     * reinterprets it as a different content type than the one this
     * server-verified. Cached aggressively since storage keys are random
     * and content at a given key never changes.
     */
    public static function media(string $content, string $contentType): self
    {
        return new self(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline',
            'Content-Length' => (string) strlen($content),
            'Cache-Control' => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ], $content);
    }

    public function send(): void
    {
        http_response_code($this->status);

        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }

        if ($this->filePath !== null) {
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            readfile($this->filePath);

            return;
        }

        echo $this->body;
    }
}
