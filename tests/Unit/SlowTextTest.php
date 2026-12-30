<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Reader\PptxReader;
use DarkSlide\Reader\RawPart;
use DarkSlide\Tests\Support\ReadBackPackage;

/**
 * Text from a file, or in a deck somebody else wrote, must not be able to keep a
 * pattern busy: a hundred thousand spaces used to take seconds. A long run is
 * planted in a whole deck, and the whole deck is read or written.
 */
function slowText(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/slow-text-cases.json'), true, 512, JSON_THROW_ON_ERROR);
}

function slowCases(string $kind): array
{
    return array_column(array_map(static fn (array $c): array => [$c['name'], [$c]], slowText()[$kind]), 1, 0);
}

function slowDeck(): array
{
    return ['id' => 's', 'title' => 'T', 'theme' => ['name' => 'default'], 'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => []]]];
}

function secondsOf(callable $do): float
{
    $from = hrtime(true);
    $do();

    return (hrtime(true) - $from) / 1e9;
}

it('reads quickly', function (array $case) {
    $plain = Agent::toBytes(slowDeck());
    $planted = ReadBackPackage::withParts($plain, [$case['part'] => function (string $xml) use ($case): string {
        [$head, $tail] = explode($case['find'], $xml, 2);
        $long = str_repeat($case['repeat'], intdiv(slowText()['characters'], strlen($case['repeat'])));

        return $head . $case['before'] . $long . $case['after'] . (isset($case['cut']) ? '' : $tail);
    }]);

    $deck = null;
    $seconds = secondsOf(function () use ($planted, &$deck) {
        $deck = (new PptxReader())->fromBytes($planted);
    });

    expect($seconds)->toBeLessThan(slowText()['seconds']);
    if (isset($case['same'])) {
        expect($deck)->toEqual((new PptxReader())->fromBytes($plain));
    }
})->with(slowCases('read'));

it('writes quickly', function (array $case) {
    $json = json_encode($case['deck'], JSON_THROW_ON_ERROR);
    $deck = json_decode(str_replace('{{long}}', str_repeat(' ', slowText()['characters']), $json), true, 512, JSON_THROW_ON_ERROR);
    $bytes = '';

    expect(secondsOf(function () use ($deck, &$bytes) {
        $bytes = Agent::toBytes($deck);
    }))->toBeLessThan(slowText()['seconds']);
    expect((new PptxReader())->fromBytes($bytes)['slides'])->toHaveCount(1);
})->with(slowCases('write'));

it('finds a tag, an attribute and what stands between two tags', function () {
    expect(RawPart::tag('<p:sldSzX/><p:sldSz cx="1"/>', 'p:sldSz'))->toBe('<p:sldSz cx="1"/>')
        ->and(RawPart::tag('<p:sldSz cx="1"', 'p:sldSz'))->toBeNull()
        ->and(RawPart::attribute('<p:font a="1"/><p:font typeface="Inter" b="2"/>', 'p:font', 'typeface'))->toBe('Inter')
        ->and(RawPart::attribute('<p:font xtypeface="Inter"/>', 'p:font', 'typeface'))->toBeNull()
        ->and(RawPart::attribute('<p:font typeface="Inter', 'p:font', 'typeface'))->toBeNull()
        ->and(RawPart::between('<a>1</a><a>2</a><a>3', '<a>', '</a>'))->toBe(['1', '2']);
});
