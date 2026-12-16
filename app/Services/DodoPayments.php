<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Logger;
use App\Models\Setting;

/**
 * The few Dodo Payments API calls the site makes, with raw curl like the
 * rest of the codebase (composer.json only has phpmailer):
 * creating a checkout session, reading a payment or a session back, and
 * checking a webhook's signature.
 *
 * Keys live in .env (DODO_API_KEY, DODO_WEBHOOK_SECRET, set from the
 * Settings page); test vs live is the "dodo_mode" setting. Test keys only
 * work against the test host and live keys against the live one.
 */
final class DodoPayments
{
    private const TEST_URL = 'https://test.dodopayments.com';
    private const LIVE_URL = 'https://live.dodopayments.com';

    /** Standard Webhooks' replay window. */
    private const WEBHOOK_TOLERANCE_SECONDS = 300;

    public static function configured(): bool
    {
        return trim((string) env('DODO_API_KEY', '')) !== '';
    }

    /**
     * @param array<string, mixed> $customer {"email", "name"}
     * @param array<string, string|int> $metadata
     * @return array<string, mixed>|null {"session_id", "checkout_url"}, or null on failure
     */
    public function createCheckout(string $productId, array $customer, string $returnUrl, string $cancelUrl, array $metadata): ?array
    {
        return $this->request('POST', '/checkouts', [
            'product_cart' => [['product_id' => $productId, 'quantity' => 1]],
            'customer' => array_filter($customer, static fn ($value) => $value !== null && $value !== ''),
            'return_url' => $returnUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => $metadata,
        ]);
    }

    /**
     * What one of this product would cost a buyer in this country. Creates
     * nothing.
     *
     * @return array<string, mixed>|null including total_price (smallest
     *         currency unit, tax included) and currency
     */
    public function previewCheckout(string $productId, string $country): ?array
    {
        return $this->request('POST', '/checkouts/preview', [
            'product_cart' => [['product_id' => $productId, 'quantity' => 1]],
            'billing_address' => ['country' => $country],
        ], 8);
    }

    /**
     * @return array<string, mixed>|null the payment: payment_id, status,
     *         metadata, checkout_session_id, product_cart, total_amount, ...
     */
    public function getPayment(string $paymentId): ?array
    {
        return $this->request('GET', '/payments/' . rawurlencode($paymentId));
    }

    /**
     * @return array<string, mixed>|null the session, including payment_id once one exists
     */
    public function getCheckout(string $sessionId): ?array
    {
        return $this->request('GET', '/checkouts/' . rawurlencode($sessionId));
    }

    /**
     * Standard Webhooks verification: HMAC-SHA256 over "id.timestamp.body"
     * with the secret (base64 after its "whsec_" prefix), compared against
     * every "v1,<base64>" in the signature header.
     */
    public static function webhookIsValid(?string $id, ?string $timestamp, ?string $signatureHeader, string $rawBody): bool
    {
        $secret = trim((string) env('DODO_WEBHOOK_SECRET', ''));

        if ($secret === '' || $id === null || $timestamp === null || $signatureHeader === null || !ctype_digit($timestamp)) {
            return false;
        }

        if (abs(time() - (int) $timestamp) > self::WEBHOOK_TOLERANCE_SECONDS) {
            return false;
        }

        $key = base64_decode(str_starts_with($secret, 'whsec_') ? substr($secret, 6) : $secret, true);

        if ($key === false || $key === '') {
            return false;
        }

        $expected = base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $rawBody, $key, true));

        foreach (preg_split('/\s+/', trim($signatureHeader)) ?: [] as $part) {
            [$version, $signature] = array_pad(explode(',', $part, 2), 2, '');

            if ($version === 'v1' && hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>|null null on any transport/HTTP failure
     */
    private function request(string $method, string $path, ?array $body = null, int $timeout = 20): ?array
    {
        $base = Setting::get('dodo_mode', 'test') === 'live' ? self::LIVE_URL : self::TEST_URL;
        $ch = curl_init($base . $path);

        $options = [
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . trim((string) env('DODO_API_KEY', '')),
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
        ];

        if ($method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = json_encode($body, JSON_UNESCAPED_SLASHES);
        }

        curl_setopt_array($ch, $options);

        $response = curl_exec($ch);
        $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($response === false || $httpStatus < 200 || $httpStatus >= 300) {
            // Dodo's error body is {"code", "message"}: safe to log, and the
            // quickest way to see why a call was refused.
            $error = is_string($response) ? json_decode($response, true) : null;

            Logger::error('Dodo Payments API call failed', [
                'method' => $method,
                'path' => $path,
                'http_status' => $httpStatus,
                'curl_error' => $curlError,
                'code' => is_array($error) ? ($error['code'] ?? null) : null,
                'message' => is_array($error) ? ($error['message'] ?? null) : null,
            ]);

            return null;
        }

        $decoded = json_decode((string) $response, true);

        return is_array($decoded) ? $decoded : null;
    }
}
