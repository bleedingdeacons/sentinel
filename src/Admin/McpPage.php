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
 * Sentinel → MCP: the MCP server's key and switches.
 *
 * What an administrator needs to connect a client: the endpoint URL, a key,
 * the command that registers both with Claude Code, and the one switch that
 * decides whether the server can write — journal entries, on the "mcp"
 * channel.
 *
 * The key panel is Warden's {@see SingleKeyAdminSection}: Generate,
 * Regenerate and Revoke post to admin-post.php under the action names this
 * page used before Warden, and the new key is shown once. The journal switch
 * is this page's own form, handled the same way. Handlers stop short of exit;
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

        $settings = (new McpSettings())->all();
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
                'SENTINEL_MCP_KILL is set in wp-config.php, so the endpoint is not registered. Keys and settings below are kept but have no effect until it is removed.',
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
            'It can always read the log and the journal. Note the log can hold whatever plugins put in it — exception messages, request details, client addresses — so treat the key like an administrator password.',
            'sentinel'
        ) . '</p>';

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(self::SAVE_ACTION);
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SAVE_ACTION) . '" />';
        echo '<table class="form-table" role="presentation"><tbody>';
        echo '<tr><th scope="row">' . esc_html__('Allow journal entries', 'sentinel') . '</th><td>';
        echo '<label><input type="checkbox" name="allow_journal_writes" value="1" '
            . checked($settings['allow_journal_writes'], true, false) . ' /> ';
        echo esc_html__('Let the MCP client add entries to the journal, on the "mcp" channel.', 'sentinel');
        echo '</label><p class="description">' . esc_html__(
            'Off by default. Journal entries are permanent: nothing deletes them short of dropping the table on uninstall.',
            'sentinel'
        ) . '</p></td></tr>';
        echo '</tbody></table>';
        submit_button(__('Save settings', 'sentinel'));
        echo '</form>';

        echo '</div>';
    }

    public static function handleSave(): void
    {
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You do not have permission to manage the Sentinel MCP server.', 'sentinel'));
        }

        check_admin_referer(self::SAVE_ACTION);

        // An unchecked checkbox is absent from the POST, not false.
        (new McpSettings())->save([
            'allow_journal_writes' => isset($_POST['allow_journal_writes']),
        ]);

        wp_safe_redirect(self::pageUrl());
    }

    private static function pageUrl(): string
    {
        return admin_url('admin.php?page=' . self::PAGE_SLUG);
    }
}
