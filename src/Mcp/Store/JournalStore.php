<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Store;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Queries over the journal table, {prefix}sentinel_journal.
 *
 * Reads only. Writing goes through wp_journal(), the same door every plugin
 * uses, so an entry made over MCP is validated, stamped and announced
 * (sentinel_journal_recorded) exactly like any other.
 *
 * recorded_at is site time (wp_timezone()), so every time argument here is
 * site time too.
 */
class JournalStore
{
    /**
     * Whether there is a journal table to read.
     */
    public function available(): bool
    {
        return class_exists('Sentinel_Journal') && \Sentinel_Journal::tableExists();
    }

    /**
     * Whether entries can be written: the mu-plugin's wp_journal() is loaded.
     */
    public function writable(): bool
    {
        return function_exists('wp_journal');
    }

    /**
     * One page of entries matching the filters, and how many match in all.
     *
     * @return array{rows: list<object>, total: int}
     */
    public function query(
        string $channel,
        string $search,
        string $since,
        string $until,
        bool $oldestFirst,
        int $limit,
        int $offset
    ): array {
        global $wpdb;

        $where = [];
        $params = [];

        if ($channel !== '') {
            $where[] = 'channel = %s';
            $params[] = $channel;
        }

        if ($search !== '') {
            // Over the JSON text, so it matches keys as well as values. CAST
            // because LIKE on a json column compares in a binary collation on
            // MySQL, which would make the search case-sensitive.
            $where[] = 'CAST(data AS CHAR) LIKE %s';
            $params[] = '%' . $wpdb->esc_like($search) . '%';
        }

        if ($since !== '') {
            $where[] = 'recorded_at >= %s';
            $params[] = $since;
        }

        if ($until !== '') {
            $where[] = 'recorded_at < %s';
            $params[] = $until;
        }

        $table = $this->escapedTable();
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countSql = "SELECT COUNT(*) FROM {$table} {$whereSql}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; placeholders built above
        $total = (int) $wpdb->get_var($params === [] ? $countSql : $wpdb->prepare($countSql, ...$params));

        if ($total === 0) {
            return ['rows' => [], 'total' => 0];
        }

        // id as the tie-break, as the Journal page does: uuids are random, so
        // it orders nothing meaningful, but it makes the order stable between
        // pages for entries stamped in the same microsecond.
        $direction = $oldestFirst ? 'ASC' : 'DESC';
        $sql = "SELECT id, recorded_at, channel, data FROM {$table} {$whereSql}
                ORDER BY recorded_at {$direction}, id {$direction}
                LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see above
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...[...$params, $limit, $offset]));

        return ['rows' => $this->objects($rows), 'total' => $total];
    }

    /**
     * One entry by uuid, or null.
     */
    public function find(string $id): ?object
    {
        global $wpdb;
        $table = $this->escapedTable();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
        $row = $wpdb->get_row($wpdb->prepare("SELECT id, recorded_at, channel, data FROM {$table} WHERE id = %s", $id));

        return is_object($row) ? $row : null;
    }

    /**
     * Entry counts and first/last times, per channel.
     *
     * @return list<object>
     */
    public function summary(string $since): array
    {
        global $wpdb;
        $table = $this->escapedTable();

        $where = '';
        $params = [];
        if ($since !== '') {
            $where = 'WHERE recorded_at >= %s';
            $params[] = $since;
        }

        $sql = "SELECT channel, COUNT(*) AS entries, MIN(recorded_at) AS first_recorded_at, MAX(recorded_at) AS last_recorded_at
                FROM {$table} {$where}
                GROUP BY channel
                ORDER BY channel ASC";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix
        return $this->objects($wpdb->get_results($params === [] ? $sql : $wpdb->prepare($sql, ...$params)));
    }

    /**
     * Record an entry through wp_journal().
     *
     * @param array<mixed>|object $entry
     * @return string|null The new uuid, or null when nothing was recorded.
     */
    public function record(string $channel, array|object $entry): ?string
    {
        if (!$this->writable()) {
            return null;
        }

        return wp_journal($channel, $entry);
    }

    private function escapedTable(): string
    {
        return '`' . esc_sql(\Sentinel_Journal::tableName()) . '`';
    }

    /**
     * @param mixed $rows
     * @return list<object>
     */
    private function objects(mixed $rows): array
    {
        return array_values(array_filter((array) $rows, 'is_object'));
    }
}
