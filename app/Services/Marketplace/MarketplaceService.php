<?php

declare(strict_types=1);

namespace App\Services\Marketplace;

use App\Core\Exceptions\ConflictException;
use App\Core\Exceptions\ForbiddenException;
use App\Core\Exceptions\NotFoundException;
use App\Core\Exceptions\ValidationException;
use App\Core\Uuid;
use App\Repositories\NodeRepository;
use App\Repositories\OrderItemRepository;
use App\Repositories\OrderRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\ProductRepository;
use App\Services\Payment\PaymentService;

final class MarketplaceService
{
    private const PRODUCT_FIELDS = ['title', 'description', 'price', 'currency', 'product_type', 'digital_asset_url', 'digital_asset_metadata', 'status', 'visibility', 'media', 'is_promoted'];
    private const VISIBILITIES = ['PUBLIC', 'UNLISTED', 'PRIVATE'];
    private const PRODUCT_TYPES = ['PHYSICAL', 'DIGITAL', 'SERVICE'];
    private const ORDER_STATUSES = ['PENDING', 'CONFIRMED', 'PROCESSING', 'COMPLETED', 'CANCELLED', 'REFUNDED'];

    /** The only gateway that confirms a payment synchronously (local dev/tests). */
    private const SYNCHRONOUS_GATEWAY = 'DUMMY';

    public function __construct(
        private readonly ProductRepository $products,
        private readonly OrderRepository $orders,
        private readonly OrderItemRepository $orderItems,
        private readonly ?PaymentService $payments = null,
        private readonly ?NodeRepository $nodes = null,
        private readonly ?\App\Repositories\ProductDigitalAssetRepository $digitalAssets = null,
    ) {
    }

    public function createProduct(int $nodeId, array $input): array
    {
        $errors = $this->validateProductInput($input, false);
        if ($errors !== []) throw new ValidationException($errors);
        return $this->products->create(
            Uuid::v4(),
            $nodeId,
            $input['title'],
            $input['description'] ?? null,
            (string) ($input['price'] ?? '0'),
            $input['currency'] ?? 'IDR',
            $input['media'] ?? null,
            $input['product_type'] ?? 'PHYSICAL',
            $input['digital_asset_url'] ?? null,
            $input['digital_asset_metadata'] ?? null,
            (bool) ($input['is_promoted'] ?? false),
            $input['status'] ?? 'ACTIVE',
            $input['visibility'] ?? 'PUBLIC',
        );
    }

    public function getProduct(string $publicId): array
    {
        $product = $this->products->findByPublicId($publicId);
        if ($product === null) throw new NotFoundException('Product not found.');
        return $product;
    }

    /**
     * A product as the public may see it: only ACTIVE and not PRIVATE, and
     * without the external download URL, which is what the buyer pays for
     * (it is handed out by the purchase-gated download endpoint instead).
     * Anything else is a plain 404 so hidden products can't be probed.
     *
     * @return array<string, mixed>
     */
    public function getPublicProduct(string $publicId): array
    {
        $product = $this->products->findByPublicId($publicId);
        if ($product === null || (string) $product['status'] !== 'ACTIVE' || (string) $product['visibility'] === 'PRIVATE') {
            throw new NotFoundException('Product not found.');
        }

        return self::toPublicProduct($product);
    }

    /**
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    public static function toPublicProduct(array $product): array
    {
        unset($product['digital_asset_url'], $product['digital_asset_metadata']);

        return $product;
    }
public function listProducts(int $nodeId, array $query = []): array
    {
        $limit = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $limit = $limit === false ? 20 : $limit;
        $beforeId = null;
        if (isset($query['cursor']) && $query['cursor'] !== '') {
            $decoded = base64_decode(strtr((string) $query['cursor'], '-_', '+/'), true);
            if ($decoded !== false && ctype_digit($decoded)) $beforeId = (int) $decoded;
        }
        if (isset($query['mine'])) {
            return ['items' => $this->products->listByNodeId($nodeId), 'next_cursor' => null, 'has_more' => false];
        }
        $rows = array_map([self::class, 'toPublicProduct'], $this->products->listPublic($nodeId, $limit, $beforeId));
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        return ['items' => $rows, 'next_cursor' => $hasMore && $last !== null ? rtrim(strtr(base64_encode((string) $last['id']), '+/', '-_'), '=') : null, 'has_more' => $hasMore];
    }

    public function updateProduct(int $nodeId, string $publicId, array $input): array
    {
        $product = $this->products->findByPublicId($publicId);
        if ($product === null) throw new NotFoundException('Product not found.');
        if ((int) $product['node_id'] !== $nodeId) throw new ForbiddenException('You do not own this product.');
        $errors = $this->validateProductInput($input, true);
        if ($errors !== []) throw new ValidationException($errors);
        return $this->products->update($publicId, $input);
    }

    /**
     * Owner manually recording an order (e.g. a phone/offline sale) — not a
     * real visitor checkout. See checkout() for the visitor-facing,
     * payment-gateway-backed flow.
     */
    public function createOrder(int $nodeId, array $input): array
    {
        return $this->buildOrder($nodeId, $input, null, (string) ($input['buyer_email'] ?? '') ?: null, (string) ($input['buyer_name'] ?? '') ?: null);
    }

    /**
     * Visitor checkout: builds the order exactly like createOrder(), then
     * charges it through the node's active payment gateway — the same
     * generic PaymentService/PaymentGatewayFactory machinery CV access
     * already uses, so any built-in or plugin gateway works here too.
     *
     * @param array<string, mixed> $visitor Google-authenticated visitor row (id, email, display_name).
     * @return array{order: array<string, mixed>, payment: array<string, mixed>|null}
     */
    public function checkout(int $nodeId, array $visitor, array $input, ?string $returnUrlBase = null, ?string $cancelUrl = null): array
    {
        $visitorId = (int) $visitor['id'];
        $order = $this->buildOrder($nodeId, $input, $visitorId, (string) $visitor['email'], $visitor['display_name'] ?? null);
        $returnUrl = $returnUrlBase !== null ? $returnUrlBase . '&ref=' . urlencode((string) $order['public_id']) : null;

        return $this->charge($nodeId, $order, (string) $visitor['email'], $returnUrl, $cancelUrl, ['visitor_id' => $visitorId], (string) $visitorId);
    }

    /**
     * Node-to-node order: the owner of another FPDP node (identified by
     * their HTTP-signed actor) orders from this shop from their own
     * dashboard. Same rules as a visitor checkout — public, active products
     * only, priced here — and charged through this node's gateway; the
     * buyer's node sends its owner to the payment page. A retried request
     * with the same client reference returns the first order.
     *
     * @param array<string, mixed> $input items, buyer_name, buyer_email, shipping_address, notes
     * @return array{order: array<string, mixed>, payment: array<string, mixed>|null, duplicate: bool}
     */
    public function placeRemoteOrder(int $nodeId, string $remoteActorUri, string $clientReference, array $input, ?string $returnUrl, ?string $cancelUrl): array
    {
        $existing = $this->orders->findByRemoteReference($clientReference);
        if ($existing !== null) {
            if ((int) $existing['node_id'] !== $nodeId || (string) $existing['remote_actor_uri'] !== $remoteActorUri) {
                throw new ConflictException('This client reference is already in use.');
            }
            $existing['items'] = $this->orderItems->findByOrderId((int) $existing['id']);
            // The first answer may have been lost on the way back: hand the
            // still-open payment out again rather than charging twice.
            $payment = (string) $existing['status'] === 'PENDING'
                ? (new PaymentRepository(\App\Core\Database::connection()))->findLatestByOrderIdPrefix('MKT-' . (int) $existing['id'] . '-')
                : null;

            return ['order' => $existing, 'payment' => $payment, 'duplicate' => true];
        }

        $errors = [];
        $email = strtolower(trim((string) ($input['buyer_email'] ?? '')));
        $name = trim((string) ($input['buyer_name'] ?? ''));
        if ($email === '' || strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $errors[] = ['field' => 'buyer_email', 'reason' => 'invalid_format'];
        }
        if ($name === '' || mb_strlen($name) > 128) {
            $errors[] = ['field' => 'buyer_name', 'reason' => 'invalid_length'];
        }
        if (isset($input['notes']) && mb_strlen((string) $input['notes']) > 1000) {
            $errors[] = ['field' => 'notes', 'reason' => 'invalid_length'];
        }
        if (is_array($input['items'] ?? null) && count($input['items']) > 20) {
            $errors[] = ['field' => 'items', 'reason' => 'too_many'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $order = $this->buildOrder($nodeId, $input, null, $email, $name, true, $remoteActorUri, $clientReference);
        $order['items'] = $this->orderItems->findByOrderId((int) $order['id']);

        return $this->charge($nodeId, $order, $email, $returnUrl, $cancelUrl, ['remote_actor_uri' => $remoteActorUri], 'R' . substr(hash('sha256', $remoteActorUri), 0, 8)) + ['duplicate' => false];
    }

    /**
     * Charges a freshly built order through the node's active gateway (a
     * free order completes at once).
     *
     * @param array<string, mixed> $order
     * @param array<string, mixed> $buyerMetadata
     * @return array{order: array<string, mixed>, payment: array<string, mixed>|null}
     */
    private function charge(int $nodeId, array $order, string $payerEmail, ?string $returnUrl, ?string $cancelUrl, array $buyerMetadata, string $buyerTag): array
    {
        $items = $order['items'] ?? null;
        $totalAmount = (float) $order['total_amount'];
        if ($totalAmount <= 0.0) {
            $order = $this->orders->markPaid((string) $order['public_id'], 'COMPLETED', null);
            $this->prebuildPdfs($order);
            if ($items !== null) {
                $order['items'] = $items;
            }
            return ['order' => $order, 'payment' => null];
        }

        $gatewayCode = $this->resolveGatewayCode($nodeId);
        $payment = $this->getPayments()->createPayment($gatewayCode, [
            'order_id' => sprintf('MKT-%d-%s-%d', $order['id'], $buyerTag, time()),
            'amount' => $totalAmount,
            'currency' => $order['currency'],
            'description' => 'Marketplace order ' . $order['public_id'],
            'payer_email' => $payerEmail,
            'metadata' => [
                'purpose' => 'marketplace_order',
                'order_public_id' => $order['public_id'],
                'buyer_name' => $order['buyer_name'],
                'buyer_phone' => null,
                'buyer_email' => $order['buyer_email'],
            ] + $buyerMetadata,
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
        ]);

        if ($gatewayCode === self::SYNCHRONOUS_GATEWAY) {
            $order = $this->orders->markPaid((string) $order['public_id'], 'COMPLETED', (string) ($payment['payment_id'] ?? ''));
            $this->prebuildPdfs($order);

            return ['order' => $order, 'payment' => $payment];
        }

        // Asynchronous gateway: stays PENDING until PaymentController::webhook()
        // verifies the gateway's confirmation and calls confirmPayment().
        return ['order' => $order, 'payment' => $payment];
    }

    /**
     * Called by PaymentController::fulfill() once a payment created for a
     * marketplace order has been confirmed PAID by the gateway's webhook.
     */
    public function confirmPayment(string $orderPublicId, ?string $paymentReference): void
    {
        $order = $this->orders->findByPublicId($orderPublicId);
        if ($order === null || (string) $order['status'] === 'COMPLETED') {
            return; // unknown or already-fulfilled order — nothing to do
        }

        $this->orders->markPaid($orderPublicId, 'COMPLETED', $paymentReference);
        $this->prebuildPdfs($order);
    }

    /**
     * Once an order is paid, start building the buyer's watermarked PDF in
     * the background for any DOCX-sourced book in it.
     *
     * @param array<string, mixed> $order
     */
    private function prebuildPdfs(array $order): void
    {
        if ($this->digitalAssets === null || empty($order['visitor_id'])) {
            return;
        }
        try {
            foreach ($this->orderItems->findByOrderId((int) $order['id']) as $item) {
                if ($this->digitalAssets->findByProductAndKind((int) $item['product_id'], 'DOCX') !== null) {
                    PurchasePdfDispatcher::dispatch((string) $order['public_id']);

                    return;
                }
            }
        } catch (\Throwable $e) {
            error_log('[purchase-pdf] prebuild skipped: ' . $e->getMessage());
        }
    }

    /**
     * Called by PaymentFulfillmentService when an order's payment is fully
     * refunded (REFUNDED) or cancelled before payment (CANCELLED). A
     * cancellation never overrides an order the owner already moved past
     * PENDING by hand.
     */
    public function closeOrderForPayment(string $orderPublicId, string $status): void
    {
        $order = $this->orders->findByPublicId($orderPublicId);
        if ($order === null || (string) $order['status'] === $status) {
            return;
        }
        if ($status === 'CANCELLED' && (string) $order['status'] !== 'PENDING') {
            return;
        }

        $this->orders->updateStatus($orderPublicId, $status);
    }

    /**
     * What the storefront tells visitors about buying a product: whether it
     * can be bought now, through which gateway, and if not, why. Names only —
     * never credentials.
     *
     * @param array<string, mixed> $product
     * @return array{purchasable: bool, gateway: string|null, gateway_code: string|null, reason: string|null}
     */
    public function checkoutInfo(array $product): array
    {
        $labels = ['PAYWUZ' => 'Paywuz', 'MIDTRANS' => 'Midtrans', 'PAYPAL' => 'PayPal', 'DUMMY' => 'Demo', 'IPAYMU' => 'iPaymu', 'MANUAL-TRANSFER' => 'Transfer manual'];
        $code = strtoupper(str_replace('_', '-', (string) ($this->getNodes()->getActiveGateway((int) $product['node_id']) ?? '')));
        $gateway = $code !== '' ? ($labels[$code] ?? ucfirst(strtolower($code))) : null;
        $free = (float) ($product['price'] ?? 0) <= 0.0;

        $reason = null;
        if ($this->digitalAssets !== null && $this->digitalAssets->findByProductAndKind((int) $product['id'], 'DOCX') !== null
            && $this->digitalAssets->findByProductAndKind((int) $product['id'], 'PDF_FREE') === null) {
            $reason = 'free_pdf_required';
        } elseif (!$free && $gateway === null) {
            $reason = 'no_gateway';
        }

        return ['purchasable' => $reason === null, 'gateway' => $free ? null : $gateway, 'gateway_code' => $free ? null : ($code !== '' ? $code : null), 'reason' => $reason];
    }

    /**
     * The gateway to charge for this node's checkout: whichever one the
     * owner activated under Settings > Payments. No
     * silent default, since
     * without an active gateway nothing can actually collect payment.
     */
    private function resolveGatewayCode(int $nodeId): string
    {
        $gatewayCode = $this->getNodes()->getActiveGateway($nodeId);
        if ($gatewayCode === null || $gatewayCode === '') {
            throw new ConflictException(
                'This store has no active payment gateway yet. Activate one under Settings > Payments before checking out.',
            );
        }

        return strtoupper($gatewayCode);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function buildOrder(int $nodeId, array $input, ?int $visitorId, ?string $buyerEmail, ?string $buyerName, bool $remoteBuyer = false, ?string $remoteActorUri = null, ?string $remoteReference = null): array
    {
        $errors = [];
        if (empty($input['items']) || !is_array($input['items'])) $errors[] = ['field' => 'items', 'reason' => 'required'];
        if ($errors !== []) throw new ValidationException($errors);
        $totalAmount = '0';
        $orderItems = [];
        $hasPhysicalItem = false;
        $currencies = [];
        foreach ($input['items'] as $i => $item) {
            $pid = $item['product_id'] ?? '';
            $qty = max(1, (int) ($item['quantity'] ?? 1));
            $product = $this->products->findByPublicId($pid);
            if ($product === null) { $errors[] = ['field' => "items.{$i}.product_id", 'reason' => 'not_found']; continue; }
            if ((int) $product['node_id'] !== $nodeId) { $errors[] = ['field' => "items.{$i}.product_id", 'reason' => 'not_found']; continue; }
            if ((string) ($product['status'] ?? 'ACTIVE') !== 'ACTIVE') { $errors[] = ['field' => "items.{$i}.product_id", 'reason' => 'not_available']; continue; }
            // A visitor can only buy what the shop shows; the owner may still record a sale of a private product by hand.
            if (($visitorId !== null || $remoteBuyer) && (string) ($product['visibility'] ?? 'PUBLIC') === 'PRIVATE') { $errors[] = ['field' => "items.{$i}.product_id", 'reason' => 'not_found']; continue; }
            // A book whose source is a DOCX is only sold together with its free PDF.
            if ($this->digitalAssets !== null && $this->digitalAssets->findByProductAndKind((int) $product['id'], 'DOCX') !== null
                && $this->digitalAssets->findByProductAndKind((int) $product['id'], 'PDF_FREE') === null) {
                $errors[] = ['field' => "items.{$i}.product_id", 'reason' => 'free_pdf_required'];
                continue;
            }
            $currencies[(string) ($product['currency'] ?? 'IDR')] = true;
            if ((string) ($product['product_type'] ?? 'PHYSICAL') === 'PHYSICAL') { $hasPhysicalItem = true; }
            $unitPrice = $product['price'];
            $subtotal = (string) ((float) $unitPrice * $qty);
            $totalAmount = (string) ((float) $totalAmount + (float) $subtotal);
            $orderItems[] = ['product' => $product, 'quantity' => $qty, 'unit_price' => $unitPrice, 'subtotal' => $subtotal];
        }

        $shippingAddress = trim((string) ($input['shipping_address'] ?? ''));
        if ($hasPhysicalItem && $shippingAddress === '') {
            $errors[] = ['field' => 'shipping_address', 'reason' => 'required_for_physical_items'];
        }
        if ($shippingAddress !== '' && mb_strlen($shippingAddress) > 1000) {
            $errors[] = ['field' => 'shipping_address', 'reason' => 'invalid_length'];
        }

        // The order is charged in the products' own currency — never one the
        // client names — and one order can't mix currencies.
        if (count($currencies) > 1) {
            $errors[] = ['field' => 'items', 'reason' => 'mixed_currencies'];
        }

        if ($errors !== []) throw new ValidationException($errors);
        $currency = (string) (array_key_first($currencies) ?? 'IDR');
        $orderPubId = Uuid::v4();
        $order = $this->orders->create($orderPubId, $nodeId, $totalAmount, $currency, $buyerEmail, $buyerName, $input['notes'] ?? null, $visitorId, $shippingAddress !== '' ? $shippingAddress : null, $remoteActorUri, $remoteReference);
        foreach ($orderItems as $oi) {
            $this->orderItems->create((int) $order['id'], (int) $oi['product']['id'], ['public_id' => $oi['product']['public_id'], 'title' => $oi['product']['title'], 'price' => $oi['product']['price']], $oi['quantity'], $oi['unit_price'], $oi['subtotal']);
        }
        return $this->orders->findByPublicId($orderPubId);
    }

    private function getPayments(): PaymentService
    {
        return $this->payments ??= new PaymentService();
    }

    private function getNodes(): NodeRepository
    {
        return $this->nodes ??= new NodeRepository(\App\Core\Database::connection());
    }

    /**
     * An order is personal data (buyer name, email, shipping address), so
     * only the owner of the selling node or the visitor who placed it may
     * read it. Pass exactly one of $ownerNodeId / $visitorId. Anyone else
     * gets a 404, so order ids can't be probed.
     *
     * @return array<string, mixed>
     */
    public function getOrder(string $publicId, ?int $ownerNodeId = null, ?int $visitorId = null): array
    {
        $order = $this->orders->findByPublicId($publicId);
        $allowed = $order !== null && (
            ($ownerNodeId !== null && (int) $order['node_id'] === $ownerNodeId)
            || ($visitorId !== null && $order['visitor_id'] !== null && (int) $order['visitor_id'] === $visitorId)
        );
        if (!$allowed) throw new NotFoundException('Order not found.');
        $order['items'] = $this->orderItems->findByOrderId((int) $order['id']);
        $order['transaction_id'] = $this->transactionIdFor($order);
        return $order;
    }

    /**
     * The payment's own id (what a gateway webhook refers to as order_id):
     * recorded on the order once paid, otherwise that of its latest payment.
     *
     * @param array<string, mixed> $order
     */
    private function transactionIdFor(array $order): ?string
    {
        if (!empty($order['payment_reference'])) {
            return (string) $order['payment_reference'];
        }
        try {
            $payment = (new PaymentRepository(\App\Core\Database::connection()))->findLatestByOrderIdPrefix('MKT-' . (int) $order['id'] . '-');
        } catch (\PDOException) {
            return null;
        }

        return $payment === null ? null : (string) $payment['order_id'];
    }

    public function listOrders(int $nodeId, array $query = []): array
    {
        $limit = filter_var($query['limit'] ?? 20, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 100]]);
        $limit = $limit === false ? 20 : $limit;
        $beforeId = null;
        if (isset($query['cursor']) && $query['cursor'] !== '') {
            $decoded = base64_decode(strtr((string) $query['cursor'], '-_', '+/'), true);
            if ($decoded !== false && ctype_digit($decoded)) $beforeId = (int) $decoded;
        }
        $status = isset($query['status']) && in_array($query['status'], self::ORDER_STATUSES, true) ? (string) $query['status'] : null;
        $rows = $this->orders->listByNodeId($nodeId, $limit, $beforeId, $status);
        $hasMore = count($rows) > $limit;
        if ($hasMore) array_pop($rows);
        foreach ($rows as &$row) { $row['items'] = $this->orderItems->findByOrderId((int) $row['id']); $row['transaction_id'] = $this->transactionIdFor($row); }
        unset($row);
        $last = $rows === [] ? null : $rows[array_key_last($rows)];
        return ['items' => $rows, 'next_cursor' => $hasMore && $last !== null ? rtrim(strtr(base64_encode((string) $last['id']), '+/', '-_'), '=') : null, 'has_more' => $hasMore];
    }

    public function updateOrderStatus(int $nodeId, string $publicId, string $status): array
    {
        if (!in_array($status, self::ORDER_STATUSES, true)) throw new ValidationException([['field' => 'status', 'reason' => 'invalid_value']]);
        $order = $this->orders->findByPublicId($publicId);
        if ($order === null) throw new NotFoundException('Order not found.');
        if ((int) $order['node_id'] !== $nodeId) throw new ForbiddenException('You do not own this order.');
        $updated = $this->orders->updateStatus($publicId, $status);
        if (in_array($status, ['COMPLETED', 'CONFIRMED'], true)) {
            $this->prebuildPdfs($updated);
        }

        return $updated;
    }

    /**
     * Verify that the given visitor has a COMPLETED or CONFIRMED order
     * containing the specified product. Throws ForbiddenException if no
     * qualifying order is found. Used to authorize digital download access.
     */
    public function verifyDigitalPurchase(int $visitorId, int $productId): void
    {
        $orders = $this->orderItems->findByProductId($productId);
        foreach ($orders as $item) {
            if ((int) ($item['order_visitor_id'] ?? 0) === $visitorId
                && in_array($item['order_status'], ['COMPLETED', 'CONFIRMED'], true)) {
                return; // Found a valid purchase by this visitor — authorized
            }
        }

        throw new ForbiddenException('You have not purchased this digital product.');
    }

    private function validateProductInput(array $input, bool $partial): array
    {
        $errors = [];
        $unknown = array_diff(array_keys($input), self::PRODUCT_FIELDS);
        foreach ($unknown as $field) $errors[] = ['field' => $field, 'reason' => 'unknown_field'];
        if (!$partial || array_key_exists('title', $input)) {
            $title = (string) ($input['title'] ?? '');
            if ($title === '' || mb_strlen($title) > 255) $errors[] = ['field' => 'title', 'reason' => 'invalid_length'];
        }
        if (array_key_exists('price', $input)) {
            $price = (string) $input['price'];
            if (!is_numeric($price) || (float) $price < 0) $errors[] = ['field' => 'price', 'reason' => 'invalid_value'];
        }
        if (array_key_exists('product_type', $input)) {
            if (!in_array($input['product_type'], self::PRODUCT_TYPES, true)) {
                $errors[] = ['field' => 'product_type', 'reason' => 'invalid_value'];
            }
            // A digital product's file(s) can be an external digital_asset_url
            // (below) and/or a gated upload (ProductDigitalAssetService,
            // uploaded separately once the product exists — it needs a
            // product_id, so it can never be required at create time).
        }
        if (array_key_exists('digital_asset_url', $input) && $input['digital_asset_url'] !== null) {
            $url = (string) $input['digital_asset_url'];
            $parts = parse_url($url);
            if (strlen($url) > 2048 || filter_var($url, FILTER_VALIDATE_URL) === false
                || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['https', 'http'], true)
                || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
                $errors[] = ['field' => 'digital_asset_url', 'reason' => 'invalid_format'];
            }
        }
        if (array_key_exists('digital_asset_metadata', $input) && $input['digital_asset_metadata'] !== null) {
            if (!is_array($input['digital_asset_metadata'])) {
                $errors[] = ['field' => 'digital_asset_metadata', 'reason' => 'invalid_value'];
            }
        }
        if (array_key_exists('visibility', $input) && !in_array($input['visibility'], self::VISIBILITIES, true)) $errors[] = ['field' => 'visibility', 'reason' => 'invalid_value'];
        if (array_key_exists('is_promoted', $input) && !is_bool($input['is_promoted'])) $errors[] = ['field' => 'is_promoted', 'reason' => 'invalid_value'];
        if ($input === [] && !$partial) $errors[] = ['field' => '_', 'reason' => 'empty_update'];
        return $errors;
    }
}