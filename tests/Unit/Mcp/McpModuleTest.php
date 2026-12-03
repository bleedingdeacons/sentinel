<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Sentinel\Mcp\McpModule;

/*
 * The tool set is the permission model: what is registered is all a client
 * can reach.
 */

// Reading and recording the journal need no switch: a client with the key
// gets all seven.
it('registers the six read tools and journal recording', function () {
    $tools = McpModule::tools();

    expect(array_keys($tools->all()))->toEqualCanonicalizing([
        'sentinel_log_summary',
        'sentinel_log_query',
        'sentinel_log_get',
        'sentinel_journal_summary',
        'sentinel_journal_query',
        'sentinel_journal_get',
        'sentinel_journal_record',
    ]);
});

it('is not killed unless SENTINEL_MCP_KILL is set', function () {
    expect(McpModule::killed())->toBeFalse();
});

it('registers its routes on rest_api_init', function () {
    McpModule::init();

    expect(has_action('rest_api_init', [McpModule::class, 'registerRoutes']))->not->toBeFalse();
});
