<?php

declare(strict_types=1);

namespace Sentinel\Monitor\Rest;

if (!defined('ABSPATH')) {
    exit;
}

use Guardian\ProviderRegistry;
use Sentinel\Monitor\Auth\DeviceCodeStore;
use Sentinel\Monitor\Auth\DeviceRedirectValidator;
use Sentinel\Monitor\Auth\DeviceTokenMinter;
use Sentinel\Monitor\Auth\FirebaseSignIn;
use Sentinel\Monitor\Auth\PasswordAuthenticator;
use Sentinel\Monitor\Auth\StateStore;
use Sentinel\Monitor\Core\RateLimiter;
use Sentinel\Monitor\Devices\CurrentDevice;
use Sentinel\Monitor\Devices\Device;
use Sentinel\Monitor\Devices\DeviceRepository;
use Sentinel\Monitor\Devices\ResponderGate;
use Principle\XWingPublicKey;
use RuntimeException;
use Scrutiny\Audit\Interfaces\AuditLogger;
use Unity\Members\Interfaces\Member;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

use function add_action;
use function register_rest_route;
use function rest_url;

/**
 * REST controller: enrolling and managing Monitor handsets.
 *
 * Moved from Reach with the rest of the Monitor app's server side, and
 * unchanged in what it admits. It issues bearer tokens to a native app;
 * see {@see ResponderGate} for who may hold one.
 *
 * <b>Two ways in, one way out.</b> Both enrolment paths end at the same
 * place: a proven identity, checked against the gate, exchanged for a
 * device token. What differs is only how the identity is proven.
 *
 *   SSO — Monitor opens `/auth/device/start` in the system browser, which
 *   is an ordinary OAuth flow carrying a validated app redirect.
 *   {@see OAuthCallbackController} finishes it, mints a one-time code,
 *   and bounces it to the app, which posts it to
 *   `/auth/device/exchange`. The code, rather
 *   than the token, travels through the browser — see
 *   {@see DeviceCodeStore} for why that distinction matters.
 *
 *   Native Google — on Android and iOS Monitor shows the platform's own
 *   account picker, signs in to Firebase Auth with the result, and posts
 *   the Firebase ID token to `/auth/device/firebase`. No browser and no
 *   custom scheme; {@see FirebaseSignIn} pins the token to Sentinel's own
 *   Firebase project. The SSO path stays for the other providers, for
 *   the Windows head, and for a Monitor older than this route.
 *
 *   Password — Monitor posts credentials straight to
 *   `/auth/device/password`. No browser, no redirect, no custom scheme.
 *   This is what the Windows head uses when it is not packaged as MSIX
 *   and cannot claim one, and it is the fallback anywhere the browser
 *   round trip fails.
 *
 * Routes:
 *
 *   GET  /sentinel/v1/auth/device/start?provider=&redirect_uri=
 *   POST /sentinel/v1/auth/device/exchange   { code, label, platform, public_key, ... }
 *   POST /sentinel/v1/auth/device/firebase   { id_token, label, platform, public_key, ... }
 *   POST /sentinel/v1/auth/device/password   { email, password, label, platform, public_key, ... }
 *   POST /sentinel/v1/auth/device/push      { push_provider, push_token,
 *                                          lock_screen? }                [Bearer]
 *   GET  /sentinel/v1/auth/device/session                                    [Bearer]
 *   POST /sentinel/v1/auth/device/signout                                    [Bearer]
 *
 * The first four are public — they *are* the auth surface. The last
 * three authenticate with the device token itself.
 */
final class DeviceAuthController
{
    use \Sentinel\Logger\HasLogger;
    use RequiresSecureTransport;

    protected static function logChannel(): string
    {
        return 'monitor';
    }

    public const REST_NAMESPACE = 'sentinel/v1';

    /** Per-IP enrolment attempts allowed per window, and the window length. */
    private const ENROL_IP_MAX = 30;
    private const ENROL_IP_WINDOW = 15 * 60;

    /**
     * Handsets one responder may have enrolled at once.
     *
     * A responder legitimately has a couple — a phone and a desktop,
     * perhaps a tablet. The cap exists so a looping client cannot grow
     * the table without bound, and so a stack of forgotten enrolments
     * doesn't quietly become a stack of places alerts are still being
     * delivered. Reaching it revokes the least recently seen handset
     * rather than refusing the new one: someone standing there with a
     * new phone should not be locked out by an old one.
     */
    private const MAX_DEVICES_PER_MEMBER = 5;

    /** Defensive caps mirroring the column widths in WpdbDeviceRepository::install. */
    private const LABEL_MAX_BYTES = 200;
    private const PUSH_TOKEN_MAX_BYTES = 512;

    public function __construct(
        private readonly DeviceRepository $devices,
        private readonly DeviceTokenMinter $minter,
        private readonly DeviceCodeStore $codes,
        private readonly DeviceRedirectValidator $redirects,
        private readonly ResponderGate $gate,
        private readonly CurrentDevice $currentDevice,
        private readonly PasswordAuthenticator $authenticator,
        private readonly ProviderRegistry $providers,
        private readonly StateStore $stateStore,
        private readonly RateLimiter $rateLimiter,
        private readonly AuditLogger $auditLogger,
        private readonly ?FirebaseSignIn $firebase = null,
    ) {
    }

    public function register(): void
    {
        add_action('rest_api_init', [$this, 'registerRoutes']);
    }

    public function registerRoutes(): void
    {
        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/start',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'start'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'provider' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    // Deliberately NOT sanitize_text_field: it strips
                    // characters a URI legitimately contains. The value is
                    // validated as a whole against the allow-list instead,
                    // which is a stronger check than sanitising parts of it.
                    'redirect_uri' => [
                        'type'     => 'string',
                        'required' => true,
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/exchange',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'exchange'],
                'permission_callback' => '__return_true',
                'args'                => $this->enrolmentArgs([
                    'code' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                ]),
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/firebase',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'firebase'],
                'permission_callback' => '__return_true',
                // Not sanitised as text: a JWT is checked byte for byte
                // against its signature, and anything that altered it
                // could only turn a good token into a refused one.
                'args'                => $this->enrolmentArgs([
                    'id_token' => ['type' => 'string', 'required' => true],
                ]),
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/password',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'password'],
                'permission_callback' => '__return_true',
                // Passwords are not run through sanitize_text_field, for
                // the reason PasswordAuthController gives: it would
                // silently alter a chosen password.
                'args'                => $this->enrolmentArgs([
                    'email'    => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    'password' => ['type' => 'string', 'required' => true],
                ]),
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/push',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'updatePush'],
                'permission_callback' => '__return_true',
                'args'                => [
                    'push_provider' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                    'push_token' => [
                        'type'              => 'string',
                        'required'          => true,
                        'sanitize_callback' => 'sanitize_text_field',
                    ],
                    /**
                     * What the handset's lock screen does with alert
                     * text. Optional, because a build older than this
                     * does not send it and must not be refused for that.
                     */
                    'lock_screen' => [
                        'type'              => 'string',
                        'required'          => false,
                        'sanitize_callback' => 'sanitize_key',
                    ],
                ],
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/session',
            [
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => [$this, 'session'],
                'permission_callback' => '__return_true',
            ]
        );

        register_rest_route(
            self::REST_NAMESPACE,
            '/auth/device/signout',
            [
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => [$this, 'signout'],
                'permission_callback' => '__return_true',
            ]
        );
    }

    /**
     * Argument spec shared by the enrolment endpoints, merged with
     * whatever identifies the caller on that path.
     *
     * public_key is not marked required, so that a Monitor too old to send
     * one is told to update rather than that a parameter is missing.
     *
     * @param array<string, array<string, mixed>> $extra
     * @return array<string, array<string, mixed>>
     */
    private function enrolmentArgs(array $extra): array
    {
        return $extra + [
            'label' => [
                'type'              => 'string',
                'required'          => false,
                'default'           => '',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'platform' => [
                'type'              => 'string',
                'required'          => true,
                'sanitize_callback' => 'sanitize_key',
            ],
            'push_provider' => [
                'type'              => 'string',
                'required'          => false,
                'default'           => '',
                'sanitize_callback' => 'sanitize_key',
            ],
            'push_token' => [
                'type'              => 'string',
                'required'          => false,
                'default'           => '',
                'sanitize_callback' => 'sanitize_text_field',
            ],
            'public_key' => [
                'type'     => 'string',
                'required' => false,
                'default'  => '',
            ],
        ];
    }

    /**
     * Begin an SSO sign-in for a handset.
     *
     * Mints a PKCE verifier for every server-side flow (providers that
     * don't use PKCE ignore it) and stashes the validated app redirect
     * with the state, so {@see OAuthCallbackController} knows where to
     * send the exchange code.
     */
    public function start(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        $redirectUri = (string) $request->get_param('redirect_uri');
        if (!$this->redirects->isAllowed($redirectUri)) {
            // See DeviceRedirectValidator: the response says nothing
            // about why, so probing the allow-list yields nothing.
            return new WP_Error(
                'sentinel_invalid_redirect',
                'That redirect target is not permitted.',
                ['status' => 400],
            );
        }

        $providerName = (string) $request->get_param('provider');
        $provider = $this->providers->get($providerName);
        if ($provider === null || !$provider->isServerSide()) {
            return new WP_Error('sentinel_unknown_provider', 'Unknown provider.', ['status' => 400]);
        }

        $codeVerifier = bin2hex(random_bytes(32));
        $tokens = $this->stateStore->issue($providerName, '', $codeVerifier, $redirectUri);
        $callbackUrl = OAuthCallbackController::callbackUrl();

        $authUrl = $provider->getAuthorizationUrl(
            $tokens['state'],
            $tokens['nonce'],
            $callbackUrl,
            $codeVerifier,
        );

        $response = new WP_REST_Response(null, 302);
        $response->header('Location', $authUrl);
        return $response;
    }

    /**
     * Trade a one-time code from the SSO flow for a device token.
     */
    public function exchange(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        if ($this->overEnrolmentLimit()) {
            return $this->tooManyAttempts();
        }

        $identity = $this->codes->consume((string) $request->get_param('code'));
        if ($identity === null) {
            return new WP_Error(
                'sentinel_invalid_code',
                'That sign-in link has expired. Please sign in again.',
                ['status' => 400],
            );
        }

        // Re-run the gate even though the callback already did: a role
        // can be withdrawn between the browser redirect and this call.
        $member = $this->gate->authorisedMember($identity->email);
        if ($member === null) {
            return $this->notEligible();
        }

        return $this->enrol($request, $member, $identity->provider);
    }

    /**
     * Enrol a handset with a Firebase ID token from native Google sign-in.
     *
     * Refusals are kept apart because Monitor acts on each differently:
     * 503 means this intergroup has not set native sign-in up, and the
     * app falls back to the browser; 401 means the token itself was no
     * good; 403 is the same "not certified" every other path gives.
     */
    public function firebase(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        if ($this->overEnrolmentLimit()) {
            return $this->tooManyAttempts();
        }

        if ($this->firebase === null || !$this->firebase->isConfigured()) {
            return new WP_Error(
                'sentinel_firebase_unavailable',
                'Google sign-in on this device is not set up for this intergroup.',
                ['status' => 503],
            );
        }

        $identity = $this->firebase->verify((string) $request->get_param('id_token'));
        if ($identity === null) {
            return new WP_Error(
                'sentinel_invalid_id_token',
                'Google sign-in could not be confirmed. Please try again.',
                ['status' => 401],
            );
        }

        $member = $this->gate->authorisedMember($identity->email);
        if ($member === null) {
            return $this->notEligible();
        }

        return $this->enrol($request, $member, $identity->provider . ' (native)');
    }

    /**
     * Enrol a handset with an email and password, no browser involved.
     */
    public function password(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        if ($this->overEnrolmentLimit()) {
            return $this->tooManyAttempts();
        }

        $identity = $this->authenticator->attemptLogin(
            (string) $request->get_param('email'),
            (string) $request->get_param('password'),
            time(),
        );

        if ($identity === null) {
            return $this->invalidCredentials();
        }

        $member = $this->gate->authorisedMember($identity->email);
        if ($member === null) {
            // Distinct from invalid credentials on purpose. The
            // password was right; there is nothing to hide about the
            // account's existence at this point, and "your certification
            // has lapsed" is the message the responder needs in order to
            // do something about it.
            return $this->notEligible();
        }

        return $this->enrol($request, $member, PasswordAuthenticator::PROVIDER);
    }

    /**
     * Record a fresh push registration for the calling handset.
     *
     * Firebase rotates registration tokens without warning, and a stale
     * token is the single most common reason a handset stops ringing.
     * Monitor calls this whenever the platform hands it a new one.
     */
    public function updatePush(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        $device = $this->currentDevice->fromRequest($request, time());
        if ($device === null) {
            return $this->notAuthenticated();
        }

        $provider = $this->normalisePushProvider((string) $request->get_param('push_provider'));
        $token    = $this->cap((string) $request->get_param('push_token'), self::PUSH_TOKEN_MAX_BYTES);

        // A push provider with no token is a device that will never be
        // pushed to and doesn't know it. Refuse rather than store the
        // half-state.
        if ($provider !== Device::PUSH_NONE && $token === '') {
            return new WP_Error(
                'sentinel_missing_push_token',
                'A push token is required for that push provider.',
                ['status' => 400],
            );
        }

        $this->devices->updatePushToken($device->id, $provider, $token);

        // Carried on this call rather than given an endpoint of its own,
        // because Monitor already re-registers its push token at every
        // launch as the backstop against a silently rotated one. That
        // makes this a value refreshed whenever the app starts, which is
        // as fresh as a setting its owner can change at any moment is
        // ever going to be, for no extra request.
        //
        // Unrecognised values are dropped by the repository rather than
        // stored. Absent means the handset said nothing, which stays
        // whatever it last said rather than resetting to unknown — an
        // older build must not be able to erase a warning.
        $lockScreen = $request->get_param('lock_screen');
        if (is_string($lockScreen) && $lockScreen !== '') {
            $this->devices->recordLockScreen($device->id, $lockScreen);
        }

        return new WP_REST_Response([
            'updated'       => true,
            'push_provider' => $provider,
        ], 200);
    }

    /**
     * Who this handset is, and confirmation that it is still allowed.
     *
     * Monitor calls it at launch. A 401 here is the app's signal to drop
     * its stored token and show sign-in — which is how a revoked
     * certification reaches the handset as a message rather than as
     * alerts that silently stop arriving.
     */
    public function session(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        if (($insecure = $this->insecureTransport()) !== null) {
            return $insecure;
        }

        $now = time();
        $device = $this->currentDevice->fromRequest($request, $now);
        if ($device === null) {
            return $this->notAuthenticated();
        }

        $member = $this->currentDevice->memberFor($device);

        return new WP_REST_Response([
            'authorised'    => true,
            'device_id'     => $device->id,
            'responder'     => $member !== null ? $member->getAnonymousName() : '',
            'platform'      => $device->platform,
            'push_provider' => $device->pushProvider,
            'label'         => $device->label,
            // <b>Feature discovery, not a permission.</b> Every enrolled
            // handset may raise a message — see
            // {@see \Sentinel\Monitor\Rest\AlertController::raise()} on why there is
            // no capability to report. What this answers is whether this
            // *server* has those routes at all, so a handset newer than
            // the Sentinel it is pointed at hides the compose screen instead
            // of offering a button that 404s. Monitor reads an absent value
            // as false, which is the ordinary way round for an app that
            // updates itself faster than the site it talks to.
            'can_send'      => true,
        ], 200);
    }

    /**
     * Sign this handset out, revoking its token.
     *
     * Always reports success. A caller signing out with a token that is
     * already dead has got the outcome it asked for, and saying so
     * spares the app an error path for a state it cannot act on.
     */
    public function signout(WP_REST_Request $request): WP_REST_Response
    {
        $now = time();
        $device = $this->currentDevice->fromRequest($request, $now);
        if ($device !== null) {
            $this->devices->revoke($device->id, $now);
        }

        return new WP_REST_Response(['signed_out' => true], 200);
    }

    /**
     * Mint a token, store the handset, and answer the app.
     *
     * Shared tail of both enrolment paths — the point at which they
     * become indistinguishable.
     */
    private function enrol(WP_REST_Request $request, Member $member, string $provider): WP_REST_Response|WP_Error
    {
        $platform = Device::normalisePlatform((string) $request->get_param('platform'));
        if ($platform === '') {
            return new WP_Error(
                'sentinel_unknown_platform',
                'Unknown device platform.',
                ['status' => 400],
            );
        }

        $publicKey = XWingPublicKey::tryParse((string) $request->get_param('public_key'));
        if ($publicKey === null) {
            return new WP_Error(
                'sentinel_bad_public_key',
                'This version of Monitor is too old to sign in. Please update it and try again.',
                ['status' => 400],
            );
        }

        $pushProvider = $this->normalisePushProvider((string) $request->get_param('push_provider'));
        $pushToken    = $this->cap((string) $request->get_param('push_token'), self::PUSH_TOKEN_MAX_BYTES);
        if ($pushProvider === Device::PUSH_NONE) {
            // No transport means no token to keep, whatever was sent.
            $pushToken = '';
        }

        $label = $this->cap((string) $request->get_param('label'), self::LABEL_MAX_BYTES);
        $email = strtolower(trim($member->getPersonalEmail()));
        $now   = time();

        $this->pruneDevicesFor($email, $now);

        $token = $this->minter->mint();

        // A failed write must not become a successful-looking enrolment.
        // The repository throws rather than returning a row with id 0, so
        // the responder is told sign-in failed and can try again, instead
        // of being handed a token that 401s on its next use and sends them
        // round the sign-in loop with no explanation.
        try {
            $device = $this->devices->create(
                $this->minter->hash($token),
                $email,
                $member->getId(),
                $label,
                $platform,
                $pushProvider,
                $pushToken,
                $now,
                $publicKey->toBase64(),
            );
        } catch (RuntimeException $e) {
            self::logError('Handset enrolment failed', [
                'member' => $member->getId(),
                'error'  => $e->getMessage(),
            ]);

            return new WP_Error(
                'sentinel_enrolment_failed',
                'This handset could not be enrolled. Please try again, and tell your intergroup if it keeps happening.',
                ['status' => 500],
            );
        }

        $this->auditLogger->log(
            AuditLogger::ACTION_VIEW,
            AuditLogger::ENTITY_MEMBER,
            $member->getId(),
            'authentication',
            'Monitor device enrolled via ' . $provider,
        );

        // The only time the token is ever emitted. The handset stores it and
        // cannot ask for it again; losing it means enrolling afresh.
        return new WP_REST_Response([
            'token'         => $token,
            'device_id'     => $device->id,
            'responder'     => $member->getAnonymousName(),
            'platform'      => $platform,
            'push_provider' => $pushProvider,
        ], 201);
    }

    /**
     * Keep a responder's enrolments under {@see MAX_DEVICES_PER_MEMBER}
     * by revoking the least recently seen, oldest first, to make room
     * for the one being enrolled now.
     */
    private function pruneDevicesFor(string $email, int $now): void
    {
        $existing = $this->devices->findByMemberEmail($email);
        $surplus = (count($existing) + 1) - self::MAX_DEVICES_PER_MEMBER;
        if ($surplus <= 0) {
            return;
        }

        usort(
            $existing,
            static fn(Device $a, Device $b): int => [$a->lastSeenAt, $a->id] <=> [$b->lastSeenAt, $b->id],
        );

        foreach (array_slice($existing, 0, $surplus) as $stale) {
            $this->devices->revoke($stale->id, $now);
        }
    }

    /**
     * Coerce a claimed push transport to one we support, defaulting to
     * "pull only". Unknown transports become PUSH_NONE rather than an
     * error: a newer app asking for a transport this server has never
     * heard of should still enrol and fall back to polling.
     */
    private function normalisePushProvider(string $provider): string
    {
        $provider = strtolower(trim($provider));
        return $provider === Device::PUSH_FCM ? Device::PUSH_FCM : Device::PUSH_NONE;
    }

    /**
     * Cap a value at $maxBytes without splitting a multibyte UTF-8
     * sequence, matching the call-request controller's helper.
     */
    private function cap(string $value, int $maxBytes): string
    {
        $value = trim($value);
        if (strlen($value) > $maxBytes) {
            $value = (string) mb_strcut($value, 0, $maxBytes, 'UTF-8');
        }
        return $value;
    }

    private function overEnrolmentLimit(): bool
    {
        return $this->rateLimiter->overLimit(
            'device:' . $this->rateLimiter->clientIp(),
            self::ENROL_IP_MAX,
            self::ENROL_IP_WINDOW,
        );
    }

    private function invalidCredentials(): WP_Error
    {
        return new WP_Error(
            'sentinel_invalid_credentials',
            'Email or password is incorrect.',
            ['status' => 401],
        );
    }

    private function notAuthenticated(): WP_Error
    {
        return new WP_Error(
            'sentinel_device_not_authenticated',
            'This device is not signed in.',
            ['status' => 401],
        );
    }

    private function notEligible(): WP_Error
    {
        return new WP_Error(
            'sentinel_not_eligible',
            'Monitor is for certified telephone responders. Please contact your intergroup if you believe this is in error.',
            ['status' => 403],
        );
    }

    private function tooManyAttempts(): WP_Error
    {
        return new WP_Error(
            'sentinel_rate_limited',
            'Too many attempts. Please wait a little while and try again.',
            ['status' => 429],
        );
    }
}
