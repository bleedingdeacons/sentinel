<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Store;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Read-only queries over the shared log table, {prefix}sentinel_log_entries.
 *
 * The table belongs to the mu-plugin (Sentinel_Logger); this class only reads
 * it, and answers "unavailable" rather than failing when the mu-plugin is not
 * loaded or the table has not been created yet.
 *
 * logged_at is UTC — the logger stamps it with gmdate() — so every time
 * argument here is UTC too.
 */
class LogStore
{
    /**
     * How a deprecation's context starts. The logger's error handler stores
     * deprecations as notices on the php channel, so the PHP error number it
     * puts first in the context is what tells them apart: E_DEPRECATED and
     * E_USER_DEPRECATED. The wording does not, since few of PHP's say
     * "deprecated" in the same place and a real error may mention it.
     */
    private const DEPRECATION_CONTEXTS = ['{"errno":8192,%', '{"errno":16384,%'];

    /** Matches a deprecation, given DEPRECATION_CONTEXTS as its parameters. */
    private const IS_DEPRECATION = "(channel = 'php' AND (context LIKE %s OR context LIKE %s))";

    /**
     * Whether there is a log table to read.
     */
    public function available(): bool
    {
        if (!class_exists('Sentinel_Logger')) {
            return false;
        }

        global $wpdb;
        $table = \Sentinel_Logger::tableName();

        return $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) === $table;
    }

    /**
     * One page of entries matching the filters, and how many match in all.
     *
     * @param list<string> $levels Levels to include; empty for all.
     * @return array{rows: list<object>, total: int}
     */
    public function query(
        string $channel,
        array $levels,
        string $search,
        string $since,
        string $until,
        string $requestId,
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

        if ($levels !== []) {
            $where[] = 'level IN (' . implode(', ', array_fill(0, count($levels), '%s')) . ')';
            array_push($params, ...$levels);
        }

        if ($search !== '') {
            $like = '%' . $wpdb->esc_like($search) . '%';
            $where[] = '(message LIKE %s OR context LIKE %s)';
            $params[] = $like;
            $params[] = $like;
        }

        if ($since !== '') {
            $where[] = 'logged_at >= %s';
            $params[] = $since;
        }

        if ($until !== '') {
            $where[] = 'logged_at < %s';
            $params[] = $until;
        }

        if ($requestId !== '') {
            $where[] = 'request_id = %s';
            $params[] = $requestId;
        }

        $table = $this->escapedTable();
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);

        $countSql = "SELECT COUNT(*) FROM {$table} {$whereSql}";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; placeholders built above
        $total = (int) $wpdb->get_var($params === [] ? $countSql : $wpdb->prepare($countSql, ...$params));

        if ($total === 0) {
            return ['rows' => [], 'total' => 0];
        }

        // id, not logged_at: logged_at has one-second resolution and a busy
        // request writes many lines in the same second. The id is the order
        // they were written in.
        $direction = $oldestFirst ? 'ASC' : 'DESC';
        $sql = "SELECT * FROM {$table} {$whereSql} ORDER BY id {$direction} LIMIT %d OFFSET %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- see above
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...[...$params, $limit, $offset]));

        return ['rows' => $this->objects($rows), 'total' => $total];
    }

    /**
     * The entries before an id, newest first, for reading the whole table a
     * batch at a time. Null starts from the latest. Keyed on the id and not an
     * offset, which would repeat entries if more were logged part-way through.
     *
     * @return list<object>
     */
    public function before(?int $id, int $limit, bool $excludeDeprecations = false): array
    {
        global $wpdb;

        $where = [];
        $params = [];

        if ($id !== null) {
            $where[] = 'id < %d';
            $params[] = $id;
        }

        if ($excludeDeprecations) {
            $where[] = 'NOT ' . self::IS_DEPRECATION;
            array_push($params, ...self::DEPRECATION_CONTEXTS);
        }

        $table = $this->escapedTable();
        $whereSql = $where === [] ? '' : 'WHERE ' . implode(' AND ', $where);
        $sql = "SELECT * FROM {$table} {$whereSql} ORDER BY id DESC LIMIT %d";

        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix; placeholders built above
        $rows = $wpdb->get_results($wpdb->prepare($sql, ...[...$params, $limit]));

        return $this->objects($rows);
    }

    /**
     * How many entries are PHP or WordPress deprecations.
     */
    public function countDeprecations(): int
    {
        global $wpdb;
        $table = $this->escapedTable();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
        return (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE " . self::IS_DEPRECATION, ...self::DEPRECATION_CONTEXTS));
    }

    /**
     * One entry by id, or null.
     */
    public function find(int $id): ?object
    {
        global $wpdb;
        $table = $this->escapedTable();

        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE id = %d", $id));

        return is_object($row) ? $row : null;
    }

    /**
     * Counts by channel and level, and the time span the table holds.
     *
     * @return array{groups: list<object>, span: object|null}
     */
    public function summary(string $since): array
    {
        global $wpdb;
        $table = $this->escapedTable();

        $where = '';
        $params = [];
        if ($since !== '') {
            $where = 'WHERE logged_at >= %s';
            $params[] = $since;
        }

        $groupSql = "SELECT channel, level, COUNT(*) AS entries, MAX(logged_at) AS latest
                     FROM {$table} {$where}
                     GROUP BY channel, level
                     ORDER BY channel ASC";
        // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name from $wpdb->prefix
        $groups = $wpdb->get_results($params === [] ? $groupSql : $wpdb->prepare($groupSql, ...$params));

        // The span of the whole table, not of the filtered window: what it
        // answers is how far back the log reaches before pruning took it.
        // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix
        $span = $wpdb->get_row("SELECT COUNT(*) AS entries, MIN(logged_at) AS oldest, MAX(logged_at) AS newest FROM {$table}");

        return [
            'groups' => $this->objects($groups),
            'span' => is_object($span) ? $span : null,
        ];
    }

    private function escapedTable(): string
    {
        return '`' . esc_sql(\Sentinel_Logger::tableName()) . '`';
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
