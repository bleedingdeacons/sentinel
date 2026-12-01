<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * One MCP tool.
 *
 * Implementations describe themselves well enough for a model to choose them
 * unaided — name, a description that says *when* to reach for the tool and not
 * only what it does, and a JSON Schema for the arguments.
 *
 * call() returns structured data. Wrapping it into MCP's content blocks is
 * Server's job, so tools never build protocol envelopes and can be tested by
 * asserting on a plain array.
 */
interface Tool
{
    /**
     * Unique machine name, e.g. "sentinel_log_query".
     */
    public function name(): string;

    /**
     * Short human-readable title for client UIs.
     */
    public function title(): string;

    /**
     * What the tool does and when to call it.
     */
    public function description(): string;

    /**
     * JSON Schema for the arguments object.
     *
     * @return array<string, mixed>
     */
    public function inputSchema(): array;

    /**
     * Whether the tool only reads.
     *
     * Surfaced to clients as the readOnlyHint annotation, which is what lets
     * a host decide a call needs confirming. Every tool here reads, except
     * sentinel_journal_record.
     */
    public function isReadOnly(): bool;

    /**
     * Execute the tool.
     *
     * @param array<string, mixed> $arguments Not validated against
     *                                        inputSchema beforehand —
     *                                        implementations check their own
     *                                        types.
     * @return array<string, mixed> Structured result, JSON-encodable.
     * @throws ToolException When the arguments are unusable or the store
     *                       refuses the operation. Server turns this into an
     *                       isError tool result, not a protocol error.
     */
    public function call(array $arguments): array;
}
