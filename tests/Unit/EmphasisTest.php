<?php

declare(strict_types=1);

use DarkSlide\Helpers\MarkdownInline;

/**
 * What starts and ends emphasis, and what is only a star. One table,
 * `tests/fixtures/emphasis-cases.json`, for the PHP, Node and Python engines.
 */
it('marks', function (array $case) {
    $runs = array_map(
        static fn (array $r): array => [$r['text'], ($r['b'] ? 'b' : '') . ($r['i'] ? 'i' : '') . ($r['code'] ? 'c' : '')],
        MarkdownInline::tokenize($case['text']),
    );

    expect($runs)->toBe($case['runs']);
})->with(function () {
    foreach (json_decode((string) file_get_contents(__DIR__ . '/../fixtures/emphasis-cases.json'), true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
        yield json_encode($case['text']) => [$case];
    }
});
