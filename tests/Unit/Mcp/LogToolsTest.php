<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Mcp;

use Mockery;
use Sentinel\Mcp\Store\LogStore;
use Sentinel\Mcp\ToolException;
use Sentinel\Mcp\Tools\LogGetTool;
use Sentinel\Mcp\Tools\LogQueryTool;
use Sentinel\Mcp\Tools\LogSummaryTool;
use Sentinel\Mcp\Tools\Present;

/*
 * The log tools, over a mocked LogStore: what they ask the store for, and
 * what they make of the answer. LogStoreTest covers the SQL.
 */

function logRow(array $overrides = []): object
{
    return (object) array_merge([
        'id' => '42',
        'logged_at' => '2026-11-30 21:15:02',
        'level' => 'error',
        'channel' => 'unity',
        'request_type' => 'REST',
        'request_id' => 'a1b2c3d4',
        'memory' => '24 MB',
        'message' => 'Member lookup failed',
        'context' => '{"exception":"Boom","trace":"#0 x.php(1)\n#1 {main}"}',
    ], $overrides);
}

function logStore(): LogStore
{
    $store = Mockery::mock(LogStore::class);
    $store->allows('available')->andReturn(true);

    return $store;
}

describe('sentinel_log_query', function () {
    it('turns a minimum level into that level and everything worse', function () {
        $store = logStore();
        $store->expects('query')
            ->withArgs(fn ($channel, $levels) => $levels === ['emergency', 'alert', 'critical', 'error', 'warning'])
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call(['level' => 'warning']);
    });

    it('matches one level when asked to', function () {
        $store = logStore();
        $store->expects('query')
            ->withArgs(fn ($channel, $levels) => $levels === ['notice'])
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call(['level' => 'NOTICE', 'exact_level' => true]);
    });

    it('treats debug as no level filter', function () {
        $store = logStore();
        $store->expects('query')
            ->withArgs(fn ($channel, $levels) => $levels === [])
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call(['level' => 'debug']);
    });

    it('refuses an unknown level', function () {
        (new LogQueryTool(logStore()))->call(['level' => 'fatal']);
    })->throws(ToolException::class, '"level" must be one of');

    it('passes filters through normalised', function () {
        $store = logStore();
        $store->expects('query')
            ->with('unity', [], 'lookup', '2026-11-30 00:00:00', '2026-12-01 00:00:00', 'a1b2c3d4', true, 10, 20)
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call([
            'channel' => 'Unity',
            'search' => ' lookup ',
            'since' => '2026-11-30',
            'until' => '2026-11-30',
            'request_id' => 'A1B2C3D4',
            'order' => 'oldest',
            'limit' => 10,
            'offset' => 20,
        ]);
    });

    it('clamps the limit', function () {
        $store = logStore();
        $store->expects('query')
            ->withArgs(fn (...$args) => $args[7] === 200)
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call(['limit' => 5000]);
    });

    it('takes a time to the minute as given', function () {
        $store = logStore();
        $store->expects('query')
            ->withArgs(fn (...$args) => $args[3] === '2026-11-30 21:15:00' && $args[4] === '2026-11-30 22:00:00')
            ->andReturn(['rows' => [], 'total' => 0]);

        (new LogQueryTool($store))->call(['since' => '2026-11-30T21:15', 'until' => '2026-11-30 22:00:00']);
    });

    it('refuses a date that is not a day', function () {
        (new LogQueryTool(logStore()))->call(['since' => '2026-02-30']);
    })->throws(ToolException::class, '"since" must be a date');

    it('refuses a time that is not a time', function () {
        (new LogQueryTool(logStore()))->call(['until' => '2026-02-03 25:00']);
    })->throws(ToolException::class, 'not a real time');

    it('refuses an unknown order', function () {
        (new LogQueryTool(logStore()))->call(['order' => 'sideways']);
    })->throws(ToolException::class, '"order"');

    it('returns a page with truncated context', function () {
        $long = json_encode(['trace' => str_repeat('x', 2000)]);
        $store = logStore();
        $store->allows('query')->andReturn(['rows' => [logRow(), logRow(['id' => '41', 'context' => $long])], 'total' => 5]);

        $page = (new LogQueryTool($store))->call(['limit' => 2]);

        expect($page['returned'])->toBe(2)
            ->and($page['total'])->toBe(5)
            ->and($page['has_more'])->toBeTrue()
            ->and($page['entries'][0]['logged_at_utc'])->toBe('2026-11-30 21:15:02')
            ->and($page['entries'][0]['context_truncated'])->toBeFalse()
            ->and($page['entries'][1]['context_truncated'])->toBeTrue()
            ->and(mb_strlen($page['entries'][1]['context']))->toBe(Present::LIST_CONTEXT_LIMIT + 1);
    });

    it('says so when there is no log', function () {
        $store = Mockery::mock(LogStore::class);
        $store->allows('available')->andReturn(false);

        (new LogQueryTool($store))->call([]);
    })->throws(ToolException::class, 'no Sentinel log');
});

describe('sentinel_log_get', function () {
    it('returns one entry with its context decoded', function () {
        $store = logStore();
        $store->expects('find')->with(42)->andReturn(logRow());

        $entry = (new LogGetTool($store))->call(['id' => '42']);

        expect($entry['id'])->toBe(42)
            ->and($entry['context'])->toBe(['exception' => 'Boom', 'trace' => "#0 x.php(1)\n#1 {main}"]);
    });

    it('returns null context for an entry without one', function () {
        $store = logStore();
        $store->allows('find')->andReturn(logRow(['context' => '']));

        expect((new LogGetTool($store))->call(['id' => 1])['context'])->toBeNull();
    });

    it('explains a missing entry may have been pruned', function () {
        $store = logStore();
        $store->allows('find')->andReturn(null);

        (new LogGetTool($store))->call(['id' => 9]);
    })->throws(ToolException::class, 'pruned');

    it('requires a positive id', function () {
        (new LogGetTool(logStore()))->call(['id' => 0]);
    })->throws(ToolException::class, '"id" is required');
});

describe('sentinel_log_summary', function () {
    it('groups levels under their channel, most severe first', function () {
        $store = logStore();
        $store->expects('summary')->with('')->andReturn([
            'groups' => [
                (object) ['channel' => 'unity', 'level' => 'info', 'entries' => '30', 'latest' => '2026-11-30 20:00:00'],
                (object) ['channel' => 'unity', 'level' => 'error', 'entries' => '2', 'latest' => '2026-11-30 21:00:00'],
                (object) ['channel' => 'trusted', 'level' => 'debug', 'entries' => '5', 'latest' => '2026-11-29 08:00:00'],
            ],
            'span' => (object) ['entries' => '37', 'oldest' => '2026-11-01 00:00:00', 'newest' => '2026-11-30 21:00:00'],
        ]);

        $summary = (new LogSummaryTool($store))->call([]);

        expect($summary['channels'][0])->toBe([
            'channel' => 'unity',
            'entries' => 32,
            'latest_utc' => '2026-11-30 21:00:00',
            'levels' => ['error' => 2, 'info' => 30],
        ])
            ->and($summary['channels'][1]['channel'])->toBe('trusted')
            ->and($summary['held'])->toBe(['entries' => 37, 'oldest_utc' => '2026-11-01 00:00:00', 'newest_utc' => '2026-11-30 21:00:00'])
            ->and($summary['since_utc'])->toBeNull();
    });
});
