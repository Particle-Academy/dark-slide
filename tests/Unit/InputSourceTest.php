<?php

declare(strict_types=1);

use DarkSlide\Agent;

function sourceDeck(): string
{
    return Agent::toBytes(['id' => 'synthetic', 'title' => 'Made-up deck', 'theme' => ['name' => 'default'], 'slides' => [[
        'id' => 's1', 'layout' => 'blank', 'elements' => [],
    ]]]);
}

it('keeps source contents separate from absolute and relative template filenames', function (): void {
    $dir = sys_get_temp_dir().'/deck-source-'.bin2hex(random_bytes(8));
    mkdir($dir);
    mkdir($dir.'/nested');
    $bytes = sourceDeck();
    file_put_contents($dir.'/owned.pptx', $bytes);
    file_put_contents($dir.'/nested/owned.pptx', $bytes);
    $cwd = getcwd();
    try {
        chdir($dir.'/nested');
        $expected = Agent::convertTemplate($bytes, 'template', ['source' => 'bytes']);
        foreach ([$dir.'/owned.pptx', 'owned.pptx', '../owned.pptx'] as $path) {
            expect(fn () => Agent::convertTemplate($path, 'template', ['source' => 'bytes']))->toThrow(RuntimeException::class);
            expect(Agent::convertTemplate($path, 'template', ['source' => 'path']))->toBe($expected)
                ->and(Agent::convertTemplate($path, 'template'))->toBe($expected);
        }
        expect(fn () => Agent::convertTemplate('absent.pptx', 'template', ['source' => 'path']))->toThrow(RuntimeException::class);
        expect(fn () => Agent::convertTemplate($bytes, 'template', ['source' => 'path']))->toThrow(RuntimeException::class);
    } finally {
        chdir($cwd);
        unlink($dir.'/owned.pptx');
        unlink($dir.'/nested/owned.pptx');
        rmdir($dir.'/nested');
        rmdir($dir);
    }
});

final class DeckSourceFtpProbe
{
    public mixed $context;
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): false
    {
        self::$calls++;

        return false;
    }
}

it('does not probe a URL while choosing a template source', function (): void {
    $hadFtp = in_array('ftp', stream_get_wrappers(), true);
    if ($hadFtp) stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', DeckSourceFtpProbe::class);
    try {
        foreach ([[], ['source' => 'bytes'], ['source' => 'path']] as $options) {
            clearstatcache();
            DeckSourceFtpProbe::$calls = 0;
            expect(fn () => Agent::convertTemplate('ftp://example.com/owned.pptx', 'template', $options))->toThrow(RuntimeException::class);
            expect(DeckSourceFtpProbe::$calls)->toBe(0);
        }
    } finally {
        stream_wrapper_unregister('ftp');
        if ($hadFtp) stream_wrapper_restore('ftp');
    }
});

it('refuses a source value outside the two explicit modes', function (mixed $mode): void {
    expect(fn () => Agent::convertTemplate(sourceDeck(), 'template', ['source' => $mode]))->toThrow(InvalidArgumentException::class);
})->with(['auto' => ['auto'], 'null' => [null], 'false' => [false], 'number' => [7]]);
