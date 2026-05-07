<?php

/**
 * PayMongo WHMCS Hooks
 *
 * Registers WHMCS action hooks for the PayMongo gateway module.
 * Currently handles:
 * - Database table creation on module activation
 * - Cron job for cleaning expired sessions
 *
 * @package    WHMCS PayMongo Gateway
 * @version    1.0.0
 */

declare(strict_types=1);

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * Hook: Run database migrations on gateway activation.
 * Creates the custom tables needed by the PayMongo module.
 */
add_hook('AdminAreaPage', 1, function ($vars) {
    // Only run migration check on gateway configuration pages
    if (isset($_GET['action']) && $_GET['action'] === 'activate' && isset($_GET['module'])) {
        if ($_GET['module'] === 'paymongo') {
            paymongo_runMigrations();
        }
    }
});

/**
 * Hook: Clean up expired PayMongo sessions (older than 24 hours).
 * Runs on the daily WHMCS cron job.
 */
add_hook('DailyCronJob', 1, function () {
    try {
        $pdo = paymongo_getHookDbConnection();
        $pdo->exec(
            "DELETE FROM mod_paymongo_sessions 
             WHERE created_at < DATE_SUB(NOW(), INTERVAL 24 HOUR)"
        );
        $pdo->exec(
            "DELETE FROM mod_paymongo_events 
             WHERE processed_at < DATE_SUB(NOW(), INTERVAL 30 DAY)"
        );
    } catch (\Exception $e) {
        logActivity('[PayMongo] Failed to clean up old sessions: ' . $e->getMessage());
    }
});

/**
 * Create required database tables for the PayMongo module.
 *
 * Tables created:
 * - mod_paymongo_sessions: Maps WHMCS invoice IDs to PayMongo session/intent IDs
 * - mod_paymongo_events:   Tracks processed webhook events (idempotency)
 *
 * @return void
 */
function paymongo_runMigrations(): void
{
    try {
        $pdo = paymongo_getHookDbConnection();

        // Table: Checkout session → invoice mapping
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS mod_paymongo_sessions (
                id                 INT          UNSIGNED NOT NULL AUTO_INCREMENT,
                invoice_id         INT          UNSIGNED NOT NULL,
                session_id         VARCHAR(255) NOT NULL DEFAULT '',
                payment_intent_id  VARCHAR(255) NOT NULL DEFAULT '',
                created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_invoice (invoice_id),
                KEY idx_session_id (session_id),
                KEY idx_payment_intent_id (payment_intent_id),
                KEY idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        // Table: Processed webhook events (prevents duplicate processing)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS mod_paymongo_events (
                id           INT          UNSIGNED NOT NULL AUTO_INCREMENT,
                event_id     VARCHAR(255) NOT NULL,
                event_type   VARCHAR(100) NOT NULL DEFAULT '',
                processed_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_event_id (event_id),
                KEY idx_processed_at (processed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        logActivity('[PayMongo] Database tables created/verified successfully.');

    } catch (\Exception $e) {
        logActivity('[PayMongo] Migration failed: ' . $e->getMessage());
    }
}

/**
 * Get PDO connection for hooks (standalone helper to avoid dependency on paymongo.php).
 *
 * @return \PDO
 */
function paymongo_getHookDbConnection(): \PDO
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
