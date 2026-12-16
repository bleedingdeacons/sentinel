<?php

declare(strict_types=1);

namespace Sentinel\Admin;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\Store\LogStore;

use function home_url;

/**
 * Class LogExport
 *
 * The whole log as plain text, laid out to be searched. Every entry is one
 * line, so whatever does the searching (an editor's find, grep, findstr)
 * hands back the complete entry and not a fragment of it:
 *
 *     2026-12-16 09:30:00 level=error channel=unity request=a1b2c3d4 type=AJAX id=12 memory=2MB message=Save failed context={"post":7}
 *
 * The fields are named and always in the same order with single spaces
 * between them, so "level=error channel=unity" is a plain-text search and
 * does not also find messages that merely mention Unity.
 */
class LogExport
{
    /** Entries read from the database at a time. */
    public const BATCH = 500;

    /**
     * @param bool $excludeDeprecations Leave out PHP's and WordPress's
     *     deprecations, which can be most of the log. The file says how many.
     */
    public function __construct(
        private readonly LogStore $store,
        private readonly bool $excludeDeprecations = false
    ) {
    }

    /**
     * Echo the whole log, latest entry first, a batch at a time so a large
     * table never has to fit in memory.
     *
     * The last line says how many entries there were. A file without it was
     * cut short.
     */
    public function write(): void
    {
        global $wpdb;

        $available = $this->store->available();

        echo self::header($this->excludeDeprecations && $available ? $this->store->countDeprecations() : null);

        $count = 0;
        $lastId = null;

        if ($available) {
            do {
                $rows = $this->store->before($lastId, self::BATCH, $this->excludeDeprecations);
                foreach ($rows as $row) {
                    echo self::line($row) . "\n";
                    $lastId = (int) self::field($row, 'id');
                    $count++;
                }
            } while (count($rows) === self::BATCH);
        }

        // A failed query reads as an empty batch. Say so, rather than sign
        // off a partial file as the whole log.
        echo $wpdb->last_error === ''
            ? "# End of log: {$count} entries\n"
            : "# INCOMPLETE: a database error stopped the export after {$count} entries\n";
    }

    /**
     * One entry as one line.
     */
    public static function line(object $row): string
    {
        $line = self::field($row, 'logged_at')
            . ' level=' . self::token($row, 'level')
            . ' channel=' . self::token($row, 'channel')
            . ' request=' . self::token($row, 'request_id')
            . ' type=' . self::token($row, 'request_type')
            . ' id=' . self::token($row, 'id')
            . ' memory=' . self::token($row, 'memory')
            . ' message=' . self::oneLine(self::field($row, 'message'));

        $context = self::oneLine(self::field($row, 'context'));

        return $context === '' ? $line : $line . ' context=' . $context;
    }

    /**
     * Name for the downloaded file. Carries the site, since a folder of these
     * usually holds more than one.
     */
    public static function filename(): string
    {
        $host = (string) parse_url(home_url(), PHP_URL_HOST);
        $host = (string) preg_replace('/[^A-Za-z0-9.-]+/', '-', $host);

        return 'sentinel-log-' . ($host === '' ? '' : $host . '-') . gmdate('Y-m-d-His') . '.txt';
    }

    /**
     * The notes at the top. The searches are written with placeholders so
     * that they are not themselves found by the searches they describe.
     *
     * @param int|null $excluded Deprecations left out, or null when none were
     *     asked to be.
     */
    private static function header(?int $excluded): string
    {
        return '# Sentinel log: ' . self::oneLine(home_url()) . "\n"
            . '# Exported ' . gmdate('Y-m-d H:i:s') . ", latest entry first. All times are UTC.\n"
            . ($excluded === null ? '' : "# Deprecations excluded: {$excluded}\n")
            . "# One entry per line. A line break inside an entry is written as \\n.\n"
            . "# Search for:\n"
            . "#   level=<level> channel=<channel>   one level on one channel\n"
            . "#   request=<id>                      everything one request logged\n"
            . "#   <YYYY-MM-DD HH:MM>                everything logged in that minute\n"
            . "\n";
    }

    /**
     * A field that must stay a single word: no spaces, and never empty.
     */
    private static function token(object $row, string $name): string
    {
        $value = (string) preg_replace('/[\x00-\x20\x7F]+/', '', self::field($row, $name));

        return $value === '' ? '-' : $value;
    }

    /**
     * Line breaks become a literal \n, and the other control characters
     * spaces: some editors break lines on them, and a terminal obeys them.
     */
    private static function oneLine(string $text): string
    {
        $text = str_replace(["\r\n", "\n", "\r"], '\n', trim($text));

        return (string) preg_replace('/[\x00-\x1F\x7F]/', ' ', $text);
    }

    private static function field(object $row, string $name): string
    {
        $value = $row->{$name} ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
