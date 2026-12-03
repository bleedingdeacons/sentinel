<?php

declare(strict_types=1);

namespace Sentinel\Admin;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\McpController;
use Sentinel\Mcp\McpModule;
use Sentinel\Mcp\McpSettings;
use Sentinel\Mcp\SiteIdentity;
use Sentinel\Plugin;
use Warden\FailureThrottle;
use Warden\SingleKey\SingleKeyAdminSection;

/**
 * Sentinel → MCP: the MCP server's key and how long it lives.
 *
 * What an administrator needs to connect a client: the endpoint URL, a key,
 * and the command that registers both with Claude Code. A client with the
 * key can read the log and the journal and add journal entries on the "mcp"
 * channel. The one setting is the key's lifetime: three months by default,
 * overridable here, down to a month or up to never expiring.
 *
 * The key panel is Warden's {@see SingleKeyAdminSection}: Generate,
 * Regenerate and Revoke post to admin-post.php under the action names this
 * page used before Warden, and the new key is shown once. The lifetime is
 * this page's own form, handled the same way. Handlers stop short of exit;
 * the hooks add it, so the handlers can be tested by calling them.
 */
class McpPage
{
    public const PAGE_SLUG = 'sentinel-mcp';
    private const CAPABILITY = 'manage_options';

    /** Prefixes the key panel's actions and its show-once transient. */
    public const KEY_ACTION_PREFIX = 'sentinel_mcp';

    public const SAVE_ACTION = 'sentinel_mcp_save_settings';

    public static function init(): void
    {
        add_action('admin_menu', [self::class, 'registerPage']);

        self::keySection()->register();

        add_action('admin_post_' . self::SAVE_ACTION, function (): void {
            self::handleSave();
            exit;
        });
    }

    /**
     * Warden's key panel, over the key McpModule builds.
     */
    public static function keySection(): SingleKeyAdminSection
    {
        return new SingleKeyAdminSection(
            McpModule::key(new McpSettings()),
            self::KEY_ACTION_PREFIX,
            self::pageUrl(),
            self::CAPABILITY
        );
    }

    public static function registerPage(): void
    {
        add_submenu_page(
            Plugin::MENU_SLUG,
            __('Sentinel MCP Server', 'sentinel'),
            __('MCP', 'sentinel'),
            self::CAPABILITY,
            self::PAGE_SLUG,
            [self::class, 'renderPage']
        );
    }

    public static function renderPage(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage the Sentinel MCP server.', 'sentinel'));
        }

        $endpoint = McpController::endpointUrl();
        $keySection = self::keySection();

        // Taken here rather than inside the panel, so the Claude Code command
        // below can carry the real key the one time it is shown.
        $newKey = $keySection->takeNewKey();
        $shownKey = $newKey !== '' ? $newKey : '<your API key>';

        echo '<div class="wrap">';
        echo '<h1>' . esc_html__('Sentinel MCP Server', 'sentinel') . '</h1>';
        echo '<p>' . esc_html__(
            'An MCP (Model Context Protocol) endpoint over the Sentinel log and journal, so an assistant such as Claude can search what the suite has logged and recorded on this site.',
            'sentinel'
        ) . '</p>';

        if (McpModule::killed()) {
            echo '<div class="notice notice-warning"><p>' . esc_html__(
                'SENTINEL_MCP_KILL is set in wp-config.php, so the endpoint is not registered. The key below is kept but has no effect until it is removed.',
                'sentinel'
            ) . '</p></div>';
        }

        echo '<h2>' . esc_html__('Endpoint', 'sentinel') . '</h2>';
        echo '<p><code style="user-select:all;">' . esc_html($endpoint) . '</code></p>';
        if (!str_starts_with($endpoint, 'https://')) {
            echo '<p class="description">' . esc_html(McpController::allowsPlainHttp()
                ? __('This site is not served over HTTPS, so the key travels in clear text. Plain HTTP is allowed only because this is a local site or SENTINEL_MCP_ALLOW_HTTP is set; use it only on a local or private network.', 'sentinel')
                : __('This site is not served over HTTPS, and the endpoint refuses requests that are not. Serve the site over HTTPS, or for local development set SENTINEL_MCP_ALLOW_HTTP in wp-config.php.', 'sentinel')) . '</p>';
        } else {
            echo '<p class="description">' . esc_html__('Requests that are not HTTPS are refused.', 'sentinel') . '</p>';
        }
        if (class_exists(FailureThrottle::class)) {
            echo '<p class="description">' . esc_html(sprintf(
                /* translators: 1: failed attempts allowed per address, 2: minutes in the window */
                __('After %1$d failed attempts within %2$d minutes, an address is refused without its key being checked until those minutes are up.', 'sentinel'),
                FailureThrottle::DEFAULT_MAX_FAILURES,
                intdiv(FailureThrottle::DEFAULT_WINDOW_SECONDS, 60)
            )) . '</p>';
        }

        echo '<h2>' . esc_html__('API key', 'sentinel') . '</h2>';
        $keySection->render($newKey);
        self::renderLifetime();

        $serverName = SiteIdentity::current()->mcpServerName();

        echo '<h2>' . esc_html__('Connect Claude Code', 'sentinel') . '</h2>';
        echo '<p>' . esc_html__('Register this site as an MCP server, available in every project:', 'sentinel') . '</p>';
        echo '<pre style="user-select:all;white-space:pre-wrap;background:#f6f7f7;padding:8px 12px;">'
            . esc_html(sprintf(
                'claude mcp add --scope user --transport http %s %s --header "Authorization: Bearer %s"',
                $serverName,
                $endpoint,
                $shownKey
            ))
            . '</pre>';
        echo '<p class="description">' . esc_html(sprintf(
            /* translators: %s: the suggested MCP server name */
            __('The name %s comes from this site\'s address, so the same command from another site — test, staging, live — adds a second server instead of replacing this one. One Claude Code session can use them all; each tool is prefixed with its server\'s name.', 'sentinel'),
            $serverName
        )) . '</p>';
        echo '<p>' . esc_html__(
            'Or, for a single site, install the Sentinel plugin for Claude Code, which asks for the endpoint and the key when it is enabled:',
            'sentinel'
        ) . '</p>';
        echo '<pre style="user-select:all;white-space:pre-wrap;background:#f6f7f7;padding:8px 12px;">'
            . esc_html('/plugin install sentinel --marketplace bleedingdeacons/sentinel')
            . '</pre>';

        echo '<h2>' . esc_html__('What the server can do', 'sentinel') . '</h2>';
        echo '<p>' . esc_html__(
            'It can read the log and the journal, and add journal entries on the "mcp" channel. Journal entries are permanent: nothing deletes them short of dropping the table on uninstall. The log can hold whatever plugins put in it — exception messages, request details, client addresses — so treat the key like an administrator password.',
            'sentinel'
        ) . '</p>';

        echo '</div>';
    }

    /**
     * When the key expires, and the form that changes how long keys live.
     */
    private static function renderLifetime(): void
    {
        $settings = new McpSettings();
        $key = McpModule::key($settings);
        $lifetime = McpModule::keyLifetime($settings);

        if ($lifetime === null) {
            echo '<p class="description">' . esc_html__(
                'An older copy of the Warden library is loaded on this site, so keys do not expire. Update the other suite plugins (Integrity, Promises) to enforce the key lifetime.',
                'sentinel'
            ) . '</p>';
        } elseif ($key->isIssued()) {
            $createdAt = $key->createdAt();

            if (!$lifetime->expires()) {
                echo '<p>' . esc_html__('This key does not expire.', 'sentinel') . '</p>';
            } elseif ($lifetime->hasExpired($createdAt)) {
                echo '<div class="notice notice-error inline"><p>' . esc_html(sprintf(
                    /* translators: %s: when the key expired (UTC) */
                    __('This key expired on %s UTC. Every request is refused until you generate a new key or lengthen the lifetime below.', 'sentinel'),
                    $lifetime->expiresAt($createdAt)
                )) . '</p></div>';
            } else {
                echo '<p>' . esc_html(sprintf(
                    /* translators: %s: when the key expires (UTC) */
                    __('This key expires on %s UTC. Generate a new one before then.', 'sentinel'),
                    $lifetime->expiresAt($createdAt)
                )) . '</p>';
            }
        }

        $current = $settings->keyLifetimeMonths();

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::SAVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row"><label for="sentinel-mcp-key-lifetime">' . esc_html__('Key lifetime', 'sentinel') . '</label></th><td>';
        echo '<select id="sentinel-mcp-key-lifetime" name="key_lifetime_months">';
        foreach (McpSettings::KEY_LIFETIME_CHOICES as $months) {
            echo '<option value="' . esc_attr((string) $months) . '"' . selected($current, $months, false) . '>'
                . esc_html(self::lifetimeLabel($months)) . '</option>';
        }
        echo '</select><p class="description">' . esc_html__(
            'How long a key works after it is generated. Three months unless changed. The change applies to the key already issued too: lengthening it revives an expired key, shortening it may expire the key at once.',
            'sentinel'
        ) . '</p></td></tr>';
        echo '</tbody></table>';
        submit_button(__('Save lifetime', 'sentinel'), 'secondary');
        echo '</form>';
    }

    private static function lifetimeLabel(int $months): string
    {
        if ($months === 0) {
            return __('Never expires', 'sentinel');
        }

        $label = sprintf(
            /* translators: %d: number of months */
            _n('%d month', '%d months', $months, 'sentinel'),
            $months
        );

        return $months === McpSettings::DEFAULT_KEY_LIFETIME_MONTHS
            ? sprintf(
                /* translators: %s: e.g. "3 months" */
                __('%s (default)', 'sentinel'),
                $label
            )
            : $label;
    }

    public static function handleSave(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage the Sentinel MCP server.', 'sentinel'));
        }

        check_admin_referer(self::SAVE_ACTION);

        $posted = isset($_POST['key_lifetime_months']) ? sanitize_text_field(wp_unslash((string) $_POST['key_lifetime_months'])) : '';

        (new McpSettings())->save([
            'key_lifetime_months' => McpSettings::lifetimeChoice($posted),
        ]);

        wp_safe_redirect(self::pageUrl());
    }

    private static function pageUrl(): string
    {
        return admin_url('admin.php?page=' . self::PAGE_SLUG);
    }
}
