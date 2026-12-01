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
 * sentinel_log_get — one log entry, with its whole context.
 */
class LogGetTool extends BaseTool
{
    public function __construct(private LogStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_log_get';
    }

    public function title(): string
    {
        return 'Get a log entry';
    }

    public function description(): string
    {
        return 'One Sentinel log entry by id, with its full context decoded — the exception, stack trace and whatever else the plugin attached. Use after sentinel_log_query when an entry\'s context was truncated.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'integer',
                    'minimum' => 1,
                    'description' => 'The entry id, from sentinel_log_query.',
                ],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        $id = $this->requiredId($arguments, 'id');

        if (!$this->store->available()) {
            throw new ToolException('There is no Sentinel log to read on this site: the shared logger is not deployed, or has not written anything yet.');
        }

        $row = $this->store->find($id);

        if ($row === null) {
            throw new ToolException(sprintf('No log entry %d. It may have been pruned: the log keeps a capped number of rows and drops the oldest.', $id));
        }

        return Present::logEntry($row, null);
    }
}
