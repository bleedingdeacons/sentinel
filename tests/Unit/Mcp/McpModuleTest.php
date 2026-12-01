<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;

/*
 * The tool set is the permission model: what is registered is all a client
 * can reach.
 */

it('registers the six read tools by default', function () {
    $tools = McpModule::tools(new McpSettings());

    expect(array_keys($tools->all()))->toEqualCanonicalizing([
        'sentinel_log_summary',
        'sentinel_log_query',
        'sentinel_log_get',
        'sentinel_journal_summary',
        'sentinel_journal_query',
        'sentinel_journal_get',
    ]);
});

it('adds journal recording only when an administrator allows it', function () {
    $settings = new McpSettings();
    $settings->save(['allow_journal_writes' => true]);

    expect(McpModule::tools($settings)->has('sentinel_journal_record'))->toBeTrue();
});

it('is not killed unless SENTINEL_MCP_KILL is set', function () {
    expect(McpModule::killed())->toBeFalse();
});

it('registers its routes on rest_api_init', function () {
    McpModule::init();

    expect(has_action('rest_api_init', [McpModule::class, 'registerRoutes']))->not->toBeFalse();
});
