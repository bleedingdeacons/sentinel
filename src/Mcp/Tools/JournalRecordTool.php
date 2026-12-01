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
 * sentinel_journal_record — add an entry to the journal.
 *
 * Registered only when an administrator has turned journal writes on (Sentinel
 * → MCP). Always on the "mcp" channel: the channel names who wrote an entry,
 * and letting a remote client write as "unity" or "trusted" would make the
 * journal's record of what those plugins did untrustworthy.
 */
class JournalRecordTool extends BaseTool
{
    public const CHANNEL = 'mcp';

    /** Bytes of encoded JSON one entry may take. */
    public const MAX_BYTES = 65536;

    public function __construct(private JournalStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_journal_record';
    }

    public function title(): string
    {
        return 'Record a journal entry';
    }

    public function isReadOnly(): bool
    {
        return false;
    }

    public function description(): string
    {
        return 'Add a permanent entry to the Sentinel journal, on the "mcp" channel. The entry is a JSON object of your choosing — include an "event" key saying what it records. Journal entries cannot be edited or deleted, so record only what you have been asked to. Returns the new entry\'s uuid.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'entry' => [
                    'type' => 'object',
                    'description' => 'The entry to record, e.g. {"event": "investigated", "summary": "..."}.',
                ],
            ],
            'required' => ['entry'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        $entry = $arguments['entry'] ?? null;

        // A JSON object decodes to an associative array. A list is an array
        // too, but is not an object, and nor is an empty one: "{}" and "[]"
        // both decode to [], so an empty entry is refused rather than guessed.
        if (!is_array($entry) || $entry === [] || array_is_list($entry)) {
            throw new ToolException('"entry" is required and must be a non-empty JSON object.');
        }

        $size = strlen((string) wp_json_encode($entry));

        if ($size > self::MAX_BYTES) {
            throw new ToolException(sprintf('"entry" is %d bytes as JSON; the limit is %d.', $size, self::MAX_BYTES));
        }

        if (!$this->store->writable()) {
            throw new ToolException('The journal cannot be written on this site: the shared logger is not deployed.');
        }

        // As an object, so it is stored as {} whatever its keys look like.
        $id = $this->store->record(self::CHANNEL, (object) $entry);

        if ($id === null) {
            throw new ToolException('The entry was not recorded. The reason has been logged on the "mcp" channel.');
        }

        return [
            'id' => $id,
            'channel' => self::CHANNEL,
        ];
    }
}
