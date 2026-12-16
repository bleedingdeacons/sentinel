<?php

declare(strict_types=1);

namespace Sentinel\Admin;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use WP_List_Table;

/**
 * The entries on {@see JournalPage}, as a core list table: sortable headers,
 * core's pager, and the channel filter where the Posts screen has its own.
 *
 * No bulk actions and no row actions, because the journal is a record and
 * this screen only reads it.
 *
 * WP_List_Table is not loaded on every admin request, so the page requires it
 * before this class is autoloaded.
 *
 * @phpstan-type JournalEntry array{id: string, recorded_at: string, channel: string, data: string}
 */
final class JournalListTable extends WP_List_Table
{
    /** Entries shown per page. */
    public const PER_PAGE = 50;

    /**
     * Id of the filter form, which {@see JournalPage} prints above the table.
     *
     * The filter's controls sit inside the table's own form and reach this one
     * by their `form` attribute. In the same form as the pager's page-number
     * box, filtering from page 3 would ask for page 3 of the filtered list:
     * core's script that resets the box only does so when there is a
     * bulk-actions dropdown.
     */
    public const FILTER_FORM_ID = 'sentinel-journal-filter';

    /** The journal table's name, or null when there is none to read. */
    private ?string $table = null;

    /** @var list<string> Every channel with an entry, for the filter. */
    private array $channels = [];

    public function __construct()
    {
        parent::__construct([
            'singular' => 'journal-entry',
            'plural'   => 'journal-entries',
            'ajax'     => false,
        ]);
    }

    /** The journal table's name, or null when there is none to read. */
    public function tableName(): ?string
    {
        return $this->table;
    }

    /**
     * The channel filter from the query string; '' for all channels.
     */
    public function requestedChannel(): string
    {
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter
        $raw = $_GET['channel'] ?? '';
        return is_string($raw) ? sanitize_key(wp_unslash($raw)) : '';
    }

    /**
     * The sort from the query string, as [column key, direction].
     *
     * Newest first unless a sortable column was asked for. A column without a
     * direction is ascending, which is how core draws its header.
     *
     * @return array{0: string, 1: 'asc'|'desc'}
     */
    public function requestedSort(): array
    {
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only sort
        $column = $_GET['orderby'] ?? '';
        $order  = $_GET['order'] ?? '';
        // phpcs:enable

        if (!is_string($column) || !array_key_exists($column, $this->get_sortable_columns())) {
            return ['recorded', 'desc'];
        }

        return [$column, $order === 'desc' ? 'desc' : 'asc'];
    }

    /** @return array<string, string> */
    public function get_columns(): array
    {
        return [
            'recorded' => __('Recorded', 'sentinel'),
            'channel'  => __('Channel', 'sentinel'),
            'entry'    => __('Entry', 'sentinel'),
        ];
    }

    /**
     * Each is [orderby, descending first, abbreviation, description, initial
     * order]; only Recorded has an initial order, so its header carries the
     * arrow before anything is clicked.
     *
     * @return array<string, array<int, string|bool>>
     */
    protected function get_sortable_columns(): array
    {
        return [
            'recorded' => ['recorded', true, '', __('Table ordered by time recorded.', 'sentinel'), 'desc'],
            'channel'  => ['channel', false, '', __('Table ordered by channel.', 'sentinel')],
        ];
    }

    public function prepare_items(): void
    {
        global $wpdb;

        $this->_column_headers = [$this->get_columns(), [], $this->get_sortable_columns(), 'recorded'];
        $this->items           = [];

        $this->table = self::existingTable();
        if ($this->table === null) {
            return;
        }

        $escapedTable   = '`' . esc_sql($this->table) . '`';
        $this->channels = self::channels($escapedTable);

        $where   = '';
        $params  = [];
        $channel = $this->requestedChannel();
        if ($channel !== '') {
            $where    = 'WHERE channel = %s';
            $params[] = $channel;
        }

        $countSql = "SELECT COUNT(*) FROM {$escapedTable} {$where}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; the WHERE value is prepared
        $total = (int) $wpdb->get_var($params === [] ? $countSql : $wpdb->prepare($countSql, ...$params));
        $pages = (int) ceil($total / self::PER_PAGE);

        $this->set_pagination_args([
            'total_items' => $total,
            'per_page'    => self::PER_PAGE,
            'total_pages' => $pages,
        ]);

        if ($total === 0) {
            return;
        }

        // id is the tie-break: uuids are random, so it means nothing, but it
        // keeps the order stable between pages.
        [$column, $order] = $this->requestedSort();
        $direction = $order === 'asc' ? 'ASC' : 'DESC';
        $orderBy   = $column === 'channel'
            ? "channel {$direction}, recorded_at DESC, id DESC"
            : "recorded_at {$direction}, id {$direction}";

        $offset = (min($this->get_pagenum(), $pages) - 1) * self::PER_PAGE;

        $sql = "SELECT id, recorded_at, channel, data FROM {$escapedTable} {$where}
                ORDER BY {$orderBy}
                LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- as above; ORDER BY is built from literals
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...[...$params, self::PER_PAGE, $offset]));

        foreach ((array) $rows as $row) {
            if (!is_object($row)) {
                continue;
            }
            $this->items[] = [
                'id'          => (string) ($row->id ?? ''),
                'recorded_at' => (string) ($row->recorded_at ?? ''),
                'channel'     => (string) ($row->channel ?? ''),
                'data'        => (string) ($row->data ?? ''),
            ];
        }
    }

    public function no_items(): void
    {
        echo esc_html(
            $this->requestedChannel() === ''
                ? __('No journal entries yet.', 'sentinel')
                : __('No journal entries on this channel.', 'sentinel')
        );
    }

    /**
     * Core's, less the bulk-actions slot and its nonce. The table sits in a
     * GET form for the page-number box, so the nonce field would put a token
     * and a referer in the address of every page jumped to.
     *
     * @param 'top'|'bottom' $which
     */
    protected function display_tablenav($which): void
    {
        if ($which === 'bottom' && !$this->has_items()) {
            return;
        }

        echo '<div class="tablenav ' . esc_attr($which) . '">';
        $this->extra_tablenav($which);
        $this->pagination($which);
        echo '<br class="clear" /></div>';
    }

    /**
     * The channel filter, above the table only.
     *
     * @param 'top'|'bottom' $which
     */
    protected function extra_tablenav($which): void
    {
        if ($which !== 'top' || $this->channels === []) {
            return;
        }

        $current = $this->requestedChannel();
        ?>
        <div class="alignleft actions">
            <label class="screen-reader-text" for="sentinel-journal-channel"><?php esc_html_e('Filter by channel', 'sentinel'); ?></label>
            <select id="sentinel-journal-channel" name="channel" form="<?php echo esc_attr(self::FILTER_FORM_ID); ?>">
                <option value=""><?php esc_html_e('All channels', 'sentinel'); ?></option>
                <?php foreach ($this->channels as $channel) : ?>
                    <option value="<?php echo esc_attr($channel); ?>" <?php selected($current, $channel); ?>><?php echo esc_html($channel); ?></option>
                <?php endforeach; ?>
            </select>
            <input type="submit" class="button" form="<?php echo esc_attr(self::FILTER_FORM_ID); ?>" value="<?php esc_attr_e('Filter', 'sentinel'); ?>" />
        </div>
        <?php
    }

    /** @param JournalEntry $item */
    protected function column_recorded($item): string
    {
        return esc_html(substr($item['recorded_at'], 0, 19));
    }

    /** @param JournalEntry $item */
    protected function column_channel($item): string
    {
        $url = add_query_arg(
            ['page' => JournalPage::PAGE_SLUG, 'channel' => $item['channel']],
            admin_url('admin.php')
        );

        return '<a href="' . esc_url($url) . '"><code>' . esc_html($item['channel']) . '</code></a>';
    }

    /**
     * A one-line preview that opens to the whole entry.
     *
     * @param JournalEntry $item
     */
    protected function column_entry($item): string
    {
        return '<details>'
            . '<summary><code class="sentinel-journal-preview">' . esc_html(self::preview($item['data'])) . '</code></summary>'
            . '<pre class="sentinel-journal-json">' . esc_html(JournalPage::prettyJson($item['data'])) . '</pre>'
            . '<p class="sentinel-journal-id">' . esc_html__('ID', 'sentinel')
            . ' <code>' . esc_html($item['id']) . '</code> &middot; ' . esc_html($item['recorded_at']) . '</p>'
            . '</details>';
    }

    /**
     * A one-line preview of an entry's JSON for the collapsed row.
     */
    private static function preview(string $json): string
    {
        $flat = (string) preg_replace('/\s+/', ' ', $json);
        return mb_strlen($flat) > 120 ? mb_substr($flat, 0, 119) . '…' : $flat;
    }

    /**
     * The journal table's name if it exists. Null too when the mu-plugin is
     * not loaded, since its class is what names the table.
     */
    private static function existingTable(): ?string
    {
        global $wpdb;
        if (!class_exists('Sentinel_Journal')) {
            return null;
        }
        $table = \Sentinel_Journal::tableName();
        return $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $table)) === $table ? $table : null;
    }

    /**
     * Every channel with an entry, in order.
     *
     * @return list<string>
     */
    private static function channels(string $escapedTable): array
    {
        global $wpdb;

        $channels = [];
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix; cannot be parameterised with prepare()
        $rows = $wpdb->get_results("SELECT DISTINCT channel FROM {$escapedTable} ORDER BY channel ASC");
        foreach ((array) $rows as $row) {
            if (is_object($row) && isset($row->channel) && is_string($row->channel)) {
                $channels[] = $row->channel;
            }
        }
        return array_values(array_unique($channels));
    }
}
