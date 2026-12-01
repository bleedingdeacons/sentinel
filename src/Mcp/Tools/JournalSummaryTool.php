<?php

declare(strict_types=1);

namespace Sentinel\Mcp\Tools;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\Store\JournalStore;
use Sentinel\Mcp\ToolException;

/**
 * sentinel_journal_summary — which channels have journal entries.
 */
class JournalSummaryTool extends BaseTool
{
    public function __construct(private JournalStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_journal_summary';
    }

    public function title(): string
    {
        return 'Summarise the journal';
    }

    public function description(): string
    {
        return 'Every Sentinel journal channel with its entry count and the site-time of its first and last entry. Start here to see what is being recorded, then use sentinel_journal_query.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'since' => [
                    'type' => 'string',
                    'description' => 'Count only entries at or after this site time: YYYY-MM-DD or YYYY-MM-DD HH:MM[:SS]. Omit to count everything.',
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
            throw new ToolException('There is no Sentinel journal on this site yet: nothing has been recorded, or the shared logger is not deployed.');
        }

        $channels = [];
        $total = 0;

        foreach ($this->store->summary($since) as $row) {
            $count = is_numeric($row->entries ?? null) ? (int) $row->entries : 0;
            $total += $count;

            $channels[] = [
                'channel' => is_scalar($row->channel ?? null) ? (string) $row->channel : '',
                'entries' => $count,
                'first_recorded_at' => is_scalar($row->first_recorded_at ?? null) ? (string) $row->first_recorded_at : null,
                'last_recorded_at' => is_scalar($row->last_recorded_at ?? null) ? (string) $row->last_recorded_at : null,
            ];
        }

        return [
            'since' => $since === '' ? null : $since,
            'timezone' => wp_timezone()->getName(),
            'entries' => $total,
            'channels' => $channels,
        ];
    }
}
