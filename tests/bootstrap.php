<?php

declare(strict_types=1);

/**
 * Test bootstrap for Sentinel (Pest, over PHPUnit)
 *
 * WordPress stand-ins and the Brain Monkey lifecycle come from
 * bleedingdeacons/wp-mocks, shared across the plugin suite. Its bootstrap loads
 * Patchwork before anything patchable — Brain Monkey only requires Patchwork
 * inside Monkey\setUp(), by which time the stubs are defined, so leaving it to
 * Brain Monkey means any attempt to override a stub dies with
 * Patchwork\Exceptions\DefinedTooEarly.
 *
 * Anything below that defines WordPress functions of its own must therefore
 * stay after the require, not before it.
 *
 * Not loaded here: the `sentinel` stub group. Sentinel *is* the logger, so
 * wp_log() and Sentinel_Log_Channel come from src/Logger/sentinel-logger.php —
 * the real thing under test, not a stand-in for it.
 *
 * Loaded for the Monitor module: the `rest` group, because its controller
 * tests drive route callbacks with WP_REST_Request/WP_REST_Response, and
 * Unity's and Scrutiny's sources from the sibling checkouts, for the
 * interfaces and the test doubles those plugins ship.
 */

use BleedingDeacons\WpMocks\Bootstrap;
use BleedingDeacons\WpMocks\WpState;

// Pest's launcher does not define PHPUNIT_COMPOSER_INSTALL, which
// vendor/bin/phpunit does and PHPUnit's separate-process template reads to
// load Composer in the child. Without it the child has no autoloader at all,
// and every #[RunInSeparateProcess] test dies before it starts — which is
// what the UNITY_KILL and PRODUCTION tests need, since a defined constant
// cannot be undone.
if (!defined('PHPUNIT_COMPOSER_INSTALL')) {
    define('PHPUNIT_COMPOSER_INSTALL', dirname(__DIR__) . '/vendor/autoload.php');
}

require_once __DIR__ . '/../vendor/autoload.php';

Bootstrap::load(['wordpress', 'rest']);

// The rate limit's counter.
require_once __DIR__ . '/Support/object-cache.php';

// Unity and Scrutiny, for the Monitor module's tests. The module is written
// against their interfaces and the doubles they ship at
// {Unity,Scrutiny}\Testing\Doubles; a PSR-4 autoloader over each sibling
// checkout covers both. UNITY_PATH and SCRUTINY_PATH override the default
// locations. CI checks both out beside this repo.
//
// A missing checkout is reported rather than fatal: the logger and admin
// tests need neither, and stopping them over a sibling they never touch
// would be a poor trade. The Monitor tests then fail on the missing class,
// with this warning above them saying why.
foreach (['Unity' => 'UNITY_PATH', 'Scrutiny' => 'SCRUTINY_PATH'] as $sentinelSibling => $sentinelEnv) {
    $sentinelSiblingSrc = (getenv($sentinelEnv) ?: dirname(__DIR__, 2) . '/' . strtolower($sentinelSibling)) . '/src';

    if (!is_dir($sentinelSiblingSrc)) {
        fwrite(STDERR, PHP_EOL . 'WARNING: ' . $sentinelSibling . ' source not found at ' . $sentinelSiblingSrc
            . '. The Monitor tests need it checked out beside Sentinel (or ' . $sentinelEnv . ' set).'
            . PHP_EOL . PHP_EOL);
        continue;
    }

    $sentinelPrefix = $sentinelSibling . chr(92);
    spl_autoload_register(static function (string $class) use ($sentinelPrefix, $sentinelSiblingSrc): void {
        if (!str_starts_with($class, $sentinelPrefix)) {
            return;
        }

        $file = $sentinelSiblingSrc . '/' . str_replace(chr(92), '/', substr($class, strlen($sentinelPrefix))) . '.php';

        if (is_file($file)) {
            require_once $file;
        }
    });
}

// WP_List_Table and WP_Role live in wp-admin/includes rather than loaded
// core, so no shared stub group covers them. The Monitor devices and
// Journal screens render list tables for real inside an output buffer, and
// Capabilities grants a capability to a role.
require_once __DIR__ . '/stubs/class-wp-list-table.php';
require_once __DIR__ . '/stubs/class-wp-role.php';

// wpdb, for the Monitor repository tests: their WpdbStub records the SQL each
// repository emits, and the repositories type-hint wpdb. Nothing else in
// Sentinel names the class, so aliasing it here changes nothing for the
// logger, which takes whatever object is in the global.
if (!class_exists('wpdb')) {
    class_alias(\Sentinel\Tests\Monitor\Fixtures\WpdbStub::class, 'wpdb');
}

// Makes plugins_url()/plugin_dir_url() answer with Sentinel's own path.
WpState::$pluginSlug = 'sentinel';

// Define WordPress constants if not already defined.
//
// ABSPATH points at a real, writable temp directory rather than a fictional
// '/var/www/html/'. SettingsPage and UnityControlPage locate wp-config.php
// relative to ABSPATH and then read/rewrite it, so a genuine directory lets
// those paths be exercised against a throwaway wp-config.php instead of being
// stubbed out. Tests create and remove that file themselves; see
// Sentinel\Tests\AdminTestCase::writeWpConfig().
if (!defined('ABSPATH')) {
    $sentinelTestRoot = sys_get_temp_dir() . '/sentinel-test-abspath-' . getmypid() . '/';
    if (!is_dir($sentinelTestRoot)) {
        mkdir($sentinelTestRoot, 0777, true);
    }
    define('ABSPATH', $sentinelTestRoot);
}

if (!defined('SENTINEL_PLUGIN_DIR')) {
    define('SENTINEL_PLUGIN_DIR', dirname(__DIR__) . '/');
}

if (!defined('SENTINEL_PLUGIN_URL')) {
    define('SENTINEL_PLUGIN_URL', 'http://example.com/wp-content/plugins/sentinel/');
}

if (!defined('SENTINEL_VERSION')) {
    define('SENTINEL_VERSION', '1.0.0');
}

if (!defined('WPMU_PLUGIN_DIR')) {
    define('WPMU_PLUGIN_DIR', sys_get_temp_dir() . '/wp-mu-plugins');
}

// Sentinel_Logger::createTable() does a hard
// require_once ABSPATH . 'wp-admin/includes/upgrade.php' before calling
// dbDelta(). Nothing stubs a require, so provide a minimal stand-in at that
// exact path; it defines dbDelta() as a no-op that records the statement.
$sentinelUpgradeStub = ABSPATH . 'wp-admin/includes/';
if (!is_dir($sentinelUpgradeStub)) {
    mkdir($sentinelUpgradeStub, 0777, true);
}
if (!file_exists($sentinelUpgradeStub . 'upgrade.php')) {
    file_put_contents(
        $sentinelUpgradeStub . 'upgrade.php',
        <<<'PHP'
<?php
// Test stand-in for WordPress's upgrade.php.
if (!function_exists('dbDelta')) {
    function dbDelta($queries = '', $execute = true)
    {
        $GLOBALS['sentinel_test_dbdelta'][] = $queries;

        return [];
    }
}
PHP
    );
}
$GLOBALS['sentinel_test_dbdelta'] = [];

// StatusDashboard resolves each monitored plugin to WP_PLUGIN_DIR . '/' . $file
// and then stats it and reads its readme.txt. Pointing this at a real temp
// directory lets the tests stand up fixture plugins on disk, so the
// installed/version/build-date logic runs for real.
if (!defined('WP_PLUGIN_DIR')) {
    $sentinelTestPlugins = sys_get_temp_dir() . '/sentinel-test-plugins-' . getmypid();
    if (!is_dir($sentinelTestPlugins)) {
        mkdir($sentinelTestPlugins, 0777, true);
    }
    define('WP_PLUGIN_DIR', $sentinelTestPlugins);
}

// Load the logger classes directly so we can test them without
// the mu-plugin bootstrap (which would register global handlers).
// We extract just the class definitions by requiring a test-safe
// version or using the classes after they're defined.
//
// The sentinel-logger.php file has an ABSPATH guard and registers
// global handlers. We've already defined ABSPATH above, so the
// classes will load. The global handler registration at the bottom
// is controlled by SENTINEL_CAPTURE_ERRORS — disable it for tests.
if (!defined('SENTINEL_CAPTURE_ERRORS')) {
    define('SENTINEL_CAPTURE_ERRORS', false);
}

/**
 * Minimal $wpdb stand-in.
 *
 * Kept local rather than using wp-mocks' Doubles\FakeWpdb, which answers every
 * get_var() with one queued scalar. The logger tests need "SHOW TABLES LIKE"
 * and COUNT(*) to answer differently at the same time — see $existingTable
 * against $varReturn below — which that double cannot express.
 *
 * Deliberately a plain class rather than a Mockery double: the logger
 * registers handleShutdown() as a shutdown function, which flushes whatever
 * is left in the buffer *after* PHPUnit has finished and Mockery has closed.
 * A mock would be dead by then and take the process down with it; this
 * survives, swallows the write, and lets the run exit cleanly.
 */
if (!class_exists('Sentinel_Test_Wpdb')) {
    class Sentinel_Test_Wpdb
    {
        public string $prefix = 'wp_';
        public string $last_error = '';

        /** @var array<int, string> Every statement passed to query(). */
        public array $queries = [];

        public function prepare(string $query, mixed ...$args): string
        {
            // Good enough for assertions about shape: substitute positionally
            // without the escaping WordPress would apply.
            foreach ($args as $arg) {
                $query = preg_replace('/%[sdf]/', (string) $arg, $query, 1) ?? $query;
            }

            return $query;
        }

        /** As WordPress escapes LIKE wildcards. */
        public function esc_like(string $text): string
        {
            return addcslashes($text, '_%\\');
        }

        public function query(string $query): int
        {
            $this->queries[] = $query;

            return 1;
        }

        /**
         * Table name reported by a "SHOW TABLES LIKE" probe. Empty means the
         * table does not exist, which is the default the logger tests assume.
         * LogViewerPage's tableExists() compares the return against the name
         * it asked for, so setting this to that name makes the table "exist".
         */
        public string $existingTable = '';

        /** Scalar returned by any non-SHOW get_var(), e.g. COUNT(*). */
        public string $varReturn = '0';

        /** Rows returned by get_results(). */
        public array $rows = [];

        public function get_var(string $query): string
        {
            $this->queries[] = $query;

            if (stripos($query, 'SHOW TABLES LIKE') !== false) {
                return $this->existingTable;
            }

            return $this->varReturn;
        }

        /** @return array<int, mixed> */
        public function get_results(string $query): array
        {
            $this->queries[] = $query;

            return $this->rows;
        }

        /**
         * Real $wpdb::get_row() hands back an object by default, so the
         * return type stays loose rather than forcing an array shape.
         */
        public function get_row(string $query): mixed
        {
            $this->queries[] = $query;

            return $this->rows[0] ?? null;
        }

        /** @var array<int, array{0: string, 1: array<string, mixed>}> Rows passed to insert(). */
        public array $inserts = [];

        /** What insert() answers; false stands in for a failed write. */
        public int|false $insertReturn = 1;

        /**
         * @param array<string, mixed> $data
         */
        public function insert(string $table, array $data): int|false
        {
            $this->inserts[] = [$table, $data];

            return $this->insertReturn;
        }

        public function get_charset_collate(): string
        {
            return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
        }
    }
}

global $wpdb;
$wpdb = new Sentinel_Test_Wpdb();
