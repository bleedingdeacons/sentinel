<?php

declare(strict_types=1);

namespace Sentinel\Tests\Unit\Logger;

use Brain\Monkey\Actions;
use Scribe\Logger;
use Scribe\LoggerProvider;
use Scribe\LoggerRegistry;

/*
 * Sentinel as the logger behind Scribe, which the suite's plugins log through.
 * The attachment is made by sentinel-logger.php, the always-loaded file, so it
 * does not depend on the Sentinel plugin being active.
 */

// No covers(): sentinel-logger.php holds functions and is loaded once.

/**
 * What Sentinel has been given and not yet written, as [channel, level,
 * message].
 *
 * @return list<array{string, string, string}>
 */
function loggedThroughScribe(): array
{
    $buffer = new \ReflectionProperty(\Sentinel_Logger::class, 'buffer');

    return array_map(
        static fn (array $entry): array => [$entry['channel'], $entry['level'], $entry['message']],
        array_values($buffer->getValue(\Sentinel_Logger::instance())),
    );
}

beforeEach(function () {
    LoggerRegistry::clear();
    (new \ReflectionProperty(\Sentinel_Logger::class, 'buffer'))->setValue(\Sentinel_Logger::instance(), []);
});

afterEach(function () {
    LoggerRegistry::clear();
});

it('writes each of Scribe\'s levels to Sentinel\'s log', function (string $level) {
    sentinel_attach_to_scribe();

    LoggerRegistry::channel('amber')->{$level}('Saved {name}', ['name' => 'a member']);

    expect(loggedThroughScribe())->toBe([['amber', $level, 'Saved a member']]);
})->with(['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug']);

it('gives way to a logger attached as more than the default', function () {
    $other = new class implements LoggerProvider {
        /** @var list<string> */
        public array $asked = [];

        public function channel(string $name): Logger
        {
            $this->asked[] = $name;

            return new \Scribe\ErrorLogLogger($name);
        }
    };
    LoggerRegistry::bind($other);

    sentinel_attach_to_scribe();
    LoggerRegistry::channel('amber')->info('Saved');

    expect($other->asked)->toBe(['amber'])
        ->and(loggedThroughScribe())->toBe([]);
});

it('stops looking for Scribe once it has found it', function () {
    add_action('plugin_loaded', 'sentinel_attach_to_scribe');
    add_action('network_plugin_loaded', 'sentinel_attach_to_scribe');

    sentinel_attach_to_scribe();

    expect(Actions\has('plugin_loaded', 'sentinel_attach_to_scribe'))->toBeFalse()
        ->and(Actions\has('network_plugin_loaded', 'sentinel_attach_to_scribe'))->toBeFalse();
});
