<?php

declare(strict_types=1);

namespace DarkSlide\Tests\Support;

use DarkSlide\Agent;
use RuntimeException;
use ZipArchive;

/**
 * One slide's raw XML in an otherwise ordinary package, so the reader can be
 * asked about files this writer would never produce. The cases live in
 * `tests/fixtures/read-back-cases.json`, which the Node and Python engines run too.
 */
final class ReadBackPackage
{
    /** @return array<string, array{array<string, mixed>}> */
    public static function cases(): array
    {
        $json = (string) file_get_contents(__DIR__ . '/../fixtures/read-back-cases.json');
        $out = [];
        foreach (json_decode($json, true, 512, JSON_THROW_ON_ERROR)['cases'] as $case) {
            $out[$case['name']] = [$case];
        }

        return $out;
    }

    /** @param array<string, mixed> $case */
    public static function bytes(array $case): string
    {
        $slide = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><p:sld'
            . ' xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
            . ' xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main"'
            . ' xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006"'
            . ' xmlns:p14="http://schemas.microsoft.com/office/powerpoint/2010/main"'
            . ' xmlns:ds="urn:particle-academy:dark-slide">'
            . '<p:cSld>' . ($case['background'] ?? '') . '<p:spTree><p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr><p:grpSpPr/>'
            . $case['tree'] . '</p:spTree></p:cSld>' . ($case['tail'] ?? '') . '</p:sld>';
        $rels = '';
        foreach ($case['rels'] ?? [] as $rel) {
            $rels .= '<Relationship Id="' . $rel['id'] . '" Type="' . $rel['type'] . '" Target="' . $rel['target'] . '"'
                . (isset($rel['mode']) ? ' TargetMode="' . $rel['mode'] . '"' : '') . '/>';
        }

        return self::withParts(self::base(), [
            'ppt/slides/slide1.xml' => $slide,
            'ppt/slides/_rels/slide1.xml.rels' => static fn (string $old): string => str_replace('</Relationships>', $rels . '</Relationships>', $old),
        ] + array_combine(
            array_map(static fn (string $name): string => 'ppt/media/' . $name, array_keys($case['media'] ?? [])),
            array_map(static fn (string $b64): string => (string) base64_decode($b64, true), array_values($case['media'] ?? [])),
        ) + ($case['parts'] ?? []));
    }

    /** @param array<string, string|callable(string): string> $parts */
    public static function withParts(string $bytes, array $parts): string
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'ds-readback-');
        file_put_contents($tmp, $bytes);
        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new RuntimeException('cannot open the package');
        }
        foreach ($parts as $name => $data) {
            $zip->addFromString($name, is_string($data) ? $data : $data((string) $zip->getFromName($name)));
        }
        $zip->close();
        $out = (string) file_get_contents($tmp);
        @unlink($tmp);

        return $out;
    }

    private static function base(): string
    {
        return Agent::toBytes([
            'id' => 'base', 'title' => 'Base', 'theme' => ['name' => 'default'],
            'slides' => [['id' => 's1', 'layout' => 'blank', 'elements' => []]],
        ]);
    }
}
