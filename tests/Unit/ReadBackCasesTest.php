<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Reader\PptxReader;
use DarkSlide\Schema\Validator;
use DarkSlide\Tests\Support\ReadBackPackage;

/**
 * What read() makes of slide XML other programs write, from the fixture the
 * Node and Python engines run too: one table of answers for all three.
 */
it('reads', function (array $case) {
    $bytes = ReadBackPackage::bytes($case);
    $deck = (new PptxReader())->fromBytes($bytes);
    $slide = $deck['slides'][0];
    $expect = $case['expect'];

    if (isset($expect['ids'])) {
        expect(array_column($slide['elements'], 'id'))->toBe($expect['ids']);
    }
    if (isset($expect['elements'])) {
        expect($slide['elements'])->toEqual($expect['elements']);
    }
    // Listed keys must match; a null says the key must not be there.
    foreach ($expect['has'] ?? [] as $i => $keys) {
        foreach ($keys as $key => $value) {
            expect($slide['elements'][$i][$key] ?? null)->toEqual($value, "element {$i} {$key}");
        }
    }
    foreach ($expect['slide'] ?? [] as $key => $value) {
        expect($slide[$key] ?? null)->toEqual($value, "slide {$key}");
    }

    // Whatever came out is a deck we accept, and writing it settles it.
    expect((new Validator())->validate($deck))->toBe([]);
    $again = (new PptxReader())->fromBytes(Agent::toBytes($deck));
    expect($again)->toEqual($deck);
})->with(ReadBackPackage::cases());
