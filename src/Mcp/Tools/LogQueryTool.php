<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Tools;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\Store\LogStore;
use Sentinel\Mcp\ToolException;

/**
 * sentinel_log_query — search the shared log.
 */
class LogQueryTool extends BaseTool
{
    /**
     * Severity, most severe first, as the logger ranks it.
     */
    public const LEVELS = ['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug'];

    public function __construct(private LogStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_log_query';
    }

    public function title(): string
    {
        return 'Search the log';
    }

    public function description(): string
    {
        return 'Search the Sentinel log: what the suite\'s plugins have logged, newest first. Filter by channel (usually a plugin name, e.g. "unity"), minimum level ("error" means error and worse), text in the message or context, a UTC time window, or a request_id to see everything one request logged. Long context is truncated here; use sentinel_log_get for one entry in full. Use sentinel_log_summary first if you do not know which channels exist.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => array_merge(
                [
                    'channel' => [
                        'type' => 'string',
                        'description' => 'Only this channel. Omit for every channel.',
                    ],
                    'level' => [
                        'type' => 'string',
                        'enum' => self::LEVELS,
                        'description' => 'Minimum severity: this level and everything more severe. "warning" returns warning, error, critical, alert and emergency.',
                    ],
                    'exact_level' => [
                        'type' => 'boolean',
                        'default' => false,
                        'description' => 'Match level exactly instead of as a minimum.',
                    ],
                    'search' => [
                        'type' => 'string',
                        'description' => 'Text to find in the message or the context (case-insensitive substring).',
                    ],
                    'request_id' => [
                        'type' => 'string',
                        'description' => 'Only entries from this request (the 8-character request_id every entry carries).',
                    ],
                ],
                $this->timeSchema('UTC'),
                $this->pagingSchema(50, 200)
            ),
            'required' => [],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        if (!$this->store->available()) {
            throw new ToolException('There is no Sentinel log to read on this site: the shared logger is not deployed, or has not written anything yet.');
        }

        $limit = $this->limit($arguments, 50, 200);
        $offset = $this->offset($arguments);

        $result = $this->store->query(
            $this->channel($arguments),
            $this->levels($arguments),
            $this->optionalString($arguments, 'search'),
            $this->since($arguments),
            $this->until($arguments),
            strtolower($this->optionalString($arguments, 'request_id')),
            $this->oldestFirst($arguments),
            $limit,
            $offset
        );

        return $this->page(
            array_map(
                static fn (object $row): array => Present::logEntry($row, Present::LIST_CONTEXT_LIMIT),
                $result['rows']
            ),
            $result['total'],
            $limit,
            $offset
        );
    }

    /**
     * The levels to include, from "level" and "exact_level".
     *
     * @param array<string, mixed> $arguments
     * @return list<string> Empty for no level filter.
     * @throws ToolException
     */
    private function levels(array $arguments): array
    {
        $level = strtolower($this->optionalString($arguments, 'level'));

        if ($level === '') {
            return [];
        }

        $rank = array_search($level, self::LEVELS, true);

        if ($rank === false) {
            throw new ToolException(sprintf(
                '"level" must be one of %s; got "%s".',
                implode(', ', self::LEVELS),
                $level
            ));
        }

        if ($this->optionalBool($arguments, 'exact_level')) {
            return [$level];
        }

        // "debug" as a minimum is every level, which is no filter at all.
        if ($rank === count(self::LEVELS) - 1) {
            return [];
        }

        return array_slice(self::LEVELS, 0, $rank + 1);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function optionalBool(array $arguments, string $key): bool
    {
        return ($arguments[$key] ?? false) === true;
    }
}
