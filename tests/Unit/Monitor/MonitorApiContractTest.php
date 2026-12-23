<?php

declare(strict_types=1);

namespace Sentinel\Tests\Monitor;

use BleedingDeacons\WpMocks\WpState;
use Guardian\ProviderRegistry;
use Guardian\VerifiedIdentity;
use Mockery;
use Principle\Purpose;
use Principle\Testing\TestDevice;
use Scrutiny\Testing\Doubles\SpyAuditLogger;
use Sentinel\Monitor\Admin\DevicesPage;
use Sentinel\Monitor\Alerts\AcknowledgementNotifier;
use Sentinel\Monitor\Alerts\Alert;
use Sentinel\Monitor\Alerts\AlertApi;
use Sentinel\Monitor\Alerts\AlertDispatcher;
use Sentinel\Monitor\Alerts\AlertRequest;
use Sentinel\Monitor\Alerts\Fcm\FcmClient;
use Sentinel\Monitor\Alerts\Fcm\ServiceAccount;
use Sentinel\Monitor\Alerts\RecipientResolver;
use Sentinel\Monitor\Alerts\Transport\FcmTransport;
use Sentinel\Monitor\Auth\DeviceCodeStore;
use Sentinel\Monitor\Auth\DeviceRedirectValidator;
use Sentinel\Monitor\Auth\DeviceTokenMinter;
use Sentinel\Monitor\Auth\PasswordAuthenticator;
use Sentinel\Monitor\Auth\StateStore;
use Sentinel\Monitor\Core\RateLimiter;
use Sentinel\Monitor\Core\Settings;
use Sentinel\Monitor\Devices\CurrentDevice;
use Sentinel\Monitor\Devices\ResponderGate;
use Sentinel\Monitor\Rest\AlertController;
use Sentinel\Monitor\Rest\DeviceAuthController;
use Sentinel\Monitor\Rest\DirectoryController;
use Sentinel\Tests\Monitor\Fixtures\CommitteeStub;
use Sentinel\Tests\Monitor\Fixtures\InMemoryAlertContactRepository;
use Sentinel\Tests\Monitor\Fixtures\InMemoryAlertReplyRepository;
use Sentinel\Tests\Monitor\Fixtures\InMemoryAlertRepository;
use Sentinel\Tests\Monitor\Fixtures\InMemoryDeviceRepository;
use Sentinel\Tests\Monitor\Fixtures\MemberStub;
use Unity\Members\Interfaces\MemberFinder;
use Unity\Members\MemberQuery;
use Unity\Members\PreferredContact;
use Unity\Members\ResponderCertification;
use Unity\Testing\Doubles\GroupStub;
use Unity\Testing\Doubles\InMemoryCommitteeRepository;
use Unity\Testing\Doubles\InMemoryGroupFinder;
use Unity\Testing\Doubles\InMemoryMemberRepository;
use Unity\Testing\Doubles\InMemoryPasswordCredentialRepository;
use WP_Error;
use WP_REST_Request;

/*
 * What Monitor sends Sentinel, and what it gets back, from the file both
 * repositories keep: tests/fixtures/monitor-api.json.
 *
 * Handsets are updated by hand and some lag behind, so a field renamed here
 * is a handset that stops ringing. Each request goes through the registered
 * routes as the app sends it, all strings, and the whole answer is compared.
 *
 * Jo's handset is the one asking. Pat is on the telephones committee and has
 * a handset; Sam is not a responder and has none.
 */

/** When everything in the file happens. */
const CONTRACT_NOW = 1_790_000_000;

const CONTRACT_MESSAGE = '0b0e7a52-6c1c-4c3e-9d3a-0f6f1f1a2b3c';

/** @return array<string, mixed> */
function contractFile(): array
{
    return json_decode(
        (string) file_get_contents(dirname(__DIR__, 2) . '/fixtures/monitor-api.json'),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
}

/**
 * Compare as JSON, where an empty list and an empty object differ.
 *
 * @param mixed $value
 */
function contractJson(mixed $value): mixed
{
    return json_decode(json_encode($value, JSON_THROW_ON_ERROR), false, flags: JSON_THROW_ON_ERROR);
}

beforeEach(function () {
    WpState::$transients = [];
    WpState::$options = [];
    WpState::$restRoutes = [];
    $_SERVER['REMOTE_ADDR'] = '198.51.100.7';

    $this->startedAt = time();
    $this->handset = TestDevice::generate();
    $this->devices = new InMemoryDeviceRepository();
    $this->alerts = new InMemoryAlertRepository();
    $this->contacts = new InMemoryAlertContactRepository();
    $this->replies = new InMemoryAlertReplyRepository();
    $this->codes = new DeviceCodeStore();
    $this->pushed = [];

    $responder = static fn(int $id, string $name, string $mobile = '', string $landline = ''): MemberStub =>
        new MemberStub(
            personalEmail: strtolower(strtok($name, ' ')) . '@example.test',
            twelfthStepper: false,
            telephoneResponder: true,
            id: $id,
            anonymousName: $name,
            homeGroup: 88,
            responderCertification: ResponderCertification::Certified,
            mobileNumber: $mobile,
            landlineNumber: $landline,
            preferredContact: $landline !== '' ? PreferredContact::Landline : PreferredContact::Mobile,
        );
    $people = [
        $responder(11, 'Jo B.'),
        $responder(12, 'Pat R.', '07700 900123', '0117 496 0001'),
        new MemberStub(
            personalEmail: 'sam@example.test',
            twelfthStepper: false,
            id: 13,
            anonymousName: 'Sam T.',
            homeGroup: 0,
        ),
    ];
    $this->members = new InMemoryMemberRepository($people);
    // Everyone answers to the search the shared file asks for, and only to it:
    // what matches a name is Unity's business, not this API's.
    $this->directory = Mockery::mock(MemberFinder::class);
    $searched = Mockery::on(static fn (MemberQuery $query): bool => $query->search === 'a b&c');
    $this->directory->shouldReceive('find')->with($searched)->andReturn($people);
    $this->directory->shouldReceive('count')->with($searched)->andReturn(count($people));
    $committees = new InMemoryCommitteeRepository(
        [new CommitteeStub('telephones', 'Telephones', id: 1), new CommitteeStub('nights', 'Nights', id: 2, parentId: 1)],
        ['telephones' => [12], 'nights' => []],
    );

    $minter = new DeviceTokenMinter();
    $this->token = $minter->mint();
    foreach ([['jo', 11, "Jo's phone", $this->token], ['pat', 12, "Pat's phone", $minter->mint()]] as [$who, $id, $label, $token]) {
        $this->devices->create(
            $minter->hash($token),
            $who . '@example.test',
            $id,
            $label,
            'android',
            'fcm',
            $who . '-push',
            $this->startedAt,
            $this->handset->publicKey()->toBase64(),
        );
    }

    $credentials = new InMemoryPasswordCredentialRepository();
    $credentials->seedPassword('jo@example.test', 'correct horse battery');
    $credentials->seedPassword('sam@example.test', 'correct horse battery');

    // Pushes are sealed and sent for real, and caught where they would leave.
    $account = (string) json_encode([
        'project_id'   => 'sentinel-monitor-alerts',
        'client_email' => 'pusher@example.test',
        'private_key'  => 'key-material',
    ]);
    WpState::$transients['sentinel_monitor_fcm_token_' . ServiceAccount::fromJson($account)?->fingerprint()] = 'cached';
    $settings = new Settings();
    $settings->setFcmServiceAccount($account);
    $this->stubHttp(function (string $url, array $args = []): array {
        $message = json_decode((string) ($args['body'] ?? ''), true)['message'];
        $this->pushed[$message['token']][] = $message['data'];

        return ['response' => ['code' => 200], 'body' => '{}'];
    });

    $gate = new ResponderGate($this->members);
    $current = new CurrentDevice($this->devices, $minter, $gate);
    $resolver = new RecipientResolver($this->devices, $this->members, $committees);
    $audit = new SpyAuditLogger();
    $limiter = new RateLimiter();
    $this->dispatcher = new AlertDispatcher(
        $this->alerts,
        $this->contacts,
        $this->devices,
        $gate,
        [new FcmTransport(new FcmClient(), $settings)],
    );
    $this->alertApi = new AlertApi($this->dispatcher);

    (new AlertController(
        $this->alerts,
        $this->contacts,
        $current,
        $audit,
        $this->devices,
        new AcknowledgementNotifier($this->alerts, $this->dispatcher),
        $this->replies,
        $resolver,
        $this->alertApi,
        $limiter,
    ))->registerRoutes();
    (new DirectoryController(
        $current,
        $this->members,
        $this->directory,
        new InMemoryGroupFinder([new GroupStub(88, 'Tuesday Bristol')]),
        $resolver,
        $audit,
        $limiter,
    ))->registerRoutes();
    (new DeviceAuthController(
        $this->devices,
        $minter,
        $this->codes,
        new DeviceRedirectValidator(),
        $gate,
        $current,
        new PasswordAuthenticator($credentials),
        new ProviderRegistry(),
        new StateStore(),
        $limiter,
        $audit,
    ))->registerRoutes();

    /** Raise an alert through the dispatcher, as a plugin does. */
    $this->raise = function (array $args): Alert {
        $request = AlertRequest::fromArray($args);
        $this->assertInstanceOf(AlertRequest::class, $request);

        return $this->dispatcher->dispatch($request, $this->startedAt);
    };

    $this->callRequest = fn(): Alert => ($this->raise)([
        'kind'      => 'call_request',
        'source'    => 'reach',
        'title'     => 'Callback wanted',
        'body'      => 'Café caller, BS5 — ring back',
        'reference' => 'CR-000123',
        'level'     => 'red',
        'ttl'       => 900,
        'payload'   => ['district' => 'BS5'],
        'contact'   => 'Alex, 0117 496 0000',
    ]);

    /** A message from Pat, to Jo unless it is sent to everybody. */
    $this->message = fn(array $args = []): Alert => ($this->raise)($args + [
        'kind'         => 'responder_message',
        'source'       => 'monitor',
        'title'        => 'Cover needed',
        'body'         => 'Can you take Friday?',
        'message_uuid' => CONTRACT_MESSAGE,
        'sender_email' => 'pat@example.test',
        'target_email' => 'jo@example.test',
    ]);

    /**
     * Send a request as the app does, to the route WordPress would pick.
     *
     * @param array<string, mixed> $request
     * @return array{int, mixed}
     */
    $this->send = function (array $request): array {
        $params = ($request['form'] ?? []) + ($request['query'] ?? []);
        foreach (WpState::$restRoutes as $route) {
            if (
                $route['args']['methods'] !== $request['method']
                || !preg_match('@^' . $route['route'] . '$@i', '/' . $request['path'], $path)
            ) {
                continue;
            }

            $this->assertSame(contractFile()['root'], 'wp-json/' . $route['namespace'] . '/');

            foreach (array_filter($path, 'is_string', ARRAY_FILTER_USE_KEY) as $name => $value) {
                $params[$name] = $value;
            }
            foreach ($route['args']['args'] ?? [] as $name => $rule) {
                if (!isset($params[$name])) {
                    $this->assertFalse($rule['required'] ?? false, "Sentinel requires \"$name\" and the app does not send it");
                    if (array_key_exists('default', $rule)) {
                        $params[$name] = $rule['default'];
                    }
                    continue;
                }
                if (isset($rule['sanitize_callback'])) {
                    $params[$name] = $rule['sanitize_callback']($params[$name]);
                }
            }

            $sent = new WP_REST_Request($params);
            if ($request['signed_in'] ?? false) {
                $sent->set_header('authorization', 'Bearer ' . $this->token);
            }

            $answer = $route['args']['callback']($sent);

            // WordPress's own shape for a refusal.
            return $answer instanceof WP_Error
                ? [$answer->get_error_data()['status'], [
                    'code'    => $answer->get_error_code(),
                    'message' => $answer->get_error_message(),
                    'data'    => $answer->get_error_data(),
                ]]
                : [$answer->get_status(), $answer->get_data()];
        }

        $this->fail("Sentinel has no route for {$request['method']} {$request['path']}");
    };

    /** Put the file's values where the server made its own up. */
    $this->steady = function (mixed $body): mixed {
        if (!is_array($body)) {
            return $body;
        }

        array_walk_recursive($body, function (mixed &$value, string|int $key): void {
            if (in_array($key, ['now', 'created_at', 'expires_at'], true)) {
                $this->assertIsInt($value);
                $value += CONTRACT_NOW - $this->startedAt;
                // The clock may tick between the arranging and the asking.
                $value = $key === 'now' && $value <= CONTRACT_NOW + 5 ? CONTRACT_NOW : $value;
            } elseif ($key === 'ack_at') {
                $this->assertEqualsWithDelta($this->startedAt, (int) $value, 5);
                $value = (string) CONTRACT_NOW;
            } elseif ($key === 'token') {
                $this->assertMatchesRegularExpression('/^\S{32,}$/', $value);
                $value = '{token}';
            } elseif ($key === 'message_uuid' && $value !== '' && $value !== CONTRACT_MESSAGE) {
                $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $value);
                $value = '{message_uuid}';
            }
        });

        return $body;
    };

    /** What must be true before the request, by its name in the file. */
    $this->arrange = [
        'waiting alerts' => function (): void {
            // The real store reads has_contact back from its own table.
            $this->alerts->alerts[0] = ($this->callRequest)()->withContact(true);
            ($this->raise)([
                'kind'         => 'notice',
                'source'       => 'sentinel',
                'title'        => 'Rota published',
                'level'        => 'blue',
                'response'     => 'none',
                'message_uuid' => CONTRACT_MESSAGE,
            ]);
        },
        'contact for an alert' => fn() => ($this->callRequest)(),
        'acknowledge' => fn() => ($this->callRequest)(),
        'reply' => fn() => ($this->message)(),
        'resend' => function (): void {
            $alert = ($this->callRequest)();
            $this->alerts->acknowledge($alert->id, 1, 'jo@example.test', $this->startedAt);
        },
        'message too often' => function (): void {
            foreach (range(1, 10) as $ignored) {
                ($this->send)(contractFile()['exchanges']['message a member']['request']);
            }
        },
    ];
});

afterEach(function () {
    unset($_SERVER['REMOTE_ADDR']);
    $_POST = [];
});

test('sentinel answers the app as the shared file says', function (string $name) {
    ['request' => $request, 'status' => $status, 'body' => $body] = contractFile()['exchanges'][$name];
    ($this->arrange[$name] ?? static fn() => null)();

    foreach ($request['form'] ?? [] as $field => $value) {
        $request['form'][$field] = match ($value) {
            '{code}' => $this->codes->issue(new VerifiedIdentity(email: 'jo@example.test', provider: 'google', sub: 'sub')),
            '{public_key}' => $this->handset->publicKey()->toBase64(),
            default => $value,
        };
    }

    [$answeredStatus, $answer] = ($this->send)($request);

    expect($answeredStatus)->toBe($status)
        ->and(contractJson(($this->steady)($answer)))->toEqual(contractJson($body));
})->with(fn(): array => array_combine(
    array_keys(contractFile()['exchanges']),
    array_map(static fn(string $name): array => [$name], array_keys(contractFile()['exchanges'])),
));

test('sentinel pushes what the shared file says', function (string $name, string $to) {
    match ($name) {
        'call request' => ($this->callRequest)(),
        'acknowledged by somebody else' => (function (): void {
            ($this->message)(['target_email' => '']);
            $this->pushed = [];
            ($this->send)(['method' => 'POST', 'path' => 'alerts/1/ack', 'signed_in' => true]);
        })(),
        'reply' => (function (): void {
            ($this->message)();
            ($this->send)(contractFile()['exchanges']['reply']['request']);
        })(),
        'handset removed' => (function (): void {
            $_POST = ['device_id' => '2'];
            $page = new DevicesPage($this->devices, $this->alerts, $this->alertApi, $this->members, $this->replies);
            (fn(): string => $this->removeFromRequest())->call($page);
        })(),
    };

    expect($this->pushed[$to] ?? [])->toHaveCount(1);
    $data = $this->pushed[$to][0];
    $opened = $this->handset->open(['v' => (int) $data['v']] + $data, Purpose::MONITOR_ALERT);
    expect($opened)->toBeString();

    expect(($this->steady)(json_decode((string) $opened, true)))->toEqual(contractFile()['pushes'][$name]);
})->with([
    'call request' => ['call request', 'pat-push'],
    'acknowledged by somebody else' => ['acknowledged by somebody else', 'pat-push'],
    'reply' => ['reply', 'pat-push'],
    'handset removed' => ['handset removed', 'pat-push'],
]);

test('every push in the shared file is checked', function () {
    expect(array_keys(contractFile()['pushes']))
        ->toBe(['call request', 'acknowledged by somebody else', 'reply', 'handset removed']);
});

test('sentinel takes sign-in at the address and callback the app uses', function () {
    $signIn = contractFile()['sign_in'];

    expect(array_column(WpState::$restRoutes, 'route'))->toContain('/' . $signIn['path'])
        ->and((new DeviceRedirectValidator())->isAllowed($signIn['query']['redirect_uri']))->toBeTrue();
});

test('the longest message is the length the app stops at', function () {
    expect(AlertRequest::BODY_MAX)->toBe(contractFile()['limits']['message_body']);
});
