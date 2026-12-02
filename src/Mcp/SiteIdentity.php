<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Which site this MCP server is.
 *
 * One Claude Code session can be connected to several Sentinels at once — a
 * test bed, staging, the live site — and every one of them offers the same
 * tool names. Claude Code keeps them apart by server name
 * (mcp__sentinel-test__sentinel_log_query), but the model still needs to be
 * told which site a server is, or it can attribute one site's errors to
 * another. So the server names its site in its instructions and on
 * /mcp/health, and the admin page suggests a server name derived from the
 * site's address rather than a bare "sentinel", which a second site's
 * command would overwrite.
 */
final class SiteIdentity
{
    public function __construct(
        public readonly string $name,
        public readonly string $url,
    ) {
    }

    /**
     * This WordPress site: Settings → General's title and the home URL.
     */
    public static function current(): self
    {
        return new self(
            // get_bloginfo() hands back the title HTML-escaped ("A &amp; B").
            trim(html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES | ENT_HTML5, 'UTF-8')),
            (string) home_url('/'),
        );
    }

    /**
     * A Claude Code MCP server name for this site: "sentinel-" and the
     * site's host and path as a slug, e.g. "sentinel-aa-bristol-org-amber".
     *
     * From the address, not the title: a test copy usually shares the live
     * site's title, and two sites with one name would collide.
     */
    public function mcpServerName(): string
    {
        $host = (string) (parse_url($this->url, PHP_URL_HOST) ?? '');
        $path = (string) (parse_url($this->url, PHP_URL_PATH) ?? '');
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $host . $path), '-'));

        return $slug === '' ? 'sentinel' : 'sentinel-' . $slug;
    }

    /**
     * "AA Bristol (https://aa-bristol.org/amber/)", or just the address when
     * the site has no title.
     */
    public function describe(): string
    {
        return $this->name === '' ? $this->url : sprintf('%s (%s)', $this->name, $this->url);
    }

    /**
     * @return array{name: string, url: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'url' => $this->url];
    }
}
