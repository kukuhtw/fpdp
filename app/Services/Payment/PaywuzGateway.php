<?php

declare(strict_types=1);

namespace App\Services\Payment;

use App\Contracts\PaymentGatewayInterface;
use App\Core\Config;
use App\Core\Http\HttpClient;
use Closure;
use RuntimeException;

/**
 * Paywuz Merchant API v2 adapter (https://api.paywuz.id/v2).
 *
 * - Auth: `Authorization: Bearer <api key>`; the key prefix picks the
 *   environment (`pk_sand_` sandbox, `pk_live_` production), same base URL.
 * - Envelope: success {"data": {...}}, error {"error": {code, message, field}}.
 *   (v1's {"error": code, "message": text} is still read, for old transactions.)
 * - createPayment: POST {base}/transactions/{all|va|qris|retail} with
 *   {orderId, amount, customer{name,email,phone}, feePaidBy, expiresInMinutes,
 *   redirectUrl, metadata?}. The default is /all: the buyer picks the method
 *   on payment.url. A repeated orderId returns the existing transaction.
 * - getPaymentStatus / cancelPayment: GET|POST {base}/transactions/{orderId}
 *   [/cancel]; status is pending | settlement | success | failed | cancelled
 *   (settlement stays PENDING: confirmed, but not yet in the merchant balance).
 *   v2 also reads and cancels transactions created through v1.
 * - external_transaction_id is the orderId, not Paywuz's own UUID.
 * - Webhook (unchanged from v1): header `X-Paywuz-Signature: sha256=<hex>`,
 *   HMAC-SHA256 of the raw body with the API key as secret; events
 *   transaction.settlement / .paid / .failed / .cancelled; `X-Paywuz-Delivery`
 *   identifies a delivery (a body hash is used when absent).
 *
 * Paywuz has no refund API; refundPayment() throws so the owner records a
 * refund made outside Paywuz as a manual refund instead.
 */
final class PaywuzGateway implements PaymentGatewayInterface
{
    private const DEFAULT_BASE_URL = 'https://api.paywuz.id/v2';
    private const DEFAULT_EXPIRY_MINUTES = 720;
    private const MAX_ORDER_ID_LENGTH = 64;

    private readonly Closure $httpRequester;

    /**
     * @param array<string, mixed> $configuration Recognized keys: api_key,
     *        api_url (override Config/env), http_requester (test seam: a
     *        closure(string $method, string $url, array $headers, ?string
     *        $body): array{status:int, body:string}, defaults to a real
     *        HttpClient call).
     */
    public function __construct(private readonly array $configuration = [])
    {
        $requester = $configuration['http_requester'] ?? null;
        $this->httpRequester = $requester instanceof Closure
            ? $requester
            : static function (string $method, string $url, array $headers, ?string $body): array {
                return (new HttpClient())->request($method, $url, $headers, $body);
            };
    }

    public function getName(): string
    {
        return 'Paywuz';
    }

    public function createPayment(array $paymentData): array
    {
        $apiKey = $this->apiKey();
        $orderId = (string) ($paymentData['order_id'] ?? '');
        if ($orderId === '' || strlen($orderId) > self::MAX_ORDER_ID_LENGTH) {
            throw new RuntimeException('Paywuz order_id must be 1-64 characters.');
        }

        $amount = (int) round((float) ($paymentData['amount'] ?? 0));
        $paymentMethod = strtoupper((string) ($paymentData['payment_method'] ?? 'ALL'));
        $expiryMinutes = (int) ($paymentData['expiry_minutes'] ?? self::DEFAULT_EXPIRY_MINUTES);

        $payload = [
            'orderId' => $orderId,
            'amount' => $amount,
            'expiresInMinutes' => $expiryMinutes,
            'feePaidBy' => !empty($paymentData['fee_by_merchant']) ? 'merchant' : 'customer',
        ];
        $redirectUrl = (string) ($paymentData['redirect_url'] ?? '');
        if ($redirectUrl !== '') {
            $payload['redirectUrl'] = $redirectUrl;
        }
        $metadata = isset($paymentData['metadata']) && is_array($paymentData['metadata']) ? $paymentData['metadata'] : [];
        $customer = array_filter([
            'name' => self::stringOrNull($metadata['buyer_name'] ?? null),
            'email' => self::stringOrNull($paymentData['payer_email'] ?? ($metadata['buyer_email'] ?? null)),
            'phone' => self::stringOrNull($metadata['buyer_phone'] ?? null),
        ], static fn (?string $value): bool => $value !== null);
        // A customer object needs a name; without one it is left out and the payment page asks.
        if (isset($customer['name'])) {
            $payload['customer'] = $customer;
        }
        if ($metadata !== []) {
            $payload['metadata'] = $metadata;
        }

        [$path, $extra] = match (true) {
            $paymentMethod === 'ALL' || $paymentMethod === '' => ['/transactions/all', []],
            $paymentMethod === 'QRIS' => ['/transactions/qris', []],
            $paymentMethod === 'VA' => ['/transactions/va', []],
            in_array($paymentMethod, ['ALFAMART', 'INDOMARET'], true) => ['/transactions/retail', ['retailer' => $paymentMethod]],
            default => ['/transactions/va', ['bank' => $paymentMethod]],
        };

        $response = ($this->httpRequester)('POST', $this->baseUrl() . $path, [
            'Authorization' => 'Bearer ' . $apiKey,
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
        ], json_encode($payload + $extra));

        $status = (int) ($response['status'] ?? 0);
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new RuntimeException('Paywuz create-transaction failed: ' . (self::errorMessage($decoded) ?? "HTTP {$status}"));
        }
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : $decoded;
        $paymentUrl = (string) ($data['payment']['url'] ?? $data['paymentUrl'] ?? '');

        return [
            'gateway' => 'PAYWUZ',
            'status' => 'PENDING',
            'payment_id' => $orderId,
            'external_transaction_id' => $orderId,
            'order_id' => $orderId,
            'amount' => (float) $amount,
            'currency' => 'IDR',
            'payment_url' => $paymentUrl,
            'payment_method' => $paymentMethod,
            'expired_at' => isset($data['expiresAt']) ? (string) $data['expiresAt'] : gmdate('c', time() + $expiryMinutes * 60),
        ];
    }

    public function getPaymentStatus(string $externalTransactionId): array
    {
        $data = $this->request('GET', '/transactions/' . rawurlencode($externalTransactionId), 'get-status');

        return [
            'gateway' => 'PAYWUZ',
            'external_transaction_id' => $externalTransactionId,
            'status' => self::mapStatus((string) ($data['status'] ?? '')),
            'amount' => (float) ($data['amount'] ?? 0),
            'currency' => 'IDR',
        ];
    }

    public function cancelPayment(string $externalTransactionId): array
    {
        $data = $this->request('POST', '/transactions/' . rawurlencode($externalTransactionId) . '/cancel', 'cancel');

        return [
            'gateway' => 'PAYWUZ',
            'external_transaction_id' => $externalTransactionId,
            'status' => self::mapStatus((string) ($data['status'] ?? 'cancelled')),
        ];
    }

    public function refundPayment(string $externalTransactionId, float $amount): array
    {
        throw new RuntimeException('Paywuz has no refund API; return the money yourself and record it as a manual refund.');
    }

    public function verifyWebhook(array $headers, string $payload): bool
    {
        $signature = (string) ($headers['x-paywuz-signature'] ?? '');
        if ($signature === '') {
            return false;
        }

        $expected = 'sha256=' . hash_hmac('sha256', $payload, $this->apiKey());

        return hash_equals($expected, $signature);
    }

    public function handleWebhook(array $headers, string $payload): array
    {
        $decoded = json_decode($payload, true);
        $event = is_array($decoded) ? (string) ($decoded['event'] ?? '') : '';
        $data = is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
        $orderId = (string) ($data['orderId'] ?? '');

        $status = match (true) {
            $event === 'transaction.paid' && ($data['status'] ?? '') === 'success' => 'PAID',
            $event === 'transaction.settlement' => 'PENDING',
            $event === 'transaction.failed' => 'FAILED',
            $event === 'transaction.cancelled' => 'CANCELLED',
            default => 'UNKNOWN',
        };

        $deliveryId = (string) ($headers['x-paywuz-delivery'] ?? '');
        $eventId = $deliveryId !== '' ? $deliveryId : hash('sha256', $payload);

        return [
            'event_id' => $eventId,
            'gateway' => 'PAYWUZ',
            'order_id' => $orderId,
            'external_transaction_id' => $orderId,
            'status' => $status,
            'event_type' => $event,
            'occurred_at' => gmdate('c'),
        ];
    }

    /**
     * @return array<string, mixed> the response's `data` object
     */
    private function request(string $method, string $path, string $operation): array
    {
        $response = ($this->httpRequester)($method, $this->baseUrl() . $path, [
            'Authorization' => 'Bearer ' . $this->apiKey(),
            'Accept' => 'application/json',
        ], null);

        $status = (int) ($response['status'] ?? 0);
        $decoded = json_decode((string) ($response['body'] ?? ''), true);
        if ($status < 200 || $status >= 300 || !is_array($decoded)) {
            throw new RuntimeException("Paywuz {$operation} failed: " . (self::errorMessage($decoded) ?? "HTTP {$status}"));
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * v2 errors are {"error": {"message": ...}}; v1 errors {"error": code, "message": ...}.
     */
    private static function errorMessage(mixed $decoded): ?string
    {
        if (!is_array($decoded)) {
            return null;
        }
        if (is_array($decoded['error'] ?? null) && isset($decoded['error']['message'])) {
            return (string) $decoded['error']['message'];
        }

        return isset($decoded['message']) ? (string) $decoded['message'] : (is_string($decoded['error'] ?? null) ? $decoded['error'] : null);
    }

    private static function mapStatus(string $status): string
    {
        return match (strtolower($status)) {
            'success' => 'PAID',
            'pending', 'settlement' => 'PENDING',
            'failed' => 'FAILED',
            'cancelled' => 'CANCELLED',
            default => 'UNKNOWN',
        };
    }

    private function apiKey(): string
    {
        $key = (string) ($this->configuration['api_key'] ?? Config::get('PAYWUZ_API_KEY', ''));
        if ($key === '') {
            throw new RuntimeException('PAYWUZ_API_KEY is not configured.');
        }

        return $key;
    }

    private function baseUrl(): string
    {
        $url = rtrim((string) ($this->configuration['api_url'] ?? Config::get('PAYWUZ_API_URL', self::DEFAULT_BASE_URL)), '/');

        // A URL saved when this adapter spoke v1 keeps working: it is moved to v2.
        return preg_replace('#/v1$#', '/v2', $url) ?? $url;
    }
}
