<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Admin;

use BleedingDeacons\WpMocks\Exceptions\WpDieException;
use BleedingDeacons\WpMocks\WpState;
use Sentinel\Admin\McpPage;
use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;

/*
 * Sentinel → MCP: Warden's key panel, the key shown once, and what the
 * server can do.
 */

afterEach(function () {
    $_POST = [];
});

it('registers the page and the key handlers, under the names used before Warden', function () {
    McpPage::init();

    expect(has_action('admin_post_sentinel_mcp_generate_key'))->not->toBeFalse()
        ->and(has_action('admin_post_sentinel_mcp_revoke_key'))->not->toBeFalse()
        ->and(has_action('admin_post_' . McpPage::SAVE_ACTION))->not->toBeFalse();

    McpPage::registerPage();
});

it('refuses users without the capability', function () {
    $this->denyCapability();

    McpPage::renderPage();
})->throws(WpDieException::class);

it('says there is no key until one is generated', function () {
    $html = $this->capture(fn () => McpPage::renderPage());

    expect($html)->toContain('No key has been generated')
        ->toContain('https://example.test/wp-json/sentinel/v1/mcp')
        ->toContain('claude mcp add --scope user --transport http sentinel-example-test https://example.test/wp-json/sentinel/v1/mcp')
        ->toContain('Bearer &lt;your API key&gt;')
        ->toContain('/plugin install sentinel --marketplace bleedingdeacons/sentinel');
});

it('shows a generated key once, in the panel and in the Claude Code command', function () {
    McpPage::keySection()->handleGenerate();

    $first = $this->capture(fn () => McpPage::renderPage());
    $second = $this->capture(fn () => McpPage::renderPage());

    preg_match_all('/snt_[0-9a-f]{64}/', $first, $m);
    $key = $m[0][0] ?? '';

    expect(array_unique($m[0]))->toHaveCount(1)
        ->and($first)->toContain('Bearer ' . $key)
        ->and(McpModule::key(new McpSettings())->verify($key))->toBeTrue()
        ->and($second)->not->toContain($key)
        ->and($second)->toContain('Active key')
        ->and(end(WpState::$redirects))->toEndWith('admin.php?page=' . McpPage::PAGE_SLUG);
});

it('revokes the key', function () {
    McpPage::keySection()->handleGenerate();
    McpPage::keySection()->handleRevoke();

    expect(McpModule::key(new McpSettings())->isIssued())->toBeFalse();
});

it('says when the key expires, three months after it was generated', function () {
    McpPage::keySection()->handleGenerate();

    $expires = gmdate('Y-m-d', strtotime('+3 months'));

    expect($this->capture(fn () => McpPage::renderPage()))->toContain('This key expires on ' . $expires)
        ->toContain('3 months (default)');
});

it('says an expired key has expired', function () {
    McpPage::keySection()->handleGenerate();
    (new McpSettings())->save(['api_key_created_at' => '2026-01-01 00:00:00']);

    expect($this->capture(fn () => McpPage::renderPage()))->toContain('This key expired on 2026-04-01 00:00:00 UTC');
});

it('says a key does not expire when the lifetime is never', function () {
    McpPage::keySection()->handleGenerate();
    (new McpSettings())->save(['key_lifetime_months' => 0]);

    expect($this->capture(fn () => McpPage::renderPage()))->toContain('This key does not expire.');
});

it('saves the lifetime, and only a lifetime it offers', function () {
    $_POST = ['key_lifetime_months' => '12'];
    McpPage::handleSave();
    expect((new McpSettings())->keyLifetimeMonths())->toBe(12);

    $_POST = ['key_lifetime_months' => '0'];
    McpPage::handleSave();
    expect((new McpSettings())->keyLifetimeMonths())->toBe(0);

    $_POST = ['key_lifetime_months' => '999'];
    McpPage::handleSave();
    expect((new McpSettings())->keyLifetimeMonths())->toBe(3);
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

    match ($handler) {
        'generate' => McpPage::keySection()->handleGenerate(),
        'revoke' => McpPage::keySection()->handleRevoke(),
        'save' => McpPage::handleSave(),
    };
})->with(['generate', 'revoke', 'save'])->throws(WpDieException::class);
