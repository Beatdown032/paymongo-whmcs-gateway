<?php

/**
 * PayMongo Logger
 *
 * Provides structured logging for the PayMongo gateway module.
 * Writes to both:
 * 1. A rotating log file in /modules/gateways/logs/
 * 2. WHMCS Gateway Log (via error_log) for admin visibility
 *
 * Log levels: DEBUG, INFO, WARNING, ERROR
 *
 * @package    WHMCS\PayMongo
 * @version    1.0.0
 */

declare(strict_types=1);

namespace WHMCS\PayMongo;

/**
 * PayMongoLogger
 *
 * Structured logger that writes to file and WHMCS activity log.
 * Debug logging is only written when debug mode is enabled.
 */
class PayMongoLogger
{
    private const LOG_DIR = __DIR__ . '/../logs';

    private bool   $debugEnabled;
    private string $logFile;

    public function __construct(bool $debugEnabled = false)
    {
        $this->debugEnabled = $debugEnabled;
        $this->logFile      = self::LOG_DIR . '/paymongo-' . date('Y-m') . '.log';

        // Ensure log directory exists with restricted permissions
        if (!is_dir(self::LOG_DIR)) {
            mkdir(self::LOG_DIR, 0750, true);
            // Create .htaccess to prevent web access to log files
            file_put_contents(self::LOG_DIR . '/.htaccess', "Deny from all\n");
        }
    }

    /**
     * Log a debug message (only when debug mode enabled).
     *
     * @param  string               $message
     * @param  array<string, mixed> $context
     * @return void
     */
    public function debug(string $message, array $context = []): void
    {
        if ($this->debugEnabled) {
            $this->write('DEBUG', $message, $context);
        }
    }

    /**
     * Log an informational message.
     *
     * @param  string               $message
     * @param  array<string, mixed> $context
     * @return void
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /**
     * Log a warning message.
     *
     * @param  string               $message
     * @param  array<string, mixed> $context
     * @return void
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /**
     * Log an error message.
     *
     * @param  string               $message
     * @param  array<string, mixed> $context
     * @return void
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /**
     * Write a log entry.
     *
     * Format: [YYYY-MM-DD HH:MM:SS] [LEVEL] Message {"context":"data"}
     *
     * @param  string               $level
     * @param  string               $message
     * @param  array<string, mixed> $context
     * @return void
     */
    private function write(string $level, string $message, array $context = []): void
    {
        $timestamp = date('Y-m-d H:i:s');
        $contextJson = !empty($context)
            ? ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : '';

        $logLine = "[{$timestamp}] [{$level}] {$message}{$contextJson}" . PHP_EOL;

        // Write to rotating log file
        $this->writeToFile($logLine);

        // For errors and warnings, also log to PHP error log (visible in server logs)
        if (in_array($level, ['ERROR', 'WARNING'], true)) {
            error_log('[PayMongo Gateway] [' . $level . '] ' . $message . $contextJson);
        }
    }

    /**
     * Write to the log file with file locking to prevent race conditions.
     *
     * @param  string $content
     * @return void
     */
    private function writeToFile(string $content): void
    {
        try {
            $handle = fopen($this->logFile, 'ab');
            if ($handle === false) {
                return;
            }

            if (flock($handle, LOCK_EX)) {
                fwrite($handle, $content);
                flock($handle, LOCK_UN);
            }

            fclose($handle);

            // Rotate if file exceeds 10MB
            if (file_exists($this->logFile) && filesize($this->logFile) > 10 * 1024 * 1024) {
                $this->rotateLog();
            }

        } catch (\Throwable $e) {
            // Swallow logging errors — never let logging break the payment flow
            error_log('[PayMongo] Logger write failed: ' . $e->getMessage());
        }
    }

    /**
     * Rotate the current log file by appending a timestamp suffix.
     *
     * @return void
     */
    private function rotateLog(): void
    {
        $rotatedFile = self::LOG_DIR . '/paymongo-' . date('Y-m-d-His') . '.log.gz';
        if (function_exists('gzopen') && file_exists($this->logFile)) {
            $in  = fopen($this->logFile, 'rb');
            $out = gzopen($rotatedFile, 'wb9');
            if ($in && $out) {
                while (!feof($in)) {
                    gzwrite($out, (string) fread($in, 65536));
                }
                fclose($in);
                gzclose($out);
                unlink($this->logFile);
            }
        }
    }
}
