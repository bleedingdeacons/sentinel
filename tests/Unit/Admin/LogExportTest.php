<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Admin;

use Sentinel\Admin\LogExport;
use Sentinel\Mcp\Store\LogStore;

/*
 * Tests for the downloaded log.
 *
 * The file exists to be searched, so what matters is that an entry is always
 * exactly one line with its fields in a fixed order, whatever was logged,
 * and that a partial file never passes for a complete one.
 */

/**
 * @param array<string, string> $fields
 */
function logExportRow(array $fields = []): object
{
    return (object) ($fields + [
        'id'           => '12',
        'logged_at'    => '2026-12-16 09:30:00',
        'level'        => 'error',
        'channel'      => 'unity',
        'request_type' => 'AJAX',
        'request_id'   => 'a1b2c3d4',
        'memory'       => '2 MB',
        'message'      => 'Save failed',
        'context'      => '{"post":7}',
    ]);
}

/**
 * A LogStore over an array, so a read can span batches.
 *
 * @param list<object> $rows
 */
function logExportStore(array $rows, bool $available = true): LogStore
{
    return new class ($rows, $available) extends LogStore {
        /** @param list<object> $rows */
        public function __construct(private array $rows, private bool $available)
        {
        }

        public function available(): bool
        {
            return $this->available;
        }

        public function before(?int $id, int $limit, bool $excludeDeprecations = false): array
        {
            $rest = array_filter($this->rows, static fn (object $row): bool => ($id === null || (int) $row->id < $id)
                && !($excludeDeprecations && str_starts_with($row->context, '{"errno":8192,')));

            return array_slice(array_reverse($rest), 0, $limit);
        }

        public function countDeprecations(): int
        {
            return count($this->rows) - count($this->before(null, PHP_INT_MAX, true));
        }
    };
}

afterEach(function () {
    global $wpdb;
    $wpdb->last_error = '';
});

describe('line', function () {
    it('names every field, in a fixed order', function () {
        expect(LogExport::line(logExportRow()))->toBe(
            '2026-12-16 09:30:00 level=error channel=unity request=a1b2c3d4 type=AJAX id=12 memory=2MB'
            . ' message=Save failed context={"post":7}'
        );
    });

    it('leaves context out when there is none', function () {
        expect(LogExport::line(logExportRow(['context' => ''])))->toEndWith('message=Save failed');
    });

    it('marks an empty field rather than closing the gap', function () {
        expect(LogExport::line(logExportRow(['request_id' => ''])))->toContain(' request=- type=');
    });

    it('keeps an entry on one line whatever it contains', function () {
        $line = LogExport::line(logExportRow([
            'message' => "First\r\nSecond\nThird\tend\x1b[31m\n",
            'context' => "{\n\"a\": 1\n}",
        ]));

        expect($line)->toContain('message=First\nSecond\nThird end [31m context={\n"a": 1\n}')
            ->and(preg_match('/[\x00-\x1F]/', $line))->toBe(0);
    });

    it('leaves accented and other multibyte text alone', function () {
        expect(LogExport::line(logExportRow(['message' => 'Café – ✓'])))->toContain('message=Café – ✓');
    });
});

describe('write', function () {
    it('writes every entry across batches, once each and latest first', function () {
        $total = LogExport::BATCH * 2 + 1;
        $rows = array_map(static fn (int $id): object => logExportRow(['id' => (string) $id]), range(1, $total));

        $text = $this->capture([new LogExport(logExportStore($rows)), 'write']);

        preg_match_all('/ id=(\d+) /', $text, $ids);
        expect($ids[1])->toBe(array_map('strval', range($total, 1)))
            ->and($text)->toEndWith("# End of log: {$total} entries\n");
    });

    it('stops when the last batch is exactly full', function () {
        $rows = array_map(static fn (int $id): object => logExportRow(['id' => (string) $id]), range(1, LogExport::BATCH));

        expect($this->capture([new LogExport(logExportStore($rows)), 'write']))
            ->toEndWith('# End of log: ' . LogExport::BATCH . " entries\n");
    });

    it('explains the layout without matching the searches it suggests', function () {
        $text = $this->capture([new LogExport(logExportStore([])), 'write']);

        expect($text)->toContain('All times are UTC')
            ->toContain('level=<level> channel=<channel>')
            ->not->toContain('level=error');
    });

    it('leaves deprecations out when asked, and says how many', function () {
        $store = logExportStore([
            logExportRow(['id' => '1', 'channel' => 'php', 'message' => 'Old call', 'context' => '{"errno":8192,"file":"a.php"}']),
            logExportRow(['id' => '2', 'message' => 'The deprecated endpoint failed']),
        ]);

        $without = $this->capture([new LogExport($store, true), 'write']);
        $with = $this->capture([new LogExport($store), 'write']);

        expect($without)->not->toContain('Old call')
            ->toContain('The deprecated endpoint failed')
            ->toContain("# Deprecations excluded: 1\n")
            ->toEndWith("# End of log: 1 entries\n")
            ->and($with)->toContain('Old call')
            ->not->toContain('Deprecations excluded')
            ->toEndWith("# End of log: 2 entries\n");
    });

    it('writes an empty log when there is no table', function () {
        expect($this->capture([new LogExport(logExportStore([logExportRow()], false)), 'write']))
            ->toEndWith("# End of log: 0 entries\n");
    });

    it('says so when a database error cut it short', function () {
        global $wpdb;
        $wpdb->last_error = 'Lost connection';

        expect($this->capture([new LogExport(logExportStore([logExportRow()])), 'write']))
            ->toContain('# INCOMPLETE')
            ->not->toContain('# End of log');
    });
});

it('names the file after the site', function () {
    expect(LogExport::filename())->toMatch('/^sentinel-log-[A-Za-z0-9.-]+-\d{4}-\d{2}-\d{2}-\d{6}\.txt$/');
});
