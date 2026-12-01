<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Sentinel\Mcp\JsonRpc;
use Sentinel\Mcp\Server;
use Sentinel\Mcp\Tool;
use Sentinel\Mcp\ToolException;
use Sentinel\Mcp\ToolRegistry;

/*
 * The protocol layer: one decoded JSON-RPC request in, one response out.
 */

function serverWith(Tool ...$tools): Server
{
    $registry = new ToolRegistry();
    foreach ($tools as $tool) {
        $registry->add($tool);
    }

    return new Server($registry);
}

function rpc(string $method, array $params = [], int|string|null $id = 1): array
{
    return ['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params];
}

describe('initialize', function () {
    it('echoes a supported protocol version back', function () {
        $response = serverWith()->handle(rpc('initialize', ['protocolVersion' => '2025-06-18']));

        expect($response['result']['protocolVersion'])->toBe('2025-06-18')
            ->and($response['result']['serverInfo']['name'])->toBe('sentinel')
            ->and($response['result']['capabilities'])->toBe(['tools' => ['listChanged' => false]]);
    });

    it('answers an unknown version with its own', function () {
        $response = serverWith()->handle(rpc('initialize', ['protocolVersion' => '1999-01-01']));

        expect($response['result']['protocolVersion'])->toBe(Server::PROTOCOL_VERSION);
    });

    it('names the two clocks in its instructions', function () {
        $instructions = serverWith()->handle(rpc('initialize'))['result']['instructions'];

        expect($instructions)->toContain('UTC')->toContain('site\'s own timezone');
    });

    it('mentions journal recording only when the tool is registered', function () {
        $without = serverWith(new FakeTool('sentinel_log_query'))->handle(rpc('initialize'))['result']['instructions'];
        $with = serverWith(new FakeTool('sentinel_journal_record'))->handle(rpc('initialize'))['result']['instructions'];

        expect($without)->not->toContain('sentinel_journal_record')
            ->and($with)->toContain('sentinel_journal_record');
    });
});

describe('dispatch', function () {
    it('answers ping with an empty object', function () {
        expect(serverWith()->handle(rpc('ping'))['result'])->toEqual(new \stdClass());
    });

    it('lists tools with annotations', function () {
        $tools = serverWith(new FakeTool('b_tool'), new FakeTool('a_tool', readOnly: false))
            ->handle(rpc('tools/list'))['result']['tools'];

        expect(array_column($tools, 'name'))->toBe(['a_tool', 'b_tool'])
            ->and($tools[0]['annotations']['readOnlyHint'])->toBeFalse()
            ->and($tools[0]['annotations']['idempotentHint'])->toBeFalse()
            ->and($tools[1]['annotations']['readOnlyHint'])->toBeTrue();
    });

    it('returns nothing for a notification', function () {
        expect(serverWith()->handle(['jsonrpc' => '2.0', 'method' => 'notifications/initialized']))->toBeNull();
    });

    it('refuses something that is not a JSON-RPC request', function () {
        expect(serverWith()->handle(['hello' => 'world'])['error']['code'])->toBe(JsonRpc::INVALID_REQUEST);
    });

    it('reports an unknown method', function () {
        expect(serverWith()->handle(rpc('resources/list'))['error']['code'])->toBe(JsonRpc::METHOD_NOT_FOUND);
    });
});

describe('tools/call', function () {
    it('wraps a result as text and structured content', function () {
        $result = serverWith(new FakeTool('t', result: ['a' => 1]))
            ->handle(rpc('tools/call', ['name' => 't', 'arguments' => []]))['result'];

        expect($result['isError'])->toBeFalse()
            ->and($result['structuredContent'])->toBe(['a' => 1])
            ->and(json_decode($result['content'][0]['text'], true))->toBe(['a' => 1]);
    });

    it('passes the arguments through', function () {
        $tool = new FakeTool('t');
        serverWith($tool)->handle(rpc('tools/call', ['name' => 't', 'arguments' => ['x' => 'y']]));

        expect($tool->received)->toBe(['x' => 'y']);
    });

    it('turns a ToolException into an isError result the model can read', function () {
        $result = serverWith(new FakeTool('t', throws: new ToolException('No such entry.')))
            ->handle(rpc('tools/call', ['name' => 't']))['result'];

        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->toBe('No such entry.');
    });

    it('hides the detail of an unexpected failure', function () {
        $result = serverWith(new FakeTool('t', throws: new \RuntimeException('SQL: SELECT secret')))
            ->handle(rpc('tools/call', ['name' => 't']))['result'];

        expect($result['isError'])->toBeTrue()
            ->and($result['content'][0]['text'])->not->toContain('secret');
    });

    it('rejects an unknown tool as invalid params, naming the ones there are', function () {
        $error = serverWith(new FakeTool('real'))->handle(rpc('tools/call', ['name' => 'imaginary']))['error'];

        expect($error['code'])->toBe(JsonRpc::INVALID_PARAMS)
            ->and($error['message'])->toContain('real');
    });

    it('rejects arguments that are not an object', function () {
        $error = serverWith(new FakeTool('t'))->handle(rpc('tools/call', ['name' => 't', 'arguments' => 'x']))['error'];

        expect($error['code'])->toBe(JsonRpc::INVALID_PARAMS);
    });
});

class FakeTool implements Tool
{
    /** @var array<string, mixed>|null */
    public ?array $received = null;

    public function __construct(
        private string $name,
        private bool $readOnly = true,
        private array $result = ['ok' => true],
        private ?\Throwable $throws = null
    ) {
    }

    public function name(): string
    {
        return $this->name;
    }

    public function title(): string
    {
        return 'Fake';
    }

    public function description(): string
    {
        return 'A fake tool.';
    }

    public function inputSchema(): array
    {
        return ['type' => 'object'];
    }

    public function isReadOnly(): bool
    {
        return $this->readOnly;
    }

    public function call(array $arguments): array
    {
        $this->received = $arguments;

        if ($this->throws !== null) {
            throw $this->throws;
        }

        return $this->result;
    }
}
