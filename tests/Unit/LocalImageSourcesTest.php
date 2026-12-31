<?php

declare(strict_types=1);

namespace {
    use DarkSlide\Agent;
    use DarkSlide\DarkSlide;
    use DarkSlide\Images\CallbackImageResolver;
    use DarkSlide\Images\LocalFileImageResolver;

    function localPictureFixture(): array
    {
        return json_decode(file_get_contents(__DIR__.'/../fixtures/local-image-policy.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    function withLocalPictures(callable $check): void
    {
        $dir = sys_get_temp_dir().'/local-picture-'.bin2hex(random_bytes(8));
        $dirs = [$dir, $dir.'/allowed', $dir.'/allowed/nested', $dir.'/outside', $dir.'/allowed-too', $dir.'/work'];
        foreach ($dirs as $path) mkdir($path);
        $pictures = array_map(fn ($value) => base64_decode($value, true), localPictureFixture()['pictures']);
        $files = ['allowed/red.png' => $pictures['red'], 'outside/blue.png' => $pictures['blue'],
            'allowed-too/blue.png' => $pictures['blue'], 'work/red.png' => $pictures['blue'],
            'allowed/marker.png' => 'harmless marker, not a picture'];
        foreach ($files as $path => $bytes) file_put_contents($dir.'/'.$path, $bytes);
        $cwd = getcwd();
        try { chdir($dir.'/work'); $check($dir, $pictures); }
        finally {
            LocalPictureIo::$enabled = false;
            chdir($cwd);
            foreach ($files as $path => $_) if (is_file($dir.'/'.$path)) unlink($dir.'/'.$path);
            foreach (array_reverse($dirs) as $path) rmdir($path);
        }
    }

    function localPictureDeck(string $src, string $route = 'element'): array
    {
        $slide = ['id' => 's1', 'layout' => 'blank', 'elements' => []];
        if ($route === 'background') $slide['background'] = ['image' => $src];
        else $slide['elements'][] = ['id' => 'picture', 'type' => 'image', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5, 'src' => $src];
        return ['id' => 'example', 'title' => 'Example', 'theme' => ['name' => 'default'], 'slides' => [$slide],
            'metadata' => ['created' => '2026-01-01T00:00:00Z', 'modified' => '2026-01-01T00:00:00Z']];
    }

    function localPictureParts(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'picture-');
        file_put_contents($path, $bytes);
        $zip = new \ZipArchive();
        try {
            expect($zip->open($path))->toBeTrue();
            $parts = [];
            for ($i = 0; $i < $zip->numFiles; $i++) $parts[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
            $zip->close();
            return $parts;
        } finally { unlink($path); }
    }

    function localPictureMedia(string $bytes): array
    {
        return array_values(array_filter(localPictureParts($bytes), fn ($key) => str_starts_with($key, 'ppt/media/'), ARRAY_FILTER_USE_KEY));
    }

    function localPictureExpand(mixed $value, string $dir): mixed
    {
        if (is_array($value)) return array_map(fn ($v) => localPictureExpand($v, $dir), $value);
        return is_string($value) ? str_replace('@', $dir.'/', $value) : $value;
    }

    foreach (['element', 'background'] as $route) {
        it('holds the local-picture contract through '.$route, function (array $case) use ($route): void {
            withLocalPictures(function ($dir, $pictures) use ($case, $route): void {
                $scope = localPictureExpand($case['scope'], $dir);
                $options = $scope === 'omitted' ? [] : ['allowLocalImages' => $scope];
                $bytes = Agent::toBytes(localPictureDeck(localPictureExpand($case['src'], $dir), $route), $options);
                expect(localPictureMedia($bytes))->toBe($case['picture'] === null ? [] : [$pictures[$case['picture']]]);
            });
        })->with(array_map(fn ($case) => [$case], array_column(localPictureFixture()['cases'], null, 'id')));
    }

    it('never probes a disabled local picture and is independent of its existence', function (): void {
        withLocalPictures(function ($dir): void {
            $deck = localPictureDeck($dir.'/allowed/red.png');
            LocalPictureIo::$enabled = true;
            LocalPictureIo::$calls = 0;
            LocalPictureIo::$watched = [$dir.'/allowed/red.png', $dir.'/allowed'];
            $present = localPictureParts(Agent::toBytes($deck));
            expect(LocalPictureIo::$calls)->toBe(0);
            unlink($dir.'/allowed/red.png');
            $absent = localPictureParts(Agent::toBytes($deck));
            expect(LocalPictureIo::$calls)->toBe(0)->and($absent)->toBe($present);
        });
    });

    it('forwards the option through the instance writer used by the facade', function (): void {
        withLocalPictures(function ($dir, $pictures): void {
            $host = new DarkSlide();
            $deck = localPictureDeck($dir.'/allowed/red.png');
            expect(localPictureMedia($host->toBytes($deck)))->toBe([]);
            expect(localPictureMedia($host->toBytes($deck, ['allowLocalImages' => $dir.'/allowed'])))->toBe([$pictures['red']]);
            $out = $dir.'/result.pptx';
            try {
                $host->write($deck, $out, ['allowLocalImages' => $dir.'/allowed']);
                expect(localPictureMedia(file_get_contents($out)))->toBe([$pictures['red']]);
            } finally { @unlink($out); }
        });
    });

    it('does not let a null custom resolver bypass the local-picture gate', function (): void {
        withLocalPictures(function ($dir, $pictures): void {
            $deck = localPictureDeck($dir.'/allowed/red.png');
            $resolver = new CallbackImageResolver(fn () => null);
            expect(localPictureMedia(Agent::toBytes($deck, ['images' => $resolver])))->toBe([]);
            expect(localPictureMedia(Agent::toBytes($deck, ['images' => $resolver, 'allowLocalImages' => $dir.'/allowed'])))->toBe([$pictures['red']]);
            $trusted = new CallbackImageResolver(fn () => $pictures['red']);
            expect(localPictureMedia(Agent::toBytes(localPictureDeck('asset:example'), ['images' => $trusted])))->toBe([$pictures['red']]);
        });
    });

    it('contains the explicit base-folder resolver without changing the no-base resolver', function (): void {
        withLocalPictures(function ($dir, $pictures): void {
            $resolver = new LocalFileImageResolver($dir.'/allowed');
            expect($resolver->resolve('red.png'))->toBe($pictures['red'])
                ->and($resolver->resolve($dir.'/outside/blue.png'))->toBeNull()
                ->and($resolver->resolve('../outside/blue.png'))->toBeNull()
                ->and($resolver->resolve($dir.'/allowed-too/blue.png'))->toBeNull()
                ->and((new LocalFileImageResolver())->resolve($dir.'/outside/blue.png'))->toBe($pictures['blue']);
            // A folder of pictures can hold other files too, and those stay there.
            expect($resolver->resolve('marker.png'))->toBeNull()
                ->and((new LocalFileImageResolver())->resolve($dir.'/allowed/marker.png'))->toBeNull();
        });
    });

    function localPictureLink(string $target, string $link): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            if (! symlink($target, $link)) throw new \RuntimeException('Could not create the test directory link.');
            return;
        }
        $quote = fn ($value) => "'".str_replace("'", "''", $value)."'";
        $command = 'New-Item -ItemType Junction -Path '.$quote($link).' -Target '.$quote($target).' -ErrorAction Stop | Out-Null';
        $process = proc_open(['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', $command],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        foreach ($pipes as $pipe) { stream_get_contents($pipe); fclose($pipe); }
        if (proc_close($process) !== 0 || ! is_dir($link)) throw new \RuntimeException('Could not create the test junction.');
    }

    it('resolves folder and image links before checking containment', function (): void {
        withLocalPictures(function ($dir, $pictures): void {
            $escape = $dir.'/allowed/jump';
            $alias = $dir.'/alias';
            localPictureLink($dir.'/outside', $escape);
            try {
                localPictureLink($dir.'/allowed', $alias);
                try {
                    $deck = localPictureDeck($escape.'/blue.png');
                    expect(localPictureMedia(Agent::toBytes($deck, ['allowLocalImages' => $dir.'/allowed'])))->toBe([])
                        ->and((new LocalFileImageResolver($dir.'/allowed'))->resolve($escape.'/blue.png'))->toBeNull();
                    expect(localPictureMedia(Agent::toBytes(localPictureDeck('red.png'), ['allowLocalImages' => $alias])))->toBe([$pictures['red']]);
                } finally { PHP_OS_FAMILY === 'Windows' ? rmdir($alias) : unlink($alias); }
            } finally { PHP_OS_FAMILY === 'Windows' ? rmdir($escape) : unlink($escape); }
            expect(file_get_contents($dir.'/outside/blue.png'))->toBe($pictures['blue']);
        });
    });

    it('sniffs authorized picture bytes instead of trusting the filename', function (string $payload, ?string $extension): void {
        withLocalPictures(function ($dir) use ($payload, $extension): void {
            $path = $dir.'/allowed/sample.png';
            file_put_contents($path, $payload);
            try {
                $parts = localPictureParts(Agent::toBytes(localPictureDeck($path), ['allowLocalImages' => $dir.'/allowed']));
                $media = array_filter($parts, fn ($name) => str_starts_with($name, 'ppt/media/'), ARRAY_FILTER_USE_KEY);
                expect(array_values($media))->toBe($extension === null ? [] : [$payload]);
                if ($extension !== null) expect(array_key_first($media))->toEndWith('.'.$extension);
            } finally { unlink($path); }
        });
    })->with([
        'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>', 'svg'],
        'svg with a plain doctype' => ['<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd"><svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"/>', 'svg'],
        'not an image' => ['harmless marker', null],
        'other XML' => ['<note>harmless marker</note>', null],
        'malformed SVG' => ['<svg', null],
        'DTD' => ['<!DOCTYPE svg [<!ENTITY x "harmless">]><svg xmlns="http://www.w3.org/2000/svg">&x;</svg>', null],
        'truncated PNG' => ["\x89PNG\r\n\x1a\n", null],
    ]);

    it('keeps inline chart fallbacks and never treats their local path as an image', function (): void {
        withLocalPictures(function ($dir, $pictures): void {
            $deck = localPictureDeck('unused');
            $deck['slides'][0]['elements'][0] = ['id' => 'chart', 'type' => 'chart', 'x' => 0.1, 'y' => 0.1, 'w' => 0.5, 'h' => 0.5,
                'mode' => 'native', 'option' => ['title' => ['text' => 'Example'], 'series' => [['type' => 'gauge', 'data' => [17]]]],
                'src' => $dir.'/allowed/marker.png'];
            expect(localPictureMedia(Agent::toBytes($deck, ['allowLocalImages' => true])))->toBe([]);
            $deck['slides'][0]['elements'][0]['src'] = 'data:image/png;base64,'.base64_encode($pictures['red']);
            expect(localPictureMedia(Agent::toBytes($deck)))->toBe([$pictures['red']]);
        });
    });

    it('requires an explicit network folder without contacting a real share', function (): void {
        $picture = base64_decode(localPictureFixture()['pictures']['red'], true);
        LocalPictureIo::$networkBytes = $picture;
        LocalPictureIo::$fakeNetwork = true;
        try {
            $names = ['//example.com/pictures/red.png', 'file://example.com/pictures/red.png'];
            // Elsewhere a backslash is an ordinary letter in a file name, so this names nothing.
            $backslashes = '\\\\example.com\\pictures\\red.png';
            if (PHP_OS_FAMILY === 'Windows') $names[] = $backslashes;
            else expect(localPictureMedia(Agent::toBytes(localPictureDeck($backslashes), ['allowLocalImages' => '//example.com/pictures'])))->toBe([]);
            foreach ($names as $src) {
                expect(localPictureMedia(Agent::toBytes(localPictureDeck($src), ['allowLocalImages' => true])))->toBe([]);
                expect(localPictureMedia(Agent::toBytes(localPictureDeck($src), ['allowLocalImages' => '//example.com/pictures'])))->toBe([$picture]);
            }
        } finally { LocalPictureIo::$fakeNetwork = false; }
    });

    it('rejects a non-local folder configuration before any rendering', function (): void {
        $data = 'data:image/png;base64,'.localPictureFixture()['pictures']['red'];
        expect(fn () => Agent::toBytes(localPictureDeck($data), ['allowLocalImages' => 'ftp://example.com/pictures']))->toThrow(\InvalidArgumentException::class);
    });

    it('refuses a resolved network target before probing the target file', function (): void {
        LocalPictureIo::$fakeNetwork = true;
        LocalPictureIo::$networkAlias = 'local-alias.png';
        LocalPictureIo::$enabled = true;
        LocalPictureIo::$watched = ['//example.com/pictures/red.png'];
        LocalPictureIo::$calls = 0;
        try {
            expect(localPictureMedia(Agent::toBytes(localPictureDeck('local-alias.png'), ['allowLocalImages' => true])))->toBe([]);
            expect(LocalPictureIo::$calls)->toBe(0);
        } finally {
            LocalPictureIo::$fakeNetwork = false;
            LocalPictureIo::$networkAlias = '';
            LocalPictureIo::$enabled = false;
        }
    });

    it('does not accept document metadata as local-picture permission', function (): void {
        withLocalPictures(function ($dir): void {
            $deck = localPictureDeck($dir.'/allowed/red.png');
            $deck['metadata']['allowLocalImages'] = true;
            $deck['metadata']['allow_local_images'] = true;
            expect(localPictureMedia(Agent::toBytes($deck)))->toBe([]);
        });
    });

    it('keeps filesystem separator and case rules when testing canonical containment', function (string $path, string $folder, bool $windows, bool $expected): void {
        $check = new \ReflectionMethod(\DarkSlide\Images\LocalImageSource::class, 'inside');
        expect($check->invoke(null, $path, $folder, $windows))->toBe($expected);
    })->with([
        'POSIX backslash sibling' => ['/tmp/pictures\\outside.png', '/tmp/pictures', false, false],
        'POSIX child' => ['/tmp/pictures/red.png', '/tmp/pictures', false, true],
        'Windows ASCII case' => ['v:\\pictures\\root\\red.png', 'V:\\pictures\\ROOT', true, true],
        'Windows distinct Unicode sibling' => ["V:/pictures/i\u{0307}/red.png", "V:/pictures/\u{0130}", true, false],
    ]);
}
