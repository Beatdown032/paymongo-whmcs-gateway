<?php

/**
 * PayMongo WHMCS Callback Handler
 *
 * This file handles TWO types of incoming requests:
 *
 * 1. CUSTOMER RETURN (GET requests):
 *    After checkout, PayMongo redirects the customer back here with ?action=success|fail|cancel
 *    We verify the session, mark the invoice paid, then redirect to WHMCS invoice page.
 *
 * 2. WEBHOOK EVENTS (POST requests with X-PayMongo-Signature header):
 *    PayMongo sends signed HTTP POST requests for async payment events.
 *    WHY WEBHOOKS? E-wallets like GCash/Maya complete payment OUTSIDE the browser —
 *    the customer scans a QR or opens their app. We can't rely on the return redirect
 *    to always fire. Webhooks guarantee we receive payment confirmation regardless.
 *
 * WHMCS CALLBACK ARCHITECTURE:
 * - Include WHMCS init file to access helper functions
 * - Use checkCbInvoiceID() to validate the invoice exists and belongs to a client
 * - Use checkCbTransID() to prevent duplicate transaction processing
 * - Use addInvoicePayment() to mark the invoice as paid in WHMCS
 * - Use logTransaction() to record the raw gateway response
 *
 * @package    WHMCS PayMongo Gateway
 * @version    1.0.0
 */

declare(strict_types=1);

// Load WHMCS environment — required for all gateway callbacks
require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

// Load our library classes
require_once __DIR__ . '/../lib/PayMongoClient.php';
require_once __DIR__ . '/../lib/WebhookVerifier.php';
require_once __DIR__ . '/../lib/PayMongoLogger.php';

use WHMCS\PayMongo\PayMongoClient;
use WHMCS\PayMongo\WebhookVerifier;
use WHMCS\PayMongo\PayMongoLogger;

// Retrieve the configured gateway parameters from WHMCS
$gatewayModuleName = 'paymongo';
$gatewayParams     = getGatewayVariables($gatewayModuleName);

// Abort if gateway is not active/configured
if (!$gatewayParams['type']) {
    logTransaction($gatewayModuleName, ['error' => 'Gateway not configured'], 'Module Not Active');
    die('PayMongo gateway is not configured.');
}

$logger = new PayMongoLogger($gatewayParams['debug_logging'] === 'on');
$requestMethod = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ─────────────────────────────────────────────────────────────────────────────
// ROUTE: Webhook (POST with PayMongo signature header)
// ─────────────────────────────────────────────────────────────────────────────
if ($requestMethod === 'POST') {
    handleWebhookRequest($gatewayParams, $logger);
    exit;
}

// ─────────────────────────────────────────────────────────────────────────────
// ROUTE: Customer Return (GET request from PayMongo redirect)
// ─────────────────────────────────────────────────────────────────────────────
if ($requestMethod === 'GET') {
    handleReturnRequest($gatewayParams, $logger);
    exit;
}

http_response_code(405);
die('Method Not Allowed');

// ═════════════════════════════════════════════════════════════════════════════
// WEBHOOK HANDLER
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Process incoming PayMongo webhook events.
 *
 * PayMongo signs all webhook payloads using HMAC-SHA256 with your webhook secret.
 * We MUST verify this signature before processing to prevent spoofed requests.
 *
 * Supported events:
 * - payment.paid              → Payment completed (cards, some e-wallets)
 * - payment.failed            → Payment failed or declined
 * - source.chargeable         → Source became chargeable (deprecated flow)
 * - checkout_session.payment.paid → Checkout session payment confirmed
 *
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return void
 */
function handleWebhookRequest(array $gatewayParams, PayMongoLogger $logger): void
{
    // Read raw request body BEFORE any parsing
    $rawBody = file_get_contents('php://input');
    if ($rawBody === false || $rawBody === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Empty request body']);
        return;
    }

    $webhookSecret = (string) ($gatewayParams['webhook_secret'] ?? '');
    $signature     = $_SERVER['HTTP_PAYMONGO_SIGNATURE'] ?? '';

    $logger->debug('Webhook received', [
        'signature_present' => !empty($signature),
        'body_length'       => strlen($rawBody),
        'ip'                => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
    ]);

    // ── Verify webhook signature ──────────────────────────────────────────
    if (!empty($webhookSecret)) {
        $verifier = new WebhookVerifier($webhookSecret);
        if (!$verifier->verify($rawBody, $signature)) {
            $logger->warning('Webhook signature verification failed', [
                'signature' => substr($signature, 0, 30) . '...',
            ]);
            http_response_code(401);
            echo json_encode(['error' => 'Invalid signature']);
            return;
        }
        $logger->debug('Webhook signature verified successfully');
    } else {
        $logger->warning('Webhook secret not configured — skipping signature verification');
    }

    // ── Parse payload ─────────────────────────────────────────────────────
    $payload = json_decode($rawBody, true);
    if (!is_array($payload) || !isset($payload['data']['type'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid payload structure']);
        return;
    }

    $eventType = (string) $payload['data']['type'];
    $eventId   = (string) ($payload['data']['id'] ?? '');

    $logger->info('Processing webhook event', [
        'event_type' => $eventType,
        'event_id'   => $eventId,
    ]);

    // ── Idempotency check — prevent duplicate processing ──────────────────
    if (paymongo_isEventProcessed($eventId)) {
        $logger->info('Webhook event already processed, skipping', ['event_id' => $eventId]);
        http_response_code(200);
        echo json_encode(['status' => 'already_processed']);
        return;
    }

    // ── Dispatch event ────────────────────────────────────────────────────
    $result = false;
    switch ($eventType) {
        case 'payment.paid':
            $result = handlePaymentPaidEvent($payload, $gatewayParams, $logger);
            break;

        case 'payment.failed':
            $result = handlePaymentFailedEvent($payload, $gatewayParams, $logger);
            break;

        case 'checkout_session.payment.paid':
            $result = handleCheckoutSessionPaidEvent($payload, $gatewayParams, $logger);
            break;

        case 'source.chargeable':
            $result = handleSourceChargeableEvent($payload, $gatewayParams, $logger);
            break;

        default:
            $logger->info('Unhandled webhook event type', ['event_type' => $eventType]);
            http_response_code(200);
            echo json_encode(['status' => 'unhandled_event']);
            return;
    }

    // ── Mark event as processed ───────────────────────────────────────────
    if ($result) {
        paymongo_markEventProcessed($eventId, $eventType);
    }

    http_response_code(200);
    echo json_encode(['status' => $result ? 'processed' : 'error']);
}

/**
 * Handle payment.paid webhook event.
 * This fires when a payment is confirmed via card or direct payment method.
 *
 * @param  array<string, mixed> $payload
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function handlePaymentPaidEvent(array $payload, array $gatewayParams, PayMongoLogger $logger): bool
{
    $attributes    = $payload['data']['attributes'] ?? [];
    $paymentId     = (string) ($payload['data']['id'] ?? '');
    $amountCents   = (int) ($attributes['amount'] ?? 0);
    $currency      = strtoupper((string) ($attributes['currency'] ?? 'PHP'));
    $status        = (string) ($attributes['status'] ?? '');
    $paymentMethod = (string) ($attributes['source']['type'] ?? $attributes['payment_method_type'] ?? 'unknown');

    // Extract invoice ID from payment metadata
    $invoiceId = (int) ($attributes['metadata']['invoice_id']
        ?? $attributes['description_metadata']['invoice_id']
        ?? 0);

    if ($invoiceId === 0) {
        // Try to resolve via payment intent
        $intentId  = (string) ($attributes['payment_intent_id'] ?? '');
        $invoiceId = paymongo_lookupInvoiceByIntent($intentId);
    }

    if ($invoiceId === 0) {
        $logger->error('Could not determine invoice ID from payment.paid event', [
            'payment_id' => $paymentId,
            'attributes' => $attributes,
        ]);
        return false;
    }

    $amountDecimal = $amountCents / 100;

    $logger->info('Payment paid event', [
        'invoice_id'     => $invoiceId,
        'payment_id'     => $paymentId,
        'amount'         => $amountDecimal,
        'currency'       => $currency,
        'payment_method' => $paymentMethod,
    ]);

    return processSuccessfulPayment(
        $invoiceId,
        $paymentId,
        $amountDecimal,
        $currency,
        $paymentMethod,
        $payload,
        $gatewayParams,
        $logger
    );
}

/**
 * Handle checkout_session.payment.paid webhook event.
 * This fires when payment is completed via a Checkout Session.
 *
 * @param  array<string, mixed> $payload
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function handleCheckoutSessionPaidEvent(array $payload, array $gatewayParams, PayMongoLogger $logger): bool
{
    $attributes = $payload['data']['attributes'] ?? [];
    $sessionId  = (string) ($payload['data']['id'] ?? '');

    // Extract invoice ID from session metadata
    $invoiceId = (int) ($attributes['metadata']['invoice_id']
        ?? $attributes['reference_number']
        ?? 0);

    if ($invoiceId === 0) {
        $invoiceId = paymongo_lookupInvoiceBySession($sessionId);
    }

    if ($invoiceId === 0) {
        $logger->error('Cannot resolve invoice from checkout session', [
            'session_id' => $sessionId,
        ]);
        return false;
    }

    // Extract payment details from the nested payment intent
    $paymentIntent = $attributes['payment_intent'] ?? [];
    $payments      = $paymentIntent['attributes']['payments'] ?? [];
    $payment       = !empty($payments) ? $payments[0] : [];
    $paymentId     = (string) ($payment['id'] ?? $sessionId);
    $amountCents   = (int) ($payment['attributes']['amount'] ?? $attributes['line_items'][0]['amount'] ?? 0);

    // Sum line items if no payment amount found
    if ($amountCents === 0 && !empty($attributes['line_items'])) {
        foreach ($attributes['line_items'] as $item) {
            $amountCents += (int) ($item['amount'] ?? 0) * (int) ($item['quantity'] ?? 1);
        }
    }

    $amountDecimal = $amountCents / 100;
    $paymentMethod = (string) ($payment['attributes']['source']['type'] ?? 'checkout');
    $currency      = strtoupper((string) ($attributes['currency'] ?? 'PHP'));

    $logger->info('Checkout session paid', [
        'invoice_id'  => $invoiceId,
        'session_id'  => $sessionId,
        'payment_id'  => $paymentId,
        'amount'      => $amountDecimal,
    ]);

    return processSuccessfulPayment(
        $invoiceId,
        $paymentId,
        $amountDecimal,
        $currency,
        $paymentMethod,
        $payload,
        $gatewayParams,
        $logger
    );
}

/**
 * Handle payment.failed webhook event.
 *
 * @param  array<string, mixed> $payload
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function handlePaymentFailedEvent(array $payload, array $gatewayParams, PayMongoLogger $logger): bool
{
    $attributes = $payload['data']['attributes'] ?? [];
    $paymentId  = (string) ($payload['data']['id'] ?? '');
    $invoiceId  = (int) ($attributes['metadata']['invoice_id'] ?? 0);

    if ($invoiceId === 0) {
        $invoiceId = paymongo_lookupInvoiceByIntent(
            (string) ($attributes['payment_intent_id'] ?? '')
        );
    }

    logTransaction(
        'paymongo',
        json_encode($payload),
        'Payment Failed'
    );

    $logger->warning('Payment failed', [
        'invoice_id' => $invoiceId,
        'payment_id' => $paymentId,
        'reason'     => $attributes['last_payment_error']['message'] ?? 'Unknown',
    ]);

    return true; // Return true so we mark event as processed
}

/**
 * Handle source.chargeable webhook event (legacy e-wallet flow).
 *
 * @param  array<string, mixed> $payload
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function handleSourceChargeableEvent(array $payload, array $gatewayParams, PayMongoLogger $logger): bool
{
    // The source is chargeable — we need to create a payment against it
    $sourceId    = (string) ($payload['data']['id'] ?? '');
    $attributes  = $payload['data']['attributes'] ?? [];
    $amountCents = (int) ($attributes['amount'] ?? 0);
    $currency    = strtoupper((string) ($attributes['currency'] ?? 'PHP'));
    $invoiceId   = (int) ($attributes['metadata']['invoice_id'] ?? 0);

    if ($invoiceId === 0 || $amountCents === 0) {
        $logger->error('Cannot process source.chargeable: missing invoice_id or amount', [
            'source_id' => $sourceId,
        ]);
        return false;
    }

    try {
        $client = new PayMongoClient(
            (string) $gatewayParams['secret_key'],
            (string) $gatewayParams['public_key'],
            $gatewayParams['test_mode'] === 'on',
            $gatewayParams['debug_logging'] === 'on'
        );

        // Create the actual payment from this chargeable source
        $payment = $client->createPaymentFromSource(
            $sourceId,
            $amountCents,
            $currency,
            $invoiceId
        );

        $logger->info('Payment created from chargeable source', [
            'source_id'  => $sourceId,
            'payment_id' => $payment['data']['id'] ?? 'unknown',
        ]);

        return true;

    } catch (\Exception $e) {
        $logger->error('Failed to charge source', [
            'source_id' => $sourceId,
            'error'     => $e->getMessage(),
        ]);
        return false;
    }
}

/**
 * Core function to record a successful payment in WHMCS.
 *
 * Uses official WHMCS callback functions:
 * - checkCbInvoiceID(): Validates invoice exists and returns amount owed
 * - checkCbTransID(): Prevents duplicate transaction recording
 * - addInvoicePayment(): Records the payment and updates invoice status
 * - logTransaction(): Logs the raw gateway response for audit trail
 *
 * @param  int                  $invoiceId
 * @param  string               $transactionId
 * @param  float                $amount
 * @param  string               $currency
 * @param  string               $paymentMethod
 * @param  array<string, mixed> $rawPayload
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function processSuccessfulPayment(
    int $invoiceId,
    string $transactionId,
    float $amount,
    string $currency,
    string $paymentMethod,
    array $rawPayload,
    array $gatewayParams,
    PayMongoLogger $logger
): bool {
    // Step 1: Validate the invoice exists in WHMCS
    // checkCbInvoiceID() throws/returns false if invoice doesn't exist
    $invoiceCheck = checkCbInvoiceID($invoiceId, 'paymongo');
    if (!$invoiceCheck) {
        $logger->error('Invoice validation failed', ['invoice_id' => $invoiceId]);
        logTransaction('paymongo', json_encode($rawPayload), 'Invalid Invoice ID');
        return false;
    }

    // Step 2: Check for duplicate transaction
    // checkCbTransID() returns true if this transaction was already recorded
    $duplicateCheck = checkCbTransID($transactionId);
    if ($duplicateCheck) {
        $logger->info('Duplicate transaction detected, skipping', [
            'transaction_id' => $transactionId,
            'invoice_id'     => $invoiceId,
        ]);
        logTransaction('paymongo', json_encode($rawPayload), 'Duplicate Transaction');
        return true; // Not an error, just skip
    }

    // Step 3: Log raw transaction data for audit trail
    logTransaction('paymongo', json_encode($rawPayload), 'Successful Payment');

    // Step 4: Record the payment in WHMCS
    // addInvoicePayment(invoiceId, transactionId, amount, fee, gatewayModuleName)
    // Setting fee to 0 — adjust if you want to track PayMongo processing fees
    addInvoicePayment(
        $invoiceId,
        $transactionId,
        $amount,
        0,      // Transaction fee (0 = no fee tracking)
        'paymongo'
    );

    $logger->info('Payment recorded in WHMCS successfully', [
        'invoice_id'     => $invoiceId,
        'transaction_id' => $transactionId,
        'amount'         => $amount,
        'currency'       => $currency,
        'method'         => $paymentMethod,
    ]);

    return true;
}

// ═════════════════════════════════════════════════════════════════════════════
// CUSTOMER RETURN HANDLER
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Handle customer return from PayMongo hosted checkout.
 *
 * PayMongo redirects customers back to our success/fail/cancel URLs.
 * We verify the request, check payment status, and redirect to WHMCS invoice page.
 *
 * NOTE: We always verify payment status via API on return — NEVER trust URL parameters
 * alone as proof of payment. A user could manually type the success URL.
 *
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return void
 */
function handleReturnRequest(array $gatewayParams, PayMongoLogger $logger): void
{
    $action    = htmlspecialchars($_GET['action'] ?? 'unknown', ENT_QUOTES, 'UTF-8');
    $invoiceId = (int) ($_GET['invoiceid'] ?? 0);
    $token     = (string) ($_GET['token'] ?? '');
    $sessionId = htmlspecialchars($_GET['session_id'] ?? '', ENT_QUOTES, 'UTF-8');

    $systemUrl  = rtrim((string) $gatewayParams['systemurl'], '/');
    $invoiceUrl = $systemUrl . '/viewinvoice.php?id=' . $invoiceId;

    $logger->debug('Customer return', [
        'action'     => $action,
        'invoice_id' => $invoiceId,
        'token'      => substr($token, 0, 8) . '...',
    ]);

    if ($invoiceId === 0) {
        header('Location: ' . $systemUrl . '/clientarea.php');
        exit;
    }

    switch ($action) {
        case 'success':
            // Validate the HMAC token to ensure this return came from our checkout
            if (!paymongo_validateToken($invoiceId, $token, (string) $gatewayParams['secret_key'])) {
                $logger->warning('Invalid return token on success callback', [
                    'invoice_id' => $invoiceId,
                ]);
                // Still redirect to invoice — webhook may have already marked it paid
                header('Location: ' . $invoiceUrl . '&paymongo=unverified');
                exit;
            }

            // Verify payment with PayMongo API (don't trust redirect alone)
            $verified = verifyPaymentViaApi($invoiceId, $gatewayParams, $logger);

            if ($verified) {
                header('Location: ' . $invoiceUrl . '&paymongo=paid');
            } else {
                // Payment may be processing (async) — webhook will handle it
                header('Location: ' . $invoiceUrl . '&paymongo=processing');
            }
            break;

        case 'cancel':
            $logger->info('Payment cancelled by customer', ['invoice_id' => $invoiceId]);
            header('Location: ' . $invoiceUrl . '&paymongo=cancelled');
            break;

        case 'fail':
            $logger->info('Payment failed on checkout page', ['invoice_id' => $invoiceId]);
            header('Location: ' . $invoiceUrl . '&paymongo=failed');
            break;

        default:
            header('Location: ' . $invoiceUrl);
    }
    exit;
}

/**
 * Verify payment status by querying PayMongo API directly.
 * Called on customer return to confirm payment before redirecting.
 *
 * @param  int                  $invoiceId
 * @param  array<string, mixed> $gatewayParams
 * @param  PayMongoLogger       $logger
 * @return bool
 */
function verifyPaymentViaApi(int $invoiceId, array $gatewayParams, PayMongoLogger $logger): bool
{
    try {
        // Look up the checkout session ID stored during payment initiation
        $sessionData = paymongo_getSessionByInvoice($invoiceId);
        if (!$sessionData) {
            $logger->debug('No session found for invoice during return verification', [
                'invoice_id' => $invoiceId,
            ]);
            return false;
        }

        $client = new PayMongoClient(
            (string) $gatewayParams['secret_key'],
            (string) $gatewayParams['public_key'],
            $gatewayParams['test_mode'] === 'on',
            $gatewayParams['debug_logging'] === 'on'
        );

        $session       = $client->getCheckoutSession($sessionData['session_id']);
        $sessionStatus = $session['data']['attributes']['status'] ?? '';
        $paymentStatus = $session['data']['attributes']['payment_intent']['attributes']['status'] ?? '';

        $logger->debug('Session status on return', [
            'invoice_id'     => $invoiceId,
            'session_status' => $sessionStatus,
            'payment_status' => $paymentStatus,
        ]);

        if ($sessionStatus === 'completed' || $paymentStatus === 'succeeded') {
            // Payment confirmed — process it (idempotent, safe to call again)
            $payments = $session['data']['attributes']['payment_intent']['attributes']['payments'] ?? [];
            if (!empty($payments)) {
                $payment   = $payments[0];
                $paymentId = $payment['id'];

                // Check if already processed (webhook may have beat us)
                if (!checkCbTransID($paymentId)) {
                    $amountCents = (int) ($payment['attributes']['amount'] ?? 0);
                    processSuccessfulPayment(
                        $invoiceId,
                        $paymentId,
                        $amountCents / 100,
                        strtoupper($payment['attributes']['currency'] ?? 'PHP'),
                        $payment['attributes']['source']['type'] ?? 'card',
                        $session,
                        $gatewayParams,
                        $logger
                    );
                }
                return true;
            }
        }

        return false;

    } catch (\Exception $e) {
        $logger->error('API verification on return failed', [
            'invoice_id' => $invoiceId,
            'error'      => $e->getMessage(),
        ]);
        return false;
    }
}

// ═════════════════════════════════════════════════════════════════════════════
// DATABASE HELPER FUNCTIONS
// ═════════════════════════════════════════════════════════════════════════════

/**
 * Check if a webhook event has already been processed (idempotency).
 *
 * @param  string $eventId
 * @return bool
 */
function paymongo_isEventProcessed(string $eventId): bool
{
    if (empty($eventId)) {
        return false;
    }
    try {
        $pdo  = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT COUNT(*) FROM mod_paymongo_events WHERE event_id = ? LIMIT 1'
        );
        $stmt->execute([$eventId]);
        return (int) $stmt->fetchColumn() > 0;
    } catch (\Exception $e) {
        return false;
    }
}

/**
 * Mark a webhook event as processed.
 *
 * @param  string $eventId
 * @param  string $eventType
 * @return void
 */
function paymongo_markEventProcessed(string $eventId, string $eventType): void
{
    if (empty($eventId)) {
        return;
    }
    try {
        $pdo  = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO mod_paymongo_events (event_id, event_type, processed_at) VALUES (?, ?, NOW())'
        );
        $stmt->execute([$eventId, $eventType]);
    } catch (\Exception $e) {
        error_log('[PayMongo] Failed to mark event processed: ' . $e->getMessage());
    }
}

/**
 * Look up invoice ID from a payment intent ID.
 *
 * @param  string $intentId
 * @return int
 */
function paymongo_lookupInvoiceByIntent(string $intentId): int
{
    if (empty($intentId)) {
        return 0;
    }
    try {
        $pdo  = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT invoice_id FROM mod_paymongo_sessions WHERE payment_intent_id = ? LIMIT 1'
        );
        $stmt->execute([$intentId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    } catch (\Exception $e) {
        return 0;
    }
}

/**
 * Look up invoice ID from a checkout session ID.
 *
 * @param  string $sessionId
 * @return int
 */
function paymongo_lookupInvoiceBySession(string $sessionId): int
{
    if (empty($sessionId)) {
        return 0;
    }
    try {
        $pdo  = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT invoice_id FROM mod_paymongo_sessions WHERE session_id = ? LIMIT 1'
        );
        $stmt->execute([$sessionId]);
        return (int) ($stmt->fetchColumn() ?: 0);
    } catch (\Exception $e) {
        return 0;
    }
}

/**
 * Get session data by invoice ID.
 *
 * @param  int $invoiceId
 * @return array<string, mixed>|null
 */
function paymongo_getSessionByInvoice(int $invoiceId): ?array
{
    try {
        $pdo  = paymongo_getDbConnection();
        $stmt = $pdo->prepare(
            'SELECT * FROM mod_paymongo_sessions WHERE invoice_id = ? ORDER BY created_at DESC LIMIT 1'
        );
        $stmt->execute([$invoiceId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Exception $e) {
        return null;
    }
}

/**
 * Get a PDO database connection using WHMCS config.
 *
 * @return \PDO
 */
function paymongo_getDbConnection(): \PDO
{
    if (class_exists('\\WHMCS\\Database\\Capsule')) {
        return \WHMCS\Database\Capsule::connection()->getPdo();
    }
    global $db_host, $db_username, $db_password, $db_name;
    $dsn = "mysql:host={$db_host};dbname={$db_name};charset=utf8mb4";
    return new \PDO($dsn, $db_username, $db_password, [
        \PDO::ATTR_ERRMODE            => \PDO::ERRMODE_EXCEPTION,
        \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
    ]);
}
