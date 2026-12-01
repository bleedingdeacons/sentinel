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
 * sentinel_journal_query — search the journal.
 */
class JournalQueryTool extends BaseTool
{
    public function __construct(private JournalStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_journal_query';
    }

    public function title(): string
    {
        return 'Search the journal';
    }

    public function description(): string
    {
        return 'Search the Sentinel journal: durable JSON records the suite\'s plugins write on purpose (what happened, as opposed to the log\'s diagnostics). Newest first; filter by channel, text anywhere in the JSON (keys or values), or a site-time window. Each entry\'s data is the stored JSON text.';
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
                    'search' => [
                        'type' => 'string',
                        'description' => 'Text to find anywhere in the entry\'s JSON, keys included (case-insensitive substring). Searching "\"event\":\"shift_swapped\"" will not match reliably — stored JSON may be spaced differently; search a value instead.',
                    ],
                ],
                $this->timeSchema('site'),
                $this->pagingSchema(25, 100)
            ),
            'required' => [],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        if (!$this->store->available()) {
            throw new ToolException('There is no Sentinel journal on this site yet: nothing has been recorded, or the shared logger is not deployed.');
        }

        $limit = $this->limit($arguments, 25, 100);
        $offset = $this->offset($arguments);

        $result = $this->store->query(
            $this->channel($arguments),
            $this->optionalString($arguments, 'search'),
            $this->since($arguments),
            $this->until($arguments),
            $this->oldestFirst($arguments),
            $limit,
            $offset
        );

        return $this->page(
            array_map(
                static fn (object $row): array => Present::journalEntry($row),
                $result['rows']
            ),
            $result['total'],
            $limit,
            $offset
        );
    }
}
