<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Logger\HasLogger;

/**
 * The MCP server: turns one decoded JSON-RPC request into one response.
 *
 * Ported from Promises, and like it implements MCP revision 2026-07-28, which
 * is stateless at the protocol layer — no session to establish, and any
 * request may be the first this process has seen. That is what lets an MCP
 * server live inside WordPress at all.
 *
 * Down-level clients are still served. A client speaking 2025-11-25 or
 * earlier opens with initialize and then sends notifications/initialized;
 * the first is answered with that client's own protocol version echoed back,
 * the second accepted silently, and nothing is remembered afterwards.
 *
 * Tools only: no resources, prompts, sampling or completions. The
 * capabilities object says so, so a client knows without probing.
 */
class Server
{
    use HasLogger;

    /**
     * The MCP revision this server implements.
     */
    public const PROTOCOL_VERSION = '2026-07-28';

    /**
     * Revisions this server will echo back to a client that opens with
     * initialize. Anything outside the list is answered with our own version
     * instead, which is the spec's instruction for an unsupported request.
     */
    private const SUPPORTED_PROTOCOL_VERSIONS = [
        '2026-07-28',
        '2025-11-25',
        '2025-06-18',
        '2025-03-26',
    ];

    /**
     * @param SiteIdentity|null $site Which site this is, named in the
     *                                instructions so a session connected to
     *                                several Sentinels can tell them apart.
     */
    public function __construct(private ToolRegistry $tools, private ?SiteIdentity $site = null)
    {
    }

    protected static function logChannel(): string
    {
        return 'mcp';
    }

    /**
     * Dispatch one request.
     *
     * @param mixed $payload The decoded request body.
     * @return array<string, mixed>|null The response, or null for a
     *                                   notification, which gets no reply.
     */
    public function handle(mixed $payload): ?array
    {
        if (!JsonRpc::isRequest($payload)) {
            return JsonRpc::error(
                is_array($payload) ? JsonRpc::id($payload) : null,
                JsonRpc::INVALID_REQUEST,
                'Not a JSON-RPC 2.0 request: expected an object with "jsonrpc": "2.0" and a string "method".'
            );
        }

        /** @var array<string, mixed> $payload */
        $method = (string) $payload['method'];
        $id = JsonRpc::id($payload);
        $params = JsonRpc::params($payload);

        // Every notifications/* method a client might send — initialized,
        // cancelled, progress — is something this server has nothing to do
        // about. Answering one, even with an error, breaks a down-level
        // client that is not listening for a reply.
        if (JsonRpc::isNotification($payload)) {
            return null;
        }

        try {
            return match ($method) {
                'initialize' => JsonRpc::result($id, $this->initialize($params)),
                'ping' => JsonRpc::result($id, []),
                'tools/list' => JsonRpc::result($id, ['tools' => $this->tools->describe()]),
                'tools/call' => JsonRpc::result($id, $this->callTool($params)),
                default => JsonRpc::error(
                    $id,
                    JsonRpc::METHOD_NOT_FOUND,
                    sprintf('Unknown method "%s". This server implements initialize, ping, tools/list and tools/call.', $method)
                ),
            };
        } catch (InvalidParamsException $e) {
            return JsonRpc::error($id, JsonRpc::INVALID_PARAMS, $e->getMessage());
        } catch (\Throwable $e) {
            self::logError('MCP dispatch failed: ' . $e->getMessage(), [
                'method' => $method,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return JsonRpc::error($id, JsonRpc::INTERNAL_ERROR, 'Internal server error.');
        }
    }

    /**
     * The initialize result, for down-level clients that still open with one.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? null;

        $version = is_string($requested) && in_array($requested, self::SUPPORTED_PROTOCOL_VERSIONS, true)
            ? $requested
            : self::PROTOCOL_VERSION;

        return [
            'protocolVersion' => $version,
            'capabilities' => [
                // The tool set is fixed for the life of a request, and there
                // is no connection to push a change down anyway.
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'sentinel',
                'title' => $this->site === null || $this->site->name === ''
                    ? 'Sentinel — log and journal MCP server'
                    : 'Sentinel — ' . $this->site->name,
                'version' => defined('SENTINEL_VERSION') ? (string) SENTINEL_VERSION : 'unknown',
            ],
            'instructions' => $this->instructions(),
        ];
    }

    /**
     * Guidance handed to the model alongside the tool list.
     *
     * The two clocks are the thing most worth saying: the log is stamped in
     * UTC and the journal in site time, and a model that assumes one clock
     * for both will filter one of them by the wrong hours.
     */
    private function instructions(): string
    {
        $lines = [];

        if ($this->site !== null) {
            // First, so it frames everything after it. A session may be
            // connected to several Sentinels with identical tool names.
            $lines[] = sprintf(
                'This server is the Sentinel on %s. Everything its tools return comes from that site alone; if other Sentinel servers are connected, they are other sites — say which site a result came from.',
                $this->site->describe()
            );
            $lines[] = '';
        }

        $lines = [
            ...$lines,
            'This server reads one WordPress site\'s Sentinel log and journal. Sentinel is the shared logger for the Bleeding Deacons plugin suite (Unity, Trusted, Scrutiny, Amber, Monitor and others); each plugin logs on its own channel, usually its own name.',
            '',
            'The log is diagnostic: PSR-3 levels (emergency, alert, critical, error, warning, notice, info, debug), pruned to a row cap, so old entries disappear. The journal is a durable record of JSON entries that plugins write on purpose, never pruned.',
            '',
            'Clocks differ. Log times (logged_at_utc, and the since/until filters of sentinel_log_query) are UTC. Journal times (recorded_at, and the journal tools\' since/until) are the site\'s own timezone. Dates are ISO: YYYY-MM-DD or YYYY-MM-DD HH:MM:SS.',
            '',
            'Start with sentinel_log_summary or sentinel_journal_summary to see which channels exist and how busy they are, then narrow with sentinel_log_query by channel, level and time. Every log entry carries a request_id; querying by it shows everything one request logged, which is usually how an error is explained. List results truncate long context; fetch one entry with sentinel_log_get for the whole of it.',
            '',
            'Journal entry data is the JSON text as the database returns it. MySQL normalises JSON when it stores it — keys may be reordered, spacing changes, and numbers are kept as doubles (1.10 reads 1.1; integers past 2^53 lose precision) — so treat it as the content of the entry, not the original bytes its writer sent.',
        ];

        if ($this->tools->has('sentinel_journal_record')) {
            $lines[] = '';
            $lines[] = 'sentinel_journal_record adds a permanent entry on the "mcp" channel. Journal entries cannot be edited or deleted, so record only what someone asked you to record.';
        }

        return implode("\n", $lines);
    }

    /**
     * tools/call.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     * @throws InvalidParamsException When name is missing or unknown.
     */
    private function callTool(array $params): array
    {
        $name = $params['name'] ?? null;

        if (!is_string($name) || $name === '') {
            throw new InvalidParamsException('tools/call requires a "name" string naming the tool to run.');
        }

        $tool = $this->tools->get($name);

        if ($tool === null) {
            throw new InvalidParamsException(sprintf(
                'Unknown tool "%s". Available tools: %s.',
                $name,
                implode(', ', array_keys($this->tools->all()))
            ));
        }

        $arguments = $params['arguments'] ?? [];

        if (!is_array($arguments)) {
            throw new InvalidParamsException('"arguments" must be an object.');
        }

        try {
            /** @var array<string, mixed> $arguments */
            $structured = $tool->call($arguments);
        } catch (ToolException $e) {
            return $this->toolError($e->getMessage());
        } catch (\Throwable $e) {
            self::logError('Tool "' . $name . '" threw: ' . $e->getMessage(), [
                'tool' => $name,
                'exception' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return $this->toolError(sprintf('The "%s" tool failed unexpectedly. The error has been logged.', $name));
        }

        $json = wp_json_encode($structured, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return [
            // Both forms: structuredContent for current clients, the text
            // block for those that predate it.
            'content' => [
                [
                    'type' => 'text',
                    'text' => $json === false ? '{}' : $json,
                ],
            ],
            'structuredContent' => $structured === [] ? new \stdClass() : $structured,
            'isError' => false,
        ];
    }

    /**
     * A failed tool call: a successful JSON-RPC response carrying isError.
     *
     * @return array<string, mixed>
     */
    private function toolError(string $message): array
    {
        return [
            'content' => [
                [
                    'type' => 'text',
                    'text' => $message,
                ],
            ],
            'isError' => true,
        ];
    }
}
