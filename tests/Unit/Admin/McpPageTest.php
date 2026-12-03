<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Admin;

use BleedingDeacons\WpMocks\Exceptions\WpDieException;
use BleedingDeacons\WpMocks\WpState;
use Sentinel\Admin\McpPage;
use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;

/*
 * Sentinel → MCP: Warden's keys panel, a new key shown once, and what the
 * server can do.
 */

beforeEach(function () {
    \Brain\Monkey\Functions\when('submit_button')->alias(function (string $text = ''): void {
        echo '<button>' . $text . '</button>';
    });
});

afterEach(function () {
    $_POST = [];
});

function addMcpKey(string $label = 'Laptop', int $seconds = 30 * DAY_IN_SECONDS): void
{
    $_POST = ['label' => $label, 'auto_disable_after' => (string) $seconds];
    McpPage::keySection()->handleAdd();
    $_POST = [];
}

it('registers the page and the key handlers', function () {
    McpPage::init();

    foreach (['add', 'enable', 'disable', 'revoke', 'auto_disable'] as $verb) {
        expect(has_action('admin_post_sentinel_mcp_' . $verb . '_key'))->not->toBeFalse();
    }

    McpPage::registerPage();
});

it('refuses users without the capability', function () {
    $this->denyCapability();

    McpPage::renderPage();
})->throws(WpDieException::class);

it('says there are no keys until one is added', function () {
    $html = $this->capture(fn () => McpPage::renderPage());

    expect($html)->toContain('No keys have been added')
        ->toContain('Add API key')
        ->toContain('https://example.test/wp-json/sentinel/v1/mcp')
        ->toContain('claude mcp add --scope user --transport http sentinel-example-test https://example.test/wp-json/sentinel/v1/mcp')
        ->toContain('Bearer &lt;your API key&gt;')
        ->toContain('/plugin install sentinel --marketplace bleedingdeacons/sentinel');
});

it('shows a new key once, in the panel and in the Claude Code command', function () {
    addMcpKey('Build server');

    $first = $this->capture(fn () => McpPage::renderPage());
    $second = $this->capture(fn () => McpPage::renderPage());

    preg_match_all('/snt_[0-9a-f]{64}/', $first, $m);
    $key = $m[0][0] ?? '';

    expect(array_unique($m[0]))->toHaveCount(1)
        ->and($first)->toContain('Bearer ' . $key)
        ->and(McpModule::keys(new McpSettings())->verify($key)?->label)->toBe('Build server')
        ->and($second)->not->toContain($key)
        ->and($second)->toContain('Build server')
        ->and($second)->toMatch('/(30 days|29 days 23 hours) left/')
        ->and(end(WpState::$redirects))->toEndWith('admin.php?page=' . McpPage::PAGE_SLUG);
});

it('lists several keys, each with its own buttons', function () {
    addMcpKey('Laptop');
    addMcpKey('Desktop', HOUR_IN_SECONDS);

    $html = $this->capture(fn () => McpPage::renderPage());

    expect($html)->toContain('Laptop')
        ->toContain('Desktop')
        ->and(substr_count($html, 'name="action" value="sentinel_mcp_disable_key"'))->toBe(2)
        ->and(substr_count($html, 'name="action" value="sentinel_mcp_revoke_key"'))->toBe(2);
});

it('disables, enables and revokes one key', function () {
    addMcpKey('Laptop');
    $id = McpModule::keys(new McpSettings())->all()[0]->id;

    $_POST = ['key_id' => $id];
    McpPage::keySection()->handleDisable();
    expect(McpModule::keys(new McpSettings())->get($id)?->disabled)->toBeTrue()
        ->and($this->capture(fn () => McpPage::renderPage()))->toContain('>Disabled<');

    McpPage::keySection()->handleEnable();
    expect(McpModule::keys(new McpSettings())->get($id)?->disabled)->toBeFalse();

    McpPage::keySection()->handleRevoke();
    expect(McpModule::keys(new McpSettings())->isEmpty())->toBeTrue();
});

it('says the server can add journal entries, with no switch to turn it off', function () {
    $html = $this->capture(fn () => McpPage::renderPage());

    expect($html)->toContain('add journal entries on the &quot;mcp&quot; channel')
        ->not->toContain('allow_journal_writes');
});

it('says requests must be HTTPS and how the throttle behaves', function () {
    $html = $this->capture(fn () => McpPage::renderPage());

    expect($html)->toContain('Requests that are not HTTPS are refused.')
        ->toContain('After 20 failed attempts within 15 minutes');
});

it('refuses the handlers without the capability', function (string $handler) {
    $this->denyCapability();

    McpPage::keySection()->{$handler}();
})->with(['handleAdd', 'handleEnable', 'handleDisable', 'handleRevoke', 'handleAutoDisable'])->throws(WpDieException::class);
