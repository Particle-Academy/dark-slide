<?php

declare(strict_types=1);

use DarkSlide\Agent;
use DarkSlide\Fonts\EmbeddedFonts;
use DarkSlide\Fonts\FontEmbeddingException;
use DarkSlide\Tests\Support\GeneratedFont;

it('treats host font contents as bytes without opening an absolute or relative filename', function (string $api): void {
    $dir = sys_get_temp_dir().'/font-source-'.bin2hex(random_bytes(8));
    mkdir($dir);
    mkdir($dir.'/nested');
    $bytes = GeneratedFont::build('Synthetic');
    file_put_contents($dir.'/owned.ttf', $bytes);
    file_put_contents($dir.'/nested/owned.ttf', $bytes);
    $cwd = getcwd();
    $load = static function (string $input, array $options) use ($api): mixed {
        $fonts = ['Synthetic' => ['regular' => $input]];
        if ($api === 'fonts') return EmbeddedFonts::fromOptions($fonts, $options);

        return Agent::toBytes(['id' => 'font-source', 'title' => 'Synthetic', 'theme' => ['name' => 'default'],
            'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => []]]], ['fonts' => $fonts] + $options);
    };
    try {
        chdir($dir.'/nested');
        foreach ([$dir.'/owned.ttf', 'owned.ttf', '../owned.ttf'] as $path) {
            expect(fn () => $load($path, ['source' => 'bytes']))->toThrow(FontEmbeddingException::class);
            expect($load($path, ['source' => 'path']))->not->toBeNull();
            expect($load($path, []))->not->toBeNull();
        }
        expect($load($bytes, ['source' => 'bytes']))->not->toBeNull();
        expect($load($bytes, []))->not->toBeNull();
        expect(fn () => $load($bytes, ['source' => 'path']))->toThrow(FontEmbeddingException::class);
        expect(fn () => $load('absent.ttf', ['source' => 'path']))->toThrow(FontEmbeddingException::class);
        expect(fn () => $load($bytes, ['source' => 'auto']))->toThrow(InvalidArgumentException::class);
    } finally {
        chdir($cwd);
        unlink($dir.'/owned.ttf');
        unlink($dir.'/nested/owned.ttf');
        rmdir($dir.'/nested');
        rmdir($dir);
    }
})->with(['fonts', 'writer']);

final class FontSourceFtpProbe
{
    public mixed $context;
    public static int $calls = 0;

    public function url_stat(string $path, int $flags): false
    {
        self::$calls++;

        return false;
    }
}

it('never probes a URL supplied as a font source', function (): void {
    $hadFtp = in_array('ftp', stream_get_wrappers(), true);
    if ($hadFtp) stream_wrapper_unregister('ftp');
    stream_wrapper_register('ftp', FontSourceFtpProbe::class);
    try {
        foreach ([[], ['source' => 'bytes'], ['source' => 'path']] as $options) {
            clearstatcache();
            FontSourceFtpProbe::$calls = 0;
            expect(fn () => EmbeddedFonts::fromOptions(['Synthetic' => ['regular' => 'ftp://example.com/font.ttf']], $options))->toThrow(FontEmbeddingException::class);
            expect(FontSourceFtpProbe::$calls)->toBe(0);
        }
    } finally {
        stream_wrapper_unregister('ftp');
        if ($hadFtp) stream_wrapper_restore('ftp');
    }
});
