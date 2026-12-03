<?php

declare(strict_types=1);

namespace Sentinel\Mcp;

// Prevent direct access
if (!defined('ABSPATH')) {
    exit;
}

use Warden\KeySet\KeySet;
use Warden\KeySet\KeySetStorage;

/**
 * Reads and writes the single wp_options row the MCP server owns.
 *
 * One row rather than an option per field, as Promises does, so uninstall is
 * one delete_option() and a half-saved form cannot leave the server half
 * configured.
 *
 * It is also where Warden keeps the API keys: {@see KeySetStorage} over the
 * "api_keys" field, a list of key records (hashes, labels, auto-disable
 * timers — never a key itself).
 *
 * The default exposes nothing: no keys means the endpoint rejects every
 * request.
 *
 * <b>Before 3.12</b> the row held one key (api_key_hash, api_key_prefix,
 * api_key_created_at) and a lifetime in months (key_lifetime_months).
 * {@see migrateLegacyKey()} moves that key into the list once, and the next
 * save drops the old fields with anything else this class no longer knows.
 */
class McpSettings implements KeySetStorage
{
    public const OPTION_KEY = 'sentinel_mcp_settings';

    /** The label the key carried over from before 3.12 is given. */
    public const LEGACY_KEY_LABEL = 'Original key';

    /**
     * @var array{api_keys: list<array<mixed>>}
     */
    private const DEFAULTS = [
        'api_keys' => [],
    ];

    /**
     * @return array{api_keys: list<array<mixed>>}
     */
    public function all(): array
    {
        $stored = $this->stored();
        $keys = $stored['api_keys'] ?? [];

        return [
            'api_keys' => is_array($keys) ? array_values(array_filter($keys, 'is_array')) : [],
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

    // ── KeySetStorage ──

    public function keyRecords(): array
    {
        return $this->all()['api_keys'];
    }

    public function storeKeyRecords(array $records): void
    {
        $this->save(['api_keys' => $records]);
    }

    // ── Before 3.12 ──

    /**
     * Move the single key stored before 3.12 into $keys, once.
     *
     * The key keeps working: it is imported with its hash and creation time,
     * labelled "Original key", with an auto-disable period matching the old
     * lifetime (three months unless it was changed) counted from now. A key
     * the old lifetime had already expired — on a site running 3.11, which
     * enforced it — comes across disabled, so moving to 3.12 does not bring it
     * back without someone pressing Enable.
     *
     * Does nothing when there is no old key, or once the list has keys.
     */
    public function migrateLegacyKey(KeySet $keys): void
    {
        $stored = $this->stored();
        $hash = isset($stored['api_key_hash']) && is_string($stored['api_key_hash']) ? $stored['api_key_hash'] : '';

        if ($hash === '' || !$keys->isEmpty()) {
            return;
        }

        $months = self::legacyMonths($stored['key_lifetime_months'] ?? null);
        $createdAt = isset($stored['api_key_created_at']) && is_string($stored['api_key_created_at']) ? $stored['api_key_created_at'] : '';

        $record = $keys->import(
            $hash,
            isset($stored['api_key_prefix']) && is_string($stored['api_key_prefix']) ? $stored['api_key_prefix'] : '',
            $createdAt,
            self::LEGACY_KEY_LABEL,
            $months === 0 ? 0 : self::monthsInSeconds($months)
        );

        // Only a site that was enforcing a lifetime refused the key: the row
        // has key_lifetime_months only once a version with expiry (3.11) has
        // saved it. Before that, a key of any age worked, and must keep working.
        $enforced = array_key_exists('key_lifetime_months', $stored);

        if ($record !== null && $enforced && $months > 0 && self::legacyKeyExpired($createdAt, $months, $keys->now())) {
            $keys->disable($record->id);
        }
    }

    /** @return array<mixed> */
    private function stored(): array
    {
        $stored = get_option(self::OPTION_KEY, []);

        return is_array($stored) ? $stored : [];
    }

    /** The lifetime choices before 3.12 were 1, 3, 6 and 12 months, or 0 for never; three by default. */
    private static function legacyMonths(mixed $value): int
    {
        return is_numeric($value) && in_array((int) $value, [1, 3, 6, 12, 0], true) ? (int) $value : 3;
    }

    private static function monthsInSeconds(int $months): int
    {
        return $months === 12 ? 365 * DAY_IN_SECONDS : $months * 30 * DAY_IN_SECONDS;
    }

    private static function legacyKeyExpired(string $createdAt, int $months, int $now): bool
    {
        $created = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt, new \DateTimeZone('UTC'));

        return $created === false || $now >= $created->modify(sprintf('+%d months', $months))->getTimestamp();
    }
}
