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
 * sentinel_journal_get — one journal entry by uuid.
 */
class JournalGetTool extends BaseTool
{
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/';

    public function __construct(private JournalStore $store)
    {
    }

    public function name(): string
    {
        return 'sentinel_journal_get';
    }

    public function title(): string
    {
        return 'Get a journal entry';
    }

    public function description(): string
    {
        return 'One Sentinel journal entry by its uuid — for example an id a plugin logged, or one returned by sentinel_journal_record.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'id' => [
                    'type' => 'string',
                    'description' => 'The entry\'s uuid, e.g. 3f2c1d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f.',
                ],
            ],
            'required' => ['id'],
            'additionalProperties' => false,
        ];
    }

    public function call(array $arguments): array
    {
        $id = strtolower($this->requiredString($arguments, 'id'));

        if (preg_match(self::UUID, $id) !== 1) {
            throw new ToolException(sprintf('"id" must be a uuid (8-4-4-4-12 hex digits); got "%s".', $id));
        }

        if (!$this->store->available()) {
            throw new ToolException('There is no Sentinel journal on this site yet: nothing has been recorded, or the shared logger is not deployed.');
        }

        $row = $this->store->find($id);

        if ($row === null) {
            throw new ToolException(sprintf('No journal entry %s.', $id));
        }

        return Present::journalEntry($row);
    }
}
