<?php

declare(strict_types=1);

use DarkSlide\Agent;

it('writes long gradient text without exhausting the pattern budget', function (array $case): void {
    $deck = json_decode(str_replace('{{long}}', str_repeat(' ', 100000), json_encode($case['deck'], JSON_THROW_ON_ERROR)), true, flags: JSON_THROW_ON_ERROR);
    $started = hrtime(true);
    $bytes = Agent::toBytes($deck);
    expect((hrtime(true) - $started) / 1e9)->toBeLessThan(1.0)
        ->and(substr($bytes, 0, 4))->toBe("PK\x03\x04");
})->with(array_map(fn (array $case): array => [$case], array_column(
    json_decode(file_get_contents(__DIR__.'/../fixtures/gradient-text.json'), true, flags: JSON_THROW_ON_ERROR),
    null,
    'name',
)));
