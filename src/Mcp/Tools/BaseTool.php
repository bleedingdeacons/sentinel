<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Tools;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\Tool;
use Sentinel\Mcp\ToolException;

/**
 * Argument reading, shared by every tool.
 *
 * Nothing validates the arguments against inputSchema before call() runs —
 * the schema is advisory — so each accessor re-checks the type it needs and
 * throws a ToolException naming the argument when it does not get it. The
 * model reads that and retries; silently coercing a bad value into "no
 * filter" would answer a different question than the one asked.
 */
abstract class BaseTool implements Tool
{
    public function isReadOnly(): bool
    {
        return true;
    }

    /**
     * @param array<string, mixed> $arguments
     * @throws ToolException
     */
    protected function requiredString(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? null;

        if (!is_string($value) || trim($value) === '') {
            throw new ToolException(sprintf('"%s" is required and must be a non-empty string.', $key));
        }

        return trim($value);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function optionalString(array $arguments, string $key): string
    {
        $value = $arguments[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    /**
     * A channel name, sanitised the way the logger and journal sanitise
     * channels when they write them — so "Unity" finds what was logged as
     * "unity".
     *
     * @param array<string, mixed> $arguments
     */
    protected function channel(array $arguments): string
    {
        $value = $this->optionalString($arguments, 'channel');

        return $value === '' ? '' : sanitize_key($value);
    }

    /**
     * A required positive integer.
     *
     * @param array<string, mixed> $arguments
     * @throws ToolException
     */
    protected function requiredId(array $arguments, string $key): int
    {
        $value = $arguments[$key] ?? null;

        if (is_int($value) && $value > 0) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value) && (int) $value > 0) {
            return (int) $value;
        }

        throw new ToolException(sprintf('"%s" is required and must be a positive integer id.', $key));
    }

    /**
     * Whether results run oldest first. Newest first unless asked.
     *
     * @param array<string, mixed> $arguments
     * @throws ToolException
     */
    protected function oldestFirst(array $arguments): bool
    {
        $order = $this->optionalString($arguments, 'order');

        return match (strtolower($order)) {
            '', 'newest' => false,
            'oldest' => true,
            default => throw new ToolException(sprintf('"order" must be "newest" or "oldest"; got "%s".', $order)),
        };
    }

    /**
     * A page size, silently clamped. A model asking for 5,000 rows has
     * guessed at a limit, not made an error worth failing over.
     *
     * @param array<string, mixed> $arguments
     */
    protected function limit(array $arguments, int $default, int $max): int
    {
        $value = $arguments['limit'] ?? null;

        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        if (!is_int($value) || $value < 1) {
            return $default;
        }

        return min($value, $max);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    protected function offset(array $arguments): int
    {
        $value = $arguments['offset'] ?? null;

        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }

        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * A lower time bound, as the database compares it: "Y-m-d H:i:s".
     *
     * Accepts a date (midnight), or a date and time with a space or a "T"
     * between them, to the minute or the second. Empty when absent.
     *
     * @param array<string, mixed> $arguments
     * @throws ToolException
     */
    protected function since(array $arguments): string
    {
        $parsed = $this->time($arguments, 'since');

        return $parsed === null ? '' : $parsed[0]->format('Y-m-d H:i:s');
    }

    /**
     * An exclusive upper time bound. A bare date means "through the end of
     * that day", so it becomes midnight of the next.
     *
     * @param array<string, mixed> $arguments
     * @throws ToolException
     */
    protected function until(array $arguments): string
    {
        $parsed = $this->time($arguments, 'until');

        if ($parsed === null) {
            return '';
        }

        [$time, $dateOnly] = $parsed;

        return ($dateOnly ? $time->modify('+1 day') : $time)->format('Y-m-d H:i:s');
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array{0: \DateTimeImmutable, 1: bool}|null The time, and whether
     *                                                   it was a bare date.
     * @throws ToolException
     */
    private function time(array $arguments, string $key): ?array
    {
        $value = $this->optionalString($arguments, $key);

        if ($value === '') {
            return null;
        }

        $pattern = '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2})(?::(\d{2}))?)?$/';

        if (
            preg_match($pattern, $value, $m, PREG_UNMATCHED_AS_NULL) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])
        ) {
            throw new ToolException(sprintf(
                '"%s" must be a date (YYYY-MM-DD) or a date and time (YYYY-MM-DD HH:MM[:SS]); got "%s".',
                $key,
                $value
            ));
        }

        $dateOnly = ($m[4] ?? null) === null;
        $hour = (int) ($m[4] ?? 0);
        $minute = (int) ($m[5] ?? 0);
        $second = (int) ($m[6] ?? 0);

        if ($hour > 23 || $minute > 59 || $second > 59) {
            throw new ToolException(sprintf('"%s" is not a real time: "%s".', $key, $value));
        }

        // The zone is irrelevant: nothing here converts between zones, the
        // value is only reformatted. UTC keeps a DST gap from shifting it.
        $time = (new \DateTimeImmutable('@0'))
            ->setDate((int) $m[1], (int) $m[2], (int) $m[3])
            ->setTime($hour, $minute, $second);

        return [$time, $dateOnly];
    }

    /**
     * The standard limit/offset/order properties, for an inputSchema.
     *
     * @return array<string, mixed>
     */
    protected function pagingSchema(int $default, int $max): array
    {
        return [
            'order' => [
                'type' => 'string',
                'enum' => ['newest', 'oldest'],
                'default' => 'newest',
                'description' => 'newest first (the default) or oldest first. Oldest first reads one request\'s entries in the order they happened.',
            ],
            'limit' => [
                'type' => 'integer',
                'minimum' => 1,
                'maximum' => $max,
                'default' => $default,
                'description' => sprintf('How many entries to return. Defaults to %d, capped at %d.', $default, $max),
            ],
            'offset' => [
                'type' => 'integer',
                'minimum' => 0,
                'default' => 0,
                'description' => 'How many matching entries to skip, to page through a large result.',
            ],
        ];
    }

    /**
     * since/until properties for an inputSchema, naming the clock.
     *
     * @return array<string, mixed>
     */
    protected function timeSchema(string $clock): array
    {
        return [
            'since' => [
                'type' => 'string',
                'description' => sprintf('Only entries at or after this %s time: YYYY-MM-DD or YYYY-MM-DD HH:MM[:SS].', $clock),
            ],
            'until' => [
                'type' => 'string',
                'description' => sprintf('Only entries before this %s time. A bare date includes the whole of that day.', $clock),
            ],
        ];
    }

    /**
     * A page of entries, with what a model needs to decide whether to ask
     * for more.
     *
     * @param list<array<string, mixed>> $entries
     * @return array<string, mixed>
     */
    protected function page(array $entries, int $total, int $limit, int $offset): array
    {
        return [
            'entries' => $entries,
            'returned' => count($entries),
            'total' => $total,
            'limit' => $limit,
            'offset' => $offset,
            'has_more' => ($offset + count($entries)) < $total,
        ];
    }
}
