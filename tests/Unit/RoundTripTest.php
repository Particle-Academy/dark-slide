<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Reader\PptxReader;
use DarkSlide\Schema\Schema;
use DarkSlide\Schema\Validator;
use DarkSlide\Table\TableResolver;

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

it('has a case for every field of the deck, or says why it is lost', function () {
    // So that a field added to the schema cannot be written and quietly not read.
    $fixture = roundTripFixture();
    $known = [...array_column($fixture['cases'], 'field'), ...array_keys($fixture['notRecoverable'])];
    $schema = Schema::jsonSchema()['properties'];
    $slide = $schema['slides']['items']['properties'];
    $element = $slide['elements']['items']['properties'];
    $onAnElement = ['element', 'text', 'image', 'shape', 'code', 'table', 'chart', 'composite'];

    $missing = [];
    $need = static function (array $keys, array $under) use ($known, &$missing): void {
        foreach ($keys as $key) {
            $names = array_map(static fn (string $u): string => $u . '.' . $key, $under);
            if (array_intersect($names, $known) === []) {
                $missing[] = implode(' or ', $names);
            }
        }
    };
    // Those that hold other fields are covered by what they hold.
    $need(array_diff(array_keys($schema), ['theme', 'slides']), ['deck']);
    $need([...array_keys($schema['theme']['properties']), 'defaultTransition'], ['theme']);
    $need(array_diff(array_keys($slide), ['elements', 'background', 'transition']), ['slide']);
    $need(array_keys($slide['background']['properties']), ['background']);
    $need(array_keys($slide['transition']['properties']), ['transition']);
    $need([...array_diff(array_keys($element), ['style', 'animation']), 'crop', 'image', 'items'], $onAnElement);
    $need(array_keys($element['animation']['properties']), ['animation']);
    $need(array_keys($element['style']['properties']), ['style']);
    $need(array_diff(array_keys($element['columns']['items']['properties']), ['key', 'label', 'width']), ['column']);
    $need([...TableResolver::STYLE_KEYS, 'colSpan', 'rowSpan'], ['cell']);

    expect($missing)->toBe([])
        ->and(count(array_unique($known)))->toBeGreaterThan(100);
});
