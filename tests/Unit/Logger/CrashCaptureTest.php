<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Logger;

/*
 * What a request that dies leaves behind: in Sentinel's log, in PHP's error
 * log, and in front of WordPress, whose fatal error handler shows the error
 * page and sends the recovery email.
 *
 * Each test runs tests/stubs/crash-request.php as a process of its own and
 * lets it crash. See there for what it stands in for.
 */

/**
 * @return array{events: list<array{0: string, 1: string}>, phpLog: string}
 */
function crashRequest(string $crash, string $request, string $extra = ''): array
{
    $report = (string) tempnam(sys_get_temp_dir(), 'sentinel-crash-');
    $phpLog = (string) tempnam(sys_get_temp_dir(), 'sentinel-crash-');

    try {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/stubs/crash-request.php', $report, $phpLog, $crash, $request, $extra],
            // All three named: left to inherit Pest's, proc_open() fails on 8.6.
            [['pipe', 'r'], ['pipe', 'w'], ['redirect', 1]],
            $pipes,
        );
        if ($process === false) {
            throw new \RuntimeException('The crashing request could not be started.');
        }
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        proc_close($process);

        $lines = file($report, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];

        return [
            'events' => array_map(static fn (string $line): array => json_decode($line, true), $lines),
            'phpLog' => (string) file_get_contents($phpLog),
        ];
    } finally {
        foreach ([$report, $phpLog] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }
}

/**
 * @param array{events: list<array{0: string, 1: string}>, phpLog: string} $result
 * @return list<string>
 */
function crashEvents(array $result, string $event): array
{
    return array_values(array_map(
        static fn (array $e): string => $e[1],
        array_filter($result['events'], static fn (array $e): bool => $e[0] === $event),
    ));
}

/**
 * The entries recording the crash itself, so not the wp_die() page about it
 * nor what the request had logged before.
 *
 * @param array{events: list<array{0: string, 1: string}>, phpLog: string} $result
 * @return list<string>
 */
function crashEntries(array $result): array
{
    return array_values(array_filter(
        crashEvents($result, 'logged'),
        static fn (string $entry): bool => preg_match('/^(critical|emergency) php: /', $entry) === 1,
    ));
}

describe('an uncaught exception', function () {
    it('is logged once, and still reaches PHP and WordPress', function (string $request) {
        $result = crashRequest('exception', $request);

        expect(crashEntries($result))->toBe(['critical php: Uncaught exception: boom'])
            ->and($result['phpLog'])->toContain('PHP Fatal error:  Uncaught RuntimeException: boom')
            ->and(crashEvents($result, 'wordpress'))->toHaveCount(1)
            ->and(crashEvents($result, 'wordpress')[0])->toContain('Uncaught RuntimeException: boom');
    })->with(['page', 'json', 'printing']);

    it('is announced before WordPress can exit, and not again as a fatal', function () {
        $result = crashRequest('exception', 'page');

        expect(crashEvents($result, 'action'))->toBe(['sentinel_logger_uncaught_exception']);

        $order = array_column($result['events'], 0);
        expect(array_search('action', $order, true))->toBeLessThan(array_search('wordpress', $order, true));
    });

    it('goes to the exception handler that was there first, which then decides', function () {
        $result = crashRequest('exception', 'page', 'previous-handler');

        expect(crashEvents($result, 'previous handler'))->toBe(['boom'])
            ->and(crashEntries($result))->toBe(['critical php: Uncaught exception: boom'])
            ->and(crashEvents($result, 'wordpress'))->toBe([]);
    });

    it('is the one reported when logging it fails', function () {
        $result = crashRequest('exception', 'json', 'broken-logging');

        expect(crashEvents($result, 'wordpress')[0] ?? '')->toContain('Uncaught RuntimeException: boom')
            ->and($result['phpLog'])->not->toContain('logging is broken')
            // With no entry of its own, it is recorded as the fatal it became.
            ->and(crashEntries($result))->toHaveCount(1)
            ->and(crashEntries($result)[0])->toContain('emergency php: Fatal: Uncaught RuntimeException: boom');
    });
});

describe('a fatal error', function () {
    it('is logged once, whatever notices follow it', function (string $request) {
        $result = crashRequest('fatal', $request);

        expect(crashEntries($result))->toHaveCount(1)
            ->and(crashEntries($result)[0])->toContain('emergency php: Fatal: Allowed memory size')
            ->and(crashEvents($result, 'action'))->toBe(['sentinel_logger_fatal'])
            ->and($result['phpLog'])->toContain('PHP Fatal error:  Allowed memory size')
            ->and(crashEvents($result, 'wordpress'))->toHaveCount(1);
    })->with(['page', 'json', 'printing']);
});

it('keeps what the request logged before it died', function (string $crash, string $request) {
    expect(crashEvents(crashRequest($crash, $request), 'logged'))->toContain('debug unity: loaded');
})->with(['exception', 'fatal'])->with(['page', 'json', 'printing']);
