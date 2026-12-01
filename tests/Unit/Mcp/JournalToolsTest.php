<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Mockery;
use Sentinel\Mcp\Store\JournalStore;
use Sentinel\Mcp\ToolException;
use Sentinel\Mcp\Tools\JournalGetTool;
use Sentinel\Mcp\Tools\JournalQueryTool;
use Sentinel\Mcp\Tools\JournalRecordTool;
use Sentinel\Mcp\Tools\JournalSummaryTool;

/*
 * The journal tools. Reads over a mocked JournalStore; the record tool also
 * once end to end through the real wp_journal(), since what reaches the table
 * is the point of it.
 */

const JOURNAL_ID = '3f2c1d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f';

function journalStore(): JournalStore
{
    $store = Mockery::mock(JournalStore::class);
    $store->allows('available')->andReturn(true);
    $store->allows('writable')->andReturn(true);

    return $store;
}

function journalRow(): object
{
    return (object) [
        'id' => JOURNAL_ID,
        'recorded_at' => '2026-11-30 21:15:02.123456',
        'channel' => 'unity',
        'data' => '{"event": "shift_swapped", "amount": 1.10, "ref": 12345678901234567890}',
    ];
}

describe('sentinel_journal_query', function () {
    it('passes filters through and returns data as the stored text', function () {
        $store = journalStore();
        $store->expects('query')
            ->with('unity', 'shift', '2026-11-01 00:00:00', '', false, 25, 0)
            ->andReturn(['rows' => [journalRow()], 'total' => 1]);

        $page = (new JournalQueryTool($store))->call(['channel' => 'unity', 'search' => 'shift', 'since' => '2026-11-01']);

        expect($page['entries'][0]['data'])->toBe(journalRow()->data)
            ->and($page['has_more'])->toBeFalse();
    });

    it('caps the page at 100', function () {
        $store = journalStore();
        $store->expects('query')->withArgs(fn (...$args) => $args[5] === 100)->andReturn(['rows' => [], 'total' => 0]);

        (new JournalQueryTool($store))->call(['limit' => 1000]);
    });

    it('says so when there is no journal', function () {
        $store = Mockery::mock(JournalStore::class);
        $store->allows('available')->andReturn(false);

        (new JournalQueryTool($store))->call([]);
    })->throws(ToolException::class, 'no Sentinel journal');
});

describe('sentinel_journal_get', function () {
    it('finds an entry by uuid, case-insensitively', function () {
        $store = journalStore();
        $store->expects('find')->with(JOURNAL_ID)->andReturn(journalRow());

        expect((new JournalGetTool($store))->call(['id' => strtoupper(JOURNAL_ID)])['channel'])->toBe('unity');
    });

    it('refuses something that is not a uuid before touching the store', function () {
        $store = Mockery::mock(JournalStore::class);
        $store->shouldNotReceive('find');

        (new JournalGetTool($store))->call(['id' => "1' OR '1'='1"]);
    })->throws(ToolException::class, 'must be a uuid');

    it('reports a missing entry', function () {
        $store = journalStore();
        $store->allows('find')->andReturn(null);

        (new JournalGetTool($store))->call(['id' => JOURNAL_ID]);
    })->throws(ToolException::class, 'No journal entry');
});

describe('sentinel_journal_summary', function () {
    it('lists channels and totals them', function () {
        $store = journalStore();
        $store->expects('summary')->with('')->andReturn([
            (object) ['channel' => 'amber', 'entries' => '3', 'first_recorded_at' => '2026-10-01 09:00:00.000000', 'last_recorded_at' => '2026-11-01 09:00:00.000000'],
            (object) ['channel' => 'unity', 'entries' => '7', 'first_recorded_at' => '2026-09-01 09:00:00.000000', 'last_recorded_at' => '2026-11-30 09:00:00.000000'],
        ]);

        $summary = (new JournalSummaryTool($store))->call([]);

        expect($summary['entries'])->toBe(10)
            ->and(array_column($summary['channels'], 'channel'))->toBe(['amber', 'unity'])
            ->and($summary['timezone'])->toBeString();
    });
});

describe('sentinel_journal_record', function () {
    it('is a write tool', function () {
        expect((new JournalRecordTool(journalStore()))->isReadOnly())->toBeFalse();
    });

    it('records on the mcp channel through wp_journal()', function () {
        global $wpdb;
        $wpdb->inserts = [];
        $wpdb->insertReturn = 1;

        $result = (new JournalRecordTool(new JournalStore()))->call(['entry' => ['event' => 'investigated', 'note' => 'é']]);

        $row = end($wpdb->inserts)[1];

        expect($result['channel'])->toBe('mcp')
            ->and($result['id'])->toBe($row['id'])
            ->and($row['channel'])->toBe('mcp')
            ->and($row['data'])->toBe('{"event":"investigated","note":"é"}');
    });

    it('refuses an entry that is not a non-empty object', function (mixed $entry) {
        $store = Mockery::mock(JournalStore::class);
        $store->shouldNotReceive('record');

        (new JournalRecordTool($store))->call(['entry' => $entry]);
    })->with([
        'missing' => [null],
        'empty' => [[]],
        'a list' => [['a', 'b']],
        'a string' => ['{"event":"x"}'],
    ])->throws(ToolException::class, 'non-empty JSON object');

    it('refuses an oversized entry', function () {
        (new JournalRecordTool(journalStore()))->call(['entry' => ['blob' => str_repeat('x', JournalRecordTool::MAX_BYTES)]]);
    })->throws(ToolException::class, 'the limit is');

    it('reports a failed write', function () {
        $store = journalStore();
        $store->allows('record')->andReturn(null);

        (new JournalRecordTool($store))->call(['entry' => ['event' => 'x']]);
    })->throws(ToolException::class, 'not recorded');
});
