#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Builds the buyer's watermarked PDF for every DOCX-sourced book in a paid
 * order, so the download is instant. Started in the background when an order
 * is completed (see PurchasePdfDispatcher); safe to run by hand or again:
 * an up-to-date copy is reused.
 *
 * Usage: php scripts/build-purchased-pdf.php <order-public-id>
 */

require_once __DIR__ . '/../vendor/autoload.php';

use App\Core\Config;
use App\Core\Database;
use App\Repositories\OrderItemRepository;
use App\Repositories\OrderRepository;
use App\Repositories\ProductDigitalAssetRepository;
use App\Repositories\ProductRepository;
use App\Repositories\VisitorRepository;
use App\Services\Document\DocxFooterStamper;
use App\Services\Document\DocxToPdfConverter;
use App\Services\Marketplace\ProductDigitalAssetService;
use App\Services\Marketplace\PurchasedDocumentService;

$orderPublicId = (string) ($argv[1] ?? '');
if ($orderPublicId === '') {
    fwrite(STDERR, "Usage: php scripts/build-purchased-pdf.php <order-public-id>\n");
    exit(2);
}

set_time_limit(0);
Config::load(dirname(__DIR__) . '/.env');
$connection = Database::connection();

$order = (new OrderRepository($connection))->findByPublicId($orderPublicId);
if ($order === null || $order['visitor_id'] === null || !in_array((string) $order['status'], ['COMPLETED', 'CONFIRMED'], true)) {
    fwrite(STDERR, "Order not found, not paid, or not placed by a signed-in buyer.\n");
    exit(1);
}
$visitor = (new VisitorRepository($connection))->findById((int) $order['visitor_id']);
if ($visitor === null) {
    fwrite(STDERR, "Buyer account not found.\n");
    exit(1);
}

$assets = new ProductDigitalAssetService(new ProductRepository($connection), new ProductDigitalAssetRepository($connection), dirname(__DIR__) . '/storage/products');
$documents = new PurchasedDocumentService($connection, $assets, new DocxFooterStamper(), new DocxToPdfConverter(), dirname(__DIR__) . '/storage/purchases');

$failed = 0;
foreach ((new OrderItemRepository($connection))->findByOrderId((int) $order['id']) as $item) {
    if (!$assets->hasKind((int) $item['product_id'], 'DOCX')) {
        continue;
    }
    $snapshot = json_decode((string) $item['product_snapshot'], true);
    try {
        $documents->pdfFor((int) $item['product_id'], (int) $order['visitor_id'], (string) $visitor['email'], (string) ($snapshot['title'] ?? 'book'));
        fwrite(STDOUT, "Built PDF for product {$item['product_id']}\n");
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, "Failed for product {$item['product_id']}: {$e->getMessage()}\n");
    }
}
exit($failed > 0 ? 1 : 0);
