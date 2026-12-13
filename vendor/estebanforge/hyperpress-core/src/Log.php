<?php

namespace HyperPress;

/**
 * Handles plugin-specific logging with daily rotation and source-based grouping.
 * Logs are stored in wp-content/uploads/hyperpress-logs/.
 */
class Log
{
    /** Days a daily log file survives before prune_old_logs deletes it. */
    public const DEFAULT_RETENTION_DAYS = 30;

    public const LOG_LEVEL_DEBUG = 'debug';
    public const LOG_LEVEL_INFO = 'info';
    public const LOG_LEVEL_WARNING = 'warning';
    public const LOG_LEVEL_ERROR = 'error';
    public const LOG_LEVEL_CRITICAL = 'critical';

    private static bool $logDirSetupDone = false;
    private static ?string $logBaseDir = null;
    private static ?string $lastPruneYmd = null;

    /**
     * Matches only files this class wrote: <source>-<Y-m-d>-<32 hex>.log.
     * Anything else in the directory must survive the prune.
     */
    private const LOG_FILE_PATTERN = '/-(\d{4}-\d{2}-\d{2})-[0-9a-f]{32}\.log$/';

    /**
     * Registers a handler to catch and log fatal errors.
     * This should be called once when the plugin initializes.
     */
    public static function registerFatalErrorHandler()
    {
        register_shutdown_function([new self(), 'handleFatalError']);
    }

    /**
     * Handles fatal errors at script shutdown.
     *
     * This method is registered via `register_shutdown_function` and should not be called directly.
     * It checks for a fatal error and logs it.
     */
    public function handleFatalError()
    {
        $error = error_get_last();

        if ($error !== null && in_array($error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR])) {
            $message = sprintf(
                'Fatal Error: %s in %s on line %d',
                $error['message'],
                $error['file'],
                $error['line']
            );

            // Use the existing log method to write the fatal error
            self::log(self::LOG_LEVEL_CRITICAL, $message, ['source' => 'hyperpress-fatal-error']);
        }
    }

    /**
     * Logs a message to a custom file.
     *
     * Mimics WC_Logger::log functionality with daily rotation and source-based grouping.
     * Logs are stored in wp-content/uploads/hyperpress-logs/.
     *
     * @param string $level   Log level (e.g., Log::LOG_LEVEL_DEBUG, 'info', 'error').
     * @param string $message Log message.
     * @param array  $context Context for the log message. Expected: ['source' => 'my-source'].
     *                        If 'source' is not provided, 'hyperpress-plugin' will be used.
     * @return bool True if the message was logged successfully to the custom file, false otherwise.
     */
    public static function log(string $level, string $message, array $context = []): bool
    {
        // Log CRITICAL and ERROR messages regardless of WP_DEBUG.
        // For other levels (DEBUG, INFO, WARNING), log only if WP_DEBUG is on.
        if ($level !== self::LOG_LEVEL_CRITICAL && $level !== self::LOG_LEVEL_ERROR) {
            if (!defined('WP_DEBUG') || !WP_DEBUG) {
                return true; // WP_DEBUG is off, so don't log DEBUG, INFO, or WARNING messages.
            }
        }

        if (!self::$logDirSetupDone) {
            if (!self::setupLogDirectory()) {
                // Fallback to standard PHP error log if setup fails
                error_log("HyperPress Log Directory Setup Failed. Original log: [{$level}] {$message}");

                return false;
            }
            self::$logDirSetupDone = true;

            $today = date('Y-m-d');
            if (self::$lastPruneYmd !== $today) {
                self::$lastPruneYmd = $today;
                self::prune_old_logs();
            }
        }

        $source = sanitize_file_name($context['source'] ?? 'hyperpress-plugin');
        if (empty($source)) {
            $source = 'hyperpress-plugin'; // Ensure source is not empty after sanitization
        }

        $date_suffix = date('Y-m-d');
        // WooCommerce 8.9+ filename-hash algorithm (Logging FileV2\File::generate_hash):
        // HMAC-MD5 over the file id (source + date), keyed by AUTH_SALT. Hashing
        // the file id instead of the bare source rotates the unguessable suffix
        // with each daily file. Fallback key covers writes before WP loads salts.
        $file_id = "{$source}-{$date_suffix}";
        $hash_key = defined('AUTH_SALT') ? AUTH_SALT : 'hyperpress-logs';
        $file_hash = hash_hmac('md5', $file_id, (string) $hash_key);
        $filename = "{$file_id}-{$file_hash}.log";
        $log_file_path = self::$logBaseDir . $filename;

        $timestamp = date('Y-m-d\TH:i:s\Z'); // ISO 8601 UTC
        $formatted_level = strtoupper($level);
        $log_entry = "{$timestamp} [{$formatted_level}]: {$message}" . PHP_EOL;

        if (!error_log($log_entry, 3, $log_file_path)) {
            // Fallback to standard PHP error log if custom file write fails
            error_log("HyperPress Log File Write Failed to {$log_file_path}. Original log: [{$level}] {$message}");

            return false;
        }

        return true;
    }

    /**
     * Deletes daily log files dated more than the retention days ago.
     *
     * @param int|null    $retention_days Defaults to DEFAULT_RETENTION_DAYS via the
     *                                 hyperpress_log_retention_days filter; 0 disables.
     * @param string|null $dir            Log directory override (tests); defaults to the configured base dir.
     * @return int Number of files deleted.
     */
    public static function prune_old_logs(?int $retention_days = null, ?string $dir = null): int
    {
        $dir ??= self::$logBaseDir;
        if ($dir === null || !is_dir($dir)) {
            return 0;
        }

        if ($retention_days === null) {
            $retention_days = (int) apply_filters('hyperpress_log_retention_days', self::DEFAULT_RETENTION_DAYS);
        }
        if ($retention_days <= 0) {
            return 0;
        }

        // Midnight-based cutoff: file dates parse to midnight, and a raw
        // '-N days' offset would carry the current clock time into the edge case.
        $today = strtotime('today');
        $cutoff = $today === false ? false : strtotime("-{$retention_days} days", $today);
        if ($cutoff === false) {
            return 0;
        }

        $deleted = 0;
        foreach (glob($dir . '/*.log') ?: [] as $path) {
            if (!preg_match(self::LOG_FILE_PATTERN, basename($path), $m)) {
                continue;
            }
            if (strtotime($m[1]) < $cutoff && @unlink($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * Logs a CRITICAL message.
     *
     * @param string $message The message to log.
     * @param array  $context Optional context data.
     * @return void
     */
    public static function critical(string $message, array $context = []): void
    {
        self::log(self::LOG_LEVEL_CRITICAL, $message, $context);
    }

    /**
     * Logs an ERROR message.
     *
     * @param string $message The message to log.
     * @param array  $context Optional context data.
     * @return void
     */
    public static function error(string $message, array $context = []): void
    {
        self::log(self::LOG_LEVEL_ERROR, $message, $context);
    }

    /**
     * Logs a WARNING message.
     *
     * @param string $message The message to log.
     * @param array  $context Optional context data.
     * @return void
     */
    public static function warning(string $message, array $context = []): void
    {
        self::log(self::LOG_LEVEL_WARNING, $message, $context);
    }

    /**
     * Logs an INFO message.
     *
     * @param string $message The message to log.
     * @param array  $context Optional context data.
     * @return void
     */
    public static function info(string $message, array $context = []): void
    {
        self::log(self::LOG_LEVEL_INFO, $message, $context);
    }

    /**
     * Logs a DEBUG message.
     *
     * @param string $message The message to log.
     * @param array  $context Optional context data.
     * @return void
     */
    public static function debug(string $message, array $context = []): void
    {
        self::log(self::LOG_LEVEL_DEBUG, $message, $context);
    }

    /**
     * Sets up the log directory, ensuring it exists and is secured.
     *
     * @return bool True if setup was successful or already done, false on critical failure.
     */
    private static function setupLogDirectory(): bool
    {
        if (self::$logBaseDir === null) {
            $upload_dir = wp_upload_dir();
            if (!empty($upload_dir['error'])) {
                error_log('HyperPress Log Error: Could not get WordPress upload directory. ' . $upload_dir['error']);

                return false;
            }
            self::$logBaseDir = $upload_dir['basedir'] . '/hyperpress-logs/';
        }

        if (!is_dir(self::$logBaseDir)) {
            if (!wp_mkdir_p(self::$logBaseDir)) {
                error_log('HyperPress Log Error: Could not create log directory: ' . self::$logBaseDir);

                return false;
            }
        }

        $htaccess_file = self::$logBaseDir . '.htaccess';
        if (!file_exists($htaccess_file)) {
            $htaccess_content = 'deny from all' . PHP_EOL . 'Require all denied' . PHP_EOL;
            if (@file_put_contents($htaccess_file, $htaccess_content) === false) {
                error_log('HyperPress Log Error: Could not create .htaccess file in ' . self::$logBaseDir);
            }
        }

        $index_html_file = self::$logBaseDir . 'index.html';
        if (!file_exists($index_html_file)) {
            $index_content = '<!-- Silence is golden. -->';
            if (@file_put_contents($index_html_file, $index_content) === false) {
                error_log('HyperPress Log Error: Could not create index.html file in ' . self::$logBaseDir);
            }
        }

        return true;
    }
}
