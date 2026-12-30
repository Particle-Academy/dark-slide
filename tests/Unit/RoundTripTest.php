<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Reader\PptxReader;
use DarkSlide\Schema\Validator;

/**
 * Write a deck, read it, write that, read it again: the first read carries every
 * field the file holds, and the second is the first.
 *
 * The cases are in `tests/fixtures/round-trip-cases.json`, which the Node and
 * Python engines run too.
 */
function roundTripFixture(): array
{
    static $fixture = null;

    return $fixture ??= json_decode((string) file_get_contents(__DIR__ . '/../fixtures/round-trip-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function roundTripDeck(array $case): array
{
    return [
        'id' => 'round-trip', 'title' => 'Round trip',
        'theme' => ['name' => 'default', ...($case['theme'] ?? [])],
        'slides' => [['id' => 's1', ...$case['slide']]],
        ...(isset($case['metadata']) ? ['metadata' => $case['metadata']] : []),
        ...($case['deck'] ?? []),
    ];
}

it('keeps', function (array $case) {
    $authored = roundTripDeck($case);
    expect((new Validator())->validate($authored))->toBe([]);

    $first = (new PptxReader())->fromBytes(Agent::toBytes($authored));

    // A null says the key must not be there.
    $check = function (array $want, array $got, string $where): void {
        foreach ($want as $key => $value) {
            expect($got[$key] ?? null)->toEqual($value, "{$where}.{$key}");
        }
    };
    $check($case['read']['slide'] ?? [], $first['slides'][0], 'slide');
    $check($case['read']['theme'] ?? [], $first['theme'], 'theme');
    $check($case['read']['deck'] ?? [], $first, 'deck');
    if (isset($case['read']['elements'])) {
        expect($first['slides'][0]['elements'])->toHaveCount(count($case['read']['elements']));
        foreach ($case['read']['elements'] as $i => $want) {
            $check($want, $first['slides'][0]['elements'][$i], "elements.{$i}");
        }
    }

    expect((new Validator())->validate($first))->toBe([]);
    expect((new PptxReader())->fromBytes(Agent::toBytes($first)))->toEqual($first);
})->with(function () {
    foreach (roundTripFixture()['cases'] as $i => $case) {
        yield $case['field'] . ' #' . $i => [$case];
    }
});
