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
 * The defaults expose nothing: no key means the endpoint rejects every
 * request, and journal writes are off.
 */
class McpSettings implements SingleKeyStorage
{
    public const OPTION_KEY = 'sentinel_mcp_settings';

    /**
     * @var array{
     *     api_key_hash: string,
     *     api_key_prefix: string,
     *     api_key_created_at: string,
     *     allow_journal_writes: bool
     * }
     */
    private const DEFAULTS = [
        'api_key_hash' => '',
        'api_key_prefix' => '',
        'api_key_created_at' => '',
        // Off by default. Reading the log is harmless to get wrong; a journal
        // entry is permanent — nothing in Sentinel deletes one — so an admin
        // has to opt in before a model can add any.
        'allow_journal_writes' => false,
    ];

    /**
     * @return array{
     *     api_key_hash: string,
     *     api_key_prefix: string,
     *     api_key_created_at: string,
     *     allow_journal_writes: bool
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
            'allow_journal_writes' => isset($stored['allow_journal_writes']) ? (bool) $stored['allow_journal_writes'] : self::DEFAULTS['allow_journal_writes'],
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

    // ── Switches ──

    public function allowJournalWrites(): bool
    {
        return $this->all()['allow_journal_writes'];
    }
}
