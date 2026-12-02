<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Logger\HasLogger;
use Warden\OncePerRequest;
use Warden\PresentedKey;
use Warden\SingleKey\SingleKey;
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

    public const NAMESPACE = 'sentinel/v1';
    public const ROUTE = '/mcp';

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

    public function __construct(
        private Server $server,
        private SingleKey $key,
        private ToolRegistry $tools,
        private ?SiteIdentity $site = null
    ) {
        $this->permission = new OncePerRequest(fn (WP_REST_Request $request): bool|WP_Error => $this->judge($request));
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
        return rest_url(self::NAMESPACE . self::ROUTE);
    }

    public function registerRoutes(): void
    {
        register_rest_route(self::NAMESPACE, self::ROUTE, [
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

        register_rest_route(self::NAMESPACE, self::ROUTE . '/health', [
            'methods' => WpRest::READABLE,
            'callback' => [$this, 'health'],
            'permission_callback' => [$this, 'authenticate'],
        ]);

        // After WordPress's own rest_send_allow_header() at priority 10.
        add_filter('rest_post_dispatch', [$this, 'correctAllowHeader'], 20, 3);

        // Nothing here may be cached; see noStore().
        add_filter('rest_post_dispatch', [$this, 'noStore'], 20, 3);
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

        $route = '/' . ltrim($request->get_route(), '/');

        if ($route === '/' . self::NAMESPACE . self::ROUTE || str_starts_with($route, '/' . self::NAMESPACE . self::ROUTE . '/')) {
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

        if ($request->get_route() === '/' . self::NAMESPACE . self::ROUTE) {
            $response->header('Allow', 'POST');
        }

        return $response;
    }

    /**
     * Bearer token or X-API-Key, checked against the stored hash — once per
     * request, however often WordPress asks.
     */
    public function authenticate(WP_REST_Request $request): bool|WP_Error
    {
        return ($this->permission)($request);
    }

    /**
     * @return true|WP_Error
     */
    private function judge(WP_REST_Request $request): bool|WP_Error
    {
        $presented = PresentedKey::fromRequest($request);

        if ($this->key->verify($presented)) {
            return true;
        }

        // One message for every failure; which it was goes to the log.
        self::logWarning('MCP request rejected', [
            'reason' => $presented === '' ? 'no credential presented' : 'key did not match',
            'route' => $request->get_route(),
            'ip' => isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash((string) $_SERVER['REMOTE_ADDR'])) : 'unknown',
        ]);

        return new WP_Error(
            'sentinel_mcp_unauthorized',
            'A valid API key is required. Send it as "Authorization: Bearer <key>" or in the X-API-Key header. Keys are issued on Sentinel → MCP.',
            ['status' => 401]
        );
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
