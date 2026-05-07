<?php

/**
 * PayMongo Webhook Signature Verifier
 *
 * PayMongo signs all webhook payloads using HMAC-SHA256.
 * The signature format is: t=<timestamp>,te=<test_signature>,li=<live_signature>
 *
 * VERIFICATION STEPS:
 * 1. Parse the PayMongo-Signature header to extract timestamp and signatures
 * 2. Build the signed payload string: timestamp + '.' + raw_body
 * 3. Compute HMAC-SHA256 of that string using your webhook secret
 * 4. Compare computed hash against the signature in the header (constant-time comparison)
 * 5. Optionally validate timestamp to prevent replay attacks
 *
 * WHY THIS IS CRITICAL:
 * Without signature verification, any actor on the internet can POST fake payment
 * confirmations to your callback URL, potentially marking invoices as paid without
 * actual payment. The HMAC signature proves the event genuinely came from PayMongo.
 *
 * @package    WHMCS\PayMongo
 * @version    1.0.0
 */

declare(strict_types=1);

namespace WHMCS\PayMongo;

/**
 * WebhookVerifier
 *
 * Verifies that incoming webhook requests are genuinely from PayMongo
 * by validating the HMAC-SHA256 signature in the PayMongo-Signature header.
 */
class WebhookVerifier
{
    /**
     * Maximum age of a webhook event in seconds (5 minutes).
     * Events older than this are rejected to prevent replay attacks.
     */
    private const MAX_AGE_SECONDS = 300;

    private string $webhookSecret;
    private bool   $enforceTimestamp;

    /**
     * @param  string $webhookSecret    Webhook signing secret from PayMongo dashboard
     * @param  bool   $enforceTimestamp Whether to enforce timestamp freshness check
     */
    public function __construct(string $webhookSecret, bool $enforceTimestamp = true)
    {
        $this->webhookSecret    = $webhookSecret;
        $this->enforceTimestamp = $enforceTimestamp;
    }

    /**
     * Verify a webhook request signature.
     *
     * @param  string $rawBody   The raw, unmodified request body
     * @param  string $signature The value of the PayMongo-Signature header
     * @return bool
     */
    public function verify(string $rawBody, string $signature): bool
    {
        if (empty($signature)) {
            return false;
        }

        if (empty($rawBody)) {
            return false;
        }

        // Parse signature header components
        $components = $this->parseSignatureHeader($signature);
        if ($components === null) {
            return false;
        }

        ['timestamp' => $timestamp, 'signatures' => $signatures] = $components;

        // Validate timestamp freshness (prevent replay attacks)
        if ($this->enforceTimestamp && !$this->isTimestampFresh((int) $timestamp)) {
            return false;
        }

        // Build the string that was signed: "{timestamp}.{raw_body}"
        $signedPayload = $timestamp . '.' . $rawBody;

        // Compute expected HMAC-SHA256 signature
        $expectedSignature = hash_hmac('sha256', $signedPayload, $this->webhookSecret);

        // Compare against each provided signature using constant-time comparison
        // PayMongo may provide both 'te' (test) and 'li' (live) signatures
        foreach ($signatures as $providedSignature) {
            if (hash_equals($expectedSignature, $providedSignature)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse the PayMongo-Signature header into its component parts.
     *
     * Header format: t=<timestamp>,te=<test_sig>,li=<live_sig>
     * or:            t=<timestamp>,v1=<sig>
     *
     * @param  string $header
     * @return array{timestamp: string, signatures: string[]}|null
     */
    private function parseSignatureHeader(string $header): ?array
    {
        $timestamp  = '';
        $signatures = [];

        $parts = explode(',', $header);

        foreach ($parts as $part) {
            $part = trim($part);
            if (empty($part) || !str_contains($part, '=')) {
                continue;
            }

            // Split on first '=' only (signature values may contain '=')
            $eqPos = strpos($part, '=');
            $key   = substr($part, 0, $eqPos);
            $value = substr($part, $eqPos + 1);

            switch ($key) {
                case 't':
                    $timestamp = $value;
                    break;

                case 'te':   // Test environment signature
                case 'li':   // Live environment signature
                case 'v1':   // Alternative signature key
                    if (!empty($value)) {
                        $signatures[] = $value;
                    }
                    break;
            }
        }

        if (empty($timestamp) || empty($signatures)) {
            return null;
        }

        return [
            'timestamp'  => $timestamp,
            'signatures' => $signatures,
        ];
    }

    /**
     * Check if a webhook timestamp is within the acceptable freshness window.
     *
     * @param  int $timestamp Unix timestamp from the webhook header
     * @return bool
     */
    private function isTimestampFresh(int $timestamp): bool
    {
        if ($timestamp <= 0) {
            return false;
        }

        $age = abs(time() - $timestamp);
        return $age <= self::MAX_AGE_SECONDS;
    }

    /**
     * Extract the raw body and signature from a PSR-7 style request.
     * Helper method for frameworks that abstract HTTP requests.
     *
     * @param  string $rawBody   Raw request body
     * @param  array<string, string[]> $headers  Request headers
     * @return bool
     */
    public function verifyFromHeaders(string $rawBody, array $headers): bool
    {
        $signatureHeader = '';

        // Headers may be stored with different casing
        foreach ($headers as $name => $values) {
            if (strtolower($name) === 'paymongo-signature') {
                $signatureHeader = is_array($values) ? implode(',', $values) : (string) $values;
                break;
            }
        }

        return $this->verify($rawBody, $signatureHeader);
    }
}
