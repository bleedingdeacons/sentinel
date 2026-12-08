<?php

declare(strict_types=1);

/*
 * One WordPress request that dies, for CrashCaptureTest to run as a process of
 * its own. What it is about cannot be faked in-process: PHP only hands an
 * exception to the uncaught handler, or a fatal to error_get_last(), by ending.
 *
 *     php crash-request.php <report> <php error log> <crash> <request> [<extra>]
 *
 *     crash    exception | fatal
 *     request  page      an ordinary page
 *              json      one whose wp_die() does not go through wp_die_handler
 *              printing  a page that had begun to print, so no error page
 *     extra    previous-handler  another exception handler was there first
 *              broken-logging    logging the exception throws
 *
 * The logger is the real one. WordPress is a stand-in that keeps what matters,
 * as of 7.1: its fatal error handler and then its shutdown action are
 * registered before any mu-plugin, the handler acts only on a fatal in
 * error_get_last(), and the error page ends in an exit.
 *
 * Reading an option raises a deprecation notice, as SiteGround's object cache
 * does on PHP 8.6. Every such notice replaces whatever error_get_last() held.
 *
 * The report is one JSON object per line, written as each thing happens, since
 * there is no telling which shutdown function will be the last to run.
 */

[, $crashReport, $crashPhpLog, $crashType, $crashRequest] = $argv;
$crashExtra = $argv[5] ?? '';

ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', $crashPhpLog);
ini_set('memory_limit', '64M');
error_reporting(E_ALL);

define('ABSPATH', __DIR__ . '/');

function crash_report(string $event, string $detail): void
{
    global $crashReport;
    file_put_contents($crashReport, json_encode([$event, $detail]) . "\n", FILE_APPEND);
}

// ─── WordPress ──────────────────────────────────────────────────────────────

/** @var array<string, array<int, list<callable>>> $crashHooks */
$crashHooks = [];

function add_filter(string $hook, callable $callback, int $priority = 10, int $args = 1): void
{
    global $crashHooks;
    $crashHooks[$hook][$priority][] = static fn (mixed ...$given): mixed => $callback(...array_slice($given, 0, $args));
}

function add_action(string $hook, callable $callback, int $priority = 10, int $args = 1): void
{
    add_filter($hook, $callback, $priority, $args);
}

function apply_filters(string $hook, mixed $value, mixed ...$args): mixed
{
    global $crashHooks;
    $priorities = $crashHooks[$hook] ?? [];
    ksort($priorities);
    foreach (array_merge(...array_values($priorities)) as $callback) {
        $value = $callback($value, ...$args);
    }

    return $value;
}

function do_action(string $hook, mixed ...$args): void
{
    global $crashHooks;
    if (str_starts_with($hook, 'sentinel_logger_') && $hook !== 'sentinel_logger_after_write') {
        crash_report('action', $hook);
    }

    $priorities = $crashHooks[$hook] ?? [];
    ksort($priorities);
    foreach (array_merge(...array_values($priorities)) as $callback) {
        $callback(...$args);
    }
}

function get_option(string $name, mixed $default = false): mixed
{
    trigger_error('Function is_integer() is deprecated since 8.6, use is_int() instead', E_USER_DEPRECATED);

    return $name === 'sentinel_logger_db_version' ? Sentinel_Logger::DB_VERSION : $default;
}

function sanitize_key(string $key): string
{
    return strtolower($key);
}

function esc_sql(string $sql): string
{
    return $sql;
}

function wp_strip_all_tags(string $text): string
{
    return strip_tags($text);
}

$wpdb = new class {
    public string $prefix = 'wp_';
    public string $last_error = '';

    /** @return list<mixed> */
    public function prepare(string $query, mixed ...$values): array
    {
        return array_values($values);
    }

    /** @param list<string> $values The logger's bulk INSERT, eight columns to a row. */
    public function query(array $values): int
    {
        foreach (array_chunk($values, 8) as $row) {
            $this->insert('', ['level' => $row[1], 'channel' => $row[2], 'message' => $row[6]]);
        }

        return 1;
    }

    /** @param array<string, mixed> $row */
    public function insert(string $table, array $row): int
    {
        if ($row['level'] !== 'notice') {
            crash_report('logged', $row['level'] . ' ' . $row['channel'] . ': ' . strtok($row['message'], "\n"));
        }

        return 1;
    }

    public function get_var(string $query): string
    {
        return '0';
    }
};

// WP_Fatal_Error_Handler::handle().
register_shutdown_function(static function () use ($crashRequest): void {
    $error = error_get_last();
    if ($error === null || !in_array($error['type'], [E_ERROR, E_PARSE, E_USER_ERROR, E_COMPILE_ERROR, E_RECOVERABLE_ERROR], true)) {
        return;
    }

    crash_report('wordpress', (string) strtok($error['message'], "\n"));

    if ($crashRequest === 'printing') {
        return;
    }

    // Recovery mode looks up when it last sent its email.
    get_option('recovery_mode_email_last_sent');

    $message = apply_filters('wp_php_error_message', 'There has been a critical error on this website.', $error);
    $die = apply_filters($crashRequest === 'json' ? 'wp_die_json_handler' : 'wp_die_handler', static function (): void {
    });
    $die($message);
    exit;
});

// shutdown_action_hook().
register_shutdown_function(static function (): void {
    do_action('shutdown');
});

// ─── The request ────────────────────────────────────────────────────────────

if ($crashExtra === 'previous-handler') {
    set_exception_handler(static function (Throwable $e): void {
        crash_report('previous handler', $e->getMessage());
    });
}

require dirname(__DIR__, 2) . '/src/Logger/sentinel-logger.php';

add_action('shutdown', static function (): void {
    get_option('something_a_plugin_saves_at_shutdown');
});

if ($crashExtra === 'broken-logging') {
    add_filter('sentinel_logger_entry', static function (array $entry): array {
        if ($entry['level'] === 'critical') {
            throw new LogicException('logging is broken');
        }

        return $entry;
    });
}

wp_log('unity')->debug('loaded');

if ($crashType === 'exception') {
    throw new RuntimeException('boom');
}

// More than the memory limit: a true fatal, which no exception handler sees.
str_repeat('x', 256 * 1024 * 1024);
