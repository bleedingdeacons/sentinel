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
 * sentinel_log_summary — which channels have logged what, and how far back
 * the log reaches.
 */
class LogSummaryTool extends BaseTool
{
    public function __construct(private LogStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_log_summary';
    }

    public function title(): string
    {
        return 'Summarise the log';
    }

    public function description(): string
    {
        return 'Counts of Sentinel log entries per channel and level, with each one\'s most recent time, and the time span the log holds before pruning. Start here to see which plugins are logging and whether anything is erroring, then narrow with sentinel_log_query.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'Count only entries at or after this UTC time: YYYY-MM-DD or YYYY-MM-DD HH:MM[:SS]. Omit to count everything held.',
                ],
            ],
            'required' => [],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        $since = $this->since($arguments);

        if (!$this->store->available()) {
            throw new ToolException('There is no Sentinel log to read on this site: the shared logger is not deployed, or has not written anything yet.');
        }

        $summary = $this->store->summary($since);

        $channels = [];
        foreach ($summary['groups'] as $group) {
            $channel = is_scalar($group->channel ?? null) ? (string) $group->channel : '';
            $level = is_scalar($group->level ?? null) ? (string) $group->level : '';
            $count = is_numeric($group->entries ?? null) ? (int) $group->entries : 0;
            $latest = is_scalar($group->latest ?? null) ? (string) $group->latest : '';

            $channels[$channel] ??= ['channel' => $channel, 'entries' => 0, 'latest_utc' => '', 'levels' => []];
            $channels[$channel]['entries'] += $count;
            $channels[$channel]['levels'][$level] = $count;

            if ($latest > $channels[$channel]['latest_utc']) {
                $channels[$channel]['latest_utc'] = $latest;
            }
        }

        // Levels most severe first, so the eye lands on errors.
        foreach ($channels as &$channel) {
            uksort($channel['levels'], static function (string $a, string $b): int {
                $rank = array_flip(LogQueryTool::LEVELS);
                return ($rank[$a] ?? 99) <=> ($rank[$b] ?? 99);
            });
        }
        unset($channel);

        $span = $summary['span'];

        return [
            'since_utc' => $since === '' ? null : $since,
            'channels' => array_values($channels),
            'held' => [
                'entries' => $span !== null && is_numeric($span->entries ?? null) ? (int) $span->entries : 0,
                'oldest_utc' => $span !== null && is_scalar($span->oldest ?? null) ? (string) $span->oldest : null,
                'newest_utc' => $span !== null && is_scalar($span->newest ?? null) ? (string) $span->newest : null,
            ],
        ];
    }
}
