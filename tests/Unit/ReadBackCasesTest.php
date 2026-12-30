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
    $options = isset($case['limits']) ? ['limits' => $case['limits']] : [];
    $deck = (new PptxReader())->fromBytes($bytes, $options);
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
    foreach ($expect['deck'] ?? [] as $key => $value) {
        expect($deck[$key] ?? null)->toEqual($value, "deck {$key}");
    }

    // Whatever came out is a deck we accept, and writing it settles it.
    expect((new Validator())->validate($deck))->toBe([]);
    // (`settles: false`: the file says something our files cannot hold.)
    $again = (new PptxReader())->fromBytes(Agent::toBytes($deck));
    if ($expect['settles'] ?? true) {
        expect($again)->toEqual($deck);
    } else {
        expect($again)->not->toEqual($deck)
            ->and((new PptxReader())->fromBytes(Agent::toBytes($again)))->toEqual($again);
    }
})->with(ReadBackPackage::cases());

it('does not make up points on the word of a count', function () {
    // The part says how many points a series has; only the ones it holds, and a
    // bounded number of blanks between them, are read.
    $chart = '<c:chartSpace xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart"><c:chart><c:plotArea><c:barChart>'
        . str_repeat('<c:ser><c:val><c:numLit><c:ptCount val="2000000000"/><c:pt idx="0"><c:v>7</c:v></c:pt></c:numLit></c:val></c:ser>', 3)
        . '</c:barChart></c:plotArea></c:chart></c:chartSpace>';
    $deck = (new PptxReader())->fromBytes(ReadBackPackage::bytes([
        'tree' => '<p:graphicFrame><p:nvGraphicFramePr><p:cNvPr id="4" name="c"/><p:cNvGraphicFramePr/><p:nvPr/></p:nvGraphicFramePr><p:xfrm><a:off x="0" y="0"/><a:ext cx="9" cy="9"/></p:xfrm><a:graphic><a:graphicData><c:chart xmlns:c="http://schemas.openxmlformats.org/drawingml/2006/chart" r:id="rId7"/></a:graphicData></a:graphic></p:graphicFrame>',
        'rels' => [['id' => 'rId7', 'type' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart', 'target' => '../charts/chart1.xml']],
        'parts' => ['ppt/charts/chart1.xml' => $chart],
    ]));

    $sizes = array_map(static fn (array $s): int => count($s['data']), $deck['slides'][0]['elements'][0]['option']['series']);
    expect($sizes)->toBe([100001, 1, 1])
        ->and($deck['slides'][0]['elements'][0]['option']['series'][0]['data'][0])->toBe(7.0);
});
