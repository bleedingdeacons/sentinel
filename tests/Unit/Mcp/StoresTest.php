<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Sentinel\Mcp\Store\JournalStore;
use Sentinel\Mcp\Store\LogStore;

/*
 * The SQL the stores send, over the bootstrap's $wpdb double — whose
 * prepare() substitutes placeholders unescaped, so the statements can be
 * read back as text.
 */

beforeEach(function () {
    global $wpdb;
    $wpdb->queries = [];
    $wpdb->rows = [];
    $wpdb->varReturn = '0';
    $wpdb->existingTable = '';
});

afterEach(function () {
    global $wpdb;
    $wpdb->varReturn = '0';
    $wpdb->existingTable = '';
    $wpdb->rows = [];
});

describe('LogStore', function () {
    it('is available only when the log table exists', function () {
        global $wpdb;

        expect((new LogStore())->available())->toBeFalse();

        $wpdb->existingTable = \Sentinel_Logger::tableName();

        expect((new LogStore())->available())->toBeTrue();
    });

    it('stops after the count when nothing matches', function () {
        global $wpdb;

        $result = (new LogStore())->query('unity', [], '', '', '', '', false, 50, 0);

        expect($result)->toBe(['rows' => [], 'total' => 0])
            ->and($wpdb->queries)->toHaveCount(1);
    });

    it('builds every filter into one WHERE', function () {
        global $wpdb;
        $wpdb->varReturn = '3';
        $wpdb->rows = [(object) ['id' => 1]];

        $result = (new LogStore())->query('unity', ['emergency', 'error'], '50%_off', '2026-11-30 00:00:00', '2026-12-01 00:00:00', 'a1b2c3d4', true, 10, 20);

        $select = end($wpdb->queries);

        expect($result['total'])->toBe(3)
            ->and($result['rows'])->toHaveCount(1)
            ->and($select)->toContain('channel = unity')
            ->and($select)->toContain('level IN (emergency, error)')
            ->and($select)->toContain('(message LIKE %50\%\_off% OR context LIKE %50\%\_off%)')
            ->and($select)->toContain('logged_at >= 2026-11-30 00:00:00')
            ->and($select)->toContain('logged_at < 2026-12-01 00:00:00')
            ->and($select)->toContain('request_id = a1b2c3d4')
            ->and($select)->toContain('ORDER BY id ASC LIMIT 10 OFFSET 20');
    });

    it('reads newest first by default', function () {
        global $wpdb;
        $wpdb->varReturn = '1';

        (new LogStore())->query('', [], '', '', '', '', false, 50, 0);

        expect(end($wpdb->queries))->toContain('ORDER BY id DESC')
            ->and(end($wpdb->queries))->not->toContain('WHERE');
    });

    it('reads the entries before an id, newest first', function () {
        global $wpdb;
        $wpdb->rows = [(object) ['id' => 43]];

        expect((new LogStore())->before(44, 500))->toHaveCount(1)
            ->and(end($wpdb->queries))->toContain('WHERE id < 44 ORDER BY id DESC LIMIT 500');
    });

    it('starts from the latest entry when given no id', function () {
        global $wpdb;

        (new LogStore())->before(null, 500);

        expect(end($wpdb->queries))->toContain('ORDER BY id DESC LIMIT 500')
            ->and(end($wpdb->queries))->not->toContain('WHERE');
    });

    it('leaves deprecations out by their PHP error number', function () {
        global $wpdb;

        (new LogStore())->before(44, 500, true);

        expect(end($wpdb->queries))->toContain('WHERE id < 44 AND NOT (channel = \'php\'')
            ->toContain('context LIKE {"errno":' . E_DEPRECATED . ',% OR context LIKE {"errno":' . E_USER_DEPRECATED . ',%')
            ->toContain('ORDER BY id DESC LIMIT 500');
    });

    it('recognises a deprecation as the logger stores it', function () {
        global $wpdb;

        // The context sentinel-logger.php's error handler builds, encoded as
        // enqueue() encodes it. The errno must stay first for the LIKE to hold.
        $context = json_encode(['errno' => E_DEPRECATED, 'file' => '/a.php', 'line' => 1], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $wpdb->varReturn = '7';

        expect((new LogStore())->countDeprecations())->toBe(7)
            ->and($context)->toStartWith('{"errno":8192,')
            ->and(end($wpdb->queries))->toContain('{"errno":8192,%')
            ->and((string) file_get_contents(SENTINEL_PLUGIN_DIR . 'src/Logger/sentinel-logger.php'))->toMatch('/\$errstr,\s+\[\s+\'errno\' => \$errno,/');
    });

    it('summarises by channel and level', function () {
        global $wpdb;

        (new LogStore())->summary('2026-11-01 00:00:00');

        expect($wpdb->queries[0])->toContain('GROUP BY channel, level')
            ->and($wpdb->queries[0])->toContain('logged_at >= 2026-11-01 00:00:00')
            ->and($wpdb->queries[1])->toContain('MIN(logged_at)');
    });
});

describe('JournalStore', function () {
    it('is available only when the journal table exists', function () {
        global $wpdb;

        expect((new JournalStore())->available())->toBeFalse();

        $wpdb->existingTable = \Sentinel_Journal::tableName();

        expect((new JournalStore())->available())->toBeTrue();
    });

    it('searches the JSON text case-insensitively and orders by time', function () {
        global $wpdb;
        $wpdb->varReturn = '1';

        (new JournalStore())->query('unity', 'Shift', '2026-11-01 00:00:00', '', false, 25, 0);

        $select = end($wpdb->queries);

        expect($select)->toContain('CAST(data AS CHAR) LIKE %Shift%')
            ->and($select)->toContain('channel = unity')
            ->and($select)->toContain('recorded_at >= 2026-11-01 00:00:00')
            ->and($select)->toContain('ORDER BY recorded_at DESC, id DESC');
    });

    it('finds by id', function () {
        global $wpdb;
        $wpdb->rows = [(object) ['id' => 'x']];

        expect((new JournalStore())->find('x'))->toEqual((object) ['id' => 'x'])
            ->and(end($wpdb->queries))->toContain('WHERE id = x');
    });

    it('is writable when wp_journal() is loaded', function () {
        expect((new JournalStore())->writable())->toBeTrue();
    });
});
