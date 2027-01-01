<?php

declare(strict_types=1);

use DarkSlide\Archive\SourceArchive;
use DarkSlide\Exceptions\ArchiveRefused;
use DarkSlide\Reader\PptxReader;

function slideReaderBudgetFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__ . '/../fixtures/reader-budget.json'), true, 512, JSON_THROW_ON_ERROR);
}

function slideReaderBudgetArchive(int $extra = 0): SourceArchive
{
    $fixture = slideReaderBudgetFixture();

    return SourceArchive::open((string) base64_decode($fixture['data'], true), ['maxExpandedBytes' => $fixture['expanded'] + $extra]);
}

function slideReaderBudgetRefused(callable $call): void
{
    try {
        $call();
        test()->fail('Expected the configured expanded-byte refusal.');
    } catch (ArchiveRefused $error) {
        expect($error->reason)->toBe('archive_limit')->and($error->limit)->toBe('maxExpandedBytes');
    }
}

it('charges additional XML uses to the configured byte budget', function (): void {
    $archive = slideReaderBudgetArchive(slideReaderBudgetFixture()['partBytes']);
    expect($archive->read('payload.xml', true))->toBe('<root>Example</root>');
    expect($archive->read('payload.xml', true))->toBe('<root>Example</root>');
    slideReaderBudgetRefused(fn () => $archive->read('payload.xml', true));
});

it('shares the additional-use budget between binary and XML reads', function (): void {
    $archive = slideReaderBudgetArchive(slideReaderBudgetFixture()['partBytes']);
    $archive->read('payload.xml', true);
    expect($archive->raw('payload.xml', true))->toBe('<root>Example</root>');
    slideReaderBudgetRefused(fn () => $archive->raw('payload.xml', true));
});

it('keeps stored first uses and borrowed metadata free', function (): void {
    $archive = slideReaderBudgetArchive();
    for ($i = 0; $i < 8; $i++) expect($archive->read('payload.xml'))->not->toBeNull();
    expect($archive->read('payload.xml', true))->not->toBeNull();
    expect($archive->raw('asset.bin', true))->toBe('abcde');
    expect($archive->read('second.xml', true))->toBe('<root/>');
    expect($archive->raw('missing.bin', true))->toBeNull();
});

it('starts a fresh byte-use budget for another archive', function (): void {
    $first = slideReaderBudgetArchive();
    $first->read('payload.xml', true);
    slideReaderBudgetRefused(fn () => $first->read('payload.xml', true));
    expect(slideReaderBudgetArchive()->read('payload.xml', true))->not->toBeNull();
});

foreach (slideReaderBudgetFixture()['apps'] as $case) {
    it('honours the byte budget for reused ' . $case['name'] . ' in an app read', function () use ($case): void {
        $bytes = (string) base64_decode($case['data'], true);
        $ordinary = (new PptxReader())->fromBytes($bytes);
        expect($ordinary['slides'])->toHaveCount(2);
        if ($case['name'] === 'notes') {
            expect($ordinary['slides'][0]['notes'])->toBe('Speaker notes.');
        } else {
            expect($ordinary['slides'][0]['elements'][0]['type'])->toBe($case['name'] === 'media' ? 'image' : 'chart');
        }
        slideReaderBudgetRefused(fn () => (new PptxReader())->fromBytes($bytes, ['limits' => ['maxExpandedBytes' => $case['expanded']]]));
    });
}

foreach (slideReaderBudgetFixture()['pies'] as $case) {
    it('accounts chart text without charging stored values twice: ' . $case['name'], function () use ($case): void {
        $bytes = (string) base64_decode($case['data'], true);
        $ordinary = (new PptxReader())->fromBytes($bytes);
        expect($ordinary['slides'][0]['elements'][0]['option']['series'][0]['data'][0]['name'])->toBe('Label');
        $extra = $case['name'] === 'global' ? 5 : ($case['name'] === 'shared' ? 4 : 0);
        $read = fn () => (new PptxReader())->fromBytes($bytes, ['limits' => ['maxExpandedBytes' => $case['expanded'] + $extra]]);
        if ($case['name'] === 'stored') expect($read())->toBe($ordinary);
        else slideReaderBudgetRefused($read);
    });
}
