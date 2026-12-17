<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Core\Config;
use App\Core\Uuid;
use App\Services\Document\DocxFooterStamper;
use App\Services\Document\DocxToPdfConverter;
use PDO;
use RuntimeException;

/**
 * The buyer's own copy of a book whose source is a DOCX: the DOCX gets a
 * footer line ("Buku ini dibeli oleh <email>"), is converted to PDF, and the
 * result is cached per (product, buyer) under a private directory. The DOCX
 * itself is never handed out. A replaced source DOCX invalidates the cache.
 */
final class PurchasedDocumentService
{
    public function __construct(
        private readonly PDO $connection,
        private readonly ProductDigitalAssetService $assets,
        private readonly DocxFooterStamper $stamper,
        private readonly DocxToPdfConverter $converter,
        private readonly string $storageDirectory,
    ) {
    }

    /**
     * Caller must already have verified the purchase.
     *
     * @return array{content: string, content_type: string, filename: string}
     */
    public function pdfFor(int $productId, int $visitorId, string $buyerEmail, string $title): array
    {
        // A long book can take a while to convert; do not let PHP's time limit cut it off.
        @set_time_limit(300);
        $source = $this->assets->sourceDocx($productId);
        $existing = $this->find($productId, $visitorId);

        if ($existing !== null && $existing['source_storage_key'] === $source['storage_key'] && strtolower((string) $existing['buyer_email']) === strtolower($buyerEmail)) {
            $cached = @file_get_contents($this->path((string) $existing['storage_key']));
            if ($cached !== false) {
                return $this->result($cached, $title);
            }
        }

        $text = str_replace('{email}', $buyerEmail, (string) Config::get('PURCHASE_WATERMARK_TEXT', 'Buku ini dibeli oleh {email}'));
        try {
            $pdf = $this->converter->convert($this->stamper->stamp($source['content'], $text));
        } catch (\Throwable $e) {
            // The detail goes to the server log; the buyer gets a plain message.
            error_log('[purchased-document] PDF build failed for product ' . $productId . ': ' . $e->getMessage());
            $raw = $e->getMessage();
            $reason = match (true) {
                str_contains($raw, 'Unable to start'), str_contains($raw, '(exit 127)') => 'LibreOffice belum terpasang di server',
                str_contains($raw, 'timed out') => 'waktu konversi habis',
                str_contains($raw, 'zip extension') => 'ekstensi zip PHP belum aktif di server',
                default => 'proses konversi gagal',
            };
            throw new \App\Core\Exceptions\ServiceUnavailableException(
                "PDF berwatermark belum bisa dibuat ({$reason}). Pembayaran Anda aman; hubungi penjual atau coba lagi nanti.",
            );
        }

        if (!is_dir($this->storageDirectory) && !mkdir($this->storageDirectory, 0770, true) && !is_dir($this->storageDirectory)) {
            throw new RuntimeException("Unable to create purchased-document storage directory: {$this->storageDirectory}");
        }
        $storageKey = Uuid::v4() . '.pdf';
        $temporary = $this->path($storageKey) . '.tmp';
        if (file_put_contents($temporary, $pdf) === false || !rename($temporary, $this->path($storageKey))) {
            @unlink($temporary);
            throw new RuntimeException('Unable to store the purchased document.');
        }

        if ($existing !== null) {
            @unlink($this->path((string) $existing['storage_key']));
            $this->connection->prepare('DELETE FROM purchased_documents WHERE id = :id')->execute(['id' => $existing['id']]);
        }
        $this->connection->prepare(
            'INSERT INTO purchased_documents (product_id, visitor_id, buyer_email, source_storage_key, storage_key)
             VALUES (:product_id, :visitor_id, :buyer_email, :source, :storage_key)',
        )->execute([
            'product_id' => $productId,
            'visitor_id' => $visitorId,
            'buyer_email' => $buyerEmail,
            'source' => $source['storage_key'],
            'storage_key' => $storageKey,
        ]);

        return $this->result($pdf, $title);
    }

    /**
     * @return array{available: bool, detail: string}
     */
    public function converterStatus(): array
    {
        return $this->converter->status();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(int $productId, int $visitorId): ?array
    {
        $statement = $this->connection->prepare('SELECT * FROM purchased_documents WHERE product_id = :product_id AND visitor_id = :visitor_id');
        $statement->execute(['product_id' => $productId, 'visitor_id' => $visitorId]);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    private function path(string $storageKey): string
    {
        return rtrim($this->storageDirectory, '/\\') . '/' . $storageKey;
    }

    /**
     * @return array{content: string, content_type: string, filename: string}
     */
    private function result(string $pdf, string $title): array
    {
        $name = trim((string) preg_replace('/[^\p{L}\p{N}\-_ ]+/u', '', $title));

        return ['content' => $pdf, 'content_type' => 'application/pdf', 'filename' => ($name !== '' ? $name : 'book') . '.pdf'];
    }
}
