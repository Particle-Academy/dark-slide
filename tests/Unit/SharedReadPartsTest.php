<?php

declare(strict_types=1);

use DarkSlide\Reader\PptxReader;
use DarkSlide\Exceptions\ArchiveRefused;
use DarkSlide\Tests\Support\PartParseCount;
use DarkSlide\Tests\Support\SharedReadParts;

it('parses shared notes and chart parts once in a read', function () {
    $bytes = SharedReadParts::bytes();
    PartParseCount::watch(SharedReadParts::parts($bytes));
    try {
        $deck = (new PptxReader)->fromBytes($bytes);
        expect(count($deck['slides']))->toBe(3);
        foreach ($deck['slides'] as $slide) {
            expect($slide['notes'])->toBe('Shared notes')
                ->and($slide['elements'][0]['option']['series'][0]['data'])->toEqual([1, 2]);
        }
        expect(PartParseCount::$counts)->toBe(['notes' => 1, 'chart' => 1]);
    } finally {
        PartParseCount::stop();
    }
});

it('counts malformed shared parts only once without changing their fallback', function () {
    $bytes = SharedReadParts::change(SharedReadParts::bytes(), static function (ZipArchive $zip): void {
        $zip->addFromString('ppt/notesSlides/notesSlide1.xml', '<notes>');
        $zip->addFromString('ppt/charts/chart1.xml', '<chart>');
    });
    PartParseCount::watch(SharedReadParts::parts($bytes));
    try {
        $deck = (new PptxReader)->fromBytes($bytes);
        foreach ($deck['slides'] as $slide) {
            expect($slide)->not->toHaveKey('notes')
                ->and($slide['elements'])->toBe([]);
        }
        expect(PartParseCount::$counts)->toBe(['notes' => 1, 'chart' => 1]);
    } finally {
        PartParseCount::stop();
    }
});

it('starts a fresh part cache for the next read on the same reader', function () {
    $reader = new PptxReader;
    $first = $reader->fromBytes(SharedReadParts::bytes(notes: 'First'));
    $second = $reader->fromBytes(SharedReadParts::bytes(notes: 'Second'));
    expect($first['slides'][0]['notes'])->toBe('First')
        ->and($second['slides'][0]['notes'])->toBe('Second');
});

it('resolves a shared chart from each slides own colour map', function () {
    $bytes = SharedReadParts::change(SharedReadParts::bytes(), static function (ZipArchive $zip): void {
        $theme = (string) $zip->getFromName('ppt/theme/theme1.xml');
        foreach (['accent1' => '111111', 'accent2' => '222222'] as $slot => $value) {
            $theme = preg_replace('~<a:'.$slot.'>.*?</a:'.$slot.'>~s', '<a:'.$slot.'><a:srgbClr val="'.$value.'"/></a:'.$slot.'>', $theme);
        }
        $zip->addFromString('ppt/theme/theme1.xml', $theme);
        $chart = (string) $zip->getFromName('ppt/charts/chart1.xml');
        $chart = preg_replace('~<a:srgbClr val="[0-9A-Fa-f]+"\s*/>~', '<a:schemeClr val="accent1"/>', $chart);
        $zip->addFromString('ppt/charts/chart1.xml', $chart);
        $slide = (string) $zip->getFromName('ppt/slides/slide2.xml');
        $map = '<p:clrMapOvr><a:overrideClrMapping accent1="accent2"/></p:clrMapOvr>';
        $slide = str_contains($slide, '<p:clrMapOvr>')
            ? preg_replace('~<p:clrMapOvr>.*?</p:clrMapOvr>~s', $map, $slide)
            : str_replace('</p:sld>', $map.'</p:sld>', $slide);
        $zip->addFromString('ppt/slides/slide2.xml', $slide);
    });
    $slides = (new PptxReader)->fromBytes($bytes)['slides'];
    expect($slides[0]['elements'][0]['option']['series'][0]['itemStyle']['color'])->toBe('#111111')
        ->and($slides[1]['elements'][0]['option']['series'][0]['itemStyle']['color'])->toBe('#222222')
        ->and($slides[2]['elements'][0]['option']['series'][0]['itemStyle']['color'])->toBe('#111111');
});

it('charges blank chart points for each reference to a shared chart', function () {
    $bytes = SharedReadParts::change(SharedReadParts::bytes(points: 1), static function (ZipArchive $zip): void {
        $chart = (string) $zip->getFromName('ppt/charts/chart1.xml');
        $chart = preg_replace('~(<c:val>.*?<c:ptCount val=")[0-9]+(")~s', '${1}3$2', $chart, 1);
        $zip->addFromString('ppt/charts/chart1.xml', $chart);
    });
    $slides = (new PptxReader)->fromBytes($bytes, ['limits' => ['maxBlankChartPoints' => 1]])['slides'];
    expect($slides[0]['elements'][0]['option']['series'][0]['data'])->toEqual([1, 0])
        ->and($slides[1]['elements'][0]['option']['series'][0]['data'])->toEqual([1])
        ->and($slides[2]['elements'][0]['option']['series'][0]['data'])->toEqual([1]);
});

it('keeps the namespace charge of every shared-part reference', function () {
    // The old reader charges exactly 1579 lookups for this three-slide fixture.
    $bytes = SharedReadParts::bytes();
    expect((new PptxReader)->fromBytes($bytes, ['limits' => ['maxNamespaceLookups' => 1579]])['slides'])->toHaveCount(3);
    expect(fn () => (new PptxReader)->fromBytes($bytes, ['limits' => ['maxNamespaceLookups' => 1578]]))
        ->toThrow(ArchiveRefused::class);
});
