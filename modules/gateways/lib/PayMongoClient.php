<?php

/**
 * PayMongo API Client
 *
 * Handles all HTTP communication with the PayMongo REST API.
 * Implements the Payment Intent + Checkout Session workflow.
 *
 * API Base URL: https://api.paymongo.com/v1
 * Authentication: HTTP Basic Auth with Secret Key as username, empty password
 *
 * @package    WHMCS\PayMongo
 * @version    1.0.0
 */

declare(strict_types=1);

namespace WHMCS\PayMongo;

/**
 * PayMongoClient
 *
 * Provides methods for creating checkout sessions, payment intents,
 * refunds, and querying payment/source statuses.
 */
class PayMongoClient
{
    private const API_BASE = 'https://api.paymongo.com/v1';
    private const TIMEOUT  = 30;

    private string $secretKey;
    private string $publicKey;
    private bool   $testMode;
    private PayMongoLogger $logger;

    /**
     * @param  string          $secretKey  PayMongo Secret Key (sk_live_... or sk_test_...)
     * @param  string          $publicKey  PayMongo Public Key (pk_live_... or pk_test_...)
     * @param  bool            $testMode   Whether to use test mode (for logging/labeling only)
     * @param  bool            $debugLog   Whether to log API requests/responses
     */
    public function __construct(
        string $secretKey,
        string $publicKey,
        bool $testMode = false,
        bool $debugLog = false
    ) {
        $this->secretKey = $secretKey;
        $this->publicKey = $publicKey;
        $this->testMode  = $testMode;
        $this->logger    = new PayMongoLogger($debugLog);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CHECKOUT SESSION
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a PayMongo Checkout Session.
     *
     * A Checkout Session is PayMongo's hosted payment page that supports
     * multiple payment methods. It internally creates a Payment Intent.
     * This is the recommended approach for multi-method checkouts.
     *
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     * @throws \RuntimeException
     */
    public function createCheckoutSession(array $data): array
    {
        // Convert decimal amount to centavos (PayMongo uses smallest currency unit)
        $amountCents = (int) round($data['amount'] * 100);

        // Build line items array
        $lineItems = [
            [
                'currency' => strtolower($data['currency']),
                'amount'   => $amountCents,
                'name'     => $data['description'] ?? 'Invoice Payment',
                'quantity' => 1,
            ],
        ];

        $payload = [
            'data' => [
                'attributes' => [
                    'line_items'      => $lineItems,
                    'payment_method_types' => $data['payment_methods'],
                    'success_url'     => $data['success_url'],
                    'cancel_url'      => $data['cancel_url'],
                    'billing'         => [
                        'email' => $data['client_email'],
                        'name'  => $data['client_name'],
                    ],
                    'metadata'        => [
                        'invoice_id' => (string) $data['invoice_id'],
                    ],
                    'reference_number' => (string) $data['invoice_id'],
                    'description'     => $data['description'] ?? 'Invoice Payment',
                    'statement_descriptor' => 'Invoice #' . $data['invoice_id'],
                    'show_description' => true,
                    'show_line_items'  => true,
                ],
            ],
        ];

        $this->logger->debug('Creating checkout session', [
            'invoice_id'  => $data['invoice_id'],
            'amount'      => $amountCents,
            'methods'     => $data['payment_methods'],
        ]);

        return $this->post('/checkout_sessions', $payload);
    }

    /**
     * Retrieve a Checkout Session by ID.
     *
     * @param  string $sessionId
     * @return array<string, mixed>
     */
    public function getCheckoutSession(string $sessionId): array
    {
        return $this->get('/checkout_sessions/' . urlencode($sessionId));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // PAYMENT INTENTS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a Payment Intent.
     *
     * Payment Intents represent your intent to collect payment from a customer.
     * They track the payment lifecycle from creation to completion.
     * Used internally by Checkout Sessions, but can also be used directly
     * for custom checkout implementations.
     *
     * @param  int      $amountCents  Amount in centavos
     * @param  string   $currency     ISO currency code (e.g., 'PHP')
     * @param  int      $invoiceId    WHMCS invoice ID for metadata
     * @param  string[] $methods      Payment method types
     * @return array<string, mixed>
     */
    public function createPaymentIntent(
        int $amountCents,
        string $currency,
        int $invoiceId,
        array $methods = ['card']
    ): array {
        $payload = [
            'data' => [
                'attributes' => [
                    'amount'               => $amountCents,
                    'currency'             => strtoupper($currency),
                    'payment_method_allowed' => $methods,
                    'description'          => 'Payment for Invoice #' . $invoiceId,
                    'statement_descriptor' => 'Invoice #' . $invoiceId,
                    'metadata'             => [
                        'invoice_id' => (string) $invoiceId,
                    ],
                    'capture_type'         => 'automatic',
                ],
            ],
        ];

        return $this->post('/payment_intents', $payload);
    }

    /**
     * Retrieve a Payment Intent by ID.
     *
     * @param  string $intentId
     * @return array<string, mixed>
     */
    public function getPaymentIntent(string $intentId): array
    {
        return $this->get('/payment_intents/' . urlencode($intentId));
    }

    /**
     * Attach a Payment Method to a Payment Intent to trigger payment.
     *
     * @param  string               $intentId        Payment Intent ID
     * @param  string               $paymentMethodId Payment Method ID
     * @param  string               $returnUrl       URL to return to after 3DS
     * @param  array<string, mixed> $extra           Extra attributes
     * @return array<string, mixed>
     */
    public function attachPaymentMethod(
        string $intentId,
        string $paymentMethodId,
        string $returnUrl,
        array $extra = []
    ): array {
        $payload = [
            'data' => [
                'attributes' => array_merge([
                    'payment_method' => $paymentMethodId,
                    'return_url'     => $returnUrl,
                ], $extra),
            ],
        ];

        return $this->post('/payment_intents/' . urlencode($intentId) . '/attach', $payload);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // SOURCES (Legacy e-wallet flow)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a Source for e-wallet payments (GCash, GrabPay).
     * This is the older flow — Checkout Sessions are preferred for new integrations.
     *
     * @param  int    $amountCents
     * @param  string $currency
     * @param  string $type        'gcash' or 'grab_pay'
     * @param  int    $invoiceId
     * @param  string $successUrl
     * @param  string $failedUrl
     * @return array<string, mixed>
     */
    public function createSource(
        int $amountCents,
        string $currency,
        string $type,
        int $invoiceId,
        string $successUrl,
        string $failedUrl
    ): array {
        $payload = [
            'data' => [
                'attributes' => [
                    'amount'   => $amountCents,
                    'currency' => strtoupper($currency),
                    'type'     => $type,
                    'redirect' => [
                        'success' => $successUrl,
                        'failed'  => $failedUrl,
                    ],
                    'billing'  => [],
                    'metadata' => [
                        'invoice_id' => (string) $invoiceId,
                    ],
                ],
            ],
        ];

        return $this->post('/sources', $payload);
    }

    /**
     * Create a Payment from a chargeable Source.
     * Called when source.chargeable webhook fires.
     *
     * @param  string $sourceId
     * @param  int    $amountCents
     * @param  string $currency
     * @param  int    $invoiceId
     * @return array<string, mixed>
     */
    public function createPaymentFromSource(
        string $sourceId,
        int $amountCents,
        string $currency,
        int $invoiceId
    ): array {
        $payload = [
            'data' => [
                'attributes' => [
                    'amount'      => $amountCents,
                    'currency'    => strtoupper($currency),
                    'source'      => [
                        'id'   => $sourceId,
                        'type' => 'source',
                    ],
                    'description' => 'Payment for Invoice #' . $invoiceId,
                    'metadata'    => [
                        'invoice_id' => (string) $invoiceId,
                    ],
                ],
            ],
        ];

        return $this->post('/payments', $payload);
    }

    /**
     * Retrieve a Payment by ID.
     *
     * @param  string $paymentId
     * @return array<string, mixed>
     */
    public function getPayment(string $paymentId): array
    {
        return $this->get('/payments/' . urlencode($paymentId));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // REFUNDS
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Create a Refund for a completed payment.
     *
     * PayMongo supports full and partial refunds for:
     * - Card payments
     * - Some e-wallet payments (GCash, Maya)
     *
     * Note: Not all payment methods support refunds via API.
     * Bank transfers may require manual processing.
     *
     * @param  string $paymentId     PayMongo payment ID to refund
     * @param  float  $amount        Refund amount in currency units (not centavos)
     * @param  string $currency      ISO currency code
     * @param  string $reason        Refund reason
     * @param  string $notes         Additional notes
     * @return array<string, mixed>
     */
    public function createRefund(
        string $paymentId,
        float $amount,
        string $currency,
        string $reason = 'requested_by_customer',
        string $notes = ''
    ): array {
        $amountCents = (int) round($amount * 100);

        $payload = [
            'data' => [
                'attributes' => [
                    'amount'     => $amountCents,
                    'payment_id' => $paymentId,
                    'reason'     => $reason,
                    'notes'      => $notes ?: 'WHMCS admin refund',
                    'metadata'   => [
                        'refund_source' => 'whmcs',
                    ],
                ],
            ],
        ];

        $this->logger->info('Creating refund', [
            'payment_id'  => $paymentId,
            'amount'      => $amountCents,
            'currency'    => $currency,
        ]);

        return $this->post('/refunds', $payload);
    }

    /**
     * Retrieve a Refund by ID.
     *
     * @param  string $refundId
     * @return array<string, mixed>
     */
    public function getRefund(string $refundId): array
    {
        return $this->get('/refunds/' . urlencode($refundId));
    }

    // ─────────────────────────────────────────────────────────────────────────
    // WEBHOOK MANAGEMENT
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Register a webhook endpoint with PayMongo.
     *
     * @param  string   $url     Webhook endpoint URL
     * @param  string[] $events  List of event types to subscribe to
     * @return array<string, mixed>
     */
    public function createWebhook(string $url, array $events): array
    {
        $payload = [
            'data' => [
                'attributes' => [
                    'url'    => $url,
                    'events' => $events,
                ],
            ],
        ];

        return $this->post('/webhooks', $payload);
    }

    /**
     * List all registered webhooks.
     *
     * @return array<string, mixed>
     */
    public function listWebhooks(): array
    {
        return $this->get('/webhooks');
    }

    /**
     * Enable a webhook that was disabled.
     *
     * @param  string $webhookId
     * @return array<string, mixed>
     */
    public function enableWebhook(string $webhookId): array
    {
        return $this->post('/webhooks/' . urlencode($webhookId) . '/enable', []);
    }

    /**
     * Disable a webhook.
     *
     * @param  string $webhookId
     * @return array<string, mixed>
     */
    public function disableWebhook(string $webhookId): array
    {
        return $this->post('/webhooks/' . urlencode($webhookId) . '/disable', []);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // HTTP TRANSPORT
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Make a GET request to the PayMongo API.
     *
     * @param  string $endpoint
     * @return array<string, mixed>
     * @throws \RuntimeException
     */
    private function get(string $endpoint): array
    {
        return $this->request('GET', $endpoint, []);
    }

    /**
     * Make a POST request to the PayMongo API.
     *
     * @param  string               $endpoint
     * @param  array<string, mixed> $payload
     * @return array<string, mixed>
     * @throws \RuntimeException
     */
    private function post(string $endpoint, array $payload): array
    {
        return $this->request('POST', $endpoint, $payload);
    }

    /**
     * Execute an HTTP request to the PayMongo API.
     *
     * Authentication: HTTP Basic Auth
     * - Username: Secret Key
     * - Password: (empty)
     * PayMongo encodes this as: base64(secretKey + ':')
     *
     * @param  string               $method    HTTP method
     * @param  string               $endpoint  API endpoint path
     * @param  array<string, mixed> $payload   Request body
     * @return array<string, mixed>
     * @throws \RuntimeException    On network error, HTTP error, or invalid response
     */
    private function request(string $method, string $endpoint, array $payload): array
    {
        $url     = self::API_BASE . $endpoint;
        $authKey = base64_encode($this->secretKey . ':');

        $headers = [
            'Authorization: Basic ' . $authKey,
            'Content-Type: application/json',
            'Accept: application/json',
        ];

        $this->logger->debug('API Request', [
            'method'   => $method,
            'endpoint' => $endpoint,
            'payload'  => $this->sanitizeForLog($payload),
        ]);

        $curl = curl_init();

        $curlOptions = [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_USERAGENT      => 'WHMCS-PayMongo/1.0.0',
        ];

        if ($method === 'POST') {
            $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE);
            if ($jsonPayload === false) {
                throw new \RuntimeException('Failed to encode request payload as JSON');
            }
            $curlOptions[CURLOPT_POST]       = true;
            $curlOptions[CURLOPT_POSTFIELDS] = $jsonPayload;
        } elseif ($method !== 'GET') {
            $curlOptions[CURLOPT_CUSTOMREQUEST] = $method;
        }

        curl_setopt_array($curl, $curlOptions);

        $responseBody = curl_exec($curl);
        $httpStatus   = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $curlError    = curl_error($curl);
        $curlErrno    = curl_errno($curl);

        curl_close($curl);

        // Handle cURL errors (network failure, timeout, SSL error)
        if ($curlErrno !== 0) {
            $this->logger->error('cURL error', [
                'errno'    => $curlErrno,
                'error'    => $curlError,
                'endpoint' => $endpoint,
            ]);
            throw new \RuntimeException(
                "PayMongo API connection failed: {$curlError} (errno {$curlErrno})"
            );
        }

        if ($responseBody === false) {
            throw new \RuntimeException('PayMongo API returned empty response');
        }

        // Parse JSON response
        $decoded = json_decode((string) $responseBody, true);
        if (!is_array($decoded)) {
            $this->logger->error('Invalid JSON response', [
                'status'   => $httpStatus,
                'body'     => substr((string) $responseBody, 0, 500),
                'endpoint' => $endpoint,
            ]);
            throw new \RuntimeException(
                "PayMongo API returned invalid JSON (HTTP {$httpStatus})"
            );
        }

        $this->logger->debug('API Response', [
            'status'   => $httpStatus,
            'endpoint' => $endpoint,
            'response' => $this->sanitizeForLog($decoded),
        ]);

        // Handle API errors (4xx, 5xx)
        if ($httpStatus >= 400) {
            $errorMessage = $this->extractErrorMessage($decoded);
            $this->logger->error('API error response', [
                'status'  => $httpStatus,
                'message' => $errorMessage,
                'decoded' => $decoded,
            ]);
            throw new \RuntimeException(
                "PayMongo API error (HTTP {$httpStatus}): {$errorMessage}"
            );
        }

        return $decoded;
    }

    /**
     * Extract a human-readable error message from a PayMongo error response.
     *
     * @param  array<string, mixed> $response
     * @return string
     */
    private function extractErrorMessage(array $response): string
    {
        if (isset($response['errors']) && is_array($response['errors'])) {
            $messages = [];
            foreach ($response['errors'] as $error) {
                $messages[] = ($error['detail'] ?? $error['code'] ?? 'Unknown error');
            }
            return implode('; ', $messages);
        }

        return $response['message'] ?? $response['error'] ?? 'Unknown API error';
    }

    /**
     * Remove sensitive data from payloads before logging.
     *
     * @param  array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function sanitizeForLog(array $data): array
    {
        $sensitiveKeys = ['card_number', 'cvv', 'exp_month', 'exp_year', 'number'];
        $sanitized     = $data;

        array_walk_recursive($sanitized, function (&$value, $key) use ($sensitiveKeys): void {
            if (in_array(strtolower((string) $key), $sensitiveKeys, true)) {
                $value = '***REDACTED***';
            }
        });

        return $sanitized;
    }
}
