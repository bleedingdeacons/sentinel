<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Sentinel\Mcp\Store\JournalStore;
use Sentinel\Mcp\Store\LogStore;
use Sentinel\Mcp\Tools\JournalGetTool;
use Sentinel\Mcp\Tools\JournalQueryTool;
use Sentinel\Mcp\Tools\JournalRecordTool;
use Sentinel\Mcp\Tools\JournalSummaryTool;
use Sentinel\Mcp\Tools\LogGetTool;
use Sentinel\Mcp\Tools\LogQueryTool;
use Sentinel\Mcp\Tools\LogSummaryTool;
use Warden\KeyFormat;
use Warden\SingleKey\KeyLifetime;
use Warden\SingleKey\SingleKey;

/**
 * The MCP server's boot: an MCP endpoint over the shared log and the journal,
 * at /wp-json/sentinel/v1/mcp.
 *
 * Needs nothing but Sentinel itself — like the logger, it works on a site
 * with no other suite plugin active, which is when a log is most wanted.
 * Stands down entirely with SENTINEL_MCP_KILL: it is a remote read surface
 * over everything the suite logs, so "turn it off now" must not need the
 * admin screens.
 *
 * Built only on rest_api_init, so ordinary page loads pay nothing for it.
 */
final class McpModule
{
    public const KEY_PREFIX = 'snt_';

    private static bool $initialized = false;

    public static function init(): void
    {
        if (self::$initialized || self::killed()) {
            return;
        }

        self::$initialized = true;

        add_action('rest_api_init', [self::class, 'registerRoutes']);
    }

    public static function killed(): bool
    {
        return defined('SENTINEL_MCP_KILL') && SENTINEL_MCP_KILL;
    }

    public static function registerRoutes(): void
    {
        $settings = new McpSettings();
        $tools = self::tools();

        $site = SiteIdentity::current();

        (new McpController(new Server($tools, $site), self::key($settings), $tools, $site, null, self::keyLifetime($settings)))->registerRoutes();
    }

    /**
     * How long the key lives, from the setting on Sentinel → MCP; null when
     * the loaded Warden predates KeyLifetime (1.2), in which case keys do not
     * expire.
     */
    public static function keyLifetime(McpSettings $settings): ?KeyLifetime
    {
        if (!class_exists(KeyLifetime::class)) {
            return null;
        }

        return new KeyLifetime($settings->keyLifetimeMonths());
    }

    /**
     * The server's one API key, kept in the settings row.
     *
     * "snt_" and 12 characters on screen are the shape Sentinel issued before
     * Warden, so a key generated then still verifies.
     */
    public static function key(McpSettings $settings): SingleKey
    {
        return new SingleKey($settings, new KeyFormat(self::KEY_PREFIX));
    }

    /**
     * The tool set. The registry is the permission model: a tool not added
     * here is not listed and cannot be called.
     */
    public static function tools(): ToolRegistry
    {
        $logs = new LogStore();
        $journal = new JournalStore();

        $registry = new ToolRegistry();
        $registry->add(new LogSummaryTool($logs));
        $registry->add(new LogQueryTool($logs));
        $registry->add(new LogGetTool($logs));
        $registry->add(new JournalSummaryTool($journal));
        $registry->add(new JournalQueryTool($journal));
        $registry->add(new JournalGetTool($journal));
        $registry->add(new JournalRecordTool($journal));

        return $registry;
    }
}
