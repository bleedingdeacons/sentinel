<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Logger\HasLogger;
use Warden\FailureThrottle;
use Warden\OncePerRequest;
use Warden\PresentedKey;
use Warden\KeySet\KeyRecord;
use Warden\KeySet\KeySet;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server as WpRest;

/**
 * The transport: one REST route carrying MCP's Streamable HTTP.
 *
 *   POST /sentinel/v1/mcp          JSON-RPC, one request per call
 *   GET  /sentinel/v1/mcp          405 — no server-to-client stream
 *   GET  /sentinel/v1/mcp/health   key check and the tool list
 *
 * Under sentinel/v1 alongside the Monitor routes, so Monitor's no-store header
 * covers these too when Monitor is running. Nothing else of Monitor's applies:
 * these routes are registered whether or not Monitor boots.
 *
 * Ported from Promises' controller; see it for the longer account of why GET
 * stays registered and why the Allow header has to be corrected afterwards.
 */
class McpController
{
    use HasLogger;

    public const REST_NAMESPACE = 'sentinel/v1';
    public const ROUTE = '/mcp';

    /** Names this endpoint's buckets in Warden's failure throttle. */
    public const THROTTLE_NAME = 'sentinel_mcp';

    /**
     * The permission_callback for every route here: judge(), once per request.
     *
     * WordPress runs a route's permission_callback more than once per
     * request: once to dispatch, and again for every method on the route in
     * rest_send_allow_header(), which builds the Allow header. On /mcp that
     * was three Argon2id verifications per request and, for a refused one,
     * three warnings in the log — found on the test site. Warden's
     * OncePerRequest answers the repeats from the first verdict.
     */
    private OncePerRequest $permission;

    /**
     * Failed attempts one address may make before it is refused unverified,
     * or null when the loaded Warden predates FailureThrottle (1.1).
     */
    private ?FailureThrottle $throttle;

    public function __construct(
        private Server $server,
        private KeySet $keys,
        private ToolRegistry $tools,
        private ?SiteIdentity $site = null,
        ?FailureThrottle $throttle = null
    ) {
        $this->permission = new OncePerRequest(fn (WP_REST_Request $request): bool|WP_Error => $this->judge($request));

        // One copy of Warden loads per request, and it may be an older one
        // shipped by Integrity or Promises — but a class that copy lacks is
        // still found in Sentinel's own vendor/, so this guard only matters
        // if every copy on the site is older.
        $this->throttle = $throttle ?? (class_exists(FailureThrottle::class) ? new FailureThrottle(self::THROTTLE_NAME) : null);
    }

    protected static function logChannel(): string
    {
        return 'mcp';
    }

    /**
     * The endpoint's full URL, for the admin screen and the health check.
     */
    public static function endpointUrl(): string
    {
        return rest_url(self::REST_NAMESPACE . self::ROUTE);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::REST_NAMESPACE, self::ROUTE, [
            [
                'methods' => WpRest::CREATABLE,
                'callback' => [$this, 'handle'],
                'permission_callback' => [$this, 'authenticate'],
            ],
            [
                // Declared rather than left to WordPress's 404, which would
                // read as "wrong URL".
                'methods' => WpRest::READABLE,
                'callback' => [$this, 'streamNotSupported'],
                'permission_callback' => [$this, 'authenticate'],
            ],
        ]);

        register_rest_route(self::REST_NAMESPACE, self::ROUTE . '/health', [
            'methods' => WpRest::READABLE,
            'callback' => [$this, 'health'],
            'permission_callback' => [$this, 'authenticate'],
        ]);

        // After WordPress's own rest_send_allow_header() at priority 10.
        add_filter('rest_post_dispatch', [$this, 'correctAllowHeader'], 20, 3);

        // Nothing here may be cached; see noStore().
        add_filter('rest_post_dispatch', [$this, 'noStore'], 20, 3);

        // A throttled refusal says when to come back; see retryAfter().
        add_filter('rest_post_dispatch', [$this, 'retryAfter'], 20, 3);
    }

    /**
     * Whether this request may carry a key: HTTPS, or a site that has said
     * plain HTTP is acceptable.
     *
     * The key is a bearer secret in a header, so over plain HTTP anyone on the
     * path can read it. Refusing does not unsend it, but it stops a client
     * misconfigured with an http:// address from working silently, so the
     * mistake is seen — and the refusal tells its owner to replace the key.
     *
     * The escape hatches are for development: SENTINEL_MCP_ALLOW_HTTP in
     * wp-config.php, or a site whose environment type is "local". Behind a
     * proxy that terminates TLS, is_ssl() is true only if the site is told so
     * (the usual HTTP_X_FORWARDED_PROTO line in wp-config.php), as WordPress
     * itself needs for its admin.
     */
    public static function acceptsTransport(): bool
    {
        return is_ssl() || self::allowsPlainHttp();
    }

    /**
     * Whether the site has said plain HTTP is acceptable: the constant, or an
     * environment type of "local".
     */
    public static function allowsPlainHttp(): bool
    {
        if (defined('SENTINEL_MCP_ALLOW_HTTP') && SENTINEL_MCP_ALLOW_HTTP) {
            return true;
        }

        return function_exists('wp_get_environment_type') && wp_get_environment_type() === 'local';
    }

    /**
     * Add Retry-After to a 429 from /mcp or /mcp/health.
     *
     * The verdict is cached by OncePerRequest and WordPress turns the
     * WP_Error into this response, so the status is the signal: only the
     * throttle refuses with 429 here.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function retryAfter($response, $server, WP_REST_Request $request)
    {
        if (!$response instanceof WP_REST_Response || $response->get_status() !== 429 || $this->throttle === null) {
            return $response;
        }

        if (!$this->isOwnRoute($request)) {
            return $response;
        }

        $response->header('Retry-After', (string) $this->throttle->retryAfter());

        return $response;
    }

    private function isOwnRoute(WP_REST_Request $request): bool
    {
        $route = '/' . ltrim($request->get_route(), '/');

        return $route === '/' . self::REST_NAMESPACE . self::ROUTE || str_starts_with($route, '/' . self::REST_NAMESPACE . self::ROUTE . '/');
    }

    /**
     * Mark every response from /mcp and /mcp/health `no-store, private`.
     *
     * These routes are authenticated by an API key header, which shared caches
     * do not recognise, and WordPress sends REST no-cache headers only to
     * logged-in users. On the test site SiteGround's proxy cache stored
     * Promises' authenticated `GET /health` and served it to a request with
     * no key. Sentinel's routes escaped only because Monitor marks the whole
     * sentinel/v1 namespace no-store — and Monitor boots only with Unity, so
     * on a site without it these routes would have been cached too. So they
     * say it themselves.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function noStore($response, $server, WP_REST_Request $request)
    {
        if (!$response instanceof WP_REST_Response) {
            return $response;
        }

        if ($this->isOwnRoute($request)) {
            $response->header('Cache-Control', 'no-cache, no-store, must-revalidate, max-age=0, private');
        }

        return $response;
    }

    /**
     * Force `Allow: POST` on /mcp, which WordPress would otherwise advertise
     * as `POST, GET` — and then refuse the GET.
     *
     * @param mixed $response
     * @param mixed $server
     * @return mixed
     */
    public function correctAllowHeader($response, $server, WP_REST_Request $request)
    {
        if (!$response instanceof WP_REST_Response) {
            return $response;
        }

        if ($request->get_route() === '/' . self::REST_NAMESPACE . self::ROUTE) {
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    /**
     * Bearer token or X-API-Key over HTTPS, checked against the stored keys —
     * once per request, however often WordPress asks.
     */
    public function authenticate(WP_REST_Request $request): bool|WP_Error
    {
        return ($this->permission)($request);
    }

    /**
     * In order of cost: the throttle (one transient read), the transport,
     * then the key (a full Argon2id verify).
     *
     * @return true|WP_Error
     */
    private function judge(WP_REST_Request $request): bool|WP_Error
    {
        $ip = self::clientIp();

        // Not logged: the failures that spent the budget were, and the one
        // that spent it said so. Logging every refusal after it would let a
        // flood push real entries out of the capped log.
        if ($this->throttle !== null && $this->throttle->isBlocked($ip)) {
            return new WP_Error(
                'sentinel_mcp_too_many_attempts',
                'Too many failed attempts from this address. Try again later.',
                ['status' => 429]
            );
        }

        if (!self::acceptsTransport()) {
            $this->fail($request, $ip, 'not HTTPS');

            return new WP_Error(
                'sentinel_mcp_https_required',
                'This endpoint accepts HTTPS only. If this request carried an API key, it crossed the network unencrypted: generate a new one on Sentinel → MCP and use the https:// address.',
                ['status' => 403]
            );
        }

        $presented = PresentedKey::fromRequest($request);

        $record = $this->keys->verify($presented);

        if ($record !== null) {
            $status = $record->status($this->keys->now());

            if ($status === KeyRecord::STATUS_ACTIVE) {
                $this->keys->touch($record);

                return true;
            }

            // Checked after verifying, so a key that is off costs the same as
            // one that is on, and only its holder learns that it is off. The
            // holder is told, because "press Enable" is the whole fix.
            $timedOut = $status === KeyRecord::STATUS_TIMED_OUT;
            $this->fail($request, $ip, $timedOut ? 'key disabled automatically' : 'key disabled', $record);

            return new WP_Error(
                $timedOut ? 'sentinel_mcp_key_timed_out' : 'sentinel_mcp_key_disabled',
                $timedOut
                    ? sprintf(
                        'This API key ("%s") disabled itself at %s UTC, when its auto-disable period ran out. Press Enable for it on Sentinel → MCP to restart its timer.',
                        $record->label,
                        $record->disablesAt
                    )
                    : sprintf(
                        'This API key ("%s") is disabled. Enable it on Sentinel → MCP.',
                        $record->label
                    ),
                ['status' => 401]
            );
        }

        // One message for every other failure; which it was goes to the log.
        $this->fail($request, $ip, $presented === '' ? 'no credential presented' : 'key did not match');

        return new WP_Error(
            'sentinel_mcp_unauthorized',
            'A valid API key is required. Send it as "Authorization: Bearer <key>" or in the X-API-Key header. Keys are issued on Sentinel → MCP.',
            ['status' => 401]
        );
    }

    /**
     * Log a refused request and count it against its address, logging once
     * more if this is the failure that shuts the address out.
     */
    private function fail(WP_REST_Request $request, string $ip, string $reason, ?KeyRecord $key = null): void
    {
        $context = [
            'reason' => $reason,
            'route' => $request->get_route(),
            'ip' => $ip !== '' ? $ip : 'unknown',
        ];

        if ($key !== null) {
            $context['key'] = $key->displayPrefix;
            $context['key_label'] = $key->label;
        }

        self::logWarning('MCP request rejected', $context);

        if ($this->throttle !== null && $this->throttle->penalise($ip)) {
            self::logWarning('MCP client blocked after repeated failures', $context + [
                'failures' => $this->throttle->maxFailures,
                'retry_after' => $this->throttle->retryAfter(),
            ]);
        }
    }

    /**
     * The client's address: REMOTE_ADDR only, through Warden where it can.
     */
    private static function clientIp(): string
    {
        if (class_exists(FailureThrottle::class)) {
            return FailureThrottle::clientIp();
        }

        $address = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : '';

        return filter_var($address, FILTER_VALIDATE_IP) !== false ? $address : '';
    }

    /**
     * Handle one MCP request.
     */
    public function handle(WP_REST_Request $request): WP_REST_Response
    {
        $payload = json_decode($request->get_body(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->respond(
                JsonRpc::error(null, JsonRpc::PARSE_ERROR, 'Request body is not valid JSON: ' . json_last_error_msg())
            );
        }

        // A JSON array is a JSON-RPC batch, which MCP removed in 2025-06-18.
        if (is_array($payload) && array_is_list($payload)) {
            return $this->respond(
                JsonRpc::error(null, JsonRpc::INVALID_REQUEST, 'Batched requests are not supported. Send one request per call.')
            );
        }

        $response = $this->server->handle($payload);

        // A notification: acknowledge receipt, send no body.
        if ($response === null) {
            return new WP_REST_Response(null, 202);
        }

        return $this->respond($response);
    }

    /**
     * GET on /mcp — the server-to-client stream, which this server never
     * uses.
     */
    public function streamNotSupported(): WP_REST_Response
    {
        return new WP_REST_Response([
            'code' => 'sentinel_mcp_stream_not_supported',
            'message' => 'This server does not open a notification stream: it sends nothing a client has not asked for. POST JSON-RPC requests to this same URL instead.',
            'data' => ['status' => 405],
        ], 405);
    }

    /**
     * Is the key working, and is the tool set what I expected?
     */
    public function health(): WP_REST_Response
    {
        return new WP_REST_Response([
            'status' => 'ok',
            'server' => 'sentinel',
            'version' => defined('SENTINEL_VERSION') ? (string) SENTINEL_VERSION : 'unknown',
            'protocolVersion' => Server::PROTOCOL_VERSION,
            'site' => $this->site?->toArray(),
            'tools' => array_keys($this->tools->all()),
        ], 200);
    }

    /**
     * A JSON-RPC response always leaves with HTTP 200, errors included: the
     * transport delivered it, and the failure is described inside.
     *
     * @param array<string, mixed> $payload
     */
    private function respond(array $payload): WP_REST_Response
    {
        return new WP_REST_Response($payload, 200);
    }
}
