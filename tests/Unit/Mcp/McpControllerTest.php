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
use Warden\SingleKey\KeyLifetime;
use Warden\SingleKey\SingleKey;
use Warden\SingleKey\SingleKeyStorage;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/*
 * The transport: authentication, body handling and the routes.
 *
 * One real key is generated per test. Argon2id is slow on purpose, so the
 * suite pays for it here rather than faking the hash and testing nothing.
 */

beforeEach(function () {
    WpState::$restRoutes = [];
    $this->settings = new McpSettings();
    $this->keys = McpModule::key($this->settings);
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
        $key = $this->keys->generate();

        expect($this->controller->authenticate(mcpRequest('', ['Authorization' => 'Bearer ' . $key])))->toBeTrue();
    });

    it('accepts the key in X-API-Key', function () {
        $key = $this->keys->generate();

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('rejects a wrong key with 401', function () {
        $this->keys->generate();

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
        // SingleKey reads the stored hash once per verify of a key-shaped
        // string, so the storage's read count is the verify count.
        $storage = new CountingKeyStorage();
        $controller = new McpController(new Server($this->tools), new SingleKey($storage, new KeyFormat('snt_')), $this->tools);

        $request = mcpRequest('', ['Authorization' => 'Bearer ' . WRONG_KEY]);
        $results = [$controller->authenticate($request), $controller->authenticate($request), $controller->authenticate($request)];

        expect($results)->each->toBeInstanceOf(WP_Error::class)
            ->and($storage->reads)->toBe(1);
    });

    it('checks a different request afresh', function () {
        $key = $this->keys->generate();

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY])))->toBeInstanceOf(WP_Error::class)
            ->and($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('still accepts a key issued before Warden', function () {
        // What Sentinel's own ApiKeyManager stored: same format, same hash.
        $legacy = 'snt_' . str_repeat('ab', 32);
        $this->settings->save([
            'api_key_hash' => password_hash($legacy, PASSWORD_ARGON2ID, ['memory_cost' => 65536, 'time_cost' => 4, 'threads' => 1]),
            'api_key_prefix' => substr($legacy, 0, 12),
            'api_key_created_at' => '2026-12-01 00:00:00',
        ]);

        expect($this->controller->authenticate(mcpRequest('', ['X-API-Key' => $legacy])))->toBeTrue();
    });

    it('rejects a key that has been revoked', function () {
        $key = $this->keys->generate();
        $this->keys->revoke();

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
        $key = $this->keys->generate();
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
        $key = $this->keys->generate();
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
        $key = $this->keys->generate();
        $result = $this->throttled->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('sentinel_mcp_too_many_attempts')
            ->and($result->get_error_data()['status'])->toBe(429)
            ->and($this->throttle->failures('203.0.113.7'))->toBe(2);
    });

    it('does not verify a key from a blocked address', function () {
        $storage = new CountingKeyStorage();
        $controller = new McpController(new Server($this->tools), new SingleKey($storage, new KeyFormat('snt_')), $this->tools, null, $this->throttle);

        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));
        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));
        $controller->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));

        expect($storage->reads)->toBe(2);
    });

    it('leaves other addresses alone', function () {
        $key = $this->keys->generate();
        $this->throttled->authenticate(mcpRequest());
        $this->throttled->authenticate(mcpRequest());

        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';

        expect($this->throttled->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('does not count a request that succeeds', function () {
        $key = $this->keys->generate();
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

// A key lives three months unless the lifetime is changed on Sentinel → MCP.
describe('key lifetime', function () {
    beforeEach(function () {
        $this->lifetimeAt = fn (int $offsetSeconds, int $months = 3): McpController => new McpController(
            new Server($this->tools),
            $this->keys,
            $this->tools,
            null,
            null,
            new KeyLifetime($months, static fn (): int => time() + $offsetSeconds)
        );
    });

    it('accepts a key inside its lifetime', function () {
        $key = $this->keys->generate();

        expect(($this->lifetimeAt)(80 * DAY_IN_SECONDS)->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('refuses an expired key with 401 and tells its holder why', function () {
        $key = $this->keys->generate();

        $result = ($this->lifetimeAt)(100 * DAY_IN_SECONDS)->authenticate(mcpRequest('', ['X-API-Key' => $key]));

        expect($result)->toBeInstanceOf(WP_Error::class)
            ->and($result->get_error_code())->toBe('sentinel_mcp_key_expired')
            ->and($result->get_error_data())->toBe(['status' => 401])
            ->and($result->get_error_message())->toContain('expired on');
    });

    // Only someone holding the key learns it expired; a wrong key reads as
    // any other wrong key.
    it('gives a wrong key the ordinary refusal even after expiry', function () {
        $this->keys->generate();

        $result = ($this->lifetimeAt)(100 * DAY_IN_SECONDS)->authenticate(mcpRequest('', ['X-API-Key' => WRONG_KEY]));

        expect($result->get_error_code())->toBe('sentinel_mcp_unauthorized');
    });

    it('lets a longer lifetime revive an expired key', function () {
        $key = $this->keys->generate();

        expect(($this->lifetimeAt)(100 * DAY_IN_SECONDS, 6)->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue()
            ->and(($this->lifetimeAt)(5000 * DAY_IN_SECONDS, 0)->authenticate(mcpRequest('', ['X-API-Key' => $key])))->toBeTrue();
    });

    it('builds the lifetime from the setting', function () {
        expect(McpModule::keyLifetime($this->settings)?->months)->toBe(3);

        $this->settings->save(['key_lifetime_months' => 12]);
        expect(McpModule::keyLifetime($this->settings)?->months)->toBe(12);

        $this->settings->save(['key_lifetime_months' => 0]);
        expect(McpModule::keyLifetime($this->settings)?->expires())->toBeFalse();
    });
});

describe('settings', function () {
    it('keeps the plain key out of the option row', function () {
        $key = $this->keys->generate();

        $stored = WpState::$options[McpSettings::OPTION_KEY];

        expect(json_encode($stored))->not->toContain(substr($key, 12))
            ->and($stored['api_key_prefix'])->toBe(substr($key, 0, 12))
            ->and($key)->toStartWith('snt_');
    });

    it('defaults to no key and a three-month lifetime', function () {
        expect($this->keys->isIssued())->toBeFalse()
            ->and($this->settings->keyHash())->toBe('')
            ->and($this->settings->keyLifetimeMonths())->toBe(3);
    });

    it('reads anything but an offered lifetime as the default', function (mixed $value, int $months) {
        expect(McpSettings::lifetimeChoice($value))->toBe($months);
    })->with([
        'one month' => ['1', 1],
        'a year' => [12, 12],
        'never' => ['0', 0],
        'not offered' => ['7', 3],
        'negative' => ['-1', 3],
        'junk' => ['forever', 3],
        'missing' => [null, 3],
    ]);

    it('keeps the key in the same three fields as before Warden', function () {
        $this->keys->generate();

        expect(WpState::$options[McpSettings::OPTION_KEY])->toHaveKeys(['api_key_hash', 'api_key_prefix', 'api_key_created_at'])
            ->and(WpState::$options[McpSettings::OPTION_KEY]['api_key_hash'])->toStartWith('$argon2id$');
    });

    it('clears all three on revoke', function () {
        $this->keys->generate();
        $this->keys->revoke();

        expect($this->settings->keyHash())->toBe('')
            ->and($this->settings->keyDisplayPrefix())->toBe('')
            ->and($this->settings->keyCreatedAt())->toBe('');
    });

    // The journal-writes switch was removed in 3.10. A row saved before then
    // still carries it; the next save drops it with anything else unknown.
    it('ignores keys it does not know when saving, the old journal switch included', function () {
        WpState::$options[McpSettings::OPTION_KEY] = ['allow_journal_writes' => false];
        $this->settings->save(['surprise' => 1, 'api_key_prefix' => 'snt_abc']);

        expect(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('surprise')
            ->and(WpState::$options[McpSettings::OPTION_KEY])->not->toHaveKey('allow_journal_writes')
            ->and($this->settings->keyDisplayPrefix())->toBe('snt_abc');
    });
});

/**
 * Key storage that counts reads of the hash — one per verify of a key-shaped
 * string — and has no key, so every verify fails.
 */
class CountingKeyStorage implements SingleKeyStorage
{
    public int $reads = 0;

    public function keyHash(): string
    {
        $this->reads++;

        return '';
    }

    public function keyDisplayPrefix(): string
    {
        return '';
    }

    public function keyCreatedAt(): string
    {
        return '';
    }

    public function storeKey(string $hash, string $displayPrefix, string $createdAt): void
    {
    }

    public function clearKey(): void
    {
    }
}
