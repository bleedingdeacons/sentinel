<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Admin;

use BleedingDeacons\WpMocks\Exceptions\WpDieException;
use Sentinel\Admin\JournalListTable;
use Sentinel\Admin\JournalPage;
use stdClass;

/*
 * Tests for the journal admin page.
 *
 * The bootstrap's $wpdb double answers every get_results() with the same
 * rows, so one seeded row serves both the channel list and the page of
 * entries; it carries the columns each reads.
 */

function seedJournalTable(int $total = 1): void
{
    global $wpdb;

    $wpdb->existingTable = \Sentinel_Journal::tableName();
    $wpdb->varReturn     = (string) $total;

    $row = new stdClass();
    $row->id          = '3f2c1d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f';
    $row->recorded_at = '2026-11-20 14:03:07.123456';
    $row->channel     = 'unity';
    $row->data        = '{"event":"shift_swapped","shift":"SHIFT-2026-08-15-N"}';

    $wpdb->rows = [$row];
}

/** The statement that fetched the page of entries. */
function journalSelect(): string
{
    global $wpdb;

    $selects = array_filter($wpdb->queries, fn (string $q): bool => str_contains($q, 'LIMIT'));

    return (string) end($selects);
}

beforeEach(function () {
    global $wpdb;
    $wpdb->queries = [];
});

afterEach(function () {
    global $wpdb;
    $wpdb->existingTable = '';
    $wpdb->varReturn     = '0';
    $wpdb->rows          = [];
    $_GET = [];
});

describe('registration', function () {
    it('runs init and registerPage without error', function () {
        JournalPage::init();
        JournalPage::registerPage();
    })->throwsNoExceptions();

    it('loads assets only on the journal screen', function () {
        JournalPage::enqueueAssets('some-other-page');
        JournalPage::registerPage();
        JournalPage::enqueueAssets($this->submenuHook(JournalPage::PAGE_SLUG));
    })->throwsNoExceptions();
});

describe('page', function () {
    it('refuses users without the capability', function () {
        $this->denyCapability();

        JournalPage::renderPage();
    })->throws(WpDieException::class);

    it('shows an empty state when there is no table yet', function () {
        $html = $this->capture([JournalPage::class, 'renderPage']);

        expect($html)->toContain('No journal entries yet.');
    });

    it('lists entries with their channel, id and pretty-printed JSON', function () {
        seedJournalTable();

        $html = $this->capture([JournalPage::class, 'renderPage']);

        expect($html)->toContain('unity')
            ->toContain('3f2c1d4e-5a6b-4c7d-8e9f-0a1b2c3d4e5f')
            ->toContain('2026-11-20 14:03:07')
            // esc_html() is htmlspecialchars() under wp-mocks, so the quotes arrive escaped.
            ->toContain('&quot;event&quot;: &quot;shift_swapped&quot;')
            ->toContain('wp_sentinel_journal');
    });

    it('filters by the requested channel', function () {
        global $wpdb;
        seedJournalTable();
        $_GET = ['channel' => 'unity'];

        $this->capture([JournalPage::class, 'renderPage']);

        $filtered = array_filter($wpdb->queries, fn (string $q): bool => str_contains($q, "WHERE channel = unity"));
        expect($filtered)->not->toBeEmpty();
    });

    it('says the channel is empty, not the journal, when the filter matches nothing', function () {
        seedJournalTable(0);
        $_GET = ['channel' => 'amber'];

        $html = $this->capture([JournalPage::class, 'renderPage']);

        // The filter stays, or there would be no way back to the other channels.
        expect($html)->toContain('No journal entries on this channel.')
            ->toContain('All channels');
    });

    it('lists newest first until asked otherwise', function () {
        seedJournalTable();

        $this->capture([JournalPage::class, 'renderPage']);

        expect(journalSelect())->toContain('ORDER BY recorded_at DESC, id DESC');
    });

    it('sorts by the requested column', function (array $query, string $orderBy) {
        seedJournalTable();
        $_GET = $query;

        $this->capture([JournalPage::class, 'renderPage']);

        expect(journalSelect())->toContain($orderBy);
    })->with([
        'oldest first' => [['orderby' => 'recorded', 'order' => 'asc'], 'ORDER BY recorded_at ASC, id ASC'],
        'channel' => [['orderby' => 'channel', 'order' => 'asc'], 'ORDER BY channel ASC, recorded_at DESC, id DESC'],
        'channel, reversed' => [['orderby' => 'channel', 'order' => 'desc'], 'ORDER BY channel DESC, recorded_at DESC, id DESC'],
        'no direction' => [['orderby' => 'channel'], 'ORDER BY channel ASC'],
        'a column that does not sort' => [['orderby' => 'data', 'order' => 'asc'], 'ORDER BY recorded_at DESC'],
        'not a string' => [['orderby' => ['channel']], 'ORDER BY recorded_at DESC'],
    ]);

    it('fetches the requested page and clamps one past the end', function (int $paged, int $offsetPages) {
        seedJournalTable(JournalListTable::PER_PAGE * 2 + 1);
        $_GET = ['paged' => (string) $paged];

        $this->capture([JournalPage::class, 'renderPage']);

        expect(journalSelect())
            ->toContain('LIMIT ' . JournalListTable::PER_PAGE . ' OFFSET ' . JournalListTable::PER_PAGE * $offsetPages);
    })->with([
        'second page' => [2, 1],
        'past the end' => [99, 2],
    ]);

    it('keeps the filter and sort when jumping to a page', function () {
        seedJournalTable();
        $_GET = ['channel' => 'unity', 'orderby' => 'channel', 'order' => 'desc'];

        $html = $this->capture([JournalPage::class, 'renderPage']);

        expect($html)->toContain('<input type="hidden" name="channel" value="unity" />')
            ->toContain('<input type="hidden" name="orderby" value="channel" />')
            ->toContain('<input type="hidden" name="order" value="desc" />');
    });

    it('gives the filter a form of its own, so filtering starts from page one', function () {
        seedJournalTable();

        $html = $this->capture([JournalPage::class, 'renderPage']);

        expect($html)->toContain('<form id="' . JournalListTable::FILTER_FORM_ID . '" method="get">')
            ->toContain('name="channel" form="' . JournalListTable::FILTER_FORM_ID . '"');
    });
});

describe('prettyJson', function () {
    it('falls back to the stored text when it does not decode', function () {
        expect(JournalPage::prettyJson('not json'))->toBe('not json');
    });

    it('keeps an empty value empty', function () {
        expect(JournalPage::prettyJson(''))->toBe('');
    });

    it('indents objects and arrays', function () {
        expect(JournalPage::prettyJson('{"a":1,"b":[true,null]}'))
            ->toBe("{\n    \"a\": 1,\n    \"b\": [\n        true,\n        null\n    ]\n}");
    });

    it('keeps empty containers on one line', function () {
        expect(JournalPage::prettyJson('{"a":{},"b":[ ]}'))->toBe("{\n    \"a\": {},\n    \"b\": []\n}");
    });

    it('leaves numbers exactly as stored', function () {
        // Past PHP_INT_MAX, and a float a decode would shorten.
        expect(JournalPage::prettyJson('{"id":18446744073709551615,"amount":1.10}'))
            ->toBe("{\n    \"id\": 18446744073709551615,\n    \"amount\": 1.10\n}");
    });

    it('leaves strings exactly as stored, punctuation and escapes included', function () {
        expect(JournalPage::prettyJson('["a, b: {c}","q\\"uote","\\u00e9 é"]'))
            ->toBe("[\n    \"a, b: {c}\",\n    \"q\\\"uote\",\n    \"\\u00e9 é\"\n]");
    });

    it('drops whitespace already in the stored text', function () {
        expect(JournalPage::prettyJson("{ \"a\" :\n 1 }"))->toBe("{\n    \"a\": 1\n}");
    });
});
