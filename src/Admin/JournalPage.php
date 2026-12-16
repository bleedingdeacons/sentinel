<?php

declare(strict_types=1);

namespace Sentinel\Admin;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Plugin;

use function add_action;
use function add_submenu_page;
use function current_user_can;
use function esc_attr;
use function esc_html;
use function esc_html__;
use function wp_enqueue_style;

/**
 * Class JournalPage
 *
 * Sentinel → Journal: the entries plugins have recorded through
 * wp_journal() or the {@see \Sentinel\Journal\HasJournal} trait, in a
 * standard admin list ({@see JournalListTable}).
 *
 * Read-only on purpose. The log viewer can clear its table because the log is
 * diagnostic and pruned anyway; the journal is a record, and the only way to
 * remove it is the opt-in drop on uninstall.
 */
class JournalPage
{
    public const PAGE_SLUG  = 'sentinel-journal';
    private const MENU_TITLE = 'Journal';
    private const PAGE_TITLE = 'Sentinel Journal';
    private const CAPABILITY = 'manage_options';

    /** @var string The hook suffix returned by add_submenu_page(). */
    private static string $hookSuffix = '';

    /**
     * Hook into WordPress.
     */
    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'registerPage']);
        add_action('admin_enqueue_scripts', [self::class, 'enqueueAssets']);
    }

    /**
     * Register the admin page as a submenu under Sentinel.
     */
    public static function registerPage(): void
    {
        self::$hookSuffix = (string) add_submenu_page(
            Plugin::MENU_SLUG,
            self::PAGE_TITLE,
            self::MENU_TITLE,
            self::CAPABILITY,
            self::PAGE_SLUG,
            [self::class, 'renderPage']
        );
    }

    /**
     * Enqueue CSS only on our page.
     */
    public static function enqueueAssets(string $hook): void
    {
        if (self::$hookSuffix === '' || $hook !== self::$hookSuffix) {
            return;
        }

        wp_enqueue_style(
            'sentinel-journal',
            SENTINEL_PLUGIN_URL . 'assets/journal.css',
            [],
            SENTINEL_VERSION
        );
    }

    /**
     * Pretty-print stored JSON for display, falling back to the raw value
     * when it is not valid JSON.
     *
     * Reformats the text itself — whitespace in, whitespace out — rather
     * than decoding and re-encoding it. A round trip through PHP values
     * rewrites what it touches: an integer past PHP_INT_MAX comes back a
     * rounded float, 1.10 comes back 1.1, "é" comes back "é". An
     * administrator copying an id or an amount out of this view must get
     * exactly what was stored.
     */
    public static function prettyJson(string $json): string
    {
        if ($json === '' || !json_validate($json)) {
            return $json;
        }

        $out      = '';
        $depth    = 0;
        $inString = false;
        $escaped  = false;
        $length   = strlen($json);

        for ($i = 0; $i < $length; $i++) {
            $char = $json[$i];

            if ($inString) {
                $out .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === '"') {
                    $inString = false;
                }
                continue;
            }

            switch ($char) {
                case '"':
                    $inString = true;
                    $out .= $char;
                    break;
                case '{':
                case '[':
                    // An empty container stays on one line: {} and [].
                    $next = self::nextSignificant($json, $i + 1);
                    if ($next !== null && ($json[$next] === '}' || $json[$next] === ']')) {
                        $out .= $char . $json[$next];
                        $i = $next;
                        break;
                    }
                    $depth++;
                    $out .= $char . "\n" . str_repeat('    ', $depth);
                    break;
                case '}':
                case ']':
                    $depth--;
                    $out .= "\n" . str_repeat('    ', $depth) . $char;
                    break;
                case ',':
                    $out .= ",\n" . str_repeat('    ', $depth);
                    break;
                case ':':
                    $out .= ': ';
                    break;
                case ' ':
                case "\t":
                case "\n":
                case "\r":
                    break;
                default:
                    $out .= $char;
            }
        }

        return $out;
    }

    /**
     * Index of the next non-whitespace byte at or after $from, or null.
     */
    private static function nextSignificant(string $json, int $from): ?int
    {
        $length = strlen($json);
        for ($i = $from; $i < $length; $i++) {
            if (!in_array($json[$i], [' ', "\t", "\n", "\r"], true)) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Render the full admin page.
     */
    public static function renderPage(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have sufficient permissions to access this page.', 'sentinel'));
        }

        // Core loads this only on its own list screens, and it has to be there
        // before JournalListTable is autoloaded.
        if (!class_exists('WP_List_Table')) {
            require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
        }

        $list = new JournalListTable();
        $list->prepare_items();

        ?>
        <div class="wrap sentinel-journal">
            <h1><?php echo esc_html(self::PAGE_TITLE); ?></h1>

            <?php if (!class_exists('Sentinel_Journal')) : ?>
                <div class="notice notice-warning">
                    <p>
                        <?php esc_html_e('The shared logger (mu-plugin), which provides the journal, is not deployed. Run', 'sentinel'); ?>
                        <code>wp sentinel deploy-logger</code>
                        <?php esc_html_e('or deactivate and reactivate Sentinel.', 'sentinel'); ?>
                    </p>
                </div>
            <?php endif; ?>

            <form id="<?php echo esc_attr(JournalListTable::FILTER_FORM_ID); ?>" method="get">
                <?php self::renderHiddenFields(self::sortArgs($list)); ?>
            </form>

            <form method="get">
                <?php self::renderHiddenFields(['channel' => $list->requestedChannel()] + self::sortArgs($list)); ?>
                <?php $list->display(); ?>
            </form>

            <?php if ($list->tableName() !== null) : ?>
                <p class="description">
                    <?php esc_html_e('Database table:', 'sentinel'); ?>
                    <code><?php echo esc_html($list->tableName()); ?></code>
                    &middot;
                    <?php esc_html_e('Times are site time', 'sentinel'); ?>
                    (<code><?php echo esc_html(wp_timezone()->getName()); ?></code>).
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * The sort in force, as the query arguments that ask for it.
     *
     * @return array{orderby: string, order: string}
     */
    private static function sortArgs(JournalListTable $list): array
    {
        [$orderby, $order] = $list->requestedSort();
        return ['orderby' => $orderby, 'order' => $order];
    }

    /**
     * The fields a GET form needs to come back to this page as it is now;
     * submitting one replaces the whole query string.
     *
     * @param array<string, string> $args
     */
    private static function renderHiddenFields(array $args): void
    {
        foreach (['page' => self::PAGE_SLUG] + $args as $name => $value) {
            if ($value !== '') {
                echo '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '" />';
            }
        }
    }
}
