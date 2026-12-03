<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Warden\SingleKey\SingleKeyStorage;

/**
 * Reads and writes the single wp_options row the MCP server owns.
 *
 * One row rather than an option per field, as Promises does, so uninstall is
 * one delete_option() and a half-saved form cannot leave the server half
 * configured.
 *
 * It is also where Warden keeps the API key: {@see SingleKeyStorage} over the
 * same three fields, so the key lives in this row like everything else.
 *
 * The default exposes nothing: no key means the endpoint rejects every
 * request. A key, once issued, lives three months unless the lifetime is
 * changed on Sentinel → MCP.
 */
class McpSettings implements SingleKeyStorage
{
    public const OPTION_KEY = 'sentinel_mcp_settings';

    /** Months a key lives by default. Warden's KeyLifetime::DEFAULT_MONTHS. */
    public const DEFAULT_KEY_LIFETIME_MONTHS = 3;

    /**
     * The lifetimes an administrator may choose, in months; 0 never expires.
     *
     * @var list<int>
     */
    public const KEY_LIFETIME_CHOICES = [1, 3, 6, 12, 0];

    /**
     * @var array{
     *     api_key_hash: string,
     *     api_key_prefix: string,
     *     api_key_created_at: string,
     *     key_lifetime_months: int
     * }
     */
    private const DEFAULTS = [
        'api_key_hash' => '',
        'api_key_prefix' => '',
        'api_key_created_at' => '',
        'key_lifetime_months' => self::DEFAULT_KEY_LIFETIME_MONTHS,
    ];

    /**
     * @return array{
     *     api_key_hash: string,
     *     api_key_prefix: string,
     *     api_key_created_at: string,
     *     key_lifetime_months: int
     * }
     */
    public function all(): array
    {
        $stored = get_option(self::OPTION_KEY, []);

        if (!is_array($stored)) {
            $stored = [];
        }

        return [
            'api_key_hash' => isset($stored['api_key_hash']) ? (string) $stored['api_key_hash'] : self::DEFAULTS['api_key_hash'],
            'api_key_prefix' => isset($stored['api_key_prefix']) ? (string) $stored['api_key_prefix'] : self::DEFAULTS['api_key_prefix'],
            'api_key_created_at' => isset($stored['api_key_created_at']) ? (string) $stored['api_key_created_at'] : self::DEFAULTS['api_key_created_at'],
            'key_lifetime_months' => self::lifetimeChoice($stored['key_lifetime_months'] ?? null),
        ];
    }

    /**
     * Merge the given keys into the stored row, leaving the rest alone.
     *
     * @param array<string, mixed> $values
     */
    public function save(array $values): bool
    {
        $merged = array_merge($this->all(), array_intersect_key($values, self::DEFAULTS));

        // Not autoloaded: it is read only on MCP requests and on its own
        // admin screen, and every other request would otherwise carry it.
        return (bool) update_option(self::OPTION_KEY, $merged, false);
    }

    // ── SingleKeyStorage ──

    public function keyHash(): string
    {
        return $this->all()['api_key_hash'];
    }

    public function keyDisplayPrefix(): string
    {
        return $this->all()['api_key_prefix'];
    }

    public function keyCreatedAt(): string
    {
        return $this->all()['api_key_created_at'];
    }

    public function storeKey(string $hash, string $displayPrefix, string $createdAt): void
    {
        $this->save([
            'api_key_hash' => $hash,
            'api_key_prefix' => $displayPrefix,
            'api_key_created_at' => $createdAt,
        ]);
    }

    public function clearKey(): void
    {
        $this->storeKey('', '', '');
    }

    // ── Key lifetime ──

    /** Months the key lives after it is issued; 0 never expires. */
    public function keyLifetimeMonths(): int
    {
        return $this->all()['key_lifetime_months'];
    }

    /**
     * A stored or posted lifetime, as one of the offered choices; anything
     * else reads as the default, so a tampered form cannot set "never" by
     * sending a value the screen does not offer.
     */
    public static function lifetimeChoice(mixed $value): int
    {
        if (is_numeric($value) && in_array((int) $value, self::KEY_LIFETIME_CHOICES, true)) {
            return (int) $value;
        }

        return self::DEFAULT_KEY_LIFETIME_MONTHS;
    }
}
