<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The set of tools this server exposes.
 *
 * Populated at boot by {@see McpModule}, which decides what goes in: the read
 * tools always, and sentinel_journal_record only when an administrator has
 * switched journal writes on.
 *
 * A tool that is not registered does not appear in tools/list and cannot be
 * called — there is no second permission check at call time, because the
 * registry is the permission check.
 */
class ToolRegistry
{
    /** @var array<string, Tool> Keyed by tool name. */
    private array $tools = [];

    public function add(Tool $tool): void
    {
        $this->tools[$tool->name()] = $tool;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    /**
     * @return array<string, Tool>
     */
    public function all(): array
    {
        return $this->tools;
    }

    /**
     * Every tool in MCP's tools/list shape, ordered by name so the listing is
     * stable across requests (2026-07-28 makes list results cacheable, and a
     * set that reshuffles defeats that).
     *
     * @return list<array<string, mixed>>
     */
    public function describe(): array
    {
        $tools = $this->tools;
        ksort($tools);

        $described = [];

        foreach ($tools as $tool) {
            $described[] = [
                'name' => $tool->name(),
                'title' => $tool->title(),
                'description' => $tool->description(),
                'inputSchema' => $tool->inputSchema(),
                'annotations' => [
                    'title' => $tool->title(),
                    'readOnlyHint' => $tool->isReadOnly(),
                    // Nothing here deletes or rewrites. The one write tool
                    // only ever adds a journal entry.
                    'destructiveHint' => false,
                    // Reads are idempotent; recording a journal entry is not —
                    // the same call twice makes two entries.
                    'idempotentHint' => $tool->isReadOnly(),
                    'openWorldHint' => false,
                ],
            ];
        }

        return $described;
    }
}
