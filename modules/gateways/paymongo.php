<?php

/**
 * PayMongo Payment Gateway for WHMCS
 *
 * Integrates PayMongo's Payment Intent workflow into WHMCS.
 *
 * WHY PAYMENT INTENTS?
 * PayMongo's Payment Intent workflow is the recommended approach for server-side
 * payment initiation. It provides a secure, PCI-compliant way to handle card payments
 * and alternative payment methods (GCash, Maya, GrabPay, etc.) without exposing
 * sensitive card data to your servers. The Intent is created server-side, then
 * the customer completes payment on a hosted or embedded checkout.
 *
 * WHY WEBHOOKS ARE REQUIRED?
 * Many PayMongo payment methods (GCash, Maya, bank transfers, QR payments) are
 * ASYNCHRONOUS — the customer completes payment outside your browser session
 * (e.g., in a banking app). Webhooks are the only reliable way to receive real-time
 * payment confirmation for these methods. Polling the API is unreliable and
 * resource-intensive. Webhooks ensure WHMCS invoices are updated immediately
 * when payment is confirmed, even if the customer closes their browser.
 *
 * HOW WHMCS CALLBACK FLOW WORKS:
 * 1. Customer clicks "Pay Now" → paymongo_link() creates a PayMongo Checkout Session
 * 2. Customer is redirected to PayMongo hosted checkout
 * 3. On success, customer is redirected back to /modules/gateways/callback/paymongo.php
 * 4. The callback validates the session, calls addInvoicePayment(), marks invoice paid
 * 5. Simultaneously, PayMongo sends webhook events to the same callback endpoint
 * 6. Webhooks handle async payment methods and serve as a fallback for redirect failures
 *
 * @package    WHMCS PayMongo Gateway
 * @author     PayMongo WHMCS Integration
 * @version    1.0.0
 * @license    MIT
 */

declare(strict_types=1);

// WHMCS requires these includes for gateway modules
if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

// Autoload our library classes
require_once __DIR__ . '/lib/PayMongoClient.php';
require_once __DIR__ . '/lib/WebhookVerifier.php';
require_once __DIR__ . '/lib/PayMongoLogger.php';

use WHMCS\PayMongo\PayMongoClient;
use WHMCS\PayMongo\WebhookVerifier;
use WHMCS\PayMongo\PayMongoLogger;

/**
 * Define gateway metadata.
 * WHMCS reads this to display the gateway in the admin panel.
 *
 * @return array<string, mixed>
 */
function paymongo_MetaData(): array
{
    return [
        'DisplayName'                => 'PayMongo',
        'APIVersion'                 => '1.1',
        'DisableLocalCreditCardForm' => true,  // We use PayMongo's hosted checkout
        'languageOverride'           => [],
    ];
}

/**
 * Define admin-configurable settings.
 * These appear in WHMCS Admin → Setup → Payment Gateways → PayMongo.
 *
 * @return array<string, mixed>
 */
function paymongo_config(): array
{
    return [
        'FriendlyName' => [
            'Type'  => 'System',
            'Value' => 'PayMongo',
        ],
        'public_key' => [
            'FriendlyName' => 'Public Key',
            'Type'         => 'text',
            'Size'         => '50',
            'Default'      => '',
            'Description'  => 'Your PayMongo Public Key (pk_live_... or pk_test_...)',
        ],
        'secret_key' => [
            'FriendlyName' => 'Secret Key',
            'Type'         => 'password',
            'Size'         => '50',
            'Default'      => '',
            'Description'  => 'Your PayMongo Secret Key (sk_live_... or sk_test_...)',
        ],
        'webhook_secret' => [
            'FriendlyName' => 'Webhook Secret Key',
            'Type'         => 'password',
            'Size'         => '80',
            'Default'      => '',
            'Description'  => 'Webhook secret from your PayMongo dashboard (whsec_...)',
        ],
        'test_mode' => [
            'FriendlyName' => 'Test / Sandbox Mode',
            'Type'         => 'yesno',
            'Description'  => 'Enable to use PayMongo test keys and sandbox environment',
        ],
        'enable_cards' => [
            'FriendlyName' => 'Enable Credit/Debit Cards',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept Visa, Mastercard, and other cards',
        ],
        'enable_gcash' => [
            'FriendlyName' => 'Enable GCash',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept GCash payments',
        ],
        'enable_maya' => [
            'FriendlyName' => 'Enable Maya',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept Maya (PayMaya) payments',
        ],
        'enable_grabpay' => [
            'FriendlyName' => 'Enable GrabPay',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept GrabPay payments',
        ],
        'enable_dob' => [
            'FriendlyName' => 'Enable Bank Transfers (DOB)',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept Direct Online Banking (BPI, UnionBank, etc.)',
        ],
        'enable_qrph' => [
            'FriendlyName' => 'Enable QR Ph',
            'Type'         => 'yesno',
            'Default'      => 'yes',
            'Description'  => 'Accept QR Ph payments (InstaPay QR)',
        ],
        'debug_logging' => [
            'FriendlyName' => 'Enable Debug Logging',
            'Type'         => 'yesno',
            'Description'  => 'Log all API requests and responses for debugging',
        ],
        'description' => [
            'FriendlyName' => 'Payment Description',
            'Type'         => 'text',
            'Size'         => '100',
            'Default'      => 'Payment for Invoice #{invoice_id}',
            'Description'  => 'Description shown on PayMongo checkout. Use {invoice_id} as placeholder.',
        ],
    ];
}

/**
 * Payment link / redirect generation.
 *
 * This function is called by WHMCS when rendering the payment button on the
 * invoice page. It creates a PayMongo Checkout Session and returns either:
 * - A redirect (for hosted checkout)
 * - An HTML button that redirects to the hosted checkout URL
 *
 * @param  array<string, mixed> $params  WHMCS gateway parameters
 * @return string HTML output for the payment button
 */
function paymongo_link(array $params): string
{
    // Extract WHMCS parameters
    $invoiceId   = (int) $params['invoiceid'];
    $amount      = (float) $params['amount'];
    $currencyCode = strtoupper((string) $params['currency']);
    $clientEmail = htmlspecialchars((string) $params['clientdetails']['email'], ENT_QUOTES, 'UTF-8');
    $clientName  = htmlspecialchars(
        trim($params['clientdetails']['firstname'] . ' ' . $params['clientdetails']['lastname']),
        ENT_QUOTES,
        'UTF-8'
    );

    // PayMongo primarily supports PHP; validate currency
    if ($currencyCode !== 'PHP') {
        return '<div class="alert alert-warning">PayMongo only supports PHP (Philippine Peso). '
            . 'Please contact support to change your billing currency.</div>';
    }

    // Build callback URLs
    $systemUrl   = rtrim((string) $params['systemurl'], '/');
    $callbackUrl = $systemUrl . '/modules/gateways/callback/paymongo.php';
    $successUrl  = $callbackUrl . '?action=success&invoiceid=' . $invoiceId
        . '&token=' . paymongo_generateToken($invoiceId, $params['secret_key']);
    $cancelUrl   = $callbackUrl . '?action=cancel&invoiceid=' . $invoiceId;
    $failUrl     = $callbackUrl . '?action=fail&invoiceid=' . $invoiceId;

    // Build enabled payment methods list
    $paymentMethods = paymongo_getEnabledMethods($params);

    if (empty($paymentMethods)) {
        return '<div class="alert alert-danger">No payment methods are enabled. '
            . 'Please contact the site administrator.</div>';
    }

    // Replace description placeholder
    $description = str_replace(
        '{invoice_id}',
        (string) $invoiceId,
        (string) ($params['description'] ?? 'Payment for Invoice #{invoice_id}')
    );

    try {
        $client = new PayMongoClient(
            (string) $params['secret_key'],
            (string) $params['public_key'],
            $params['test_mode'] === 'on',
            $params['debug_logging'] === 'on'
        );

        // Create a Checkout Session (PayMongo's hosted payment page)
        // This is preferred over raw Payment Intents for multi-method support
        $session = $client->createCheckoutSession([
            'invoice_id'      => $invoiceId,
            'amount'          => $amount,
            'currency'        => $currencyCode,
            'description'     => $description,
            'client_email'    => $clientEmail,
            'client_name'     => $clientName,
            'payment_methods' => $paymentMethods,
            'success_url'     => $successUrl,
            'cancel_url'      => $cancelUrl,
            'fail_url'        => $failUrl,
        ]);

        if (!isset($session['data']['attributes']['checkout_url'])) {
            throw new \RuntimeException('Invalid checkout session response from PayMongo');
        }

        $checkoutUrl  = htmlspecialchars($session['data']['attributes']['checkout_url'], ENT_QUOTES, 'UTF-8');
        $sessionId    = htmlspecialchars($session['data']['id'], ENT_QUOTES, 'UTF-8');

        // Store session ID for webhook correlation
        paymongo_storeSessionMapping($invoiceId, $sessionId, $session['data']['attributes']['payment_intent']['id'] ?? '');

        // Return styled payment button
        return paymongo_renderPayButton($checkoutUrl, $paymentMethods, $params);

    } catch (\Exception $e) {
        $logger = new PayMongoLogger($params['debug_logging'] === 'on');
        $logger->error('Checkout session creation failed', [
            'invoice_id' => $invoiceId,
            'error'      => $e->getMessage(),
        ]);

        return '<div class="alert alert-danger">'
            . '<strong>Payment Error:</strong> Unable to initialize payment. '
            . 'Please try again or contact support. (Ref: INV-' . $invoiceId . ')'
            . '</div>';
    }
}

/**
 * Refund a transaction via PayMongo.
 *
 * Called when an admin issues a refund from the WHMCS admin panel.
 * PayMongo supports refunds for card payments and some e-wallets.
 *
 * @param  array<string, mixed> $params
 * @return array<string, string>
 */
function paymongo_refund(array $params): array
{
    $transactionId = (string) $params['transid'];
    $refundAmount  = (float) $params['amount'];
    $currencyCode  = strtoupper((string) $params['currency']);

    try {
        $client = new PayMongoClient(
            (string) $params['secret_key'],
            (string) $params['public_key'],
            $params['test_mode'] === 'on',
            $params['debug_logging'] === 'on'
        );

        $refund = $client->createRefund($transactionId, $refundAmount, $currencyCode);

        if (isset($refund['data']['id'])) {
            return [
                'status'  => 'success',
                'rawdata' => json_encode($refund),
                'transid' => $refund['data']['id'],
            ];
        }

        return [
            'status'  => 'error',
            'rawdata' => 'Refund failed: ' . json_encode($refund),
        ];

    } catch (\Exception $e) {
        return [
            'status'  => 'error',
            'rawdata' => 'Refund exception: ' . $e->getMessage(),
        ];
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// HELPER FUNCTIONS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Build list of enabled PayMongo payment method types from admin config.
 *
 * @param  array<string, mixed> $params
 * @return string[]
 */
function paymongo_getEnabledMethods(array $params): array
{
    $methodMap = [
        'enable_cards'   => 'card',
        'enable_gcash'   => 'gcash',
        'enable_maya'    => 'paymaya',
        'enable_grabpay' => 'grab_pay',
        'enable_dob'     => 'dob',
        'enable_qrph'    => 'qrph',
    ];

    $enabled = [];
    foreach ($methodMap as $configKey => $methodType) {
        if (isset($params[$configKey]) && $params[$configKey] === 'on') {
            $enabled[] = $methodType;
        }
    }

    return $enabled;
}

/**
 * Generate a HMAC-based security token to validate return URLs.
 * This prevents users from faking successful payment callbacks.
 *
 * @param  int    $invoiceId
 * @param  string $secretKey
 * @return string
 */
function paymongo_generateToken(int $invoiceId, string $secretKey): string
{
    return hash_hmac('sha256', 'invoice_' . $invoiceId . '_paymongo', $secretKey);
}

/**
 * Validate a return URL token.
 *
 * @param  int    $invoiceId
 * @param  string $token
 * @param  string $secretKey
 * @return bool
 */
function paymongo_validateToken(int $invoiceId, string $token, string $secretKey): bool
{
    $expected = paymongo_generateToken($invoiceId, $secretKey);
    return hash_equals($expected, $token);
}

/**
 * Store checkout session → invoice mapping in WHMCS gateway log table.
 * This allows webhook handlers to look up the invoice ID from a session ID.
 *
 * @param  int    $invoiceId
 * @param  string $sessionId
 * @param  string $paymentIntentId
 * @return void
 */
function paymongo_storeSessionMapping(int $invoiceId, string $sessionId, string $paymentIntentId): void
{
    // Use WHMCS tblgatewaylog or a custom approach via logTransaction
    // We'll use the mod_paymongo_sessions custom table (created during install)
    try {
        $pdo = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'INSERT INTO mod_paymongo_sessions 
             (invoice_id, session_id, payment_intent_id, created_at) 
             VALUES (?, ?, ?, NOW())
             ON DUPLICATE KEY UPDATE 
             session_id = VALUES(session_id),
             payment_intent_id = VALUES(payment_intent_id),
             created_at = NOW()'
        );
        $stmt->execute([$invoiceId, $sessionId, $paymentIntentId]);
    } catch (\Exception $e) {
        // Non-fatal — webhook will still process via session_id lookup
        error_log('[PayMongo] Failed to store session mapping: ' . $e->getMessage());
    }
}

/**
 * Get a PDO database connection using WHMCS config.
 *
 * @return \PDO
 */
function paymongo_getDbConnection(): \PDO
{
    // Use WHMCS Capsule if available (WHMCS v7+)
    if (class_exists('\\WHMCS\\Database\\Capsule')) {
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        return $pdo;
    }

    // Fallback: read WHMCS configuration.php
    global $db_host, $db_username, $db_password, $db_name;
    $dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
    return new \PDO($dsn, $db_username, $db_password, [
        \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]);
}

/**
 * Render the styled payment button/widget for the invoice page.
 *
 * @param  string               $checkoutUrl
 * @param  string[]             $methods
 * @param  array<string, mixed> $params
 * @return string HTML
 */
function paymongo_renderPayButton(string $checkoutUrl, array $methods, array $params): string
{
    $methodLabels = [
        'card'     => '💳 Credit/Debit Card',
        'gcash'    => '📱 GCash',
        'paymaya'  => '📱 Maya',
        'grab_pay' => '🟢 GrabPay',
        'dob'      => '🏦 Online Banking',
        'qrph'     => '📷 QR Ph',
    ];

    $methodList = '';
    foreach ($methods as $method) {
        if (isset($methodLabels[$method])) {
            $methodList .= '<span class="paymongo-method-badge">'
                . htmlspecialchars($methodLabels[$method], ENT_QUOTES, 'UTF-8')
                . '</span>';
        }
    }

    $testBadge = ($params['test_mode'] === 'on')
        ? '<div class="paymongo-test-badge">🧪 TEST MODE</div>'
        : '';

    return <<<HTML
<div class="paymongo-widget">
    <style>
        .paymongo-widget {
            border: 1px solid #e0e0e0;
            border-radius: 8px;
            padding: 20px;
            max-width: 480px;
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
        }
        .paymongo-logo {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 16px;
        }
        .paymongo-logo img {
            height: 28px;
        }
        .paymongo-logo span {
            font-size: 18px;
            font-weight: 600;
            color: #1a1a2e;
        }
        .paymongo-methods {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 16px;
        }
        .paymongo-method-badge {
            background: #f0f4ff;
            border: 1px solid #c7d7fd;
            border-radius: 20px;
            padding: 4px 10px;
            font-size: 12px;
            color: #3b5bdb;
        }
        .paymongo-btn {
            display: block;
            width: 100%;
            background: #0069ff;
            color: #fff !important;
            border: none;
            border-radius: 6px;
            padding: 14px 20px;
            font-size: 16px;
            font-weight: 600;
            text-align: center;
            text-decoration: none !important;
            cursor: pointer;
            transition: background 0.2s;
            box-sizing: border-box;
        }
        .paymongo-btn:hover { background: #0050cc; }
        .paymongo-secure {
            font-size: 11px;
            color: #888;
            text-align: center;
            margin-top: 10px;
        }
        .paymongo-test-badge {
            background: #fff3cd;
            border: 1px solid #ffc107;
            border-radius: 4px;
            padding: 4px 8px;
            font-size: 11px;
            color: #856404;
            margin-bottom: 12px;
            display: inline-block;
        }
    </style>
    {$testBadge}
    <div class="paymongo-logo">
        <span>Pay with PayMongo</span>
    </div>
    <div class="paymongo-methods">
        {$methodList}
    </div>
    <a href="{$checkoutUrl}" class="paymongo-btn">
        Proceed to Secure Checkout →
    </a>
    <div class="paymongo-secure">
        🔒 Secured by PayMongo · PCI-DSS Compliant
    </div>
</div>
HTML;
}
