<?php

declare(strict_types=1);

namespace DarkSlide\Reader;

use DarkSlide\Archive\OfficeTemplate;
use DarkSlide\Archive\PartXml;
use DarkSlide\Archive\SourceArchive;
use DarkSlide\Helpers\DesignUnits;
use DarkSlide\Helpers\Emu;
use DarkSlide\Helpers\ImageFit;
use DarkSlide\Helpers\Link;
use DarkSlide\Limits;
use HashContext;
use SimpleXMLElement;

/**
 * @phpstan-type Slide array<string, mixed>
 */

/**
 * Best-effort PPTX → Deck reader. Extracts text, image, shape, and
 * (v0.3+) table elements with their geometry; preserves slide notes;
 * preserves gradient + solid backgrounds; reconstructs **bold** /
 * *italic* / `code` markdown spans from drawingML runs; emits embedded
 * image bytes as data URIs. Ignores parts of the PPTX surface we can't
 * represent in the Deck schema (complex masters, connectors, effects and
 * animations the deck has no word for, etc.).
 *
 * Agent-emitted decks from DarkSlide round-trip with high fidelity;
 * hand-authored PowerPoint files may drop styling we don't model.
 *
 * **read() is a pure function of its bytes.** The same package read twice —
 * in the same second or a year apart, here or on another machine — comes back
 * as an identical structure, down to every generated id. That is a contract
 * rather than a property of the current code: consumers store reads and diff
 * them, and one clock- or RNG-derived field turns a diff of unchanged content
 * into a whole-deck replace. Nothing here may put the clock, a random number,
 * the environment or a temp path into a value it returns.
 *
 * **The id is a function of the CONTENT, never of the package bytes.** That
 * distinction took three attempts to state correctly, so it is worth being
 * blunt about: a digest of the bytes identifies a SERIALISATION, and two
 * serialisations of one deck are not byte-equal. 0.10.1 hashed the whole
 * package, which followed the writer's clock. 0.10.2 excluded the clock-bearing
 * part, which removed ONE source of byte variance and left the rest — a deck
 * carrying a shape or a code block still re-serialises to different
 * `ppt/slides/slideN.xml` bytes, so the id still moved while the structure sat
 * perfectly still. `contentDigest()` hashes what this method RETURNS.
 *
 * The consequence to hold on to: **any two byte layouts that read to the same
 * structure get the same id.** It does NOT follow that a PowerPoint-authored
 * file and a DarkSlide-authored file of "the same deck" agree — that holds only
 * as far as `read()` normalises them to the same structure, which is not
 * promised here and is not what this guarantees.
 */
final class PptxReader
{
    private const NS_A = Drawing::NS_A;
    private const NS_P = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    private const NS_R = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    private const NS_MC = 'http://schemas.openxmlformats.org/markup-compatibility/2006';

    private const NS_C = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

    /** Holds an element's id in the file until its slide has been read; never returned. */
    private const SHAPE_ID = '#shape';

    /** The same for how many paragraphs it has, which is not how many lines. */
    private const PARAGRAPHS = '#paragraphs';

    /** The names the writer gives its layouts, with the type it gives each. */
    private const LAYOUTS = [
        'Title' => ['title', 'title'], 'Title Content' => ['title-content', 'obj'], 'Two Column' => ['two-column', 'twoObj'],
        'Section Divider' => ['section-divider', 'secHead'], 'Image Text' => ['image-text', 'picTx'],
        'Text Image' => ['text-image', 'picTx'], 'Quote' => ['quote', 'obj'],
    ];

    /**
     * What this read keeps to: {@see Limits}.
     *
     * @var array<string, int>
     */
    private array $limits = Limits::ARCHIVE + Limits::CONTENT;

    /** Characters of code this read may still highlight again to check that it is code. */
    private int $codeBudget = 0;

    /** Chart points this read may still make up for a count the file claims but does not fill. */
    private int $blankPoints = 0;

    /**
     * The groups around the element being read, outermost first.
     *
     * @var list<array{x: int, y: int, cx: int, cy: int, chX: int, chY: int, chCx: int, chCy: int, rot: int, flipH: bool, flipV: bool}>
     */
    private array $groups = [];

    /** Current slide's relationships, keyed by rId -> ['type', 'target' in the package, 'raw' target as written, 'external']. */
    private array $currentSlideRels = [];

    /**
     * What the current slide's colour names mean: its theme's colours, and its
     * colour map. A chart on it uses them too.
     *
     * @var array{ThemeColors, array<string, string>}
     */
    private array $currentColors;

    /**
     * The same by layout part, so each master and theme is read once.
     *
     * @var array<string, array{ThemeColors, array<string, string>}>
     */
    private array $layoutColors = [];

    /**
     * What else is read once however many slides or layouts name the part: the
     * relationships of layouts and masters, the themes' colours, the masters'
     * colour maps, and the names of the layouts.
     *
     * @var array{rels: array<string, array<string, array{type: string, target: string, raw: string, external: bool}>>, themes: array<string, ThemeColors>, maps: array<string, array<string, string>>, names: array<string, string>}
     */
    private array $shared = self::NOTHING_SHARED;

    private const NOTHING_SHARED = ['rels' => [], 'themes' => [], 'maps' => [], 'names' => []];

    /**
     * The mono typeface this deck was written with, read back from the theme's
     * `<a:extLst>`. Empty when the package does not record one — anything not
     * written by a current DarkSlide — in which case the name sniff below is
     * the only signal available.
     */
    private string $monoTypeface = '';

    /** Validated parts held during one read so parsePic can resolve media. */
    private ?SourceArchive $currentZip = null;

    /** @var array<string, string> Notes text is independent of the slide that names it. */
    private array $notesParts = [];

    /** @var array<string, SimpleXMLElement|false> Pristine trees; colours are resolved only on clones. */
    private array $chartParts = [];

    /** @var array<string, ?string> One data URI per stored media part, shared by its uses. */
    private array $mediaParts = [];


    /**
     * The 1-based number of the slide being parsed, and how many fallback ids
     * have been minted for it. Together they replace a `random_int()` fallback
     * for elements whose `<p:cNvPr>` carries no `name`. Numbering PER SLIDE is
     * deliberate: inserting one shape into slide 1 then shifts only slide 1's
     * ids instead of renumbering every element after it, which would turn a
     * one-element edit into a whole-deck diff — the same failure the clock id
     * caused, reached by an edit rather than by time.
     */
    private int $slideNumber = 0;

    private int $slideFallbackIds = 0;

    /**
     * The slide size from `<p:sldSz>`, so geometry comes back as fractions of
     * THIS slide. Every conversion used to assume 16:9 at 10in, which read a
     * 4:3 deck's positions back wrong.
     */
    private int $slideWidthEmu = Emu::DEFAULT_SLIDE_WIDTH;

    private int $slideHeightEmu = Emu::DEFAULT_SLIDE_HEIGHT;

    /**
     * @param  array{limits?: array<string, int>}  $options  see {@see Limits}
     * @return array<string, mixed>
     */
    public function read(string $path, array $options = []): array
    {
        $this->limits = Limits::from($options);

        return $this->fromArchive(SourceArchive::fromPath($path, Limits::archive($this->limits)));
    }

    /**
     * @param  array{limits?: array<string, int>}  $options  see {@see Limits}
     * @return array<string, mixed>
     */
    public function fromBytes(string $bytes, array $options = []): array
    {
        $this->limits = Limits::from($options);

        return $this->fromArchive(SourceArchive::open($bytes, Limits::archive($this->limits)));
    }

    private function fromArchive(SourceArchive $zip): array
    {
        // Everything this read returns is derived from these bytes, here or
        // below. The counters start over on every call because one reader
        // instance may be handed a second file.
        $this->slideNumber = 0;
        $this->slideFallbackIds = 0;
        $this->layoutColors = [];
        $this->shared = self::NOTHING_SHARED;
        $this->notesParts = [];
        $this->chartParts = [];
        $this->mediaParts = [];
        $this->codeBudget = $this->limits['maxCodeCharacters'];
        $this->blankPoints = $this->limits['maxBlankChartPoints'];

        try {
            $this->currentZip = $zip;
            // Classified first: a .potm or a cross-family declaration is refused
            // before any part is parsed.
            $kind = OfficeTemplate::kind($zip);
            $deck = $this->extract($zip);
            // Stamped HERE rather than inside extract() because extract() has
            // early returns for a malformed package, and an id that some return
            // paths skip is worse than one that is wrong.
            $deck['id'] = 'imported-' . $this->contentDigest($deck);
            // After the digest, deliberately: a .potx and its .pptx twin hold
            // the same content and so read to the same id. sourceKind says what
            // the PACKAGE was declared as, which is not content.
            if ($kind === OfficeTemplate::TEMPLATE) {
                $deck['sourceKind'] = OfficeTemplate::TEMPLATE;
            }
        } finally {
            $this->currentZip = null;
            $this->notesParts = [];
            $this->chartParts = [];
            $this->mediaParts = [];
        }

        return $deck;
    }

    private function part(SourceArchive $zip, string $name, bool $again = false): string|false
    {
        return $zip->read($name, $again) ?? false;
    }

    /** A part read with patterns rather than parsed, which the gate still has to pass. */
    private function readablePart(SourceArchive $zip, string $name): string|false
    {
        $xml = $this->part($zip, $name);

        return $xml === false || PartXml::declaresDoctype($xml) ? false : $xml;
    }

    /** @return array<string, mixed> */
    private function extract(SourceArchive $zip): array
    {
        $deck = [
            // Filled in by fromBytes() once the deck is complete — the digest is
            // over the content, so it cannot exist before the content does.
            // Declared first so the returned key order is unchanged.
            'id' => '',
            'title' => $this->readCoreText($zip, 'title') ?? 'Imported',
            'theme' => ['name' => 'imported'],
            'slides' => [],
        ];

        $this->monoTypeface = $this->readMonoTypeface($zip);
        $deck['theme'] += $this->readTheme($zip);
        $this->readSlideSize($zip);
        // 16:9 is the default and says nothing, whatever its size: the writer's
        // slide is 10in wide. Any other shape is part of the deck and comes back
        // as its aspect ratio.
        if ($this->writtenHeight() !== Emu::DEFAULT_SLIDE_HEIGHT) {
            // Always a float: `int / int` in PHP is an int when it divides
            // exactly, so a 2:1 slide read back as `2` and a 4:3 one as a float.
            $deck['theme']['aspectRatio'] = (float) $this->slideWidthEmu / $this->slideHeightEmu;
        }

        $presentationRels = $this->part($zip, 'ppt/_rels/presentation.xml.rels');
        if ($presentationRels === false) {
            return $deck;
        }

        foreach ($this->slideParts($zip, $presentationRels) as $i => $slidePart) {
            $slideXml = $this->part($zip, $slidePart);
            if ($slideXml === false) {
                continue;
            }
            $slideRels = $this->part($zip, dirname($slidePart) . '/_rels/' . basename($slidePart) . '.rels') ?: '';
            $notes = $this->readNotesFor($zip, $slideRels, dirname($slidePart));
            $this->currentSlideRels = $this->parseRels($slideRels, dirname($slidePart));
            $this->slideNumber = $i + 1;
            $this->slideFallbackIds = 0;

            $this->currentColors = $this->colorsOfLayout($zip);

            $slide = $this->parseSlide($slideXml, 'imported-slide-' . ($i + 1), $notes);
            $slide['layout'] = $this->layoutName($zip);
            $deck['slides'][] = $slide;
        }

        // Each only when the file has it. "Dark Slide" is what the writer says
        // when a deck names no author.
        $metadata = [];
        $author = $this->readCoreText($zip, 'creator');
        if ($author !== null && $author !== '' && $author !== 'Dark Slide') {
            $metadata['author'] = $author;
        }
        $embeddedFonts = $this->readEmbeddedFonts($zip);
        if ($embeddedFonts !== []) {
            $metadata['embeddedFonts'] = $embeddedFonts;
        }
        if ($metadata !== []) {
            $deck['metadata'] = $metadata;
        }

        return $deck;
    }

    /**
     * Parse a part's `_rels/name.xml.rels` into a flat map keyed by rId. Targets
     * are resolved from the part's folder, so in `ppt/slides`
     * "../media/image1.png" is "ppt/media/image1.png".
     *
     * @return array<string, array{type: string, target: string, raw: string, external: bool}>
     */
    private function parseRels(string $relsXml, string $folder): array
    {
        if ($relsXml === '') {
            return [];
        }
        $sx = PartXml::simple($relsXml);
        if ($sx === false) {
            return [];
        }
        $ns = $sx->getNamespaces(true);
        $default = $ns[''] ?? null;
        if ($default === null) {
            return [];
        }
        $sx->registerXPathNamespace('r', $default);

        $rels = [];
        foreach ($sx->xpath('//r:Relationship') ?: [] as $r) {
            $id = (string) $r['Id'];
            $type = (string) $r['Type'];
            $target = (string) $r['Target'];
            $resolved = $this->resolveRelTarget($folder, $target);
            $rels[$id] = ['type' => $type, 'target' => $resolved, 'raw' => $target, 'external' => (string) $r['TargetMode'] === 'External'];
        }

        return $rels;
    }

    private function resolveRelTarget(string $baseDir, string $target): string
    {
        if (str_starts_with($target, '/')) {
            return ltrim($target, '/');
        }
        $stack = explode('/', $baseDir);
        foreach (explode('/', $target) as $segment) {
            if ($segment === '..') {
                array_pop($stack);
            } elseif ($segment !== '.' && $segment !== '') {
                $stack[] = $segment;
            }
        }

        return implode('/', $stack);
    }

    /**
     * The parts of the slides, in the order the deck shows them. One it does not
     * list is not shown, and one listed twice is one slide. A file that lists none
     * has them in the order its relationships name them.
     *
     * @return list<string>
     */
    private function slideParts(SourceArchive $zip, string $relsXml): array
    {
        $rels = array_filter($this->parseRels($relsXml, 'ppt'), static fn (array $rel): bool => str_ends_with($rel['type'], '/slide'));
        $presentation = PartXml::simple($this->part($zip, 'ppt/presentation.xml') ?: '');
        $listed = [];
        if ($presentation !== false) {
            $presentation->registerXPathNamespace('p', self::NS_P);
            foreach ($presentation->xpath('/p:presentation/p:sldIdLst/p:sldId') ?: [] as $slide) {
                $listed[] = $rels[(string) $slide->attributes(self::NS_R)['id']]['target'] ?? null;
            }
        }

        return array_values(array_unique($listed === [] ? array_column($rels, 'target') : array_filter($listed)));
    }

    /**
     * The mono typeface recorded in `theme1.xml`'s `<a:extLst>`, or `''`.
     *
     * Deliberately a regex rather than a parse: this runs before the deck is
     * built, the element is one attribute deep, and a theme part that does not
     * carry the extension is the common case rather than an error.
     */
    private function readMonoTypeface(SourceArchive $zip): string
    {
        $xml = $this->readablePart($zip, 'ppt/theme/theme1.xml');
        if ($xml === false) {
            return '';
        }

        return html_entity_decode(RawPart::attribute($xml, 'ds:monoFont', 'typeface') ?? '', ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * The theme's colours and fonts, in the deck's own keys: background = lt1,
     * text = dk1, accent = accent1, muted = dk2, surface = lt2, heading = the
     * major font, body = the minor font (the mapping the writer uses).
     *
     * A colour the part does not state as an sRGB value (or a system colour
     * with a last-known value) is left out rather than guessed. The writer
     * always states every one, so its own decks come back complete.
     *
     * @return array{colors?: array<string, string>, fonts?: array<string, string>}
     */
    private function readTheme(SourceArchive $zip): array
    {
        $xml = $this->part($zip, 'ppt/theme/theme1.xml');
        $sx = $xml === false ? false : PartXml::simple($xml);
        if ($sx === false) {
            return [];
        }
        $sx->registerXPathNamespace('a', self::NS_A);

        $colors = [];
        foreach (['background' => 'lt1', 'text' => 'dk1', 'accent' => 'accent1', 'muted' => 'dk2', 'surface' => 'lt2'] as $key => $slot) {
            $node = $sx->xpath('//a:clrScheme/a:'.$slot)[0] ?? null;
            $hex = $node === null ? null : $this->schemeHex($node);
            if ($hex !== null) {
                $colors[$key] = '#'.$hex;
            }
        }

        $fonts = [];
        foreach (['heading' => 'majorFont', 'body' => 'minorFont'] as $key => $slot) {
            $latin = $sx->xpath('//a:fontScheme/a:'.$slot.'/a:latin')[0] ?? null;
            $face = $latin === null ? '' : (string) $latin['typeface'];
            if ($face !== '') {
                $fonts[$key] = $face;
            }
        }
        // Only a NAMED mono face. The writer records Consolas when a deck names
        // none, and absent and Consolas write the same bytes, so reporting it
        // would make a foreign deck gain a key on its first trip through ours
        // and change its id: read must be a fixed point of write-then-read.
        if ($this->monoTypeface !== '' && $this->monoTypeface !== 'Consolas') {
            $fonts['mono'] = $this->monoTypeface;
        }

        $out = [];
        if ($colors !== []) {
            $out['colors'] = $colors;
        }
        if ($fonts !== []) {
            $out['fonts'] = $fonts;
        }

        return $out;
    }

    /** A colour slot's sRGB value (or a system colour's last-known one), upper-case, or null. */
    private function schemeHex(SimpleXMLElement $slot): ?string
    {
        $slot->registerXPathNamespace('a', self::NS_A);
        $srgb = $slot->xpath('a:srgbClr')[0] ?? null;
        $sys = $slot->xpath('a:sysClr')[0] ?? null;
        $val = strtoupper($srgb !== null ? (string) $srgb['val'] : ($sys !== null ? (string) $sys['lastClr'] : ''));

        return preg_match('/^[0-9A-F]{6}$/', $val) === 1 ? $val : null;
    }

    /**
     * The layout a slide was written with: one of ours, by the name and the type
     * the writer gave it. Any other is `blank`, because a layout of another
     * program places things, and ours do not.
     */
    private function layoutName(SourceArchive $zip): string
    {
        $layout = self::related($this->currentSlideRels, '/slideLayout');

        return $this->shared['names'][$layout ?? ''] ??= self::nameOfLayout($this->tree($zip, $layout));
    }

    private static function nameOfLayout(?SimpleXMLElement $sx): string
    {
        if ($sx === null) {
            return 'blank';
        }
        $sx->registerXPathNamespace('p', self::NS_P);
        [$name, $type] = self::LAYOUTS[(string) ($sx->xpath('p:cSld')[0]['name'] ?? '')] ?? ['blank', ''];

        return $type === (string) $sx['type'] ? $name : 'blank';
    }

    /**
     * What colour names mean on a slide with the current one's layout: the
     * colours of its master's theme, and the master's colour map unless the
     * layout has its own.
     *
     * @return array{ThemeColors, array<string, string>}
     */
    private function colorsOfLayout(SourceArchive $zip): array
    {
        $layout = self::related($this->currentSlideRels, '/slideLayout');

        return $this->layoutColors[$layout ?? ''] ??= (function () use ($zip, $layout): array {
            $master = self::related($this->relsOf($zip, $layout), '/slideMaster');
            $theme = self::related($this->relsOf($zip, $master), '/theme');
            $own = self::mapOverride($this->tree($zip, $layout));

            return [
                $this->shared['themes'][$theme ?? ''] ??= ThemeColors::of($this->tree($zip, $theme)),
                $own !== null ? ThemeColors::map($own) : $this->shared['maps'][$master ?? ''] ??= self::mapOfMaster($this->tree($zip, $master)),
            ];
        })();
    }

    /** @return array<string, string> */
    private static function mapOfMaster(?SimpleXMLElement $master): array
    {
        $master?->registerXPathNamespace('p', self::NS_P);

        return ThemeColors::map($master?->xpath('p:clrMap')[0] ?? null);
    }

    /** The colour map a slide or a layout has in place of its master's, or null. */
    private static function mapOverride(?SimpleXMLElement $part): ?SimpleXMLElement
    {
        $part?->registerXPathNamespace('p', self::NS_P);

        return Drawing::child($part?->xpath('p:clrMapOvr')[0] ?? null, 'overrideClrMapping');
    }

    /** The first part of this type among $rels, or null. */
    private static function related(array $rels, string $type): ?string
    {
        foreach ($rels as $rel) {
            if (str_ends_with($rel['type'], $type)) {
                return $rel['target'];
            }
        }

        return null;
    }

    /** @return array<string, array{type: string, target: string, raw: string, external: bool}> */
    private function relsOf(SourceArchive $zip, ?string $part): array
    {
        return $part === null ? [] : $this->shared['rels'][$part] ??= $this->parseRels($this->part($zip, dirname($part) . '/_rels/' . basename($part) . '.rels') ?: '', dirname($part));
    }

    private function tree(SourceArchive $zip, ?string $part): ?SimpleXMLElement
    {
        $xml = $part === null ? false : $this->part($zip, $part);
        // Compared, not `?:`: a root whose children are all in a namespace is falsy.
        $sx = $xml === false ? false : PartXml::simple($xml);

        return $sx === false ? null : $sx;
    }

    /**
     * Where a whole element links to, or null. Only a target outside the file,
     * and only what {@see Link} allows: the file is untrusted, and a deck's
     * `href` ends up in a page. A jump inside the deck has no field to go in.
     *
     * (A refused link would go on a future list of what a read left out.)
     */
    private function link(SimpleXMLElement $node): ?string
    {
        $node->registerXPathNamespace('p', self::NS_P);
        $click = Drawing::child($node->xpath('.//p:cNvPr')[0] ?? null, 'hlinkClick');
        $rel = $click === null ? null : ($this->currentSlideRels[(string) ($click->attributes(self::NS_R)['id'] ?? '')] ?? null);
        if ($rel === null || ! $rel['external'] || ! str_ends_with($rel['type'], '/hyperlink')) {
            return null;
        }
        return Link::allowed($rel['raw'], $this->limits['maxLinkLength']) ? $rel['raw'] : null;
    }

    /**
     * A shape's fill and outline, in the deck's keys. `noFill` is stated as
     * `transparent`, because an absent `fill` writes the default tint and an
     * absent `stroke` the theme accent: leaving them out would ADD paint.
     *
     * @return array<string, mixed>
     */
    private function shapePaint(?SimpleXMLElement $spPr): array
    {
        $out = [];
        if (Drawing::child($spPr, 'noFill') !== null) {
            $out['fill'] = 'transparent';
        } elseif (($color = Drawing::fill($spPr)) !== null) {
            $out['fill'] = $color;
        }

        $ln = Drawing::child($spPr, 'ln');
        if ($ln !== null) {
            if (Drawing::child($ln, 'noFill') !== null) {
                $out['stroke'] = 'transparent';
            } elseif (($color = Drawing::color(Drawing::child($ln, 'solidFill'))) !== null) {
                $out['stroke'] = $color;
                $w = Drawing::number($ln, 'w');
                if ($w !== null) {
                    $out['strokeWidth'] = Pixels::fromEmu($w);
                }
                if (! in_array(Drawing::attr(Drawing::child($ln, 'prstDash'), 'val'), ['', 'solid'], true)) {
                    $out['dashed'] = true;
                }
            }
        }

        return $out;
    }

    private function readSlideSize(SourceArchive $zip): void
    {
        $this->slideWidthEmu = Emu::DEFAULT_SLIDE_WIDTH;
        $this->slideHeightEmu = Emu::DEFAULT_SLIDE_HEIGHT;

        $xml = $this->readablePart($zip, 'ppt/presentation.xml');
        $tag = $xml === false ? null : RawPart::tag($xml, 'p:sldSz');
        if ($tag === null) {
            return;
        }
        if (preg_match('/\bcx="(\d+)"/', $tag, $cx) && (int) $cx[1] > 0) {
            $this->slideWidthEmu = (int) $cx[1];
        }
        if (preg_match('/\bcy="(\d+)"/', $tag, $cy) && (int) $cy[1] > 0) {
            $this->slideHeightEmu = (int) $cy[1];
        }
    }

    private function fracX(int $emu): float
    {
        return Emu::toFracX($emu, $this->slideWidthEmu);
    }

    private function fracY(int $emu): float
    {
        return Emu::toFracY($emu, $this->slideHeightEmu);
    }

    /**
     * The typefaces the file embeds and which of the four variants each carries.
     *
     * Names and variants only, never the font bytes: a reader's output is a deck,
     * and a deck is agent-facing JSON that has no business holding licensed
     * binaries.
     *
     * @return list<array{typeface: string, variants: list<string>}>
     */
    private function readEmbeddedFonts(SourceArchive $zip): array
    {
        $xml = $this->readablePart($zip, 'ppt/presentation.xml');
        $list = $xml === false ? '' : RawPart::between($xml, '<p:embeddedFontLst>', '</p:embeddedFontLst>')[0] ?? '';

        $fonts = [];
        foreach (RawPart::between($list, '<p:embeddedFont>', '</p:embeddedFont>') as $entry) {
            $face = RawPart::attribute($entry, 'p:font', 'typeface');
            if ($face === null) {
                continue;
            }
            preg_match_all('/<p:(regular|bold|italic|boldItalic)\b/', $entry, $variants);
            $fonts[] = [
                'typeface' => html_entity_decode($face, ENT_QUOTES | ENT_XML1, 'UTF-8'),
                'variants' => $variants[1],
            ];
        }

        return $fonts;
    }

    /** A Dublin Core property of the package, or null when it is not stated. */
    private function readCoreText(SourceArchive $zip, string $name): ?string
    {
        $xml = $this->part($zip, 'docProps/core.xml');
        if ($xml === false) {
            return null;
        }
        $sx = PartXml::simple($xml);
        if ($sx === false) {
            return null;
        }
        $sx->registerXPathNamespace('dc', 'http://purl.org/dc/elements/1.1/');
        $hits = $sx->xpath('//dc:' . $name);
        if (!empty($hits)) {
            return (string) $hits[0];
        }

        return null;
    }

    private function readNotesFor(SourceArchive $zip, string $slideRelsXml, string $folder): ?string
    {
        if ($slideRelsXml === '') {
            return null;
        }
        $sx = PartXml::simple($slideRelsXml);
        if ($sx === false) {
            return null;
        }
        $ns = $sx->getNamespaces(true);
        $default = $ns[''] ?? null;
        if ($default === null) {
            return null;
        }
        $sx->registerXPathNamespace('r', $default);
        foreach ($sx->xpath('//r:Relationship') ?: [] as $r) {
            if (str_ends_with((string) $r['Type'], '/notesSlide')) {
                $target = $this->resolveRelTarget($folder, (string) $r['Target']);
                // Keep the per-reference archive charge, including on a cache hit.
                $notesXml = $this->part($zip, $target, true);
                if ($notesXml === false) {
                    return null;
                }

                return $this->notesParts[$target] ??= $this->parseNotesText($notesXml);
            }
        }

        return null;
    }

    /**
     * The words of a notes page, a line for each of its paragraphs and breaks.
     * Its number, header, footer and date belong to the page, not to the notes.
     */
    private function parseNotesText(string $xml): string
    {
        $sx = PartXml::simple($xml);
        if ($sx === false) {
            return '';
        }
        $sx->registerXPathNamespace('p', self::NS_P);
        $boxes = [];
        foreach ($sx->xpath("//p:txBody[not(../p:nvSpPr/p:nvPr/p:ph[@type='sldNum' or @type='hdr' or @type='ftr' or @type='dt'])]") ?: [] as $body) {
            $words = Drawing::text($body);
            if ($words !== '') {
                $boxes[] = $words;
            }
        }

        return implode("\n", $boxes);
    }

    /**
     * @return array<string, mixed>
     */
    private function parseSlide(string $xml, string $id, ?string $notes): array
    {
        $slide = [
            'id' => $id,
            'layout' => 'blank',
            'elements' => [],
        ];
        if ($notes !== null && $notes !== '') {
            $slide['notes'] = $notes;
        }

        $sx = PartXml::simple($xml);
        if ($sx === false) {
            return $slide;
        }
        // Colours and lengths are made plain first, in the parsed slide itself, so
        // nothing below has to know what a theme or a slide's width is.
        $own = self::mapOverride($sx);
        if ($own !== null) {
            $this->currentColors[1] = ThemeColors::map($own);
        }
        $this->currentColors[0]->resolve($sx, $this->currentColors[1]);
        SlideScale::apply($sx, $this->slideWidthEmu);
        $sx->registerXPathNamespace('p', self::NS_P);
        $sx->registerXPathNamespace('a', self::NS_A);

        $bg = $this->parseBackground($sx);
        if ($bg !== null) {
            $slide['background'] = $bg;
        }

        $this->groups = [];
        $tree = $sx->xpath('p:cSld/p:spTree')[0] ?? null;
        if ($tree !== null) {
            $slide['elements'] = $this->withAnimations($this->readTree($tree), $sx);
        }
        $transition = SlideMotion::transition($sx);
        if ($transition !== null) {
            $slide['transition'] = $transition;
        }

        return $slide;
    }

    /**
     * The elements of a shape tree, in the order the file lists them, which is
     * the order they are painted in: the first is at the back. All the kinds are
     * walked together; reading one kind after another put every picture on top
     * of every shape.
     *
     * A group's members are read in its place. Where the file offers
     * alternatives, the first one that gives an element is used and the rest
     * are not, because they are the same thing drawn again.
     *
     * Passed over: connectors, ink, and groups nested deeper than `maxGroupDepth`.
     *
     * @return list<array<string, mixed>>
     */
    private function readTree(SimpleXMLElement $tree): array
    {
        $tree->registerXPathNamespace('p', self::NS_P);
        $tree->registerXPathNamespace('mc', self::NS_MC);
        $elements = [];
        foreach ($tree->xpath('p:sp|p:pic|p:graphicFrame|p:grpSp|mc:AlternateContent') ?: [] as $node) {
            switch ($node->getName()) {
                case 'grpSp':
                    if (count($this->groups) < $this->limits['maxGroupDepth']) {
                        $this->groups[] = $this->groupSpace($node);
                        array_push($elements, ...$this->readTree($node));
                        array_pop($this->groups);
                    }
                    break;
                case 'AlternateContent':
                    $node->registerXPathNamespace('mc', self::NS_MC);
                    foreach ($node->xpath('mc:Choice|mc:Fallback') ?: [] as $branch) {
                        $read = $this->readTree($branch);
                        if ($read !== []) {
                            array_push($elements, ...$read);
                            break;
                        }
                    }
                    break;
                default:
                    $element = match ($node->getName()) {
                        'sp' => $this->parseShape($node),
                        'pic' => $this->parsePic($node),
                        default => $this->parseGraphicFrame($node),
                    };
                    if ($element !== null) {
                        $node->registerXPathNamespace('p', self::NS_P);
                        $href = $this->link($node);
                        if ($href !== null) {
                            $element['href'] = $href;
                        }
                        $element[self::SHAPE_ID] = (string) ($node->xpath('.//p:cNvPr')[0]['id'] ?? '');
                        $node->registerXPathNamespace('a', self::NS_A);
                        $element[self::PARAGRAPHS] = count($node->xpath('p:txBody/a:p') ?: []);
                        $elements[] = $element;
                    }
            }
        }

        return $elements;
    }

    /**
     * The elements with their entrance animations, and without the shape ids
     * the timing tree names them by.
     *
     * @param  list<array<string, mixed>>  $elements
     * @return list<array<string, mixed>>
     */
    private function withAnimations(array $elements, SimpleXMLElement $slide): array
    {
        $shapes = [];
        foreach ($elements as $i => $element) {
            $shapes[] = [
                'spid' => $element[self::SHAPE_ID],
                'paragraphs' => $element['type'] === 'text' ? $element[self::PARAGRAPHS] : null,
            ];
            unset($elements[$i][self::SHAPE_ID], $elements[$i][self::PARAGRAPHS]);
        }
        foreach (SlideMotion::animations($slide, $shapes, $this->limits['maxAnimationDepth']) as $i => $animation) {
            $elements[$i]['animation'] = $animation;
        }

        return $elements;
    }

    /**
     * A group's box and the space its members are written in. A group that
     * states neither changes nothing.
     *
     * @return array{x: int, y: int, cx: int, cy: int, chX: int, chY: int, chCx: int, chCy: int, rot: int, flipH: bool, flipV: bool}
     */
    private function groupSpace(SimpleXMLElement $group): array
    {
        $group->registerXPathNamespace('p', self::NS_P);
        $group->registerXPathNamespace('a', self::NS_A);
        $xfrm = $group->xpath('p:grpSpPr/a:xfrm')[0] ?? null;
        $xfrm?->registerXPathNamespace('a', self::NS_A);
        $int = static fn (string $child, string $name): int => (int) (($xfrm?->xpath('a:' . $child)[0] ?? null)[$name] ?? 0);
        $on = static fn (string $name): bool => in_array((string) ($xfrm[$name] ?? ''), ['1', 'true'], true);

        return [
            'x' => $int('off', 'x'), 'y' => $int('off', 'y'), 'cx' => $int('ext', 'cx'), 'cy' => $int('ext', 'cy'),
            'chX' => $int('chOff', 'x'), 'chY' => $int('chOff', 'y'), 'chCx' => $int('chExt', 'cx'), 'chCy' => $int('chExt', 'cy'),
            'rot' => self::angle($xfrm), 'flipH' => $on('flipH'), 'flipV' => $on('flipV'),
        ];
    }

    /** An `<a:xfrm>`'s rotation in 60000ths of a degree; 0 when absent or not an angle. */
    private static function angle(?SimpleXMLElement $xfrm, string $name = 'rot'): int
    {
        $rot = (string) ($xfrm[$name] ?? '');

        return preg_match('/^-?[0-9]{1,9}$/D', $rot) === 1 ? (int) $rot : 0;
    }

    /**
     * An element's box on the slide, with every group around it applied, or null
     * when the element does not state one (it inherits it from a layout).
     *
     * @return array{x: int, y: int, cx: int, cy: int, rot: int}|null
     */
    private function boxOf(?SimpleXMLElement $xfrm): ?array
    {
        $xfrm?->registerXPathNamespace('a', self::NS_A);
        $offset = $xfrm?->xpath('a:off')[0] ?? null;
        $extent = $xfrm?->xpath('a:ext')[0] ?? null;
        if ($offset === null || $extent === null) {
            return null;
        }

        return GroupPlacement::place([
            'x' => (int) $offset['x'], 'y' => (int) $offset['y'],
            'cx' => (int) $extent['cx'], 'cy' => (int) $extent['cy'],
            'rot' => self::angle($xfrm),
        ], $this->groups);
    }

    /**
     * @param  array{x: int, y: int, cx: int, cy: int, rot: int}  $box
     * @return array{x: float, y: float, w: float, h: float, rotation?: int|float}
     */
    private function geometry(array $box): array
    {
        return [
            'x' => $this->fracX($box['x']),
            'y' => $this->fracY($box['y']),
            'w' => $this->fracX($box['cx']),
            'h' => $this->fracY($box['cy']),
            ...($box['rot'] !== 0 ? ['rotation' => Pixels::simplest($box['rot'], 60000.0, 5, static fn (float $deg): int => (int) round($deg * 60000), $box['rot'])] : []),
        ];
    }

    /**
     * Extract the slide's background. Recognizes:
     *  - solid fill   → ['color' => '#hex']
     *  - gradient     → ['gradient' => 'linear-gradient(...)']
     *  - blipFill     → ['image' => 'data:...']
     * Returns null when no background is present.
     *
     * @return array<string, mixed>|null
     */
    private function parseBackground(SimpleXMLElement $sx): ?array
    {
        $sx->registerXPathNamespace('p', self::NS_P);
        $sx->registerXPathNamespace('a', self::NS_A);

        $bgPrList = $sx->xpath('//p:bg/p:bgPr');
        if (empty($bgPrList)) {
            return null;
        }
        $bgPr = $bgPrList[0];
        $bgPr->registerXPathNamespace('a', self::NS_A);

        // Solid fill
        $color = Drawing::color(Drawing::child($bgPr, 'solidFill'));
        if ($color !== null) {
            return ['color' => $color];
        }

        // Gradient fill
        $grad = $bgPr->xpath('.//a:gradFill');
        if (!empty($grad)) {
            $css = $this->gradFillToCss($grad[0]);
            if ($css !== null) {
                return ['gradient' => $css];
            }
        }

        // Image (blipFill)
        $blip = $bgPr->xpath('.//a:blipFill/a:blip');
        if (!empty($blip)) {
            $blip[0]->registerXPathNamespace('r', self::NS_R);
            $rid = (string) $blip[0]->attributes(self::NS_R)['embed'];
            if ($rid !== '' && isset($this->currentSlideRels[$rid])) {
                $dataUri = $this->readMediaAsDataUri($this->currentSlideRels[$rid]['target']);
                if ($dataUri !== null) {
                    return ['image' => $dataUri];
                }
            }
        }

        return null;
    }

    /**
     * Convert an `<a:gradFill>` block back to a CSS `linear-gradient(...)`
     * string. Inverts the writer's angle math (PPTX clockwise-from-east
     * 60000ths → CSS clockwise-from-north degrees).
     */
    private function gradFillToCss(SimpleXMLElement $grad): ?string
    {
        $grad->registerXPathNamespace('a', self::NS_A);
        $stops = $grad->xpath('.//a:gs');
        if (empty($stops)) {
            return null;
        }

        $stopStrings = [];
        foreach ($stops as $stop) {
            $color = $stop->xpath('.//a:srgbClr');
            if (empty($color)) {
                continue;
            }
            $hex = (string) $color[0]['val'];
            if ($hex === '') {
                continue;
            }
            $stopStrings[] = '#' . strtolower($hex) . ' ' . self::thousandths((int) $stop['pos']) . '%';
        }
        if (empty($stopStrings)) {
            return null;
        }

        $lin = $grad->xpath('.//a:lin');
        $angle = '180'; // CSS default — top to bottom
        if (!empty($lin)) {
            // 60000ths from east; a quarter turn makes it from north.
            $ang = ((self::angle($lin[0], 'ang') + 5400000) % 21600000 + 21600000) % 21600000;
            $angle = self::thousandths(intdiv($ang + 30, 60));
        }

        return 'linear-gradient(' . $angle . 'deg, ' . implode(', ', $stopStrings) . ')';
    }

    /** 12500 as "12.5": printed from the integer, so the three engines print the same digits. */
    private static function thousandths(int $value): string
    {
        $value = max(0, $value);
        $fraction = rtrim(str_pad((string) ($value % 1000), 3, '0', STR_PAD_LEFT), '0');

        return intdiv($value, 1000) . ($fraction === '' ? '' : '.' . $fraction);
    }

    /**
     * Resolve an `r:embed` rel → media archive entry → data URI string.
     */
    private function readMediaAsDataUri(string $archivePath): ?string
    {
        if (array_key_exists($archivePath, $this->mediaParts)) {
            return $this->mediaParts[$archivePath];
        }
        if ($this->currentZip === null) {
            return null;
        }
        $bytes = $this->currentZip->raw($archivePath);
        if ($bytes === null) {
            return $this->mediaParts[$archivePath] = null;
        }
        $mime = $this->guessMimeFromArchivePath($archivePath);

        return $this->mediaParts[$archivePath] = 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    private function guessMimeFromArchivePath(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return match ($ext) {
            'png' => 'image/png',
            'jpg', 'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'webp' => 'image/webp',
            default => 'application/octet-stream',
        };
    }

    /**
     * The deck id: CRC-32 over a canonical encoding of the DECK, as eight
     * lowercase hex digits. Not of the package — see the note on this class.
     *
     * `id` is removed first, because it is the value being computed. Nothing
     * else is removed: every other field is either read out of the file or
     * derived deterministically from it (`imported-slide-N`, and an element's
     * positional fallback id), so all of it is content.
     */
    private function contentDigest(array $deck): string
    {
        unset($deck['id']);

        $ctx = hash_init('crc32b');
        $this->canonicalize($deck, $ctx);

        return hash_final($ctx);
    }

    /**
     * Feed one value to the digest in a form all three engines agree on.
     *
     * This is a CANONICAL ENCODING and its rules are the contract, not an
     * implementation detail — the Node and Python ports reimplement it and the
     * reader-parity suites compare the resulting id, so a divergence here is a
     * divergence in the id. Spelled out:
     *
     *   null          `~`
     *   true / false  `T` / `F`
     *   number        `#` then the eight bytes of the IEEE-754 binary64, big endian
     *   string        `s`, the UTF-8 BYTE length in decimal, `:`, then the bytes
     *   empty array   `e`
     *   list          `[` then each item, then `]`
     *   map           `{` then each key then its value, keys ascending, then `}`
     *
     * Three of those choices are load-bearing:
     *
     * **Numbers go in as raw IEEE bits, never as text.** The three languages
     * disagree about the TYPE of a number — PHP's `int / int` is an int when it
     * divides exactly, Python's `/` is always a float, JS has only doubles — and
     * about how a float RENDERS: PHP's depends on the `serialize_precision` ini
     * setting, which a consumer can change underneath us. Bit patterns have no
     * such freedom. Two finite doubles that compare equal have identical bits,
     * and both parity suites already assert the engines read numerically equal
     * values, so agreement here follows from a property that is already tested.
     * `-0.0` is the one exception to that and is normalised; non-finite values
     * cannot occur in a deck and are mapped to a marker rather than trusted.
     *
     * **Strings are length-prefixed**, so there is no escaping convention for
     * three languages to agree on.
     *
     * **An empty array and an empty map collapse to ONE marker.** PHP cannot
     * tell them apart — `[]` is both — while Python and JS can, so a table row
     * with no cells is `[]` here and `{}` there. Both parity suites already
     * normalise the two together, which is the estate deciding that distinction
     * is not meaningful; a digest depending on it would depend on something
     * already ruled meaningless.
     *
     * Keys are sorted rather than taken in insertion order, and by BYTE value:
     * PHP's `SORT_STRING` and Python's `sorted()` are byte order for UTF-8, and
     * JS's default sort matches for everything below U+10000. Every key a read
     * deck contains is machine-generated ASCII, which `ReaderIsPureTest` checks
     * rather than assumes.
     */
    private function canonicalize(mixed $value, HashContext $ctx): void
    {
        if ($value === null) {
            hash_update($ctx, '~');

            return;
        }
        if (is_bool($value)) {
            hash_update($ctx, $value ? 'T' : 'F');

            return;
        }
        if (is_int($value) || is_float($value)) {
            $number = (float) $value;
            if (!is_finite($number)) {
                hash_update($ctx, '?');

                return;
            }
            if ($number == 0.0) {
                // -0.0 and 0.0 are equal but not bit-equal, and either can be
                // reached. Collapse to +0.0 so the engines cannot disagree.
                $number = 0.0;
            }
            hash_update($ctx, '#');
            hash_update($ctx, pack('E', $number));

            return;
        }
        if (is_string($value)) {
            hash_update($ctx, 's' . strlen($value) . ':');
            hash_update($ctx, $value);

            return;
        }
        if (is_array($value)) {
            if ($value === []) {
                hash_update($ctx, 'e');

                return;
            }
            if (array_is_list($value)) {
                hash_update($ctx, '[');
                foreach ($value as $item) {
                    $this->canonicalize($item, $ctx);
                }
                hash_update($ctx, ']');

                return;
            }
            $keys = array_map('strval', array_keys($value));
            sort($keys, SORT_STRING);
            hash_update($ctx, '{');
            foreach ($keys as $key) {
                $this->canonicalize($key, $ctx);
                $this->canonicalize($value[$key], $ctx);
            }
            hash_update($ctx, '}');

            return;
        }

        // Unreachable for a deck, which is arrays and scalars all the way down.
        hash_update($ctx, '?');
    }

    /**
     * An element's name in the file, or, when it has none or an empty one, its
     * position in the file as `imported-<slide>-<nth>`: a deck's ids must say
     * something. Asked for only when the name is missing, so the numbering stays
     * tied to the file rather than to how many elements were parsed.
     */
    private function elementId(SimpleXMLElement $node, string $prefix = 'imported-'): string
    {
        $node->registerXPathNamespace('p', self::NS_P);
        $name = (string) ($node->xpath('.//p:cNvPr')[0]['name'] ?? '');

        return $name !== '' ? $name : $this->nextFallbackId($prefix);
    }

    private function nextFallbackId(string $prefix): string
    {
        $this->slideFallbackIds++;

        return $prefix . $this->slideNumber . '-' . $this->slideFallbackIds;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseShape(SimpleXMLElement $sp): ?array
    {
        $sp->registerXPathNamespace('a', self::NS_A);
        $sp->registerXPathNamespace('p', self::NS_P);

        $box = $this->boxOf($sp->xpath('.//a:xfrm')[0] ?? null);
        if ($box === null) {
            return null;
        }

        $base = [
            'id' => $this->elementId($sp),
            ...$this->geometry($box),
        ];

        $spPr = $sp->xpath('p:spPr')[0] ?? null;
        $body = $sp->xpath('p:txBody')[0] ?? null;
        $isTextBox = in_array((string) ($sp->xpath('p:nvSpPr/p:cNvSpPr')[0]['txBox'] ?? ''), ['1', 'true'], true);
        // The box as the writer will write it, on its 10 inch slide: a corner
        // radius and an accent bar are shares of these.
        $width = Emu::fromFracX($base['w']);
        $height = Emu::fromFracY($base['h'], $this->writtenHeight());

        $code = $isTextBox ? CodeBlock::read($sp, $spPr, $body, $this->monoTypeface, $this->codeBudget, $this->limits) : null;
        if ($code !== null) {
            return $base + ['type' => 'code'] + $code;
        }

        $shapeKind = match (Drawing::attr(Drawing::child($spPr, 'prstGeom'), 'prst')) {
            'rect' => 'rect',
            'roundRect' => 'rounded-rect',
            'ellipse' => 'ellipse',
            'triangle' => 'triangle',
            'line' => 'line',
            'rightArrow' => 'arrow',
            default => null,
        };
        $paint = $this->shapePaint($spPr);
        $radius = TextBox::radius($spPr, $width, $height);
        // A fill that cannot be read is none: without one the writer would add its own tint.
        $shape = $shapeKind === null ? null : ['type' => 'shape', 'shape' => $shapeKind] + $paint + ['fill' => 'transparent'] + ($radius !== null ? ['radius' => $radius] : []);

        $text = (new TextBody($this->monoTypeface))->read($body);
        if ($text === null || ($text['empty'] && ! $isTextBox)) {
            return $shape === null ? null : $base + $shape;
        }
        $words = ['content' => $text['content'], 'format' => $text['format']];

        // A shape with a label, when the file states all of the shape: that it is
        // not a text box, its outline and its paint. One that takes its paint from
        // the theme, or has none, or fills a placeholder, reads as its words. So
        // does a rectangle with a theme style, because a text box holds all of it.
        if ($shape !== null && ! $isTextBox && isset($paint['fill'], $paint['stroke']) && [$paint['fill'], $paint['stroke']] !== ['transparent', 'transparent']
            && (! in_array($shapeKind, ['rect', 'rounded-rect'], true) || ($sp->xpath('p:style') ?: []) === []) && ($sp->xpath('p:nvSpPr/p:nvPr/p:ph') ?: []) === []) {
            // A label is centred unless it says otherwise, so it always says.
            $padding = TextBox::padding(Drawing::child($body, 'bodyPr'));

            return $base + $shape + $words + ['style' => $text['style'] + ['align' => 'left', 'verticalAlign' => 'top'] + ($padding !== null ? ['padding' => $padding] : [])];
        }

        $style = $text['style'] + TextBox::style($spPr, Drawing::child($body, 'bodyPr'), $width, $height);

        return $base + ['type' => 'text'] + $words + ($style !== [] ? ['style' => $style] : []);
    }

    /** The height the writer gives a slide of this one's proportions. */
    private function writtenHeight(): int
    {
        return DesignUnits::slideHeightEmu(['aspectRatio' => $this->slideWidthEmu / $this->slideHeightEmu]);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parsePic(SimpleXMLElement $pic): ?array
    {
        $pic->registerXPathNamespace('a', self::NS_A);
        $pic->registerXPathNamespace('p', self::NS_P);

        $box = $this->boxOf($pic->xpath('.//a:xfrm')[0] ?? null);
        if ($box === null) {
            return null;
        }

        $src = '';
        $size = null;
        $blip = $pic->xpath('.//a:blip');
        if (!empty($blip)) {
            $blip[0]->registerXPathNamespace('r', self::NS_R);
            $rid = (string) $blip[0]->attributes(self::NS_R)['embed'];
            if ($rid !== '' && isset($this->currentSlideRels[$rid])) {
                $target = $this->currentSlideRels[$rid]['target'];
                $dataUri = $this->readMediaAsDataUri($target);
                if ($dataUri !== null) {
                    $src = $dataUri;
                    $size = ImageFit::size((string) $this->currentZip->raw($target));
                }
            }
        }
        $alt = (string) ($pic->xpath('p:nvPicPr/p:cNvPr')[0]['descr'] ?? '');

        return [
            'id' => $this->elementId($pic),
            'type' => 'image',
            ...$this->geometry($box),
            'src' => $src,
            ...$this->pictureFit($pic->xpath('p:blipFill/a:srcRect')[0] ?? null, $box, $size),
            ...($alt !== '' ? ['alt' => $alt] : []),
        ];
    }

    /**
     * How the picture sits in its box, read from the crop and the proportions,
     * because the file states neither word.
     *
     *   - a crop the writer would make for `cover` is `cover`
     *   - any other crop is stated as `crop`, on a `fill`
     *   - no crop, in a box with the picture's own proportions: `contain`
     *   - no crop, in any other box: stretched, so `fill`
     *
     * A picture whose size cannot be read reads as `fill`, which is what the
     * file does with it. A crop that reaches outside the picture (PowerPoint's
     * way of leaving a margin) or leaves nothing of it has no equivalent here
     * and reads as `contain`, without a crop.
     *
     * @param  array{x: int, y: int, cx: int, cy: int, rot: int}  $box
     * @param  array{int, int}|null  $size
     * @return array{fit: string, crop?: array{x: int|float, y: int|float, w: int|float, h: int|float}}
     */
    private function pictureFit(?SimpleXMLElement $srcRect, array $box, ?array $size): array
    {
        $inset = [];
        foreach (['l', 't', 'r', 'b'] as $side) {
            $value = (string) ($srcRect[$side] ?? '0');
            if (preg_match('/^[0-9]{1,6}$/D', $value) !== 1) {
                return ['fit' => 'contain'];
            }
            $inset[$side] = (int) $value;
        }
        $boxW = max(1, $box['cx']);
        $boxH = max(1, $box['cy']);
        if (isset($srcRect['l']) && $size !== null && $inset === ImageFit::cover($boxW, $boxH, ...$size)) {
            return ['fit' => 'cover'];
        }
        if (array_sum($inset) === 0) {
            return ['fit' => $size !== null && ImageFit::sameShape($boxW, $boxH, ...$size) ? 'contain' : 'fill'];
        }
        $w = 100000 - $inset['l'] - $inset['r'];
        $h = 100000 - $inset['t'] - $inset['b'];

        return $w > 0 && $h > 0
            ? ['fit' => 'fill', 'crop' => ['x' => $inset['l'] / 100000, 'y' => $inset['t'] / 100000, 'w' => $w / 100000, 'h' => $h / 100000]]
            : ['fit' => 'contain'];
    }

    /**
     * Parse a `<p:graphicFrame>`: a table, or a native chart. Anything else is
     * null, and left out.
     *
     * @return array<string, mixed>|null
     */
    private function parseGraphicFrame(SimpleXMLElement $gf): ?array
    {
        $gf->registerXPathNamespace('a', self::NS_A);
        $gf->registerXPathNamespace('p', self::NS_P);

        $box = $this->boxOf($gf->xpath('.//p:xfrm')[0] ?? null);
        if ($box === null) {
            return null;
        }

        $tbl = $gf->xpath('.//a:tbl')[0] ?? null;
        if ($tbl === null) {
            return $this->parseChartFrame($gf, $box);
        }
        $table = TableReader::read($tbl);

        return $table === null ? null : [
            'id' => $this->elementId($gf, 'imported-table-'),
            'type' => 'table',
            ...$this->geometry($box),
            ...$table,
        ];
    }

    /**
     * A native chart, back as the ECharts option that writes it (the inverse of
     * Helpers\ChartTranslator). Charts used to vanish on read, so a read-back
     * deck showed an empty slide and an edit-and-write dropped the chart.
     *
     * What comes back: the kind (an area chart is a line with `areaStyle`), the
     * title, the category labels, each series' name, values, colour (as
     * `itemStyle.color`) and smoothing, single-point colours as
     * `data[i].itemStyle`, data labels as `label.show`, and the legend. Read from
     * the part's literal caches; a chart this reader does not model is null.
     *
     * @param  array{x: int, y: int, cx: int, cy: int, rot: int}  $box
     * @return array<string, mixed>|null
     */
    private function parseChartFrame(SimpleXMLElement $gf, array $box): ?array
    {
        $gf->registerXPathNamespace('c', self::NS_C);
        $gf->registerXPathNamespace('r', self::NS_R);
        $ref = $gf->xpath('.//c:chart')[0] ?? null;
        $rid = $ref === null ? '' : (string) ($ref->attributes(self::NS_R)['id'] ?? '');
        $target = $this->currentSlideRels[$rid]['target'] ?? null;
        $xml = $target !== null && $this->currentZip !== null ? $this->part($this->currentZip, $target, true) : false;
        if ($xml === false) {
            return null;
        }
        $pristine = $this->chartParts[$target] ??= PartXml::simple($xml);
        if ($pristine === false) {
            return null;
        }
        // Theme resolution mutates the tree; a shared chart may have a different
        // colour map on the next slide. Content budgets are also applied per use.
        $sx = clone $pristine;
        $sx->registerXPathNamespace('c', self::NS_C);
        $sx->registerXPathNamespace('a', self::NS_A);
        $own = $sx->xpath('c:clrMapOvr')[0] ?? null;
        $this->currentColors[0]->resolve($sx, $own !== null ? ThemeColors::map($own) : $this->currentColors[1]);

        $plot = null;
        $tag = '';
        foreach (['barChart', 'lineChart', 'areaChart', 'pieChart', 'scatterChart'] as $candidate) {
            $plot = $sx->xpath('//c:plotArea/c:'.$candidate)[0] ?? null;
            if ($plot !== null) {
                $tag = $candidate;
                break;
            }
        }
        if ($plot === null) {
            return null;
        }
        $type = match ($tag) {
            'barChart' => 'bar',
            'pieChart' => 'pie',
            'scatterChart' => 'scatter',
            default => 'line',
        };

        $categories = [];
        $series = [];
        $palette = [];
        foreach ($plot->children(self::NS_C) as $ser) {
            if ($ser->getName() !== 'ser') {
                continue;
            }
            $ser->registerXPathNamespace('c', self::NS_C);
            $ser->registerXPathNamespace('a', self::NS_A);
            if ($categories === [] && $type !== 'scatter') {
                $categories = array_map('strval', $this->chartPoints($ser, 'c:cat'));
            }
            $one = ['type' => $type];
            $name = $ser->xpath('c:tx//c:v')[0] ?? null;
            if ($name !== null) {
                $one['name'] = (string) $name;
            }
            $colorPath = match ($tag) {
                'lineChart', 'areaChart' => 'c:spPr/a:ln/a:solidFill/a:srgbClr | c:spPr/a:solidFill/a:srgbClr',
                'pieChart' => null,
                'scatterChart' => 'c:marker/c:spPr/a:solidFill/a:srgbClr',
                default => 'c:spPr/a:solidFill/a:srgbClr',
            };
            $colorNode = $colorPath === null ? null : ($ser->xpath($colorPath)[0] ?? null);
            if ($colorNode !== null && preg_match('/^[0-9A-F]{6}$/', strtoupper((string) $colorNode['val'])) === 1) {
                // A scatter's colours are the option's palette, not the series'.
                if ($type === 'scatter') {
                    $palette[] = '#'.strtoupper((string) $colorNode['val']);
                } else {
                    $one['itemStyle'] = ['color' => '#'.strtoupper((string) $colorNode['val'])];
                }
            }
            if ($tag === 'areaChart') {
                $one['areaStyle'] = [];
            }
            if ((string) (($ser->xpath('c:smooth')[0] ?? null)['val'] ?? '') === '1') {
                $one['smooth'] = true;
            }
            if ((string) (($ser->xpath('c:dLbls/c:showVal')[0] ?? null)['val'] ?? '') === '1') {
                $one['label'] = ['show' => true];
            }

            if ($type === 'scatter') {
                $xs = $this->chartPoints($ser, 'c:xVal');
                $ys = $this->chartPoints($ser, 'c:yVal');
                $data = [];
                foreach ($xs as $i => $x) {
                    $data[] = [(float) $x, (float) ($ys[$i] ?? 0)];
                }
            } else {
                $pointColors = [];
                foreach ($ser->xpath('c:dPt') ?: [] as $dPt) {
                    $dPt->registerXPathNamespace('c', self::NS_C);
                    $dPt->registerXPathNamespace('a', self::NS_A);
                    $idx = (string) (($dPt->xpath('c:idx')[0] ?? null)['val'] ?? '');
                    $clr = strtoupper((string) (($dPt->xpath('.//a:srgbClr')[0] ?? null)['val'] ?? ''));
                    if (ctype_digit($idx) && preg_match('/^[0-9A-F]{6}$/', $clr) === 1) {
                        $pointColors[(int) $idx] = '#'.$clr;
                    }
                }
                $data = [];
                $values = $this->chartPoints($ser, 'c:val');
                if ($type === 'pie') {
                    $needed = 0;
                    foreach ($values as $i => $_) $needed += strlen($categories[$i] ?? '');
                    $cat = $ser->xpath('c:cat')[0] ?? null;
                    $stored = $cat === null ? 0 : strlen(dom_import_simplexml($cat)?->textContent ?? '');
                    $this->currentZip?->repeatBytes(max(0, $needed - $stored));
                }
                foreach ($values as $i => $v) {
                    $value = (float) $v;
                    if ($type === 'pie') {
                        $point = ['name' => $categories[$i] ?? '', 'value' => $value];
                        if (isset($pointColors[$i])) {
                            $point['itemStyle'] = ['color' => $pointColors[$i]];
                        }
                        $data[] = $point;
                    } elseif (isset($pointColors[$i])) {
                        $data[] = ['value' => $value, 'itemStyle' => ['color' => $pointColors[$i]]];
                    } else {
                        $data[] = $value;
                    }
                }
            }
            $one['data'] = $data;
            $series[] = $one;
        }
        if ($series === []) {
            return null;
        }

        $option = [];
        $title = implode('', array_map('strval', $sx->xpath('//c:chart/c:title//a:t') ?: []));
        if ($title !== '') {
            $option['title'] = ['text' => $title];
        }
        if (($sx->xpath('//c:chart/c:legend') ?: []) !== []) {
            $option['legend'] = [];
        }
        if ($type === 'scatter') {
            $option['xAxis'] = ['type' => 'value'];
            $option['yAxis'] = ['type' => 'value'];
        } elseif ($type !== 'pie') {
            $option['xAxis'] = ['type' => 'category', 'data' => $categories];
            $option['yAxis'] = ['type' => 'value'];
        }
        $option['series'] = $series;
        if ($palette !== [] && count($palette) === count($series)) {
            $option['color'] = $palette;
        }

        return [
            'id' => $this->elementId($gf, 'imported-chart-'),
            'type' => 'chart',
            ...$this->geometry($box),
            'option' => $option,
        ];
    }

    /**
     * A series' cached points under `$host` (c:cat, c:val, c:xVal, c:yVal), in
     * index order, as strings; an index with no point is ''. The count is the
     * file's own claim, so only so many are filled in on its word.
     *
     * @return list<string>
     */
    private function chartPoints(SimpleXMLElement $ser, string $host): array
    {
        $ser->registerXPathNamespace('c', self::NS_C);
        $count = (int) (($ser->xpath($host.'//c:ptCount')[0] ?? null)['val'] ?? 0);
        $points = $ser->xpath($host.'//c:pt') ?: [];
        $count = max(0, min($count, count($points) + $this->blankPoints));
        $this->blankPoints -= max(0, $count - count($points));
        $out = array_fill(0, $count, '');
        foreach ($points as $pt) {
            $pt->registerXPathNamespace('c', self::NS_C);
            $idx = (int) $pt['idx'];
            if ($idx >= 0 && $idx < $count) {
                $out[$idx] = (string) ($pt->xpath('c:v')[0] ?? '');
            }
        }

        return $out;
    }
}
