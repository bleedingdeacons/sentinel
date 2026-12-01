<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Tools;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Turns table rows into what the tools return.
 *
 * Field by field rather than handing the row object to the encoder, so a
 * column added to either table later does not appear over MCP until someone
 * decides it should.
 */
final class Present
{
    /**
     * Characters of context kept per entry in a list. A stack trace is
     * several thousand, and fifty of them would bury the messages they
     * explain; sentinel_log_get returns the whole thing.
     */
    public const LIST_CONTEXT_LIMIT = 600;

    /**
     * One log entry.
     *
     * @param int|null $contextLimit Truncate context to this many characters,
     *                               or null to return it whole and decoded.
     * @return array<string, mixed>
     */
    public static function logEntry(object $row, ?int $contextLimit): array
    {
        $context = self::text($row, 'context');

        $entry = [
            'id' => (int) self::text($row, 'id'),
            'logged_at_utc' => self::text($row, 'logged_at'),
            'level' => self::text($row, 'level'),
            'channel' => self::text($row, 'channel'),
            'request_type' => self::text($row, 'request_type'),
            'request_id' => self::text($row, 'request_id'),
            'memory' => self::text($row, 'memory'),
            'message' => self::text($row, 'message'),
        ];

        if ($context === '') {
            $entry['context'] = null;
            return $entry;
        }

        if ($contextLimit === null) {
            // Whole: decoded, so a trace reads as lines rather than as one
            // string full of \n escapes. The logger wrote it with
            // json_encode() from PHP values, so decoding loses nothing it had.
            $decoded = json_decode($context, true);
            $entry['context'] = json_last_error() === JSON_ERROR_NONE ? $decoded : $context;
            return $entry;
        }

        $truncated = mb_strlen($context) > $contextLimit;
        $entry['context'] = $truncated ? mb_substr($context, 0, $contextLimit) . '…' : $context;
        $entry['context_truncated'] = $truncated;

        return $entry;
    }

    /**
     * One journal entry.
     *
     * data stays the JSON text the database returned rather than being
     * decoded and re-encoded here, which would add a second normalisation on
     * top of the database's. It is not the writer's original text, though:
     * MySQL's json column re-encodes on write — keys reordered, numbers held
     * as doubles, so 1.10 comes back 1.1 and a 20-digit integer in exponent
     * form. Seen on the test site; the Journal admin page's comment assumes
     * otherwise.
     *
     * @return array<string, mixed>
     */
    public static function journalEntry(object $row): array
    {
        return [
            'id' => self::text($row, 'id'),
            'recorded_at' => self::text($row, 'recorded_at'),
            'channel' => self::text($row, 'channel'),
            'data' => self::text($row, 'data'),
        ];
    }

    private static function text(object $row, string $column): string
    {
        $value = $row->{$column} ?? '';

        return is_scalar($value) ? (string) $value : '';
    }
}
