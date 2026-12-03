<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use BleedingDeacons\WpMocks\WpState;
use Brain\Monkey\Functions;
use Sentinel\Mcp\JsonRpc;
use Sentinel\Mcp\McpController;
use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;
use Sentinel\Mcp\Server;
use Sentinel\Mcp\ToolRegistry;
use Warden\FailureThrottle;
use Warden\KeyFormat;
use Warden\KeySet\KeyRecord;
use Warden\KeySet\KeySet;
use Warden\KeySet\KeySetStorage;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/*
 * The transport: authentication, body handling and the routes.
 *
 * One real key is issued per test. Argon2id is slow on purpose, so the
 * suite pays for it here rather than faking the hash and testing nothing.
 */

beforeEach(function () {
    WpState::$restRoutes = [];
    $this->settings = new McpSettings();
    $this->keys = McpModule::keys($this->settings);
    $this->issue = fn (int $seconds = 0, string $label = 'Test'): string => $this->keys->issue($label, $seconds)[0];
    $this->tools = new ToolRegistry();
    $this->controller = new McpController(new Server($this->tools), $this->keys, $this->tools);
});

const WRONG_KEY = 'snt_0000000000000000000000000000000000000000000000000000000000000000';

function mcpRequest(string $body = '', array $headers = [], string $route = '/sentinel/v1/mcp'): WP_REST_Request
{
    return new WP_REST_Request([], $route, array_change_key_case($headers, CASE_LOWER), $body);
}

describe('routes', function () {
    it('registers /mcp and /mcp/health under sentinel/v1', function () {
        $this->controller->registerRoutes();

        expect(array_column(WpState::$restRoutes, 'route'))->toBe(['/mcp', '/mcp/health'])
            ->and(array_unique(array_column(WpState::$restRoutes, 'namespace')))->toBe(['sentinel/v1']);
    });

    it('builds the endpoint URL from rest_url()', function () {
        expect(McpController::endpointUrl())->toBe('https://example.test/wp-json/sentinel/v1/mcp');
    });
});

describe('authenticate', function () {
    it('accepts the key as a bearer token', function () {
        $key = ($this->issue)();

        expect($this->controller->authenticate(mcpRequest('', ['Authorization' => 'Bearer ' . $key])))->toBeTrue();
    });

    it('accepts the key in X-API-Key', function () {
        $key = ($this->issue)();

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('rejects a wrong key with 401', function () {
        ($this->issue)();

        $result = $this->controller->authenticate(mcpRequest('', ['Authorization' => 'Bearer ' . WRONG_KEY]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_data()['status'])->toBe(401);
    });

    it('rejects everything while no key is configured', function () {
        expect($this->controller->authenticate(mcpRequest('', ['Authorization' => 'Bearer '])))->toBeInstanceOf(WP_Error::class)
            ->and($this->controller->authenticate(mcpRequest()))->toBeInstanceOf(WP_Error::class);
    });

    it('verifies a key once per request however often WordPress asks', function () {
        // Dispatch plus rest_send_allow_header() asking for POST and GET.
        // KeySet reads the stored records once per verify of a key-shaped
        // string, so the storage's read count is the verify count.
        $storage = new CountingKeyStorage();
        $controller = new McpController(new Server($this->tools), new KeySet($storage, new KeyFormat('snt_')), $this->tools);

        $request = mcpRequest('', ['Authorization' => 'Bearer ' . WRONG_KEY]);
        $results = [$controller->authenticate($request), $controller->authenticate($request), $controller->authenticate($request)];

        expect($results)->each->toBeInstanceOf(WP_Error::class)
            ->and($storage->reads)->toBe(1);
    });

    it('checks a different request afresh', function () {
        $key = ($this->issue)();

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY])))->toBeInstanceOf(WP_Error::class)
            ->and($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('still accepts the single key stored before 3.12', function () {
        // What Sentinel stored before the key list: same format, same hash.
        $legacy = 'snt_' . str_repeat('ab', 32);
        storeLegacyMcpKey($legacy, gmdate('Y-m-d H:i:s'));

        $controller = new McpController(new Server($this->tools), McpModule::keys(new McpSettings()), $this->tools);

        expect($controller->authenticate(mcpRequest('', ['X-API-Key' => $legacy])))->toBeTrue();
    });

    it('rejects a key that has been revoked', function () {
        [$key, $record] = $this->keys->issue('Test', 0);
        $this->keys->revoke($record->id);

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeInstanceOf(WP_Error::class);
    });
});

describe('handle', function () {
    it('answers a request with HTTP 200', function () {
        $response = $this->controller->handle(mcpRequest('{"jsonrpc":"2.0","id":7,"method":"ping"}'));

        expect($response->get_status())->toBe(200)
            ->and($response->get_data()['id'])->toBe(7);
    });

    it('answers a body that is not JSON with a parse error', function () {
        $data = $this->controller->handle(mcpRequest('{nope'))->get_data();

        expect($data['error']['code'])->toBe(JsonRpc::PARSE_ERROR);
    });

    it('refuses a batch', function () {
        $data = $this->controller->handle(mcpRequest('[{"jsonrpc":"2.0","id":1,"method":"ping"}]'))->get_data();

        expect($data['error']['code'])->toBe(JsonRpc::INVALID_REQUEST)
            ->and($data['error']['message'])->toContain('Batched');
    });

    it('acknowledges a notification with 202 and no body', function () {
        $response = $this->controller->handle(mcpRequest('{"jsonrpc":"2.0","method":"notifications/initialized"}'));

        expect($response->get_status())->toBe(202)
            ->and($response->get_data())->toBeNull();
    });
});

describe('GET and health', function () {
    it('answers GET on /mcp with 405', function () {
        expect($this->controller->streamNotSupported()->get_status())->toBe(405);
    });

    it('reports the tool list on health', function () {
        $data = $this->controller->health()->get_data();

        expect($data['status'])->toBe('ok')
            ->and($data['server'])->toBe('sentinel')
            ->and($data['tools'])->toBe([]);
    });

    it('corrects Allow to POST on /mcp only', function () {
        $mcp = new WP_REST_Response();
        $this->controller->correctAllowHeader($mcp, null, mcpRequest());

        $health = new WP_REST_Response();
        $this->controller->correctAllowHeader($health, null, mcpRequest('', [], '/sentinel/v1/mcp/health'));

        expect($mcp->get_headers())->toBe(['Allow' => 'POST'])
            ->and($health->get_headers())->toBe([]);
    });
});

// SiteGround's proxy cache served Promises' authenticated GET /health to a
// request with no key. These routes say no-store themselves rather than
// relying on Monitor, which boots only with Unity.
describe('no-store', function () {
    it('marks /mcp and /mcp/health responses, refusals included, as never to be cached', function (string $route, int $status) {
        $response = $this->controller->noStore(new WP_REST_Response(null, $status), null, mcpRequest('', [], $route));

        expect($response->get_headers()['Cache-Control'] ?? '')->toContain('no-store')->toContain('private');
    })->with([
        'mcp' => ['/sentinel/v1/mcp', 200],
        'health' => ['/sentinel/v1/mcp/health', 200],
        'a refusal' => ['/sentinel/v1/mcp/health', 401],
        'the 405 on GET' => ['/sentinel/v1/mcp', 405],
    ]);

    it('leaves other routes alone, Monitor\'s included', function (string $route) {
        $response = $this->controller->noStore(new WP_REST_Response(), null, mcpRequest('', [], $route));

        expect($response->get_headers())->not->toHaveKey('Cache-Control');
    })->with(['/sentinel/v1/alerts', '/sentinel/v1/mcpx', '/wp/v2/posts']);

    it('passes through anything that is not a response', function () {
        $error = new WP_Error('nope', 'nope');

        expect($this->controller->noStore($error, null, mcpRequest()))->toBe($error);
    });

    it('is hooked on rest_post_dispatch', function () {
        $this->controller->registerRoutes();

        expect(has_filter('rest_post_dispatch', [$this->controller, 'noStore']))->not->toBeFalse();
    });
});

describe('HTTPS', function () {
    afterEach(function () {
        WpState::$isSsl = true;
    });

    it('refuses a request that is not HTTPS with 403, before checking the key', function () {
        $key = ($this->issue)();
        WpState::$isSsl = false;

        $result = $this->controller->authenticate(mcpRequest('', ['Authorization' => 'Bearer ' . $key]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('sentinel_mcp_https_required')
            ->and($result->get_error_data()['status'])->toBe(403)
            ->and($result->get_error_message())->toContain('generate a new one');
    });

    it('counts a plain-HTTP request as a failure', function () {
        WpState::$isSsl = false;
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $throttle = new FailureThrottle(McpController::THROTTLE_NAME);
        $controller = new McpController(new Server($this->tools), $this->keys, $this->tools, null, $throttle);

        $controller->authenticate(mcpRequest());

        expect($throttle->failures('203.0.113.7'))->toBe(1);
        unset($_SERVER['REMOTE_ADDR']);
    });

    it('refuses plain HTTP on a production site', function () {
        Functions\when('wp_get_environment_type')->justReturn('production');
        WpState::$isSsl = false;

        expect(McpController::acceptsTransport())->toBeFalse();
    });

    it('accepts plain HTTP on a local site', function () {
        Functions\when('wp_get_environment_type')->justReturn('local');
        $key = ($this->issue)();
        WpState::$isSsl = false;

        expect(McpController::acceptsTransport())->toBeTrue()
            ->and($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });
});

describe('failure throttle', function () {
    beforeEach(function () {
        $_SERVER['REMOTE_ADDR'] = '203.0.113.7';
        $this->throttle = new FailureThrottle(McpController::THROTTLE_NAME, 2);
        $this->throttled = new McpController(new Server($this->tools), $this->keys, $this->tools, null, $this->throttle);
    });

    afterEach(function () {
        unset($_SERVER['REMOTE_ADDR']);
    });

    it('builds a throttle of its own when none is given', function () {
        $this->controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));

        expect((new FailureThrottle(McpController::THROTTLE_NAME))->failures('203.0.113.7'))->toBe(1);
    });

    it('counts each refused request once, however often WordPress asks', function () {
        $request = mcpRequest('', ['X-API-Key' => WRONG_KEY]);
        $this->throttled->authenticate($request);
        $this->throttled->authenticate($request);

        expect($this->throttle->failures('203.0.113.7'))->toBe(1);
    });

    it('refuses an address with 429 once its budget is spent, without verifying', function () {
        $this->throttled->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));
        $this->throttled->authenticate(mcpRequest());

        // A working key is refused too: the point is not to spend the
        // Argon2id verify at all.
        $key = ($this->issue)();
        $result = $this->throttled->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('sentinel_mcp_too_many_attempts')
            ->and($result->get_error_data()['status'])->toBe(429)
            ->and($this->throttle->failures('203.0.113.7'))->toBe(2);
    });

    it('does not verify a key from a blocked address', function () {
        $storage = new CountingKeyStorage();
        $controller = new McpController(new Server($this->tools), new KeySet($storage, new KeyFormat('snt_')), $this->tools, null, $this->throttle);

        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));
        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));
        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));

        expect($storage->reads)->toBe(2);
    });

    it('leaves other addresses alone', function () {
        $key = ($this->issue)();
        $this->throttled->authenticate(mcpRequest());
        $this->throttled->authenticate(mcpRequest());

        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';

        expect($this->throttled->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('does not count a request that succeeds', function () {
        $key = ($this->issue)();
        $this->throttled->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($this->throttle->failures('203.0.113.7'))->toBe(0);
    });

    it('adds Retry-After to its own 429s only', function () {
        $refused = new WP_REST_Response(null, 429);
        $this->throttled->retryAfter($refused, null, mcpRequest());

        $other = new WP_REST_Response(null, 429);
        $this->throttled->retryAfter($other, null, mcpRequest('', [], '/other/v1/thing'));

        $unauthorised = new WP_REST_Response(null, 401);
        $this->throttled->retryAfter($unauthorised, null, mcpRequest());

        expect((int) ($refused->get_headers()['Retry-After'] ?? 0))->toBeGreaterThan(0)->toBeLessThanOrEqual(FailureThrottle::DEFAULT_WINDOW_SECONDS)
            ->and($other->get_headers())->not->toHaveKey('Retry-After')
            ->and($unauthorised->get_headers())->not->toHaveKey('Retry-After');
    });
});

// Each key has its own switch and its own auto-disable timer.
describe('per-key switches', function () {
    beforeEach(function () {
        $this->now = time();
        $this->clocked = new KeySet($this->settings, new KeyFormat('snt_'), clock: fn (): int => $this->now);
        $this->clockedController = new McpController(new Server($this->tools), $this->clocked, $this->tools);
    });

    it('accepts any enabled key, each on its own', function () {
        $laptop = ($this->issue)(0, 'Laptop');
        $desktop = ($this->issue)(0, 'Desktop');

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $laptop])))->toBeTrue()
            ->and($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $desktop])))->toBeTrue();
    });

    it('refuses a disabled key with 401 and says so, leaving the others working', function () {
        [$laptop, $record] = $this->keys->issue('Laptop', 0);
        $desktop = ($this->issue)(0, 'Desktop');
        $this->keys->disable($record->id);

        $result = $this->controller->authenticate(mcpRequest('', ['X-API-Key' => $laptop]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('sentinel_mcp_key_disabled')
            ->and($result->get_error_data())->toBe(['status' => 401])
            ->and($result->get_error_message())->toContain('"Laptop"')
            ->and($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $desktop])))->toBeTrue();
    });

    it('refuses a key whose timer ran out, and says Enable restarts it', function () {
        [$key] = $this->clocked->issue('Short', HOUR_IN_SECONDS);
        $this->now += HOUR_IN_SECONDS;

        $result = $this->clockedController->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($result->get_error_code())->toBe('sentinel_mcp_key_timed_out')
            ->and($result->get_error_data())->toBe(['status' => 401])
            ->and($result->get_error_message())->toContain('Press Enable');
    });

    it('accepts the key again once enabled, for a full period', function () {
        [$key, $record] = $this->clocked->issue('Short', HOUR_IN_SECONDS);
        $this->now += 2 * HOUR_IN_SECONDS;
        $this->clocked->enable($record->id);
        $this->now += HOUR_IN_SECONDS - 1;

        expect($this->clockedController->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    // Only someone holding a key learns it is off; a wrong key reads as any
    // other wrong key.
    it('gives a wrong key the ordinary refusal', function () {
        [, $record] = $this->keys->issue('Laptop', 0);
        $this->keys->disable($record->id);

        $result = $this->controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));

        expect($result->get_error_code())->toBe('sentinel_mcp_unauthorized');
    });

    it('notes when a key was last used', function () {
        [$key, $record] = $this->keys->issue('Laptop', 0);

        $this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($this->keys->get($record->id)?->lastUsedAt)->not->toBe('');
    });
});

describe('settings', function () {
    it('keeps the plain key out of the option row', function () {
        $key = ($this->issue)();

        $stored = WpState::$options[McpSettings::OPTION_KEY];

        expect(json_encode($stored))->not->toContain(substr($key, 12))
            ->and($stored['api_keys'][0]['display_prefix'])->toBe(substr($key, 0, 12))
            ->and($key)->toStartWith('snt_');
    });

    it('defaults to no keys', function () {
        expect($this->keys->isEmpty())->toBeTrue()
            ->and($this->settings->keyRecords())->toBe([]);
    });

    it('moves the key stored before 3.12 into the list once, with a fresh timer', function () {
        $legacy = 'snt_' . str_repeat('cd', 32);
        storeLegacyMcpKey($legacy, gmdate('Y-m-d H:i:s', time() - DAY_IN_SECONDS));

        $keys = McpModule::keys(new McpSettings());
        McpModule::keys(new McpSettings());
        $record = $keys->all()[0];

        expect($keys->all())->toHaveCount(1)
            ->and($record->label)->toBe(McpSettings::LEGACY_KEY_LABEL)
            ->and($record->displayPrefix)->toBe(substr($legacy, 0, 12))
            ->and($record->autoDisableAfter)->toBe(90 * DAY_IN_SECONDS)
            ->and($record->isActive(time()))->toBeTrue()
            ->and($keys->verify($legacy)?->id)->toBe($record->id)
            ->and(WpState::$options[McpSettings::OPTION_KEY])->toHaveKey('api_keys')
            ->and(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('api_key_hash')
            ->and(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('key_lifetime_months');
    });

    it('carries the old lifetime over as the period', function (int $months, int $seconds) {
        storeLegacyMcpKey('snt_' . str_repeat('ef', 32), gmdate('Y-m-d H:i:s'), $months);

        expect(McpModule::keys(new McpSettings())->all()[0]->autoDisableAfter)->toBe($seconds);
    })->with([
        'one month' => [1, 30 * DAY_IN_SECONDS],
        'a year' => [12, 365 * DAY_IN_SECONDS],
        'never' => [0, 0],
    ]);

    it('brings over a key the old lifetime had expired, disabled', function () {
        storeLegacyMcpKey('snt_' . str_repeat('ef', 32), '2026-01-01 00:00:00');

        expect(McpModule::keys(new McpSettings())->all()[0]->status(time()))->toBe(KeyRecord::STATUS_DISABLED);
    });

    // Live ran 3.10, which never expired keys: an old key there must keep
    // working. Only a row 3.11 saved carries key_lifetime_months.
    it('keeps an old key enabled when the site never enforced a lifetime', function () {
        storeLegacyMcpKey('snt_' . str_repeat('ef', 32), '2026-01-01 00:00:00');
        unset(WpState::$options[McpSettings::OPTION_KEY]['key_lifetime_months']);

        $record = McpModule::keys(new McpSettings())->all()[0];

        expect($record->isActive(time()))->toBeTrue()
            ->and($record->autoDisableAfter)->toBe(90 * DAY_IN_SECONDS);
    });

    // The journal-writes switch was removed in 3.10. A row saved before then
    // still carries it; the next save drops it with anything else unknown.
    it('ignores keys it does not know when saving, the old journal switch included', function () {
        WpState::$options[McpSettings::OPTION_KEY] = ['allow_journal_writes' => false];
        $this->settings->save(['surprise' => 1]);

        expect(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('surprise')
            ->and(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('allow_journal_writes');
    });
});

/**
 * The single key Sentinel stored before 3.12, in the fields it used.
 */
function storeLegacyMcpKey(string $key, string $createdAt, int $months = 3): void
{
    WpState::$options[McpSettings::OPTION_KEY] = [
        'api_key_hash' => password_hash($key, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]),
        'api_key_prefix' => substr($key, 0, 12),
        'api_key_created_at' => $createdAt,
        'key_lifetime_months' => $months,
    ];
}

/**
 * Key storage that counts reads of the records — one per verify of a
 * key-shaped string — and has no keys, so every verify fails.
 */
class CountingKeyStorage implements KeySetStorage
{
    public int $reads = 0;

    public function keyRecords(): array
    {
        $this->reads++;

        return [];
    }

    public function storeKeyRecords(array $records): void
    {
    }
}
