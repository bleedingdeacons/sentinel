<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Sentinel\Mcp\McpController;
use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;
use Sentinel\Mcp\Server;
use Sentinel\Mcp\SiteIdentity;
use Sentinel\Mcp\ToolRegistry;

/*
 * One Claude Code session may be connected to several Sentinels — test,
 * staging, live — with identical tool names. Each server says which site it
 * is, and suggests a server name that does not collide with another site's.
 */

describe('SiteIdentity', function () {
    it('reads the site title and home URL', function () {
        $site = SiteIdentity::current();

        expect($site->name)->toBe('Test Site')
            ->and($site->url)->toBe('https://example.test/');
    });

    it('suggests a server name from the address, path included', function (string $url, string $expected) {
        expect((new SiteIdentity('AA Bristol', $url))->mcpServerName())->toBe($expected);
    })->with([
        'test bed in a subdirectory' => ['https://aa-bristol.org/amber/', 'sentinel-aa-bristol-org-amber'],
        'live site' => ['https://aa-bristol.org/', 'sentinel-aa-bristol-org'],
        'staging subdomain' => ['https://staging62.aa-bristol.org/', 'sentinel-staging62-aa-bristol-org'],
        'local site' => ['http://aa-bristol-future.local/', 'sentinel-aa-bristol-future-local'],
    ]);

    it('gives sites sharing a title different names', function () {
        $test = new SiteIdentity('AA Bristol', 'https://aa-bristol.org/amber/');
        $live = new SiteIdentity('AA Bristol', 'https://aa-bristol.org/');

        expect($test->mcpServerName())->not->toBe($live->mcpServerName());
    });

    it('falls back to a bare name for an address it cannot read', function () {
        expect((new SiteIdentity('', ''))->mcpServerName())->toBe('sentinel');
    });

    it('describes itself with or without a title', function () {
        expect((new SiteIdentity('AA Bristol', 'https://aa-bristol.org/'))->describe())->toBe('AA Bristol (https://aa-bristol.org/)')
            ->and((new SiteIdentity('', 'https://aa-bristol.org/'))->describe())->toBe('https://aa-bristol.org/');
    });
});

describe('the server names its site', function () {
    it('opens its instructions with the site, and titles itself after it', function () {
        $server = new Server(new ToolRegistry(), new SiteIdentity('AA Bristol', 'https://aa-bristol.org/amber/'));
        $result = $server->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => []])['result'];

        expect($result['instructions'])->toStartWith('This server is the Sentinel on AA Bristol (https://aa-bristol.org/amber/).')
            ->and($result['serverInfo']['title'])->toBe('Sentinel — AA Bristol')
            ->and($result['serverInfo']['name'])->toBe('sentinel');
    });

    it('keeps its old instructions and title when no site is given', function () {
        $result = (new Server(new ToolRegistry()))->handle(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])['result'];

        expect($result['instructions'])->toStartWith('This server reads one WordPress site')
            ->and($result['serverInfo']['title'])->toBe('Sentinel — log and journal MCP server');
    });

    it('reports its site on health', function () {
        $tools = new ToolRegistry();
        $site = new SiteIdentity('AA Bristol', 'https://aa-bristol.org/amber/');
        $controller = new McpController(new Server($tools, $site), McpModule::keys(new McpSettings()), $tools, $site);

        expect($controller->health()->get_data()['site'])->toBe(['name' => 'AA Bristol', 'url' => 'https://aa-bristol.org/amber/']);
    });

    it('wires the current site in through the module', function () {
        \BleedingDeacons\WpMocks\WpState::$restRoutes = [];
        McpModule::registerRoutes();

        $route = current(array_filter(\BleedingDeacons\WpMocks\WpState::$restRoutes, fn (array $r): bool => $r['route'] === '/mcp/health'));
        $controller = $route['args']['callback'][0];

        expect($controller->health()->get_data()['site'])->toBe(['name' => 'Test Site', 'url' => 'https://example.test/']);
    });
});
