<?php

declare(strict_types=1);

namespace DarkSlide\Writer;

use DarkSlide\Fonts\EmbeddedFonts;
use DarkSlide\Helpers\ChartTranslator;
use DarkSlide\Helpers\Color;
use DarkSlide\Helpers\DesignUnits;
use DarkSlide\Helpers\Emu;
use DarkSlide\Helpers\ImageFit;
use DarkSlide\Helpers\Link;
use DarkSlide\Helpers\MarkdownInline;
use DarkSlide\Helpers\SyntaxHighlighter;
use DarkSlide\Helpers\Xml;
use DarkSlide\Limits;
use DarkSlide\Schema\Schema;
use DarkSlide\Table\Composites;
use DarkSlide\Table\TableResolver;
use DarkSlide\Text\BoxDecoration;
use RuntimeException;
use ZipArchive;

/**
 * @phpstan-consistent-constructor
 *
 * PPTX (Office Open XML) writer. Takes a Deck schema and produces a
 * `.pptx` file PowerPoint / Keynote / Google Slides / LibreOffice
 * Impress can open.
 *
 * The PPTX format is a zip archive of XML parts following ECMA-376. This
 * writer ships the minimal viable set:
 *
 *   [Content_Types].xml
 *   _rels/.rels
 *   docProps/{core, app}.xml
 *   ppt/presentation.xml + _rels
 *   ppt/theme/theme1.xml
 *   ppt/slideMasters/slideMaster1.xml + _rels
 *   ppt/slideLayouts/slideLayoutN.xml + _rels (one per recognised layout)
 *   ppt/slides/slideN.xml + _rels (one per deck slide)
 *   ppt/notesSlides/notesSlideN.xml + _rels (one per slide with notes)
 *   ppt/charts/chartN.xml (one per chart element with a renderable option)
 *   ppt/media/imageN.* (referenced by image elements)
 *
 * Coordinates are converted from 0..1 fractions to EMU. Font sizes are
 * stored in hundredths-of-point (24pt → 2400). Colors are 6-digit hex.
 *
 * What gets written per element type:
 *   text   — `<p:sp>` with `<p:txBody>` containing styled paragraphs/runs
 *   image  — `<p:pic>` honouring `fit` (fill / cover / contain /
 *            scale-down) + explicit `crop`, binary embedded as
 *            `ppt/media/imageN.*`
 *   shape  — `<p:sp>` with `<a:prstGeom>` preset geometry (rect,
 *            ellipse, triangle, line, arrow; rounded-rect uses rect
 *            with `prstGeom="roundRect"`)
 *   code   — syntax-highlighted monospace runs on a dark fill
 *   chart  — native OOXML `ppt/charts/chartN.xml` (bar / line / area /
 *            pie / scatter) referenced by a `<p:graphicFrame>`; falls
 *            back to an embedded pre-render image or a titled placeholder
 *            when the option isn't translatable
 *   table  — real `<a:tbl>` (header + striped body rows)
 *   embed  — placeholder text "[embed: <src>]" (no PPTX equivalent)
 */
final class PptxWriter
{
    /** Drawing-ML chart namespace, reused across chart parts. */
    private const NS_CHART = 'http://schemas.openxmlformats.org/drawingml/2006/chart';

    /**
     * Slide layouts the writer ships, in registration order. Index + 1 is
     * the slideLayoutN.xml number; the value is the deck `slide.layout`
     * name. The first entry (`blank`) is the fallback.
     *
     * @var list<string>
     */
    private const LAYOUT_ORDER = [
        'blank',
        'title',
        'title-content',
        'two-column',
        'section-divider',
        'image-text',
        'text-image',
        'quote',
    ];

    /** Series fill palette (hex, no #) used when no theme accent is given. */
    /** The chart being written's own palette (ECharts option.color), or [] for the default. */
    private array $chartPalette = [];

    /** 1980-01-02 UTC, as in last-word: the time every zip entry gets. */
    private const FIXED_MTIME = 315619200;

    private const CHART_PALETTE = ['8B5CF6', 'EC4899', '06B6D4', 'F59E0B', '10B981', '3B82F6', 'EF4444', 'A855F7'];

    /** Counter for successful picture uses, including shared parts. Reset per write(). */
    private int $mediaCounter = 0;

    /** Counter for chart part file names. Reset per write(). */
    private int $chartCounter = 0;

    /** Media files queued for the archive, keyed by archive path. */
    private array $mediaFiles = [];

    /** Inline sources are immutable; host resolvers and files are still consulted per use. */
    private array $inlineMedia = [];

    /** Fingerprint buckets always compare the actual bytes before sharing a part. */
    private array $mediaByBytes = [];

    /** Chart part XML queued for the archive, keyed by archive path. */
    private array $chartFiles = [];

    /** Accent hex (no #) pulled from the deck theme; drives chart series colors. */
    private string $themeAccent = '8B5CF6';

    /** The deck's theme, kept whole so the table resolver can read its colours and {@see DesignUnits} its canvas. */
    private array $deckTheme = [];

    /** Slide height in EMU: 10in wide, `theme.aspectRatio` decides the rest. */
    private int $slideHeightEmu = Emu::DEFAULT_SLIDE_HEIGHT;

    /**
     * Monospace typeface for code runs, from `theme.fonts.mono`.
     *
     * There is no third slot in OOXML's `<a:fontScheme>` — a theme carries a
     * major and a minor font and nothing else — so unlike heading and body this
     * cannot ride along in theme1.xml and has to be written onto each code run.
     * That is why it was missed: the other two fonts were wired, this one was
     * accepted by the validator, published in `Schema::jsonSchema()` as part of
     * the LLM tool definition, described in this class's own docblocks as being
     * used, and applied nowhere. A deck asking for JetBrains Mono got Consolas.
     */
    private string $themeMono = 'Consolas';

    /** Extension uri under which the deck's mono typeface is recorded in theme1.xml. */
    public const MONO_FONT_EXT_URI = 'urn:particle-academy:dark-slide:mono-font';

    /**
     * Extension uri under which a code block says that it is one, on its shape's
     * `<p:nvPr>`, with the language it was highlighted in. Without it a code
     * block is a text box in a mono face, and reads back as that.
     */
    public const CODE_EXT_URI = 'urn:particle-academy:dark-slide:code';

    /** Namespace for DarkSlide's own elements inside an `<a:ext>`. */
    public const NS_DARK_SLIDE = 'urn:particle-academy:dark-slide';

    /** `anchor` on `<a:tcPr>` — the vertical anchor of a table cell. */
    private const ANCHOR_ATTR = ['top' => 't', 'middle' => 'ctr', 'bottom' => 'b'];

    /** `algn` on `<a:pPr>`. */
    private const ALIGN_ATTR = ['left' => 'l', 'center' => 'ctr', 'right' => 'r', 'justify' => 'just'];

    /**
     * Override the temp directory used while assembling the archive.
     * Defaults to {@see sys_get_temp_dir()}; callers running in
     * sandboxes / containers where that path isn't writable can pass
     * their own (e.g. `storage_path('app/tmp')` in Laravel).
     *
     * @param  bool  $allowHttpImages  When true, `http(s)://` image sources
     *                                 are fetched via `file_get_contents` and
     *                                 embedded. OFF by default — fetching
     *                                 remote URLs is a security boundary the
     *                                 caller must opt into.
     * @param  int  $maxLinkLength  An `href` of more bytes is left out.
     */
    public function __construct(
        private ?string $tempDir = null,
        private bool $allowHttpImages = false,
        private ?\DarkSlide\ImageResolver $images = null,
        private ?\DarkSlide\ChartRenderer $charts = null,
        private ?EmbeddedFonts $fonts = null,
        private int $maxLinkLength = Limits::CONTENT['maxLinkLength'],
        private bool|string|array $allowLocalImages = false,
    ) {
        \DarkSlide\Images\LocalImageSource::validate($allowLocalImages);
    }

    private function resolveTempDir(): string
    {
        $dir = $this->tempDir ?? sys_get_temp_dir();

        return rtrim($dir, DIRECTORY_SEPARATOR);
    }

    /**
     * Write a deck to disk.
     *
     * @param  array<string, mixed>  $deck
     * @return array{path: string, bytes: int, slides: int}
     */
    public function write(array $deck, string $path): array
    {
        $bytes = $this->toBytes($deck);
        $dir = dirname($path);
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new RuntimeException("Could not create directory: {$dir}");
        }
        $ok = file_put_contents($path, $bytes);
        if ($ok === false) {
            throw new RuntimeException("Could not write file: {$path}");
        }

        return [
            'path' => $path,
            'bytes' => strlen($bytes),
            'slides' => count($deck['slides'] ?? []),
        ];
    }

    /**
     * Build the PPTX archive entirely in memory and return its bytes.
     *
     * @param  array<string, mixed>  $deck
     */
    public function toBytes(array $deck): string
    {
        $this->mediaCounter = 0;
        $this->chartCounter = 0;
        $this->mediaFiles = [];
        $this->inlineMedia = [];
        $this->mediaByBytes = [];
        $this->chartFiles = [];
        $this->pendingSlideRels = [];
        [$this->themeAccent] = Color::parse($deck['theme']['colors']['accent'] ?? '#8B5CF6', '8B5CF6');
        $this->deckTheme = is_array($deck['theme'] ?? null) ? $deck['theme'] : [];
        $this->slideHeightEmu = DesignUnits::slideHeightEmu($this->deckTheme);
        $mono = $deck['theme']['fonts']['mono'] ?? '';
        $this->themeMono = is_string($mono) && trim($mono) !== '' ? trim($mono) : 'Consolas';

        $slides = $deck['slides'] ?? [];
        $slideCount = count($slides);

        // Build the zip in a dedicated per-call subdirectory so ZipArchive's
        // internal scratch file (which it creates next to the target during
        // close()) has a clean place to live. We can't rely on tempnam()
        // because it raises a PHP notice on some platforms that Laravel's
        // HandleExceptions promotes to a fatal ErrorException — even when
        // wrapped with `@`. The temp dir defaults to sys_get_temp_dir()
        // but is overridable via the constructor for hosts where that
        // path isn't writable.
        $base = $this->resolveTempDir();
        $tmpDir = $base . DIRECTORY_SEPARATOR . 'dark-slide-' . bin2hex(random_bytes(8));
        if (!is_dir($tmpDir) && !@mkdir($tmpDir, 0700, true) && !is_dir($tmpDir)) {
            throw new RuntimeException("Could not allocate temp dir for PPTX archive at: {$tmpDir}. Override the temp directory by passing it to the PptxWriter constructor.");
        }
        $tmp = $tmpDir . DIRECTORY_SEPARATOR . 'deck.pptx';

        try {
            $zip = new ZipArchive();
            if ($zip->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) !== true) {
                throw new RuntimeException('Could not open zip archive for writing.');
            }

            // 1. Stage every text-based part first so we know which media
            //    references to register before [Content_Types].xml is written.
            $slidesXml = [];
            $notesSlidesXml = [];
            foreach ($slides as $i => $slide) {
                $oneBased = $i + 1;
                $slidesXml[$oneBased] = $this->buildSlideXml($slide, $oneBased, $deck);
                if (!empty($slide['notes'])) {
                    $notesSlidesXml[$oneBased] = $this->buildNotesSlideXml($slide, $oneBased);
                }
            }

            // 2. Top-level + ppt-level scaffolding.
            $fonts = $this->fonts ?? EmbeddedFonts::none();

            $zip->addFromString('[Content_Types].xml', $this->buildContentTypes($slideCount, array_keys($notesSlidesXml), array_keys($this->chartFiles), ! $fonts->isEmpty()));
            $zip->addFromString('_rels/.rels', $this->buildTopRels());
            $zip->addFromString('docProps/core.xml', $this->buildCoreProps($deck));
            $zip->addFromString('docProps/app.xml', $this->buildAppProps($slideCount));

            $zip->addFromString('ppt/presentation.xml', $this->buildPresentation($slideCount, $fonts));
            $zip->addFromString('ppt/_rels/presentation.xml.rels', $this->buildPresentationRels($slideCount, $fonts));

            $zip->addFromString('ppt/theme/theme1.xml', $this->buildTheme($deck));
            $zip->addFromString('ppt/slideMasters/slideMaster1.xml', $this->buildSlideMaster());
            $zip->addFromString('ppt/slideMasters/_rels/slideMaster1.xml.rels', $this->buildSlideMasterRels());

            // 3. Slide layout parts — one per recognised layout.
            foreach (self::LAYOUT_ORDER as $idx => $layoutName) {
                $n = $idx + 1;
                $zip->addFromString("ppt/slideLayouts/slideLayout{$n}.xml", $this->buildSlideLayout($layoutName));
                $zip->addFromString("ppt/slideLayouts/_rels/slideLayout{$n}.xml.rels", $this->buildSlideLayoutRels());
            }

            // 4. Slide parts.
            foreach ($slidesXml as $i => $xml) {
                $layoutNum = $this->layoutNumberFor($slides[$i - 1]['layout'] ?? null);
                $zip->addFromString("ppt/slides/slide{$i}.xml", $xml);
                $zip->addFromString("ppt/slides/_rels/slide{$i}.xml.rels", $this->buildSlideRels($i, isset($notesSlidesXml[$i]), $layoutNum));
            }

            // 5. Notes slide parts (only for slides with notes).
            foreach ($notesSlidesXml as $i => $xml) {
                $zip->addFromString("ppt/notesSlides/notesSlide{$i}.xml", $xml);
                $zip->addFromString("ppt/notesSlides/_rels/notesSlide{$i}.xml.rels", $this->buildNotesSlideRels($i));
            }

            // 6. Native chart parts.
            foreach ($this->chartFiles as $archivePath => $chartXml) {
                $zip->addFromString($archivePath, $chartXml);
            }

            // 7. Embedded media files.
            foreach ($this->mediaFiles as $archivePath => $bytes) {
                $zip->addFromString($archivePath, $bytes);
            }

            // 8. Embedded fonts (only when the host supplied them).
            foreach ($fonts->parts as $font) {
                $zip->addFromString($font['part'], $font['bytes']);
            }

            // ZipArchive stamps the clock on every entry. Pin it, so that one
            // deck with its own timestamps always gives the same bytes.
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $zip->setMtimeIndex($i, self::FIXED_MTIME);
            }

            $zip->close();

            $contents = file_get_contents($tmp);
            if ($contents === false) {
                throw new RuntimeException('Could not read assembled PPTX archive.');
            }

            return $contents;
        } finally {
            @unlink($tmp);
            @rmdir($tmpDir);
        }
    }

    // ─── Top-level parts ───────────────────────────────────────────────────

    /**
     * @param  list<int>  $notesSlideIds
     * @param  list<string>  $chartParts  archive paths of emitted chart parts
     */
    private function buildContentTypes(int $slideCount, array $notesSlideIds, array $chartParts, bool $hasFonts = false): string
    {
        $slideOverrides = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            $slideOverrides .= '<Override PartName="/ppt/slides/slide' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slide+xml"/>';
        }
        $layoutOverrides = '';
        foreach (self::LAYOUT_ORDER as $idx => $_) {
            $n = $idx + 1;
            $layoutOverrides .= '<Override PartName="/ppt/slideLayouts/slideLayout' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideLayout+xml"/>';
        }
        $notesOverrides = '';
        foreach ($notesSlideIds as $i) {
            $notesOverrides .= '<Override PartName="/ppt/notesSlides/notesSlide' . $i . '.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.notesSlide+xml"/>';
        }
        $chartOverrides = '';
        foreach ($chartParts as $archivePath) {
            $chartOverrides .= '<Override PartName="/' . $archivePath . '" ContentType="application/vnd.openxmlformats-officedocument.drawingml.chart+xml"/>';
        }

        // Extension defaults — covers our embedded image media. PNG / JPEG
        // are the common cases; SVG and GIF are added defensively for
        // agent-emitted decks that reference data URIs of those types.
        $extensionDefaults = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Default Extension="png" ContentType="image/png"/>'
            . '<Default Extension="jpg" ContentType="image/jpeg"/>'
            . '<Default Extension="jpeg" ContentType="image/jpeg"/>'
            . '<Default Extension="gif" ContentType="image/gif"/>'
            . '<Default Extension="svg" ContentType="image/svg+xml"/>'
            . '<Default Extension="webp" ContentType="image/webp"/>'
            // Only when a font is embedded, so every other deck keeps its bytes.
            . ($hasFonts ? '<Default Extension="fntdata" ContentType="application/x-fontdata"/>' : '');

        return Xml::declaration()
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . $extensionDefaults
            . '<Override PartName="/ppt/presentation.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.presentation.main+xml"/>'
            . '<Override PartName="/ppt/slideMasters/slideMaster1.xml" ContentType="application/vnd.openxmlformats-officedocument.presentationml.slideMaster+xml"/>'
            . $layoutOverrides
            . '<Override PartName="/ppt/theme/theme1.xml" ContentType="application/vnd.openxmlformats-officedocument.theme+xml"/>'
            . $slideOverrides
            . $notesOverrides
            . $chartOverrides
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . '</Types>';
    }

    private function buildTopRels(): string
    {
        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="ppt/presentation.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    /**
     * `docProps/core.xml`.
     *
     * THE CLOCK IS A DEFAULT, NOT A FACT (dark-slide#10). This embedded
     * `gmdate()` unconditionally, so two `toBytes()` calls on one deck a second
     * apart produced different bytes -- a save that changed nothing reads as a
     * change to a content-addressed store or a byte-level diff.
     *
     * `dcterms:created` / `dcterms:modified` are legitimately timestamps, so the
     * clock stays as the default and `metadata.created` / `metadata.modified`
     * override it. A caller wanting reproducible bytes supplies them; a caller
     * that does not sees exactly the previous behaviour.
     *
     * The two keys, and `modified` falling back to `created` rather than to the
     * default, are `dark-slide-py`'s rule rather than a new invention -- it has
     * honoured them since its first release. A consumer writes ONE deck for three
     * engines, so a second spelling would be this same defect one layer out.
     *
     * NOTE the values are escaped. They were generated here before and are
     * consumer input now.
     *
     * @param array<string, mixed> $deck
     */
    private function buildCoreProps(array $deck): string
    {
        $title = Xml::text((string) ($deck['title'] ?? 'Untitled'));
        $author = isset($deck['metadata']['author']) ? Xml::text((string) $deck['metadata']['author']) : 'Dark Slide';

        $metadata = is_array($deck['metadata'] ?? null) ? $deck['metadata'] : [];
        $createdAt = $this->timestampOr($metadata['created'] ?? null, gmdate('Y-m-d\TH:i:s\Z'));
        $modifiedAt = $this->timestampOr($metadata['modified'] ?? null, $createdAt);

        $created = Xml::text($createdAt);
        $modified = Xml::text($modifiedAt);

        return Xml::declaration()
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . "<dc:title>{$title}</dc:title>"
            . "<dc:creator>{$author}</dc:creator>"
            . "<cp:lastModifiedBy>{$author}</cp:lastModifiedBy>"
            . "<dcterms:created xsi:type=\"dcterms:W3CDTF\">{$created}</dcterms:created>"
            . "<dcterms:modified xsi:type=\"dcterms:W3CDTF\">{$modified}</dcterms:modified>"
            . '</cp:coreProperties>';
    }

    /**
     * A deck-supplied timestamp, or `$fallback`. Non-strings and the empty
     * string are NOT timestamps -- writing `0` or `` into a W3CDTF field would
     * produce a document a reader can reject, which is worse than the clock.
     */
    private function timestampOr(mixed $value, string $fallback): string
    {
        return is_string($value) && $value !== '' ? $value : $fallback;
    }

    private function buildAppProps(int $slideCount): string
    {
        return Xml::declaration()
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties" xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>DarkSlide</Application>'
            . '<AppVersion>0.4.0</AppVersion>'
            . "<Slides>{$slideCount}</Slides>"
            . '</Properties>';
    }

    // ─── presentation.xml ──────────────────────────────────────────────────

    private function buildPresentation(int $slideCount, ?EmbeddedFonts $fonts = null): string
    {
        $sldIdLst = '';
        for ($i = 1; $i <= $slideCount; $i++) {
            // Slide ids must be >= 256. We start at 256 and increment.
            $id = 256 + ($i - 1);
            $sldIdLst .= '<p:sldId id="' . $id . '" r:id="rId' . ($i + 1) . '"/>';
        }
        $slideMasterRid = 'rId' . ($slideCount + 2);
        $fonts ??= EmbeddedFonts::none();

        // With embedded fonts the file says so, and drops `saveSubsetFonts`: that
        // flag declares the embedded fonts to be character subsets, and these are
        // whole fonts. LibreOffice's own export writes the same pair.
        $fontFlag = $fonts->isEmpty() ? 'saveSubsetFonts="1"' : 'embedTrueTypeFonts="1"';

        return Xml::declaration()
            . '<p:presentation xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" '
            . $fontFlag . '>'
            . '<p:sldMasterIdLst><p:sldMasterId id="2147483648" r:id="' . $slideMasterRid . '"/></p:sldMasterIdLst>'
            . '<p:sldIdLst>' . $sldIdLst . '</p:sldIdLst>'
            . $this->slideSizeXml()
            . '<p:notesSz cx="' . Emu::DEFAULT_SLIDE_HEIGHT . '" cy="' . Emu::DEFAULT_SLIDE_WIDTH . '"/>'
            . $this->buildEmbeddedFontList($slideCount, $fonts)
            . '</p:presentation>';
    }

    /**
     * `<p:sldSz>` for a 10in-wide slide shaped by `theme.aspectRatio`.
     *
     * The ratio used to be accepted by the validator and published in the schema
     * while every deck was written 16:9, so a 4:3 deck came out stretched. A
     * named size (16:9, 16:10, 4:3) keeps its `type`; anything else is custom,
     * which PPTX expresses by leaving `type` off.
     */
    private function slideSizeXml(): string
    {
        $type = DesignUnits::slideSizeType($this->slideHeightEmu);

        return '<p:sldSz cx="' . Emu::DEFAULT_SLIDE_WIDTH . '" cy="' . $this->slideHeightEmu . '"'
            . ($type !== null ? ' type="' . $type . '"' : '')
            . '/>';
    }

    /**
     * `<p:embeddedFontLst>`: one entry per typeface, its variants in the schema's
     * fixed order (regular, bold, italic, boldItalic).
     *
     * It follows `<p:notesSz>` because `CT_Presentation` is a sequence, and
     * LibreOffice's export places it there. Relationship ids continue after the
     * slide master's, in the same order {@see buildPresentationRels()} emits them.
     */
    private function buildEmbeddedFontList(int $slideCount, EmbeddedFonts $fonts): string
    {
        if ($fonts->isEmpty()) {
            return '';
        }

        $rid = $slideCount + 3;
        $entries = '';
        foreach ($fonts->byTypeface() as $typeface => $variants) {
            $entries .= '<p:embeddedFont><p:font typeface="' . Xml::attr($typeface) . '"/>';
            foreach (EmbeddedFonts::VARIANTS as $variant) {
                if (isset($variants[$variant])) {
                    $entries .= '<p:' . $variant . ' r:id="rId' . $rid++ . '"/>';
                }
            }
            $entries .= '</p:embeddedFont>';
        }

        return '<p:embeddedFontLst>' . $entries . '</p:embeddedFontLst>';
    }

    private function buildPresentationRels(int $slideCount, ?EmbeddedFonts $fonts = null): string
    {
        $rels = '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="theme/theme1.xml"/>';
        for ($i = 1; $i <= $slideCount; $i++) {
            $rels .= '<Relationship Id="rId' . ($i + 1) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="slides/slide' . $i . '.xml"/>';
        }
        $rels .= '<Relationship Id="rId' . ($slideCount + 2) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="slideMasters/slideMaster1.xml"/>';

        // Font relationships in the same typeface-then-variant order as the list.
        $rid = $slideCount + 3;
        foreach (($fonts ?? EmbeddedFonts::none())->byTypeface() as $variants) {
            foreach (EmbeddedFonts::VARIANTS as $variant) {
                if (isset($variants[$variant])) {
                    $rels .= '<Relationship Id="rId' . $rid++ . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/font" Target="' . substr($variants[$variant], strlen('ppt/')) . '"/>';
                }
            }
        }

        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    // ─── theme / master / layout (single set, reused across all slides) ───

    /** @param array<string, mixed> $deck */
    private function buildTheme(array $deck): string
    {
        $colors = (array) ($deck['theme']['colors'] ?? []);
        [$bg, ] = Color::parse($colors['background'] ?? '#FFFFFF', 'FFFFFF');
        [$text, ] = Color::parse($colors['text'] ?? '#0F172A', '0F172A');
        [$accent, ] = Color::parse($colors['accent'] ?? '#8B5CF6', '8B5CF6');
        // `muted` maps to the secondary dark (dk2 → headings / chart axes);
        // `surface` maps to the secondary light (lt2 → panel fills). Both
        // fall back to the classic Office values when the deck omits them.
        [$muted, ] = Color::parse($colors['muted'] ?? '#44546A', '44546A');
        [$surface, ] = Color::parse($colors['surface'] ?? '#E7E6E6', 'E7E6E6');

        $heading = Xml::attr((string) ($deck['theme']['fonts']['heading'] ?? 'Calibri'));
        $body = Xml::attr((string) ($deck['theme']['fonts']['body'] ?? 'Calibri'));

        // Derive a small accent ramp from the deck accent so accent1..6 stay
        // coherent with the brand instead of Office's stock rainbow.
        $mono = Xml::attr($this->themeMono);

        $palette = self::CHART_PALETTE;
        $palette[0] = $accent;

        return Xml::declaration()
            . '<a:theme xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" name="DarkSlide">'
            . '<a:themeElements>'
            . '<a:clrScheme name="DarkSlide">'
            . '<a:dk1><a:srgbClr val="' . $text . '"/></a:dk1>'
            . '<a:lt1><a:srgbClr val="' . $bg . '"/></a:lt1>'
            . '<a:dk2><a:srgbClr val="' . $muted . '"/></a:dk2>'
            . '<a:lt2><a:srgbClr val="' . $surface . '"/></a:lt2>'
            . '<a:accent1><a:srgbClr val="' . $palette[0] . '"/></a:accent1>'
            . '<a:accent2><a:srgbClr val="' . $palette[1] . '"/></a:accent2>'
            . '<a:accent3><a:srgbClr val="' . $palette[2] . '"/></a:accent3>'
            . '<a:accent4><a:srgbClr val="' . $palette[3] . '"/></a:accent4>'
            . '<a:accent5><a:srgbClr val="' . $palette[4] . '"/></a:accent5>'
            . '<a:accent6><a:srgbClr val="' . $palette[5] . '"/></a:accent6>'
            . '<a:hlink><a:srgbClr val="0563C1"/></a:hlink>'
            . '<a:folHlink><a:srgbClr val="954F72"/></a:folHlink>'
            . '</a:clrScheme>'
            . '<a:fontScheme name="DarkSlide">'
            . '<a:majorFont><a:latin typeface="' . $heading . '"/><a:ea typeface=""/><a:cs typeface=""/></a:majorFont>'
            . '<a:minorFont><a:latin typeface="' . $body . '"/><a:ea typeface=""/><a:cs typeface=""/></a:minorFont>'
            . '</a:fontScheme>'
            . '<a:fmtScheme name="DarkSlide">'
            . '<a:fillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:fillStyleLst>'
            . '<a:lnStyleLst><a:ln w="6350"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="12700"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln><a:ln w="19050"><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:ln></a:lnStyleLst>'
            . '<a:effectStyleLst><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle><a:effectStyle><a:effectLst/></a:effectStyle></a:effectStyleLst>'
            . '<a:bgFillStyleLst><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill><a:solidFill><a:schemeClr val="phClr"/></a:solidFill></a:bgFillStyleLst>'
            . '</a:fmtScheme>'
            . '</a:themeElements>'
            // The mono typeface, recorded so the READER can recognise a code
            // run again.
            //
            // `<a:fontScheme>` has exactly two slots, major and minor, so there
            // is nowhere in a standard theme for a third font — which is why the
            // reader used to identify code by SNIFFING the typeface name for
            // "consola", "mono" or "courier". That was sound while the writer
            // always emitted Consolas, and stopped being sound the moment a deck
            // could name its own: "Fira Code" and "Cascadia" match none of those
            // words, so a code run would have round-tripped back as plain text.
            //
            // `<a:extLst>` is the standard place for exactly this. Consumers
            // that do not know the uri ignore the element, so PowerPoint is
            // unaffected, and the sniff stays as the fallback for decks written
            // before this (and by anything else).
            . '<a:extLst><a:ext uri="' . self::MONO_FONT_EXT_URI . '">'
            . '<ds:monoFont xmlns:ds="' . self::NS_DARK_SLIDE . '" typeface="' . $mono . '"/>'
            . '</a:ext></a:extLst>'
            . '</a:theme>';
    }

    private function buildSlideMaster(): string
    {
        return Xml::declaration()
            . '<p:sldMaster xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld><p:bg><p:bgRef idx="1001"><a:schemeClr val="bg1"/></p:bgRef></p:bg>'
            . '<p:spTree>'
            . '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '</p:spTree>'
            . '</p:cSld>'
            . '<p:clrMap bg1="lt1" tx1="dk1" bg2="lt2" tx2="dk2" accent1="accent1" accent2="accent2" accent3="accent3" accent4="accent4" accent5="accent5" accent6="accent6" hlink="hlink" folHlink="folHlink"/>'
            . '<p:sldLayoutIdLst>' . $this->buildSlideLayoutIdLst() . '</p:sldLayoutIdLst>'
            . '<p:txStyles>'
            . '<p:titleStyle><a:lvl1pPr algn="ctr"><a:defRPr sz="4400"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill></a:defRPr></a:lvl1pPr></p:titleStyle>'
            . '<p:bodyStyle><a:lvl1pPr><a:defRPr sz="2400"><a:solidFill><a:schemeClr val="tx1"/></a:solidFill></a:defRPr></a:lvl1pPr></p:bodyStyle>'
            . '<p:otherStyle/>'
            . '</p:txStyles>'
            . '</p:sldMaster>';
    }

    /**
     * Build the master's `<p:sldLayoutId>` entries — one per layout, each
     * pointing at its rels (`rId1`..`rIdN`); the theme rel comes last.
     */
    private function buildSlideLayoutIdLst(): string
    {
        $out = '';
        foreach (self::LAYOUT_ORDER as $idx => $_) {
            $n = $idx + 1;
            $id = 2147483648 + $n; // master uses 2147483648; layouts follow
            $out .= '<p:sldLayoutId id="' . $id . '" r:id="rId' . $n . '"/>';
        }

        return $out;
    }

    private function buildSlideMasterRels(): string
    {
        $rels = '';
        foreach (self::LAYOUT_ORDER as $idx => $_) {
            $n = $idx + 1;
            $rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout' . $n . '.xml"/>';
        }
        $themeRid = 'rId' . (count(self::LAYOUT_ORDER) + 1);
        $rels .= '<Relationship Id="' . $themeRid . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/theme" Target="../theme/theme1.xml"/>';

        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    /**
     * Map a deck `slide.layout` name to its 1-based slideLayoutN number.
     * Unknown / missing layouts fall back to `blank` (layout 1).
     */
    private function layoutNumberFor(?string $layout): int
    {
        if ($layout === null) {
            return 1;
        }
        $idx = array_search($layout, self::LAYOUT_ORDER, true);

        return $idx === false ? 1 : $idx + 1;
    }

    /**
     * Map a deck layout name to the closest OOXML slide-layout `type=`.
     * The geometry is irrelevant here — elements are placed absolutely on
     * the slide — but the type lets PowerPoint's "Reset" / layout picker
     * recognise the slide's role.
     */
    private function layoutTypeFor(string $layout): string
    {
        return match ($layout) {
            'title' => 'title',
            'title-content' => 'obj',
            'two-column' => 'twoObj',
            'section-divider' => 'secHead',
            'image-text', 'text-image' => 'picTx',
            'quote' => 'obj',
            default => 'blank',
        };
    }

    /**
     * Build one slideLayout part. Layouts ship empty shape trees — DarkSlide
     * places every element absolutely on the slide itself, so layouts exist
     * purely to give PowerPoint the right theme/reset affordance and a
     * recognisable layout `type`.
     */
    private function buildSlideLayout(string $layout): string
    {
        $type = $this->layoutTypeFor($layout);
        $name = Xml::attr(ucwords(str_replace('-', ' ', $layout)));

        return Xml::declaration()
            . '<p:sldLayout xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" '
            . 'type="' . $type . '" preserve="1">'
            . '<p:cSld name="' . $name . '">'
            . '<p:spTree>'
            . '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '</p:spTree>'
            . '</p:cSld>'
            . '<p:clrMapOvr><a:masterClrMapping/></p:clrMapOvr>'
            . '</p:sldLayout>';
    }

    private function buildSlideLayoutRels(): string
    {
        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideMaster" Target="../slideMasters/slideMaster1.xml"/>'
            . '</Relationships>';
    }

    // ─── Per-slide rendering ──────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $slide
     */
    private function buildSlideXml(array $slide, int $slideNumber, array $deck = []): string
    {
        $elements = $slide['elements'] ?? [];
        // Z-order: elements without `z` keep their array order; explicit z overrides.
        usort($elements, function ($a, $b) {
            return ($a['z'] ?? -1) <=> ($b['z'] ?? -1);
        });

        $shapeId = 2; // 1 is reserved for the slide's nvGrpSpPr
        $shapeTreeXml = '';
        $slideRels = []; // collected for the slide's _rels file

        $bg = $this->buildBackground($slide['background'] ?? null, $slideNumber, $slideRels);

        // Builds collected for the `<p:timing>` tree: each animated element
        // paired with the shape id actually assigned to its `<p:cNvPr>`. We
        // capture the id here (rather than recomputing it) so the timing tree's
        // `<p:spTgt spid>` always matches the emitted shape, even as the
        // shape-id counter skips elements that render to nothing.
        $animatedBuilds = [];

        foreach ($elements as $arrayIndex => $element) {
            if (!is_array($element) || !isset($element['type'])) {
                continue;
            }
            if (!empty($element['hidden'])) {
                continue;
            }
            [$xml, $rels] = $this->buildElementXml($element, $shapeId, $slideNumber);
            if ($xml === '') {
                continue;
            }
            $shapeTreeXml .= $xml;
            $slideRels = array_merge($slideRels, $rels);

            if (isset($element['animation']) && is_array($element['animation']) && isset($element['animation']['effect'])) {
                // "By paragraph" builds only make sense for text elements: we
                // count the paragraphs the SAME way buildTextBody() splits the
                // content into `<a:p>` (a plain explode on "\n"), so paragraph
                // index i in the timing tree lines up with `<a:p>` index i in
                // the emitted `<p:txBody>`. Anything else (non-text, or text
                // without byParagraph) keeps a null paragraph count → one
                // whole-shape build node, exactly as before.
                $paragraphCount = null;
                if (
                    ($element['type'] ?? null) === 'text'
                    && !empty($element['animation']['byParagraph'])
                ) {
                    $paragraphCount = count(explode("\n", self::newlines((string) ($element['content'] ?? ''))));
                }

                $animatedBuilds[] = [
                    'shapeId' => $shapeId,
                    'arrayIndex' => $arrayIndex,
                    'animation' => $element['animation'],
                    'paragraphCount' => $paragraphCount,
                ];
            }

            $shapeId++;
        }

        // Persist the rels for buildSlideRels() to merge with the notes rel.
        $this->pendingSlideRels[$slideNumber] = $slideRels;

        $transition = $this->buildTransition($slide['transition'] ?? null, $deck['theme']['defaultTransition'] ?? null);
        $timing = $this->buildTiming($animatedBuilds);

        // CT_Slide child order is cSld, clrMapOvr, transition, timing — so the
        // timing node must come LAST, after any transition.
        return Xml::declaration()
            . '<p:sld xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld>'
            . $bg
            . '<p:spTree>'
            . '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . $shapeTreeXml
            . '</p:spTree>'
            . '</p:cSld>'
            . $transition
            . $timing
            . '</p:sld>';
    }

    /** Accumulated per-slide rels keyed by 1-based slide number. */
    private array $pendingSlideRels = [];

    /**
     * Build the `<p:transition>` for a slide. Maps the deck's terse
     * transition spec to drawingML transition effects:
     *
     *   fade  → `<p:fade/>`
     *   slide → `<p:push dir="l|r|u|d"/>` (a directional push)
     *   zoom  → `<p:circle/>` (an iris grow-from-centre — PowerPoint has no
     *           native zoom slide transition; the legacy `<p:zoom>` was dropped
     *           from the render engine, so circle is the closest effect that
     *           actually animates)
     *   none / unknown → omitted entirely
     *
     * A stated `duration` (ms) is written as PowerPoint's exact one, and as a
     * speed (`spd`) for programs that do not know that: >=700 → slow,
     * <=250 → fast, otherwise med. When the slide has no transition the
     * deck-level `theme.defaultTransition` is used as a fallback.
     *
     * @param  mixed  $transition  the slide's `transition` spec, if any
     * @param  mixed  $fallback  the deck's `theme.defaultTransition`, if any
     */
    private function buildTransition(mixed $transition, mixed $fallback): string
    {
        $spec = is_array($transition) ? $transition : null;
        if (($spec['kind'] ?? null) === null) {
            $spec = is_array($fallback) ? $fallback : null;
        }
        if ($spec === null) {
            return '';
        }

        $kind = is_string($spec['kind'] ?? null) ? strtolower((string) $spec['kind']) : 'none';
        if ($kind === 'none' || !in_array($kind, Schema::SLIDE_TRANSITION_KINDS, true)) {
            return '';
        }

        $spd = $this->transitionSpeed($spec['duration'] ?? null);

        $effect = match ($kind) {
            'fade' => '<p:fade/>',
            'slide' => '<p:push dir="' . $this->transitionDirection($spec['direction'] ?? null) . '"/>',
            // No native zoom transition survives in modern PowerPoint; an iris
            // circle grow-from-centre is the closest effect that animates.
            'zoom' => '<p:circle/>',
            default => '',
        };
        if ($effect === '') {
            return '';
        }

        $plain = '<p:transition spd="' . $spd . '">' . $effect . '</p:transition>';
        $ms = is_numeric($spec['duration'] ?? null) ? round((float) $spec['duration']) : -1.0;
        if ($ms < 0 || $ms > 2147483647) {
            return $plain;
        }

        // The exact time is an addition of PowerPoint 2010, and the format wants
        // such a thing offered beside a version without it.
        return '<mc:AlternateContent xmlns:mc="http://schemas.openxmlformats.org/markup-compatibility/2006">'
            . '<mc:Choice xmlns:p14="http://schemas.microsoft.com/office/powerpoint/2010/main" Requires="p14">'
            . '<p:transition spd="' . $spd . '" p14:dur="' . (int) $ms . '">' . $effect . '</p:transition></mc:Choice>'
            . '<mc:Fallback>' . $plain . '</mc:Fallback></mc:AlternateContent>';
    }

    /** Derive PPTX transition speed (`spd`) from a duration in milliseconds. */
    private function transitionSpeed(mixed $duration): string
    {
        if (!is_numeric($duration)) {
            return 'med';
        }
        $ms = (float) $duration;
        if ($ms >= 700) {
            return 'slow';
        }
        if ($ms <= 250) {
            return 'fast';
        }

        return 'med';
    }

    /**
     * Map a deck transition direction to a push direction (`l` / `r` / `u` /
     * `d`). `dir` names the way the slide MOVES, the deck's left and right the
     * side it comes from. Defaults to `l` (from the right).
     */
    private function transitionDirection(mixed $direction): string
    {
        return match (is_string($direction) ? strtolower($direction) : '') {
            'left' => 'r',
            'up' => 'u',
            'down' => 'd',
            default => 'l', // right
        };
    }

    // ─── Element entrance animations (`<p:timing>`) ───────────────────────────

    /** drawingML `<p:cTn>` id counter, reset per slide timing tree. */
    private int $tnId = 0;

    /**
     * Build the slide's `<p:timing>` tree from the animated builds captured
     * while emitting the shape tree. Returns '' when there are no animations
     * (so non-animated slides emit no timing node at all).
     *
     * The shape of the tree mirrors what PowerPoint authors when you add
     * entrance effects, and the build grouping mirrors fancy-slides'
     * `buildSteps()`:
     *
     *   - Animated builds are stable-sorted by `(order ?? 0)` then array index.
     *   - A "by paragraph" text build (captured with a non-null
     *     `paragraphCount`) is expanded in place into ONE sub-build per
     *     paragraph, each scoped to a single `<a:p>` via a paragraph-range
     *     target. The element's FIRST paragraph keeps the element's trigger
     *     (relative to prior builds); every later paragraph becomes its own
     *     `on-click` step (one line per click). Non-byParagraph builds expand
     *     to a single whole-shape sub-build (`paragraph = null`), unchanged.
     *   - The first sub-build and every `on-click` sub-build start a NEW click
     *     step (its step `<p:cTn>` waits on `<p:cond delay="indefinite"/>`).
     *   - `with-prev` attaches to the current step's par with begin delay 0.
     *   - `after-prev` attaches with begin delay = the previous build's
     *     duration (so it starts when the previous build finishes).
     *
     * Tree skeleton:
     *   <p:timing><p:tnLst>
     *     <p:par><p:cTn nodeType="tmRoot">
     *       <p:childTnLst><p:seq concurrent="1" nextAc="seek" nodeType="mainSeq">
     *         <p:cTn nodeType="mainSeq"><p:childTnLst>
     *           <p:par> ... one per click step ... </p:par>
     *         </p:childTnLst></p:cTn>
     *         <p:prevCondLst>/<p:nextCondLst> (click advance)
     *       </p:seq></p:childTnLst>
     *     </p:cTn></p:par>
     *   </p:tnLst></p:timing>
     *
     * @param  list<array{shapeId: int, arrayIndex: int, animation: array<string, mixed>, paragraphCount?: int|null}>  $builds
     */
    private function buildTiming(array $builds): string
    {
        if ($builds === []) {
            return '';
        }

        // Stable sort by (order ?? 0) then original array index.
        usort($builds, static function (array $a, array $b): int {
            $ao = isset($a['animation']['order']) && is_numeric($a['animation']['order']) ? (float) $a['animation']['order'] : 0.0;
            $bo = isset($b['animation']['order']) && is_numeric($b['animation']['order']) ? (float) $b['animation']['order'] : 0.0;
            if ($ao !== $bo) {
                return $ao <=> $bo;
            }

            return $a['arrayIndex'] <=> $b['arrayIndex'];
        });

        // Expand each element-level build into the sub-builds that actually
        // contribute timing nodes. A whole-shape build → one sub-build
        // (`paragraph = null`). A by-paragraph text build → one sub-build per
        // paragraph (`paragraph = 0..N-1`), each targeting a single `<a:p>`.
        // The element's first paragraph keeps its trigger so it slots into the
        // sequence where `order` placed it; every later paragraph is forced to
        // its own `on-click` step (one line revealed per click).
        /** @var list<array{shapeId: int, arrayIndex: int, animation: array<string, mixed>, paragraph: int|null}> $subBuilds */
        $subBuilds = [];
        foreach ($builds as $build) {
            $paragraphCount = $build['paragraphCount'] ?? null;
            if ($paragraphCount === null || $paragraphCount <= 1) {
                // Whole-shape build, OR a by-paragraph element with a single
                // paragraph (no point splitting): keep one node. A single
                // paragraph still scopes to its `<a:p>` when byParagraph is set.
                $subBuilds[] = [
                    'shapeId' => $build['shapeId'],
                    'arrayIndex' => $build['arrayIndex'],
                    'animation' => $build['animation'],
                    'paragraph' => $paragraphCount === null ? null : 0,
                ];

                continue;
            }

            for ($i = 0; $i < $paragraphCount; $i++) {
                $animation = $build['animation'];
                if ($i > 0) {
                    // Subsequent lines each get their own click.
                    $animation['trigger'] = 'on-click';
                }
                $subBuilds[] = [
                    'shapeId' => $build['shapeId'],
                    'arrayIndex' => $build['arrayIndex'],
                    'animation' => $animation,
                    'paragraph' => $i,
                ];
            }
        }

        // Group into click steps.
        /** @var list<list<array{shapeId: int, arrayIndex: int, animation: array<string, mixed>, paragraph: int|null}>> $steps */
        $steps = [];
        foreach ($subBuilds as $build) {
            $trigger = $this->animationTrigger($build['animation']['trigger'] ?? null);
            if ($steps === [] || $trigger === 'on-click') {
                $steps[] = [$build];
            } else {
                $steps[count($steps) - 1][] = $build;
            }
        }

        $this->tnId = 1; // tmRoot takes id 1 conventionally
        $rootId = $this->tnId++;

        // Entrance builds (presetClass="entr") make PowerPoint pre-hide their
        // targets before the first paint, so NO separate load-time hide node is
        // emitted — that approach flashed (the slide painted, then the hide ran
        // a frame later). Each build's visibility `<p:set>` reveals its target
        // when it fires; by-paragraph builds keep their pRg-scoped reveal.
        $stepPars = '';
        foreach ($steps as $step) {
            $stepPars .= $this->buildStepPar($step);
        }

        $mainSeqId = $this->tnId++;

        return '<p:timing>'
            . '<p:tnLst>'
            . '<p:par>'
            . '<p:cTn id="' . $rootId . '" dur="indefinite" restart="never" nodeType="tmRoot">'
            . '<p:childTnLst>'
            . '<p:seq concurrent="1" nextAc="seek">'
            . '<p:cTn id="' . $mainSeqId . '" dur="indefinite" nodeType="mainSeq">'
            . '<p:childTnLst>'
            . $stepPars
            . '</p:childTnLst>'
            . '</p:cTn>'
            . '<p:prevCondLst><p:cond evt="onPrev" delay="0"><p:tgtEl><p:sldTgt/></p:tgtEl></p:cond></p:prevCondLst>'
            . '<p:nextCondLst><p:cond evt="onNext" delay="0"><p:tgtEl><p:sldTgt/></p:tgtEl></p:cond></p:nextCondLst>'
            . '</p:seq>'
            . '</p:childTnLst>'
            . '</p:cTn>'
            . '</p:par>'
            . '</p:tnLst>'
            . '</p:timing>';
    }

    /**
     * Build the `<p:tgtEl>` for an entrance behavior. When `$paragraph` is
     * null the whole shape is targeted (`<p:spTgt spid="N"/>`); when it is a
     * paragraph index the target is scoped to that single `<a:p>` via a
     * paragraph range (`st = end = i` selects exactly paragraph i):
     *
     *   <p:tgtEl><p:spTgt spid="N"><p:txEl><p:pRg st="i" end="i"/></p:txEl></p:spTgt></p:tgtEl>
     *
     * The paragraph index matches `<a:p>` index i in the shape's `<p:txBody>`
     * because both come from the same `explode("\n", content)` split.
     */
    private function buildTargetEl(int $spid, ?int $paragraph): string
    {
        if ($paragraph === null) {
            return '<p:tgtEl><p:spTgt spid="' . $spid . '"/></p:tgtEl>';
        }

        return '<p:tgtEl><p:spTgt spid="' . $spid . '">'
            . '<p:txEl><p:pRg st="' . $paragraph . '" end="' . $paragraph . '"/></p:txEl>'
            . '</p:spTgt></p:tgtEl>';
    }

    /**
     * Build one click-step `<p:par>`. The step `<p:cTn>` waits for a click
     * (`<p:cond delay="indefinite"/>`); each build inside fires according to
     * its trigger. The lead build keeps its own delay; `with-prev` followers
     * start with the lead (delay 0 + own), `after-prev` followers start after
     * the lead's duration.
     *
     * @param  list<array{shapeId: int, arrayIndex: int, animation: array<string, mixed>, paragraph: int|null}>  $step
     */
    private function buildStepPar(array $step): string
    {
        $lead = $step[0];
        $leadDelay = $this->animationDelay($lead['animation']);
        $leadDuration = $this->animationDuration($lead['animation']);

        $childTns = '';
        foreach ($step as $i => $build) {
            if ($i === 0) {
                $begin = $leadDelay;
            } else {
                $trigger = $this->animationTrigger($build['animation']['trigger'] ?? null);
                // with-prev → simultaneous with the lead; after-prev → after it.
                $base = $trigger === 'after-prev' ? $leadDelay + $leadDuration : $leadDelay;
                $begin = $base + $this->animationDelay($build['animation']);
            }
            $childTns .= $this->buildEffectPar($build, $begin);
        }

        $stepId = $this->tnId++;

        return '<p:par>'
            . '<p:cTn id="' . $stepId . '" fill="hold">'
            . '<p:stCondLst><p:cond delay="indefinite"/></p:stCondLst>'
            . '<p:childTnLst>'
            . $childTns
            . '</p:childTnLst>'
            . '</p:cTn>'
            . '</p:par>';
    }

    /**
     * Build the effect `<p:par>` for a single build: a wrapper par that begins
     * after `$begin` ms, containing the visibility `<p:set>` (hidden→visible)
     * plus the effect node (`<p:animEffect>` / `<p:anim>`), all targeting the
     * build's shape id.
     *
     * @param  array{shapeId: int, arrayIndex: int, animation: array<string, mixed>, paragraph: int|null}  $build
     * @param  int  $beginMs  begin offset for the effect, in milliseconds
     */
    private function buildEffectPar(array $build, int $beginMs): string
    {
        $spid = $build['shapeId'];
        $paragraph = $build['paragraph'];
        $animation = $build['animation'];
        $effect = $this->animationEffect($animation['effect'] ?? null);
        $duration = $this->animationDuration($animation);
        $direction = $this->animationDirection($animation['direction'] ?? null);

        $wrapId = $this->tnId++;

        // The wrapper par begins (relative to its parent click step) after
        // `$beginMs`. PowerPoint expresses this as a `<p:cond delay="...">`.
        $stCond = '<p:stCondLst><p:cond delay="' . max(0, $beginMs) . '"/></p:stCondLst>';

        $effectXml = match ($effect) {
            'fly-in' => $this->buildFlyInEffect($spid, $duration, $direction, $paragraph),
            'zoom' => $this->buildZoomEffect($spid, $duration, $paragraph),
            'wipe' => $this->buildWipeEffect($spid, $duration, $direction, $paragraph),
            default => $this->buildFadeEffect($spid, $duration, $paragraph),
        };

        // `presetClass="entr"` is what tells PowerPoint this is an ENTRANCE —
        // it pre-hides the target before the first paint, so the shape never
        // flashes visible at slide load. The visibility `<p:set>` inside the
        // effect then reveals it when the build fires. (No separate load-time
        // hide node is emitted — that approach flashed.)
        $presetId = $this->animationPresetId($effect);

        return '<p:par>'
            . '<p:cTn id="' . $wrapId . '" presetID="' . $presetId . '" presetClass="entr" presetSubtype="0" fill="hold">'
            . $stCond
            . '<p:childTnLst>'
            . $effectXml
            . '</p:childTnLst>'
            . '</p:cTn>'
            . '</p:par>';
    }

    /**
     * Map an entrance effect to its PowerPoint preset id (used alongside
     * `presetClass="entr"` so PowerPoint recognises the build as an entrance
     * and pre-hides the target). Appear=1, Fly In=2, Fade=10, Wipe=22, Zoom=23.
     */
    private function animationPresetId(string $effect): int
    {
        return match ($effect) {
            'fly-in' => 2,
            'wipe' => 22,
            'zoom' => 23,
            default => 10, // fade
        };
    }

    /**
     * The visibility `<p:set>` that flips `style.visibility` to `visible` at
     * the start of an entrance. Paired (in the shape's pre-build state) with a
     * `<p:set>` to `hidden`, this is how PowerPoint keeps a not-yet-built
     * element invisible until its build fires.
     */
    private function buildVisibilitySet(int $spid, ?int $paragraph = null): string
    {
        $id = $this->tnId++;

        return '<p:set>'
            . '<p:cBhvr>'
            . '<p:cTn id="' . $id . '" dur="1" fill="hold">'
            . '<p:stCondLst><p:cond delay="0"/></p:stCondLst>'
            . '</p:cTn>'
            . $this->buildTargetEl($spid, $paragraph)
            . '<p:attrNameLst><p:attrName>style.visibility</p:attrName></p:attrNameLst>'
            . '</p:cBhvr>'
            . '<p:to><p:strVal val="visible"/></p:to>'
            . '</p:set>';
    }

    /**
     * `fade` entrance — a visibility set plus `<p:animEffect transition="in"
     * filter="fade">` over the build duration. When `$paragraph` is set the
     * effect is scoped to that single `<a:p>` rather than the whole shape.
     */
    private function buildFadeEffect(int $spid, int $durationMs, ?int $paragraph = null): string
    {
        $set = $this->buildVisibilitySet($spid, $paragraph);
        $id = $this->tnId++;

        $effect = '<p:animEffect transition="in" filter="fade">'
            . '<p:cBhvr>'
            . '<p:cTn id="' . $id . '" dur="' . $durationMs . '"/>'
            . $this->buildTargetEl($spid, $paragraph)
            . '</p:cBhvr>'
            . '</p:animEffect>';

        return $set . $effect;
    }

    /**
     * `fly-in` entrance — a visibility set plus a `<p:anim>` translating the
     * shape from off-slide (per `direction`) to its final position. Offsets are
     * expressed as fractions of the slide (`ppt_x` / `ppt_y` are 0..1), so a
     * from-value of `-#ppt_w` (i.e. one shape-width left) slides it in from
     * the left edge. PowerPoint's stock fly-in uses ±0.5 of the slide; we
     * follow that for a comparable distance. When `$paragraph` is set the
     * effect is scoped to that single `<a:p>` rather than the whole shape.
     */
    private function buildFlyInEffect(int $spid, int $durationMs, string $direction, ?int $paragraph = null): string
    {
        $set = $this->buildVisibilitySet($spid, $paragraph);

        // from → to over ppt_x / ppt_y (slide-fraction coordinates of the
        // shape's centre). The shape's final centre is "#ppt_x"/"#ppt_y"; we
        // start it a half-slide off in the chosen direction.
        [$attr, $fromExpr, $toExpr] = match ($direction) {
            'right' => ['ppt_x', '1+#ppt_w/2', '#ppt_x'],
            'up' => ['ppt_y', '1+#ppt_h/2', '#ppt_y'], // moving up, so from the bottom
            'down' => ['ppt_y', '0-#ppt_h/2', '#ppt_y'],
            default => ['ppt_x', '0-#ppt_w/2', '#ppt_x'], // left
        };

        $id = $this->tnId++;

        $anim = '<p:anim calcmode="lin" valueType="num">'
            . '<p:cBhvr additive="base">'
            . '<p:cTn id="' . $id . '" dur="' . $durationMs . '" fill="hold"/>'
            . $this->buildTargetEl($spid, $paragraph)
            . '<p:attrNameLst><p:attrName>' . $attr . '</p:attrName></p:attrNameLst>'
            . '</p:cBhvr>'
            . '<p:tavLst>'
            . '<p:tav tm="0"><p:val><p:strVal val="' . $fromExpr . '"/></p:val></p:tav>'
            . '<p:tav tm="100000"><p:val><p:strVal val="' . $toExpr . '"/></p:val></p:tav>'
            . '</p:tavLst>'
            . '</p:anim>';

        return $set . $anim;
    }

    /**
     * `zoom` entrance — PowerPoint's "Zoom" is a scale-up from a point paired
     * with a fade. A generic `<p:anim>` on `ppt_w`/`ppt_h` is NOT rendered as a
     * grow (it pops); the dedicated `<p:animScale>` behavior is. We run a fade
     * (`<p:animEffect>`) concurrently so it grows AND fades in. When
     * `$paragraph` is set the effect is scoped to that single `<a:p>` rather
     * than the whole shape.
     */
    private function buildZoomEffect(int $spid, int $durationMs, ?int $paragraph = null): string
    {
        $set = $this->buildVisibilitySet($spid, $paragraph);
        $fadeId = $this->tnId++;
        $scaleId = $this->tnId++;

        $fade = '<p:animEffect transition="in" filter="fade">'
            . '<p:cBhvr>'
            . '<p:cTn id="' . $fadeId . '" dur="' . $durationMs . '"/>'
            . $this->buildTargetEl($spid, $paragraph)
            . '</p:cBhvr>'
            . '</p:animEffect>';

        // Scale from a point (0%) to full size (100%). x/y in thousandths-of-percent.
        $scale = '<p:animScale>'
            . '<p:cBhvr>'
            . '<p:cTn id="' . $scaleId . '" dur="' . $durationMs . '" fill="hold"/>'
            . $this->buildTargetEl($spid, $paragraph)
            . '</p:cBhvr>'
            . '<p:from x="0" y="0"/>'
            . '<p:to x="100000" y="100000"/>'
            . '</p:animScale>';

        return $set . $fade . $scale;
    }

    /**
     * `wipe` entrance — a visibility set plus `<p:animEffect transition="in"
     * filter="wipe(...)">` keyed to `direction`. The filter names the edge the
     * wipe starts from, and up starts from the bottom edge. When `$paragraph` is set the effect is scoped to that
     * single `<a:p>` rather than the whole shape.
     */
    private function buildWipeEffect(int $spid, int $durationMs, string $direction, ?int $paragraph = null): string
    {
        $set = $this->buildVisibilitySet($spid, $paragraph);

        $filter = match ($direction) {
            'right' => 'wipe(right)',
            'up' => 'wipe(down)',
            'down' => 'wipe(up)',
            default => 'wipe(left)', // left
        };

        $id = $this->tnId++;

        $effect = '<p:animEffect transition="in" filter="' . $filter . '">'
            . '<p:cBhvr>'
            . '<p:cTn id="' . $id . '" dur="' . $durationMs . '"/>'
            . $this->buildTargetEl($spid, $paragraph)
            . '</p:cBhvr>'
            . '</p:animEffect>';

        return $set . $effect;
    }

    /** Normalise the animation effect name; unknown effects fall back to fade. */
    private function animationEffect(mixed $effect): string
    {
        $name = is_string($effect) ? strtolower($effect) : '';

        return in_array($name, Schema::ANIMATION_EFFECTS, true) ? $name : 'fade';
    }

    /** Normalise the animation trigger; defaults to on-click. */
    private function animationTrigger(mixed $trigger): string
    {
        $name = is_string($trigger) ? strtolower($trigger) : '';

        return in_array($name, Schema::ANIMATION_TRIGGERS, true) ? $name : 'on-click';
    }

    /** Normalise the animation direction; defaults to left. */
    private function animationDirection(mixed $direction): string
    {
        $name = is_string($direction) ? strtolower($direction) : '';

        return in_array($name, Schema::ANIMATION_DIRECTIONS, true) ? $name : 'left';
    }

    /**
     * Resolve a build's duration in milliseconds (default 500, clamped >= 1 so
     * `<p:cTn dur>` is always a positive number PowerPoint accepts).
     *
     * @param  array<string, mixed>  $animation
     */
    private function animationDuration(array $animation): int
    {
        $duration = isset($animation['duration']) && is_numeric($animation['duration'])
            ? (int) round((float) $animation['duration'])
            : Schema::ANIMATION_DEFAULT_DURATION_MS;

        return max(1, $duration);
    }

    /**
     * Resolve a build's begin delay in milliseconds (default 0, clamped >= 0).
     *
     * @param  array<string, mixed>  $animation
     */
    private function animationDelay(array $animation): int
    {
        $delay = isset($animation['delay']) && is_numeric($animation['delay'])
            ? (int) round((float) $animation['delay'])
            : 0;

        return max(0, $delay);
    }

    /**
     * Build the slide background XML. Three shapes are supported:
     *
     *   `image`    — CSS `url()` or path; embeds the binary as a media
     *                relationship + `<p:blipFill>`.
     *   `gradient` — CSS-style `linear-gradient(...)` parsed into PPTX
     *                `<a:gradFill>` with stops; angles converted to
     *                drawingML's 60,000ths-of-a-degree units.
     *   `color`    — solid fill (fallback when nothing else matches).
     *
     * @param  array<string, mixed>  $bg
     * @param  int  $slideNumber  used to keep media rel ids unique
     * @param  list<array{id: string, type: string, target: string}>  $rels  populated when a background image is embedded
     */
    private function buildBackground(mixed $bg, int $slideNumber, array &$rels): string
    {
        if (!is_array($bg)) {
            return '';
        }

        if (isset($bg['image']) && is_string($bg['image']) && $bg['image'] !== '') {
            $embed = $this->stageMedia($bg['image'], $slideNumber);
            if ($embed !== null) {
                $rels[] = [
                    'id' => $embed['relId'],
                    'type' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
                    'target' => $embed['target'],
                ];

                return '<p:bg><p:bgPr>'
                    . '<a:blipFill dpi="0" rotWithShape="1"><a:blip r:embed="' . $embed['relId'] . '"/><a:srcRect/><a:stretch><a:fillRect/></a:stretch></a:blipFill>'
                    . '<a:effectLst/></p:bgPr></p:bg>';
            }
            // Fall through to gradient / color when the image couldn't be staged.
        }

        if (isset($bg['gradient']) && is_string($bg['gradient'])) {
            $grad = $this->parseGradient($bg['gradient']);
            if ($grad !== null) {
                return '<p:bg><p:bgPr>' . $grad . '<a:effectLst/></p:bgPr></p:bg>';
            }
        }

        if (isset($bg['color']) && is_string($bg['color'])) {
            [$hex, $alpha] = Color::parse($bg['color']);

            return '<p:bg><p:bgPr><a:solidFill><a:srgbClr val="' . $hex . '"><a:alpha val="' . $alpha . '"/></a:srgbClr></a:solidFill><a:effectLst/></p:bgPr></p:bg>';
        }

        return '';
    }

    /**
     * Parse a CSS-style `linear-gradient(...)` string into a PPTX
     * `<a:gradFill>` block. Supports angle-or-direction + 2+ stops; falls
     * back to null when the input doesn't look like a CSS gradient.
     *
     * Examples that parse:
     *   linear-gradient(135deg, #fef3c7 0%, #fce7f3 100%)
     *   linear-gradient(to right, #ff0000, #00ff00)
     *   linear-gradient(#000, #fff)
     */
    private function parseGradient(string $css): ?string
    {
        $css = trim($css);
        // Neither this nor the stop below may have two ways to share out one run of spaces: that is quadratic.
        if (!preg_match('/^linear-gradient\((.+)\)\s*(?:;\s*)?$/i', $css, $m)) {
            return null;
        }
        $args = $m[1];

        // Split top-level commas (rgba() inside stops contains commas too).
        $parts = $this->splitTopLevelCommas($args);
        if (count($parts) < 2) {
            return null;
        }

        // Direction is optional. It's the first part iff it doesn't look
        // like a color stop.
        $angleDeg = 90.0; // CSS default — top to bottom
        $first = trim($parts[0]);
        $directionLike = preg_match('/^(?:to\s+|[-+]?[0-9.]+(?:deg|rad|turn|grad)?\s*$)/i', $first) === 1;
        if ($directionLike) {
            $angleDeg = $this->parseGradientDirection($first);
            array_shift($parts);
        }

        // Remaining parts are stops: "color [position]"
        $stops = [];
        $count = count($parts);
        foreach ($parts as $i => $part) {
            $part = trim($part);
            // Pull off the trailing position (e.g. "50%" or "0.5"); the rest is the color.
            if (preg_match('/^(.*\S)\s+([0-9.]+%?)\s*$/', $part, $sm)) {
                $colorStr = $sm[1];
                $posStr = $sm[2];
                if (str_ends_with($posStr, '%')) {
                    $pos = (float) rtrim($posStr, '%') / 100;
                } else {
                    $pos = (float) $posStr;
                }
            } else {
                $colorStr = $part;
                $pos = $count <= 1 ? 0.0 : $i / ($count - 1);
            }
            [$hex, ] = Color::parse($colorStr);
            $stops[] = ['hex' => $hex, 'pos' => max(0.0, min(1.0, $pos))];
        }

        $gsList = '';
        foreach ($stops as $stop) {
            $pos1000 = (int) round($stop['pos'] * 100000);
            $gsList .= '<a:gs pos="' . $pos1000 . '"><a:srgbClr val="' . $stop['hex'] . '"/></a:gs>';
        }

        // PPTX angles are in 60000ths of a degree, measured clockwise from
        // east (so CSS 0deg=top becomes PPTX 270deg). CSS is clockwise from
        // north → PPTX is clockwise from east; subtract 90 + clamp.
        $pptxAngle = (int) round(($angleDeg - 90) * 60000);
        $pptxAngle = (($pptxAngle % (360 * 60000)) + (360 * 60000)) % (360 * 60000);

        return '<a:gradFill flip="none" rotWithShape="1">'
            . '<a:gsLst>' . $gsList . '</a:gsLst>'
            . '<a:lin ang="' . $pptxAngle . '" scaled="0"/>'
            . '</a:gradFill>';
    }

    /**
     * Split a comma-separated argument list while respecting parentheses.
     * Used so `rgb(255, 0, 0)` inside a gradient stop doesn't get cut up.
     *
     * @return list<string>
     */
    private function splitTopLevelCommas(string $s): array
    {
        $out = [];
        $depth = 0;
        $buf = '';
        $len = strlen($s);
        for ($i = 0; $i < $len; $i++) {
            $c = $s[$i];
            if ($c === '(') {
                $depth++;
                $buf .= $c;
            } elseif ($c === ')') {
                $depth = max(0, $depth - 1);
                $buf .= $c;
            } elseif ($c === ',' && $depth === 0) {
                $out[] = $buf;
                $buf = '';
            } else {
                $buf .= $c;
            }
        }
        if ($buf !== '') {
            $out[] = $buf;
        }

        return $out;
    }

    /**
     * Convert a CSS gradient direction (`135deg`, `to right`, `to top left`)
     * into a CSS-clockwise angle in degrees, 0 = up.
     */
    private function parseGradientDirection(string $dir): float
    {
        $dir = trim($dir);
        if (preg_match('/^([-+]?[0-9.]+)deg$/i', $dir, $m)) {
            return (float) $m[1];
        }
        if (preg_match('/^([-+]?[0-9.]+)rad$/i', $dir, $m)) {
            return ((float) $m[1]) * 180 / M_PI;
        }
        if (preg_match('/^([-+]?[0-9.]+)turn$/i', $dir, $m)) {
            return ((float) $m[1]) * 360;
        }
        return match (strtolower($dir)) {
            'to top' => 0,
            'to top right' => 45,
            'to right' => 90,
            'to bottom right' => 135,
            'to bottom' => 180,
            'to bottom left' => 225,
            'to left' => 270,
            'to top left' => 315,
            default => 180, // top→bottom (CSS default)
        };
    }

    /**
     * Build a single element's shape XML + any relationships it needs.
     *
     * @param  array<string, mixed>  $element
     * @return array{0: string, 1: list<array{id: string, type: string, target: string}>}
     */
    private function buildElementXml(array $element, int $shapeId, int $slideNumber): array
    {
        $rels = [];

        // Composites are authoring sugar: they become an ordinary `table`
        // element here, before anything is serialised. See Table\Composites.
        if (Composites::isComposite($element['type'] ?? null)) {
            $element = Composites::expand($element, $this->deckTheme);
        }

        $xml = match ($element['type']) {
            'text' => $this->buildTextShape($element, $shapeId),
            'image' => $this->buildImageShape($element, $shapeId, $slideNumber, $rels),
            'shape' => $this->buildShape($element, $shapeId),
            'code' => $this->buildCodeShape($element, $shapeId),
            'chart' => $this->buildChart($element, $shapeId, $slideNumber, $rels),
            'table' => $this->buildTable($element, $shapeId),
            'embed' => $this->buildPlaceholder('[embed: ' . (string) ($element['src'] ?? '') . ']', $element, $shapeId),
            default => '',
        };

        // Whole-element hyperlink — inject an <a:hlinkClick> into the shape's
        // <p:cNvPr> and register an external relationship. Mirrors the
        // fancy-slides ElementBase.href click target.
        $xml = $this->applyHyperlink($xml, $element, $shapeId, $rels);

        return [$xml, $rels];
    }

    /**
     * If the element carries an `href`, register an external hyperlink
     * relationship and inject `<a:hlinkClick r:id="…">` into the shape's first
     * `<p:cNvPr>` (the relationships + drawingml namespaces are already declared
     * on the slide root, so the element needs no extra xmlns). No-op when there
     * is no href, no shape XML, or the href is one {@see Link} does not allow:
     * whoever clicks it did not write it.
     *
     * @param  array<string, mixed>  $element
     * @param  list<array{id: string, type: string, target: string, mode?: string}>  $rels
     */
    private function applyHyperlink(string $xml, array $element, int $shapeId, array &$rels): string
    {
        $href = $element['href'] ?? null;
        if (!is_string($href) || $xml === '' || !Link::allowed($href, $this->maxLinkLength)) {
            return $xml;
        }

        $relId = 'rIdLink' . $shapeId;
        $rels[] = [
            'id' => $relId,
            'type' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/hyperlink',
            'target' => $href,
            'mode' => 'External',
        ];

        $hlink = '<a:hlinkClick r:id="' . $relId . '"/>';
        $count = 0;
        $injected = preg_replace(
            '/<p:cNvPr\b([^>]*)\/>/',
            '<p:cNvPr$1>' . $hlink . '</p:cNvPr>',
            $xml,
            1,
            $count
        );

        return ($injected !== null && $count > 0) ? $injected : $xml;
    }

    // ─── Element renderers ────────────────────────────────────────────────

    /** @param array<string, mixed> $element */
    private function buildTextShape(array $element, int $shapeId): string
    {
        $xfrm = $this->xfrmFromFractions($element);
        $style = is_array($element['style'] ?? null) ? $element['style'] : [];
        $body = $this->buildTextBody((string) ($element['content'] ?? ''), $style, $element['format'] ?? 'plain');
        $id = $element['id'] ?? "text-{$shapeId}";

        $widthEmu = Emu::fromFracX((float) ($element['w'] ?? 0.8));
        $heightEmu = Emu::fromFracY((float) ($element['h'] ?? 0.2), $this->slideHeightEmu);

        return '<p:sp>'
            . '<p:nvSpPr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvSpPr txBox="1"/>'
            . '<p:nvPr/>'
            . '</p:nvSpPr>'
            . '<p:spPr>'
            . $xfrm
            . BoxDecoration::spPr($style, $widthEmu, $heightEmu, $this->deckTheme)
            . '</p:spPr>'
            . $body
            . '</p:sp>';
    }

    /**
     * Build a `<p:pic>` honouring the element's `fit` + `crop`.
     *
     * The box is `x/y/w/h`; how the image lands in it depends on `fit`:
     *
     *   fill (default)       — stretch to the box (`<a:stretch>`)
     *   cover                — fill the box, centre-crop the overflowing
     *                          axis via `<a:srcRect>`
     *   contain / scale-down — preserve aspect inside the box: shrink
     *                          the off/ext to the fitted (letterboxed)
     *                          rect; no crop
     *   explicit `crop`      — `{x,y,w,h}` (0..1 of source) → `<a:srcRect>`,
     *                          takes precedence over `fit`
     *
     * @param  array<string, mixed>  $element
     * @param  list<array{id: string, type: string, target: string}>  $rels  populated with the embedded-image relationship.
     */
    private function buildImageShape(array $element, int $shapeId, int $slideNumber, array &$rels): string
    {
        $src = (string) ($element['src'] ?? '');
        $embed = $this->stageMedia($src, $slideNumber);
        if ($embed === null) {
            // Image couldn't be embedded — fall back to a placeholder text box.
            return $this->buildPlaceholder('[image: ' . $src . ']', $element, $shapeId);
        }
        $relId = $embed['relId'];
        $rels[] = [
            'id' => $relId,
            'type' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/image',
            'target' => $embed['target'],
        ];

        $id = $element['id'] ?? "image-{$shapeId}";
        $alt = Xml::attr((string) ($element['alt'] ?? ''));
        $fit = is_string($element['fit'] ?? null) ? strtolower((string) $element['fit']) : 'fill';

        // Box geometry in EMU.
        $boxX = Emu::fromFracX((float) ($element['x'] ?? 0));
        $boxY = Emu::fromFracY((float) ($element['y'] ?? 0), $this->slideHeightEmu);
        $boxW = max(1, Emu::fromFracX((float) ($element['w'] ?? 0)));
        $boxH = max(1, Emu::fromFracY((float) ($element['h'] ?? 0), $this->slideHeightEmu));

        // Intrinsic dimensions (best effort — null when undeterminable).
        $intrinsic = @getimagesizefromstring($embed['bytes']);
        $imgW = is_array($intrinsic) ? (int) ($intrinsic[0] ?? 0) : 0;
        $imgH = is_array($intrinsic) ? (int) ($intrinsic[1] ?? 0) : 0;

        $offX = $boxX;
        $offY = $boxY;
        $extW = $boxW;
        $extH = $boxH;
        $srcRect = '';

        $explicitCrop = $this->imageCropRect($element['crop'] ?? null);
        if ($explicitCrop !== null) {
            $srcRect = $explicitCrop;
        } elseif ($fit === 'cover' && $imgW > 0 && $imgH > 0) {
            $cover = ImageFit::cover($boxW, $boxH, $imgW, $imgH);
            $srcRect = '<a:srcRect l="' . $cover['l'] . '" t="' . $cover['t'] . '" r="' . $cover['r'] . '" b="' . $cover['b'] . '"/>';
        } elseif (($fit === 'contain' || $fit === 'scale-down') && $imgW > 0 && $imgH > 0) {
            [$offX, $offY, $extW, $extH] = $this->containedRect($boxX, $boxY, $boxW, $boxH, $imgW, $imgH);
        }

        $blipFill = '<p:blipFill><a:blip r:embed="' . $relId . '"/>' . $srcRect . '<a:stretch><a:fillRect/></a:stretch></p:blipFill>';

        return '<p:pic>'
            . '<p:nvPicPr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '" descr="' . $alt . '"/>'
            . '<p:cNvPicPr><a:picLocks noChangeAspect="1"/></p:cNvPicPr>'
            . '<p:nvPr/>'
            . '</p:nvPicPr>'
            . $blipFill
            . '<p:spPr>'
            . '<a:xfrm' . $this->rotAttr($element) . '><a:off x="' . $offX . '" y="' . $offY . '"/><a:ext cx="' . $extW . '" cy="' . $extH . '"/></a:xfrm>'
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
            . '</p:spPr>'
            . '</p:pic>';
    }

    /**
     * Build an `<a:srcRect>` for an explicit crop `{x,y,w,h}` (0..1 of the
     * source). Insets are in thousandths-of-percent (100% = 100000).
     * Returns null when the crop isn't a usable rectangle.
     *
     * @param  mixed  $crop
     */
    private function imageCropRect(mixed $crop): ?string
    {
        if (!is_array($crop)) {
            return null;
        }
        $x = isset($crop['x']) && is_numeric($crop['x']) ? (float) $crop['x'] : null;
        $y = isset($crop['y']) && is_numeric($crop['y']) ? (float) $crop['y'] : null;
        $w = isset($crop['w']) && is_numeric($crop['w']) ? (float) $crop['w'] : null;
        $h = isset($crop['h']) && is_numeric($crop['h']) ? (float) $crop['h'] : null;
        if ($x === null || $y === null || $w === null || $h === null) {
            return null;
        }
        $l = (int) round($x * 100000);
        $t = (int) round($y * 100000);
        $r = (int) round((1 - $x - $w) * 100000);
        $b = (int) round((1 - $y - $h) * 100000);
        $l = max(0, min(100000, $l));
        $t = max(0, min(100000, $t));
        $r = max(0, min(100000, $r));
        $b = max(0, min(100000, $b));

        return '<a:srcRect l="' . $l . '" t="' . $t . '" r="' . $r . '" b="' . $b . '"/>';
    }

    /**
     * Compute the letterboxed off/ext (in EMU) for `fit: contain` /
     * `scale-down`: the image is scaled to fit entirely inside the box,
     * preserving aspect, and centred. A box that already has the image's
     * proportions is kept exactly, so reading a letterboxed image and writing
     * it again does not move it by the rounding.
     *
     * @return array{0: int, 1: int, 2: int, 3: int}  [offX, offY, extW, extH]
     */
    private function containedRect(int $boxX, int $boxY, int $boxW, int $boxH, int $imgW, int $imgH): array
    {
        if (ImageFit::sameShape($boxW, $boxH, $imgW, $imgH)) {
            return [$boxX, $boxY, $boxW, $boxH];
        }
        $scale = min($boxW / $imgW, $boxH / $imgH);
        $extW = max(1, (int) round($imgW * $scale));
        $extH = max(1, (int) round($imgH * $scale));
        $offX = $boxX + (int) round(($boxW - $extW) / 2);
        $offY = $boxY + (int) round(($boxH - $extH) / 2);

        return [$offX, $offY, $extW, $extH];
    }

    /** @param array<string, mixed> $element */
    private function buildShape(array $element, int $shapeId): string
    {
        $xfrm = $this->xfrmFromFractions($element);
        $id = $element['id'] ?? "shape-{$shapeId}";
        $kind = (string) ($element['shape'] ?? 'rect');
        $prst = match ($kind) {
            'rect' => 'rect',
            'rounded-rect' => 'roundRect',
            'ellipse' => 'ellipse',
            'triangle' => 'triangle',
            'line' => 'line',
            'arrow' => 'rightArrow',
            default => 'rect',
        };

        [$fillHex, $fillAlpha] = Color::parse($element['fill'] ?? 'rgba(139,92,246,0.15)', '8B5CF6');
        // The theme accent, as fancy-slides draws it. A fixed purple put a purple
        // edge on every shape of an orange (or any) brand.
        [$strokeHex, $strokeAlpha] = Color::parse($element['stroke'] ?? $this->deckTheme['colors']['accent'] ?? '#8B5CF6', '8B5CF6');
        // Design pixels, as fancy-slides draws it: the default 2px is 0.75pt.
        $strokeWidth = (float) ($element['strokeWidth'] ?? 2);
        $strokeWidthEmu = Emu::fromPt(DesignUnits::toPt($strokeWidth, $this->deckTheme));
        $dashStr = !empty($element['dashed']) ? '<a:prstDash val="dash"/>' : '';

        $fillXml = $fillAlpha === 0
            ? '<a:noFill/>'
            : '<a:solidFill><a:srgbClr val="' . $fillHex . '"><a:alpha val="' . $fillAlpha . '"/></a:srgbClr></a:solidFill>';

        // "No outline" has to be sayable. `<a:ln w="0">` is a HAIRLINE in every
        // renderer tested, not an absence, so a zero width or a transparent
        // stroke has to become an explicit `<a:noFill/>` — otherwise every
        // composed callout carries a thin border nobody asked for.
        $lnXml = ($strokeWidth <= 0 || $strokeAlpha === 0)
            ? '<a:ln><a:noFill/></a:ln>'
            : '<a:ln w="' . $strokeWidthEmu . '"><a:solidFill><a:srgbClr val="' . $strokeHex . '"/></a:solidFill>' . $dashStr . '</a:ln>';

        // A shape carrying `content` gets a real text body. Before this it was
        // always an empty `<a:endParaRPr/>`, so a labelled shape was two
        // elements the author had to keep aligned by hand.
        $content = (string) ($element['content'] ?? '');
        $txBody = $content === ''
            ? '<p:txBody><a:bodyPr/><a:lstStyle/><a:p><a:endParaRPr lang="en-US"/></a:p></p:txBody>'
            : $this->buildTextBody(
                $content,
                array_merge(['align' => 'center', 'verticalAlign' => 'middle'], is_array($element['style'] ?? null) ? $element['style'] : []),
                (string) ($element['format'] ?? 'plain'),
            );

        // A rounded rectangle takes its `radius` (design pixels, fancy-slides'
        // default 8) instead of PowerPoint's default corner, which it ignored.
        $geometry = $prst === 'roundRect'
            ? BoxDecoration::roundRectGeometry(
                // A radius that is not a number falls back to the default, not to 0.
                is_numeric($element['radius'] ?? null) ? (float) $element['radius'] : 8.0,
                Emu::fromFracX((float) ($element['w'] ?? 0)),
                Emu::fromFracY((float) ($element['h'] ?? 0), $this->slideHeightEmu),
                $this->deckTheme,
            )
            : '<a:prstGeom prst="' . $prst . '"><a:avLst/></a:prstGeom>';

        return '<p:sp>'
            . '<p:nvSpPr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvSpPr/>'
            . '<p:nvPr/>'
            . '</p:nvSpPr>'
            . '<p:spPr>'
            . $xfrm
            . $geometry
            . $fillXml
            . $lnXml
            . '</p:spPr>'
            . $txBody
            . '</p:sp>';
    }

    /** @param array<string, mixed> $element */
    private function buildCodeShape(array $element, int $shapeId): string
    {
        $xfrm = $this->xfrmFromFractions($element);
        $code = (string) ($element['code'] ?? '');
        $id = $element['id'] ?? "code-{$shapeId}";
        $language = isset($element['language']) ? (string) $element['language'] : null;
        $style = is_array($element['style'] ?? null) ? $element['style'] : [];
        $body = $this->buildHighlightedCodeBody($code, $language, (float) ($style['fontSize'] ?? 32));

        return '<p:sp>'
            . '<p:nvSpPr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvSpPr txBox="1"/>'
            . '<p:nvPr><p:extLst><p:ext uri="' . self::CODE_EXT_URI . '">'
            . '<ds:code xmlns:ds="' . self::NS_DARK_SLIDE . '"' . ((string) $language !== '' ? ' language="' . Xml::attr((string) $language) . '"' : '') . '/>'
            . '</p:ext></p:extLst></p:nvPr>'
            . '</p:nvSpPr>'
            . '<p:spPr>'
            . $xfrm
            . '<a:prstGeom prst="rect"><a:avLst/></a:prstGeom>'
            . '<a:solidFill><a:srgbClr val="0F172A"/></a:solidFill>'
            . '</p:spPr>'
            . $body
            . '</p:sp>';
    }

    /**
     * Build a `<p:txBody>` for a code block: monospace, dark fill, one
     * `<a:r>` per highlighted token so keywords / strings / comments /
     * numbers render in distinct colors.
     */
    private function buildHighlightedCodeBody(string $code, ?string $language, float $fontSizePx = 32.0): string
    {
        // It was a fixed 12pt that no style could change. 32 design px is that
        // same 12pt on the default canvas.
        $sz = Emu::hundredthsOfPoint(DesignUnits::fontPt($fontSizePx, $this->deckTheme));
        $paragraphs = '';
        $lines = explode("\n", self::newlines($code));
        foreach ($lines as $line) {
            $tokens = SyntaxHighlighter::tokenize($line, $language);
            $runs = '';
            foreach ($tokens as $token) {
                if ($token['text'] === '') {
                    continue;
                }
                $color = SyntaxHighlighter::colorFor($token['kind']);
                $runs .= '<a:r>'
                    . '<a:rPr lang="en-US" sz="' . $sz . '">'
                    . '<a:solidFill><a:srgbClr val="' . $color . '"/></a:solidFill>'
                    . '<a:latin typeface="' . Xml::attr($this->themeMono) . '"/>'
                    . '</a:rPr>'
                    . '<a:t>' . Xml::text($token['text']) . '</a:t>'
                    . '</a:r>';
            }
            if ($runs === '') {
                // Preserve blank lines so the rendered layout matches the source.
                $runs = '<a:endParaRPr lang="en-US" sz="' . $sz . '"/>';
            }
            $paragraphs .= '<a:p><a:pPr algn="l"/>' . $runs . '</a:p>';
        }

        return '<p:txBody>'
            . '<a:bodyPr wrap="square" anchor="t" rtlCol="0" lIns="91440" tIns="45720" rIns="91440" bIns="45720"/>'
            . '<a:lstStyle/>'
            . $paragraphs
            . '</p:txBody>';
    }

    /**
     * Build a real PPTX table — `<p:graphicFrame>` wrapping `<a:tbl>`.
     * Header row gets the accent color background + white bold text;
     * body rows alternate between transparent and a tinted "surface" fill
     * for readability.
     *
     * @param  array<string, mixed>  $element
     */
    private function buildTable(array $element, int $shapeId): string
    {
        $columnsRaw = is_array($element['columns'] ?? null) ? $element['columns'] : [];
        if (empty($columnsRaw)) {
            return $this->buildPlaceholder('[table: no columns]', $element, $shapeId);
        }

        $table = TableResolver::resolve($element, $this->deckTheme);

        $totalWidthEmu = Emu::fromFracX((float) ($element['w'] ?? 0.5));
        $widths = TableResolver::columnWidthsEmu($table['columns'], $totalWidthEmu);

        $gridCols = '';
        foreach ($widths as $w) {
            $gridCols .= '<a:gridCol w="' . $w . '"/>';
        }

        $rowsXml = '';
        foreach ($table['rows'] as $row) {
            $cells = '';
            foreach ($row['cells'] as $cell) {
                $cells .= $this->buildTableCell($cell);
            }
            $rowsXml .= '<a:tr h="' . Emu::fromPt((float) $row['height']) . '">' . $cells . '</a:tr>';
        }

        $id = $element['id'] ?? "table-{$shapeId}";

        // "No Style, No Grid". Every fill and every rule is now stated per
        // cell, so a built-in table style is not a default to fall back on —
        // it is a second opinion layered on top of ours. The old id was
        // Medium Style 2 Accent 1, whose banding fought the striping below it.
        $tblPr = '<a:tblPr' . ($table['hasHeader'] ? ' firstRow="1"' : '')
            . '><a:tableStyleId>{2D5ABB26-0587-4C30-8999-92F81FD0307C}</a:tableStyleId></a:tblPr>';

        return '<p:graphicFrame>'
            . '<p:nvGraphicFramePr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvGraphicFramePr><a:graphicFrameLocks noGrp="1"/></p:cNvGraphicFramePr>'
            . '<p:nvPr/>'
            . '</p:nvGraphicFramePr>'
            . $this->frameXfrm($element)
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/table">'
            . '<a:tbl>'
            . $tblPr
            . '<a:tblGrid>' . $gridCols . '</a:tblGrid>'
            . $rowsXml
            . '</a:tbl>'
            . '</a:graphicData>'
            . '</a:graphic>'
            . '</p:graphicFrame>';
    }

    /**
     * Serialise one resolved cell. Makes no styling decisions — every value
     * here was decided by {@see TableResolver}.
     *
     * Two things in here are load-bearing and easy to get wrong:
     *
     *   - `gridSpan` / `rowSpan` / `hMerge` / `vMerge` are attributes of
     *     `<a:tc>`, NOT of `<a:tcPr>`. On `tcPr` they parse fine and are
     *     silently ignored, so the table renders unmerged with no error.
     *   - `<a:tcPr>` has a FIXED child order: lnL, lnR, lnT, lnB, then the
     *     fill. Emitting the fill first produces a file whose fill a reader
     *     drops on the floor.
     *
     * @param  array<string, mixed>  $cell
     */
    private function buildTableCell(array $cell): string
    {
        $attrs = '';
        if ($cell['colSpan'] > 1) {
            $attrs .= ' gridSpan="' . $cell['colSpan'] . '"';
        }
        if ($cell['rowSpan'] > 1) {
            $attrs .= ' rowSpan="' . $cell['rowSpan'] . '"';
        }
        if ($cell['merged'] === 'horizontal' || $cell['merged'] === 'both') {
            $attrs .= ' hMerge="1"';
        }
        if ($cell['merged'] === 'vertical' || $cell['merged'] === 'both') {
            $attrs .= ' vMerge="1"';
        }

        $pad = $cell['padding'];
        $tcPrAttrs = ' marL="' . Emu::fromPt((float) $pad['left']) . '"'
            . ' marR="' . Emu::fromPt((float) $pad['right']) . '"'
            . ' marT="' . Emu::fromPt((float) $pad['top']) . '"'
            . ' marB="' . Emu::fromPt((float) $pad['bottom']) . '"'
            . ' anchor="' . self::ANCHOR_ATTR[$cell['anchor']] . '"';

        // "No border" is STATED, never left out. An absent `<a:lnL>` is not an
        // absent rule — it is an unspecified one, and a reader fills it in from
        // its own default table style. LibreOffice draws a full grid over a
        // table carrying no line elements at all, which is exactly how a
        // `borders: false` metadata panel came back fully ruled.
        $borders = '';
        foreach (['left' => 'L', 'right' => 'R', 'top' => 'T', 'bottom' => 'B'] as $side => $suffix) {
            $spec = $cell['borders'][$side] ?? null;
            if ($spec === null) {
                $borders .= '<a:ln' . $suffix . '><a:noFill/></a:ln' . $suffix . '>';

                continue;
            }
            $borders .= '<a:ln' . $suffix . ' w="' . Emu::fromPt((float) $spec['width']) . '" cap="flat" cmpd="sng" algn="ctr">'
                . '<a:solidFill><a:srgbClr val="' . $spec['color'] . '"/></a:solidFill>'
                . '<a:prstDash val="' . $spec['style'] . '"/>'
                . '</a:ln' . $suffix . '>';
        }

        $fill = $cell['fill'] === null
            ? '<a:noFill/>'
            : '<a:solidFill><a:srgbClr val="' . $cell['fill'] . '"/></a:solidFill>';

        return '<a:tc' . $attrs . '>'
            . '<a:txBody>'
            . '<a:bodyPr/>'
            . '<a:lstStyle/>'
            . '<a:p><a:pPr algn="' . self::ALIGN_ATTR[$cell['align']] . '"/>'
            . $this->buildCellRun($cell)
            . '</a:p>'
            . '</a:txBody>'
            . '<a:tcPr' . $tcPrAttrs . '>' . $borders . $fill . '</a:tcPr>'
            . '</a:tc>';
    }

    /** @param array<string, mixed> $cell */
    private function buildCellRun(array $cell): string
    {
        $rPr = '<a:rPr lang="en-US" sz="' . Emu::hundredthsOfPoint((float) $cell['fontSize']) . '"';
        if ($cell['bold']) {
            $rPr .= ' b="1"';
        }
        if ($cell['italic']) {
            $rPr .= ' i="1"';
        }
        if ($cell['underline']) {
            $rPr .= ' u="sng"';
        }
        if ((float) $cell['letterSpacing'] !== 0.0) {
            $rPr .= ' spc="' . Emu::hundredthsOfPoint((float) $cell['letterSpacing']) . '"';
        }
        if ($cell['caps'] !== 'none') {
            $rPr .= ' cap="' . $cell['caps'] . '"';
        }
        $rPr .= '>';
        $rPr .= '<a:solidFill>' . Color::srgb($cell['color'], $cell['colorAlpha'] ?? 100000) . '</a:solidFill>';
        if ($cell['fontFamily'] !== null) {
            $rPr .= '<a:latin typeface="' . Xml::attr((string) $cell['fontFamily']) . '"/>';
        }
        $rPr .= '</a:rPr>';

        // An empty run is legal but PowerPoint prefers an endParaRPr for a
        // genuinely empty cell — and a merged continuation cell is always one.
        if ($cell['text'] === '') {
            return '<a:endParaRPr lang="en-US" sz="' . Emu::hundredthsOfPoint((float) $cell['fontSize']) . '"/>';
        }

        $lines = array_map(
            static fn (string $line): string => $line === '' ? '' : '<a:r>' . $rPr . '<a:t>' . Xml::text($line) . '</a:t></a:r>',
            explode("\n", self::newlines((string) $cell['text'])),
        );

        return implode('<a:br>' . $rPr . '</a:br>', $lines);
    }

    // ─── Charts ───────────────────────────────────────────────────────────

    /**
     * Build a chart element. The happy path translates the ECharts-style
     * `option` into a native OOXML chart part (`ppt/charts/chartN.xml`)
     * referenced by a `<p:graphicFrame>`. When the option can't be
     * translated (no recognisable series / categories, or an unsupported
     * series type) it falls back, in order, to:
     *
     *   1. a pre-rendered `image` / `src` data-URI on the element, embedded
     *      as a `<p:pic>`;
     *   2. a tidy titled placeholder box.
     *
     * Never throws — a chart it can't model degrades gracefully.
     *
     * @param  array<string, mixed>  $element
     * @param  list<array{id: string, type: string, target: string}>  $rels
     */
    private function buildChart(array $element, int $shapeId, int $slideNumber, array &$rels): string
    {
        $option = is_array($element['option'] ?? null) ? $element['option'] : null;

        // Chart export strategy (DS #4): default to PNG so the .pptx matches the
        // browser editor pixel-for-pixel, falling back to a native OOXML chart
        // when no PNG source is available. `chart.mode = 'native'` forces native.
        $mode = is_string($element['mode'] ?? null) ? $element['mode'] : 'png';

        if ($mode !== 'native') {
            // (a) a pre-rendered data: URI on the element, or (b) a consumer
            // ChartRenderer rendering the option to PNG bytes on demand.
            $png = $this->chartPreRenderSrc($element);
            if ($png === null && $this->charts !== null && $option !== null) {
                $w = max(1, (int) round((float) ($element['w'] ?? 0.5) * 1280));
                $h = max(1, (int) round((float) ($element['h'] ?? 0.4) * 720));
                $bytes = $this->charts->render($option, $w, $h);
                if (is_string($bytes) && $bytes !== '') {
                    $png = 'data:image/png;base64,'.base64_encode($bytes);
                }
            }
            if ($png !== null) {
                $imageElement = $element;
                $imageElement['src'] = $png;
                $imageElement['fit'] = $element['fit'] ?? 'contain';

                return $this->buildImageShape($imageElement, $shapeId, $slideNumber, $rels);
            }
            // No PNG available — degrade to native below.
        }

        $spec = $option !== null ? ChartTranslator::translate($option) : null;

        if ($spec !== null) {
            $this->chartCounter++;
            $n = $this->chartCounter;
            $archivePath = "ppt/charts/chart{$n}.xml";
            $this->chartFiles[$archivePath] = $this->buildChartPart($spec);

            $relId = 'rIdChart' . $n;
            $rels[] = [
                'id' => $relId,
                'type' => 'http://schemas.openxmlformats.org/officeDocument/2006/relationships/chart',
                'target' => "../charts/chart{$n}.xml",
            ];

            return $this->buildChartFrame($element, $shapeId, $relId);
        }

        // Fallback: a pre-rendered chart image on the element (native mode path).
        $preRender = $this->chartPreRenderSrc($element);
        if ($preRender !== null) {
            $imageElement = $element;
            $imageElement['src'] = $preRender;
            $imageElement['fit'] = $element['fit'] ?? 'contain';

            return $this->buildImageShape($imageElement, $shapeId, $slideNumber, $rels);
        }

        // Fallback 2: a titled placeholder box.
        $title = '';
        if (is_array($option)) {
            $title = (string) ($option['title']['text'] ?? '');
        }
        $label = $title !== '' ? $title : 'chart';

        return $this->buildChartPlaceholder($label, $element, $shapeId);
    }

    /**
     * Pull a pre-rendered chart image data-URI off the element, if present.
     * Accepts `image` or `src` carrying a `data:` URI.
     *
     * @param  array<string, mixed>  $element
     */
    private function chartPreRenderSrc(array $element): ?string
    {
        foreach (['image', 'src'] as $key) {
            $value = $element[$key] ?? null;
            if (is_string($value) && str_starts_with($value, 'data:')) {
                return $value;
            }
        }

        return null;
    }

    /**
     * Build the `<p:graphicFrame>` that hosts a native chart part, placed at
     * the element's x/y/w/h.
     *
     * @param  array<string, mixed>  $element
     */
    private function buildChartFrame(array $element, int $shapeId, string $relId): string
    {
        $id = $element['id'] ?? "chart-{$shapeId}";

        return '<p:graphicFrame>'
            . '<p:nvGraphicFramePr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvGraphicFramePr/>'
            . '<p:nvPr/>'
            . '</p:nvGraphicFramePr>'
            . $this->frameXfrm($element)
            . '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
            . '<a:graphicData uri="' . self::NS_CHART . '">'
            . '<c:chart xmlns:c="' . self::NS_CHART . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" r:id="' . $relId . '"/>'
            . '</a:graphicData>'
            . '</a:graphic>'
            . '</p:graphicFrame>';
    }

    /**
     * Build a complete `ppt/charts/chartN.xml` part from a normalised chart
     * spec. Uses literal caches (`<c:strLit>` / `<c:numLit>`) so no embedded
     * workbook is required.
     *
     * @param  array{kind: string, title: string, categories: list<string>, series: list<array<string, mixed>>}  $spec
     */
    private function buildChartPart(array $spec): string
    {
        $kind = $spec['kind'];
        $this->chartPalette = $spec['palette'] ?? [];
        $plot = match ($kind) {
            'bar' => $this->buildBarChartXml($spec),
            'line' => $this->buildLineChartXml($spec),
            'pie' => $this->buildPieChartXml($spec),
            'scatter' => $this->buildScatterChartXml($spec),
            default => $this->buildBarChartXml($spec),
        };

        if ($spec['title'] !== '') {
            $title = '<c:title><c:tx><c:rich><a:bodyPr/><a:p><a:r><a:t>' . Xml::text($spec['title']) . '</a:t></a:r></a:p></c:rich></c:tx><c:overlay val="0"/></c:title><c:autoTitleDeleted val="0"/>';
        } else {
            $title = '<c:autoTitleDeleted val="1"/>';
        }

        return Xml::declaration()
            . '<c:chartSpace xmlns:c="' . self::NS_CHART . '" '
            . 'xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<c:chart>'
            . $title
            . '<c:plotArea>'
            . '<c:layout/>'
            . $plot
            . '</c:plotArea>'
            // Only when the option asks, as ECharts draws it: a legend for one
            // series repeats the title and was the commonest "default chart" note.
            . ($spec['legend'] ? '<c:legend><c:legendPos val="b"/><c:overlay val="0"/></c:legend>' : '')
            . '<c:plotVisOnly val="1"/>'
            . '<c:dispBlanksAs val="gap"/>'
            . '</c:chart>'
            . '</c:chartSpace>';
    }

    /**
     * @param  array{categories: list<string>, series: list<array<string, mixed>>}  $spec
     */
    private function buildBarChartXml(array $spec): string
    {
        $sers = '';
        foreach ($spec['series'] as $idx => $series) {
            $sers .= '<c:ser>'
                . '<c:idx val="' . $idx . '"/>'
                . '<c:order val="' . $idx . '"/>'
                . $this->chartSeriesName($series, $idx)
                . $this->chartSeriesFill($idx, $series)
                . $this->chartPointColors($series, 'bar')
                . $this->chartDataLabels($series, 'outEnd')
                . $this->chartCatRef($spec['categories'], $series['values'])
                . $this->chartValRef($series['values'])
                . '</c:ser>';
        }

        return '<c:barChart>'
            . '<c:barDir val="col"/>'
            . '<c:grouping val="clustered"/>'
            . '<c:varyColors val="0"/>'
            . $sers
            . '<c:axId val="111111111"/>'
            . '<c:axId val="222222222"/>'
            . '</c:barChart>'
            . $this->buildCatValAxes(self::nonNegative($spec));
    }

    /**
     * @param  array{categories: list<string>, series: list<array<string, mixed>>}  $spec
     */
    private function buildLineChartXml(array $spec): string
    {
        // Promote to an area chart when any series carries an areaStyle.
        $isArea = false;
        foreach ($spec['series'] as $series) {
            if (!empty($series['area'])) {
                $isArea = true;
                break;
            }
        }

        $sers = '';
        foreach ($spec['series'] as $idx => $series) {
            $smooth = (!$isArea && !empty($series['smooth'])) ? '<c:smooth val="1"/>' : '';
            $sers .= '<c:ser>'
                . '<c:idx val="' . $idx . '"/>'
                . '<c:order val="' . $idx . '"/>'
                . $this->chartSeriesName($series, $idx)
                . $this->chartSeriesLine($idx, $series)
                . $this->chartPointColors($series, $isArea ? 'area' : 'line')
                . $this->chartDataLabels($series, $isArea ? null : 't')
                . $this->chartCatRef($spec['categories'], $series['values'])
                . $this->chartValRef($series['values'])
                . $smooth
                . '</c:ser>';
        }

        if ($isArea) {
            return '<c:areaChart>'
                . '<c:grouping val="standard"/>'
                . '<c:varyColors val="0"/>'
                . $sers
                . '<c:axId val="111111111"/>'
                . '<c:axId val="222222222"/>'
                . '</c:areaChart>'
                . $this->buildCatValAxes(self::nonNegative($spec));
        }

        return '<c:lineChart>'
            . '<c:grouping val="standard"/>'
            . '<c:varyColors val="0"/>'
            . $sers
            . '<c:marker val="1"/>'
            . '<c:axId val="111111111"/>'
            . '<c:axId val="222222222"/>'
            . '</c:lineChart>'
            . $this->buildCatValAxes();
    }

    /**
     * Pie charts carry a single series; each data point gets its own
     * colored `<c:dPt>` so slices read distinctly.
     *
     * @param  array{categories: list<string>, series: list<array<string, mixed>>}  $spec
     */
    private function buildPieChartXml(array $spec): string
    {
        $series = $spec['series'][0] ?? ['values' => [], 'name' => ''];
        $values = is_array($series['values'] ?? null) ? $series['values'] : [];
        $categories = $spec['categories'];

        $own = array_column(is_array($series['pointColors'] ?? null) ? $series['pointColors'] : [], 'color', 'index');
        $dPts = '';
        foreach ($values as $idx => $_) {
            $dPts .= '<c:dPt>'
                . '<c:idx val="' . $idx . '"/>'
                . '<c:bubble3D val="0"/>'
                . '<c:spPr><a:solidFill><a:srgbClr val="' . ($own[$idx] ?? $this->chartColor($idx)) . '"/></a:solidFill></c:spPr>'
                . '</c:dPt>';
        }

        return '<c:pieChart>'
            . '<c:varyColors val="1"/>'
            . '<c:ser>'
            . '<c:idx val="0"/>'
            . '<c:order val="0"/>'
            . $this->chartSeriesName($series, 0)
            . $dPts
            . $this->chartDataLabels($series, 'bestFit')
            . $this->chartCatRef($categories, $values)
            . $this->chartValRef($values)
            . '</c:ser>'
            . '<c:firstSliceAng val="0"/>'
            . '</c:pieChart>';
    }

    /**
     * @param  array{series: list<array<string, mixed>>}  $spec
     */
    private function buildScatterChartXml(array $spec): string
    {
        $sers = '';
        foreach ($spec['series'] as $idx => $series) {
            $points = is_array($series['points'] ?? null) ? $series['points'] : [];
            $xs = [];
            $ys = [];
            foreach ($points as $point) {
                $xs[] = (float) ($point['x'] ?? 0);
                $ys[] = (float) ($point['y'] ?? 0);
            }
            $sers .= '<c:ser>'
                . '<c:idx val="' . $idx . '"/>'
                . '<c:order val="' . $idx . '"/>'
                . $this->chartSeriesName($series, $idx)
                . '<c:spPr><a:ln w="19050"><a:noFill/></a:ln></c:spPr>'
                . '<c:marker><c:symbol val="circle"/><c:size val="6"/><c:spPr><a:solidFill><a:srgbClr val="' . $this->chartColor($idx) . '"/></a:solidFill></c:spPr></c:marker>'
                . '<c:xVal>' . $this->numLit($xs) . '</c:xVal>'
                . '<c:yVal>' . $this->numLit($ys) . '</c:yVal>'
                . '</c:ser>';
        }

        return '<c:scatterChart>'
            . '<c:scatterStyle val="lineMarker"/>'
            . '<c:varyColors val="0"/>'
            . $sers
            . '<c:axId val="111111111"/>'
            . '<c:axId val="222222222"/>'
            . '</c:scatterChart>'
            . '<c:valAx><c:axId val="111111111"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="b"/><c:crossAx val="222222222"/></c:valAx>'
            . '<c:valAx><c:axId val="222222222"/><c:scaling><c:orientation val="minMax"/></c:scaling><c:delete val="0"/><c:axPos val="l"/><c:crossAx val="111111111"/></c:valAx>';
    }

    /**
     * Every plotted value is zero or more: the value axis of a bar or area
     * chart then starts at zero. Left to the renderer, an axis over values
     * like 90-97 starts near 88 and a three-point gap reads as a collapse.
     *
     * @param  array{series: list<array<string, mixed>>}  $spec
     */
    private static function nonNegative(array $spec): bool
    {
        foreach ($spec['series'] as $series) {
            foreach (is_array($series['values'] ?? null) ? $series['values'] : [] as $v) {
                if ((float) $v < 0) {
                    return false;
                }
            }
        }

        return true;
    }

    /** Category + value axis pair shared by bar / line / area charts. */
    private function buildCatValAxes(bool $zeroBase = false): string
    {
        return '<c:catAx>'
            . '<c:axId val="111111111"/>'
            . '<c:scaling><c:orientation val="minMax"/></c:scaling>'
            . '<c:delete val="0"/>'
            . '<c:axPos val="b"/>'
            // Stated, never left to a reader's default: absent tick marks drew a
            // dense rule of minor ticks in LibreOffice, which ECharts never draws.
            . '<c:majorTickMark val="out"/>'
            . '<c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/>'
            . '<c:crossAx val="222222222"/>'
            . '</c:catAx>'
            . '<c:valAx>'
            . '<c:axId val="222222222"/>'
            . '<c:scaling><c:orientation val="minMax"/>' . ($zeroBase ? '<c:min val="0"/>' : '') . '</c:scaling>'
            . '<c:delete val="0"/>'
            . '<c:axPos val="l"/>'
            . '<c:majorTickMark val="none"/>'
            . '<c:minorTickMark val="none"/>'
            . '<c:tickLblPos val="nextTo"/>'
            . '<c:crossAx val="111111111"/>'
            . '</c:valAx>';
    }

    /**
     * Build the `<c:tx>` series-name node. Falls back to "Series N".
     *
     * @param  array<string, mixed>  $series
     */
    private function chartSeriesName(array $series, int $idx): string
    {
        $name = is_string($series['name'] ?? null) && $series['name'] !== ''
            ? (string) $series['name']
            : 'Series ' . ($idx + 1);

        return '<c:tx><c:strRef><c:f>Sheet1!$A$' . ($idx + 1) . '</c:f><c:strCache><c:ptCount val="1"/><c:pt idx="0"><c:v>' . Xml::text($name) . '</c:v></c:pt></c:strCache></c:strRef></c:tx>';
    }

    /**
     * `<c:dLbls>` showing each point's value, when the series asks for it with
     * ECharts' `label.show`; '' otherwise. `$position` is omitted for an area
     * series, which takes no `dLblPos`.
     *
     * @param  array<string, mixed>  $series
     */
    private function chartDataLabels(array $series, ?string $position): string
    {
        if (empty($series['labels'])) {
            return '';
        }

        return '<c:dLbls>'
            . '<c:spPr><a:noFill/><a:ln><a:noFill/></a:ln></c:spPr>'
            . ($position !== null ? '<c:dLblPos val="' . $position . '"/>' : '')
            . '<c:showLegendKey val="0"/><c:showVal val="1"/><c:showCatName val="0"/>'
            . '<c:showSerName val="0"/><c:showPercent val="0"/><c:showBubbleSize val="0"/>'
            . '</c:dLbls>';
    }

    /** Solid-fill `<c:spPr>` for a bar/area series, colored from the palette. */
    private function chartSeriesFill(int $idx, array $series = []): string
    {
        return '<c:spPr><a:solidFill><a:srgbClr val="' . ($series['color'] ?? $this->chartColor($idx)) . '"/></a:solidFill></c:spPr>';
    }

    /**
     * A point coloured on its own (ECharts data[i].itemStyle.color): a `<c:dPt>`
     * after the series' fill and before its labels, as CT_BarSer / CT_LineSer /
     * CT_AreaSer order them. Nothing at all when no point names a colour.
     *
     * @param  array<string, mixed>  $series
     */
    private function chartPointColors(array $series, string $shape): string
    {
        $out = '';
        foreach (is_array($series['pointColors'] ?? null) ? $series['pointColors'] : [] as $point) {
            $solid = '<a:solidFill><a:srgbClr val="' . $point['color'] . '"/></a:solidFill>';
            $out .= '<c:dPt><c:idx val="' . $point['index'] . '"/>' . match ($shape) {
                'line' => '<c:marker><c:symbol val="circle"/><c:size val="7"/><c:spPr>' . $solid . '<a:ln>' . $solid . '</a:ln></c:spPr></c:marker><c:bubble3D val="0"/>',
                'area' => '<c:bubble3D val="0"/><c:spPr>' . $solid . '</c:spPr>',
                default => '<c:invertIfNegative val="0"/><c:bubble3D val="0"/><c:spPr>' . $solid . '</c:spPr>',
            } . '</c:dPt>';
        }

        return $out;
    }

    /** Line `<c:spPr>` for a line/area series, colored from the palette. */
    private function chartSeriesLine(int $idx, array $series = []): string
    {
        return '<c:spPr><a:ln w="28575"><a:solidFill><a:srgbClr val="' . ($series['color'] ?? $this->chartColor($idx)) . '"/></a:solidFill></a:ln></c:spPr>';
    }

    /**
     * Category reference (`<c:cat>`) as a string literal cache. When there
     * are no categories, synthesises index labels so the cache point count
     * matches the value count (PowerPoint dislikes mismatches).
     *
     * @param  list<string>  $categories
     * @param  list<float>  $values
     */
    private function chartCatRef(array $categories, array $values): string
    {
        if ($categories === []) {
            $categories = [];
            foreach (array_keys($values) as $i) {
                $categories[] = (string) ($i + 1);
            }
        }

        $pts = '';
        foreach ($categories as $i => $label) {
            $pts .= '<c:pt idx="' . $i . '"><c:v>' . Xml::text((string) $label) . '</c:v></c:pt>';
        }

        return '<c:cat><c:strLit><c:ptCount val="' . count($categories) . '"/>' . $pts . '</c:strLit></c:cat>';
    }

    /**
     * Value reference (`<c:val>`) as a numeric literal cache.
     *
     * @param  list<float>  $values
     */
    private function chartValRef(array $values): string
    {
        return '<c:val>' . $this->numLit($values) . '</c:val>';
    }

    /**
     * Numeric literal cache (`<c:numLit>`) shared by val / xVal / yVal.
     *
     * @param  list<float>  $values
     */
    private function numLit(array $values): string
    {
        $pts = '';
        foreach ($values as $i => $value) {
            $pts .= '<c:pt idx="' . $i . '"><c:v>' . $this->numStr((float) $value) . '</c:v></c:pt>';
        }

        return '<c:numLit><c:formatCode>General</c:formatCode><c:ptCount val="' . count($values) . '"/>' . $pts . '</c:numLit>';
    }

    /** Render a float without a trailing `.0` / locale separators. */
    private function numStr(float $value): string
    {
        if ($value === floor($value) && abs($value) < 1.0e15) {
            return (string) (int) $value;
        }

        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    /** Pick a series color: accent for the first series, palette thereafter. */
    private function chartColor(int $idx): string
    {
        if ($this->chartPalette !== []) {
            return $this->chartPalette[$idx % count($this->chartPalette)];
        }
        if ($idx === 0) {
            return $this->themeAccent;
        }
        $palette = self::CHART_PALETTE;

        return $palette[$idx % count($palette)];
    }

    /**
     * Build a tidy titled placeholder box for an untranslatable chart — a
     * rounded rect with a tinted fill and the chart title / "chart" label.
     *
     * @param  array<string, mixed>  $element
     */
    private function buildChartPlaceholder(string $label, array $element, int $shapeId): string
    {
        $xfrm = $this->xfrmFromFractions($element);
        $id = $element['id'] ?? "chart-{$shapeId}";

        return '<p:sp>'
            . '<p:nvSpPr>'
            . '<p:cNvPr id="' . $shapeId . '" name="' . Xml::attr((string) $id) . '"/>'
            . '<p:cNvSpPr/>'
            . '<p:nvPr/>'
            . '</p:nvSpPr>'
            . '<p:spPr>'
            . $xfrm
            . '<a:prstGeom prst="roundRect"><a:avLst/></a:prstGeom>'
            . '<a:solidFill><a:srgbClr val="F1F5F9"/></a:solidFill>'
            . '<a:ln w="12700"><a:solidFill><a:srgbClr val="CBD5E1"/></a:solidFill></a:ln>'
            . '</p:spPr>'
            . '<p:txBody>'
            . '<a:bodyPr wrap="square" anchor="ctr" rtlCol="0"/>'
            . '<a:lstStyle/>'
            . '<a:p><a:pPr algn="ctr"/><a:r><a:rPr lang="en-US" sz="1600" b="1"><a:solidFill><a:srgbClr val="64748B"/></a:solidFill></a:rPr><a:t>' . Xml::text($label) . '</a:t></a:r></a:p>'
            . '</p:txBody>'
            . '</p:sp>';
    }

    /** @param array<string, mixed> $element */
    private function buildPlaceholder(string $label, array $element, int $shapeId): string
    {
        return $this->buildTextShape([
            'id' => $element['id'] ?? "placeholder-{$shapeId}",
            'type' => 'text',
            'x' => $element['x'] ?? 0.1,
            'y' => $element['y'] ?? 0.4,
            'w' => $element['w'] ?? 0.8,
            'h' => $element['h'] ?? 0.2,
            'content' => $label,
            'format' => 'plain',
            'style' => ['fontSize' => 20, 'align' => 'center', 'color' => '#64748B'],
        ], $shapeId);
    }

    // ─── Text body / paragraphs / runs ────────────────────────────────────

    /**
     * Build the `<p:txBody>` for a text shape.
     *
     * In "markdown" mode each paragraph is tokenized with
     * {@see MarkdownInline::tokenize()} so bold / italic / code spans
     * become real per-`<a:r>` `<a:rPr>` decorations rather than
     * flattening to plain text. Bulleted lines (`- ` / `* ` prefix)
     * become paragraphs with bullet point markup.
     *
     * @param  array<string, mixed>  $style
     */
    private function buildTextBody(string $content, array $style, string $format): string
    {
        // Design pixels scaled with the canvas (see DesignUnits), defaulting to
        // fancy-slides' own 28. This was a halving with an 8pt floor, which made
        // PowerPoint text a third larger than the fancy-slides preview.
        $pt = DesignUnits::fontPt((float) ($style['fontSize'] ?? 28), $this->deckTheme);
        $sz = Emu::hundredthsOfPoint($pt);
        $baseBold = $this->weightToBold($style['weight'] ?? null);
        $baseItalic = !empty($style['italic']) ? ' i="1"' : '';
        $baseUnderline = !empty($style['underline']) ? ' u="sng"' : '';
        $align = $this->alignToAlgn($style['align'] ?? 'left');
        // Unstyled text takes the theme's text colour, as fancy-slides draws it.
        // A fixed #0F172A here made every unstyled box invisible on a dark theme.
        $color = Color::srgb(...Color::parse((string) ($style['color'] ?? $this->deckTheme['colors']['text'] ?? '#0F172A'), '0F172A'));
        $fontFamily = isset($style['fontFamily']) ? '<a:latin typeface="' . Xml::attr((string) $style['fontFamily']) . '"/>' : '';
        $anchor = match ($style['verticalAlign'] ?? 'top') {
            'middle' => 't="ctr"',
            'bottom' => 't="b"',
            default => 't="t"',
        };

        $renderRuns = $format === 'markdown';
        $spacing = $this->paragraphSpacing($style);
        $bullet = $this->bulletMarkup($style['bullet'] ?? null);
        $runExtra = $this->runExtraAttrs($style);

        $paragraphs = '';
        $lines = explode("\n", self::newlines($content));
        foreach ($lines as $line) {
            // Paragraph-level markers: heading first (it disqualifies
            // bullets), then bullet. Heading content drops the `# ` prefix
            // and gets an inflated, bold-by-default size.
            $headingLevel = 0;
            $isBullet = false;
            $body = $line;
            if ($renderRuns) {
                [$headingLevel, $body] = MarkdownInline::headingPrefix($line);
                if ($headingLevel === 0) {
                    [$isBullet, $body] = MarkdownInline::bulletPrefix($line);
                }
            }

            // Heading lines get a bigger font + bold base; level 1 is
            // largest, falling toward the base body size at level 4+.
            $paragraphSz = $sz;
            $paragraphBold = $baseBold;
            if ($headingLevel > 0) {
                $multiplier = match ($headingLevel) {
                    1 => 1.8,
                    2 => 1.45,
                    3 => 1.2,
                    default => 1.0,
                };
                $paragraphSz = Emu::hundredthsOfPoint($pt * $multiplier);
                $paragraphBold = ' b="1"';
            }

            $pPr = '<a:pPr algn="' . $align . '"';
            $pPr .= $isBullet ? ' indent="-228600" marL="228600">' : '>';
            $pPr .= $spacing;
            $pPr .= $isBullet ? $bullet : '<a:buNone/>';
            $pPr .= '</a:pPr>';

            $runs = '';
            if ($renderRuns) {
                $tokens = MarkdownInline::tokenize($body);
                foreach ($tokens as $token) {
                    $runs .= $this->buildRun($token['text'], $paragraphSz, $paragraphBold, $baseItalic, $baseUnderline, $color, $fontFamily, $token['b'], $token['i'], $token['code'], $runExtra);
                }
            } else {
                $runs = $this->buildRun($body, $paragraphSz, $paragraphBold, $baseItalic, $baseUnderline, $color, $fontFamily, false, false, false, $runExtra);
            }

            $paragraphs .= '<a:p>' . $pPr . $runs . '</a:p>';
        }

        return '<p:txBody>'
            . '<a:bodyPr wrap="square" anchor="' . substr($anchor, 3, -1) . '" rtlCol="0"' . BoxDecoration::bodyInsets($style, $this->deckTheme) . '/>'
            . '<a:lstStyle/>'
            . $paragraphs
            . '</p:txBody>';
    }

    /** Every way of ending a line as "\n": a carriage return left in a run is one more line to whoever reads it. */
    private static function newlines(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }

    /**
     * Build a single `<a:r>` (drawingML text run) with the supplied base
     * formatting layered on top of inline markdown flags from the tokenizer.
     *
     * `code` spans switch to the theme's mono font + a darker fill so
     * they read as code on every theme. Inline `**bold**` overrides the
     * base weight even when the surrounding text was non-bold; inline
     * `*italic*` is additive.
     */
    private function buildRun(string $text, int $sz, string $baseBold, string $baseItalic, string $baseUnderline, string $color, string $fontFamily, bool $bold, bool $italic, bool $code, string $extra = ''): string
    {
        $b = $bold ? ' b="1"' : $baseBold;
        $i = ($italic ? ' i="1"' : '') ?: $baseItalic;
        $u = $baseUnderline;
        $family = $fontFamily;

        if ($code) {
            // Inline code: keep the run inline but switch font + tint.
            $color = Color::srgb('8B5CF6');
            $family = '<a:latin typeface="' . Xml::attr($this->themeMono) . '"/>';
        }

        $rPr = '<a:rPr lang="en-US" sz="' . $sz . '"' . $b . $i . $u . $extra . '><a:solidFill>' . $color . '</a:solidFill>' . $family . '</a:rPr>';

        return '<a:r>' . $rPr . '<a:t>' . Xml::text($text) . '</a:t></a:r>';
    }

    /**
     * `<a:lnSpc>` / `<a:spcBef>` / `<a:spcAft>` for a paragraph.
     *
     * `lineHeight` is a MULTIPLE (1.4 = 140%), matching CSS and the fancy-slides
     * editor; `spaceBefore` / `spaceAfter` are points. Empty when the style is
     * silent, so decks that predate this keep their bytes.
     *
     * @param  array<string, mixed>  $style
     */
    private function paragraphSpacing(array $style): string
    {
        $out = '';
        if (isset($style['lineHeight']) && is_numeric($style['lineHeight'])) {
            $pct = (int) round((float) $style['lineHeight'] * 100000);
            $out .= '<a:lnSpc><a:spcPct val="' . $pct . '"/></a:lnSpc>';
        }
        if (isset($style['spaceBefore']) && is_numeric($style['spaceBefore'])) {
            $out .= '<a:spcBef><a:spcPts val="' . Emu::hundredthsOfPoint(DesignUnits::toPt((float) $style['spaceBefore'], $this->deckTheme)) . '"/></a:spcBef>';
        }
        if (isset($style['spaceAfter']) && is_numeric($style['spaceAfter'])) {
            $out .= '<a:spcAft><a:spcPts val="' . Emu::hundredthsOfPoint(DesignUnits::toPt((float) $style['spaceAfter'], $this->deckTheme)) . '"/></a:spcAft>';
        }

        return $out;
    }

    /**
     * The bullet markup for a list paragraph.
     *
     * `none` suppresses it, `number` makes an auto-numbered list, and anything
     * else is taken as the literal character — which is all a check-mark list
     * is. The default stays the round bullet the writer has always emitted.
     */
    private function bulletMarkup(mixed $bullet): string
    {
        if ($bullet === null || $bullet === '' || $bullet === true) {
            return '<a:buFont typeface="Arial"/><a:buChar char="•"/>';
        }
        if ($bullet === 'none' || $bullet === false) {
            return '<a:buNone/>';
        }
        if ($bullet === 'number') {
            return '<a:buAutoNum type="arabicPeriod"/>';
        }

        return '<a:buFont typeface="Arial"/><a:buChar char="' . Xml::attr((string) $bullet) . '"/>';
    }

    /**
     * Run attributes that apply to every run in the body: letter spacing and
     * capitalisation. Both are `<a:rPr>` attributes, so they have to be built
     * as a string and appended rather than nested.
     *
     * @param  array<string, mixed>  $style
     */
    private function runExtraAttrs(array $style): string
    {
        $out = '';
        if (isset($style['letterSpacing']) && is_numeric($style['letterSpacing'])) {
            $out .= ' spc="' . Emu::hundredthsOfPoint(DesignUnits::toPt((float) $style['letterSpacing'], $this->deckTheme)) . '"';
        }
        $caps = $style['caps'] ?? null;
        if ($caps === 'small') {
            $out .= ' cap="small"';
        } elseif ($caps === 'all' || $caps === 'upper') {
            $out .= ' cap="all"';
        }

        return $out;
    }

    /** @param mixed $weight */
    private function weightToBold(mixed $weight): string
    {
        if (is_numeric($weight) && (int) $weight >= 600) {
            return ' b="1"';
        }
        if (in_array($weight, ['bold', 'semibold'], true)) {
            return ' b="1"';
        }

        return '';
    }

    private function alignToAlgn(string $align): string
    {
        return match ($align) {
            'center' => 'ctr',
            'right' => 'r',
            'justify' => 'just',
            default => 'l',
        };
    }

    // ─── Geometry helper ──────────────────────────────────────────────────

    /** @param array<string, mixed> $element */
    private function xfrmFromFractions(array $element): string
    {
        $x = Emu::fromFracX((float) ($element['x'] ?? 0));
        $y = Emu::fromFracY((float) ($element['y'] ?? 0), $this->slideHeightEmu);
        $cx = Emu::fromFracX((float) ($element['w'] ?? 0));
        $cy = Emu::fromFracY((float) ($element['h'] ?? 0), $this->slideHeightEmu);

        return '<a:xfrm' . $this->rotAttr($element) . '><a:off x="' . $x . '" y="' . $y . '"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm>';
    }

    /**
     * The same box as a table's or a chart's frame states it.
     *
     * @param  array<string, mixed>  $element
     */
    private function frameXfrm(array $element): string
    {
        return str_replace(['<a:xfrm', '</a:xfrm>'], ['<p:xfrm', '</p:xfrm>'], $this->xfrmFromFractions($element));
    }

    /** @param array<string, mixed> $element */
    private function rotAttr(array $element): string
    {
        $rot = is_numeric($element['rotation'] ?? null) ? (int) round(((float) $element['rotation']) * 60000) : 0;

        return $rot !== 0 ? ' rot="' . $rot . '"' : '';
    }

    // ─── Media staging ────────────────────────────────────────────────────

    /**
     * @return array{relId: string, target: string, bytes: string}|null
     */
    private function stageMedia(string $src, int $slideNumber): ?array
    {
        $inline = $this->images === null && str_starts_with($src, 'data:');
        if ($inline && array_key_exists($src, $this->inlineMedia)) {
            $media = $this->inlineMedia[$src];
        } else {
            $data = $this->loadImageBytes($src);
            $media = null;
            if ($data !== null) {
                $ext = $this->extensionForMime($data['mime']) ?? 'png';
                $key = $ext . ':' . strlen($data['bytes']) . ':' . crc32($data['bytes']);
                foreach ($this->mediaByBytes[$key] ?? [] as $candidate) {
                    if ($candidate['bytes'] === $data['bytes']) {
                        $media = $candidate;
                        break;
                    }
                }
                if ($media === null) {
                    // Names follow the first successful use, so a file without
                    // repeated pictures keeps every previous part and byte.
                    $number = $this->mediaCounter + 1;
                    $media = ['target' => "../media/image{$number}.{$ext}", 'bytes' => $data['bytes']];
                    $this->mediaFiles["ppt/media/image{$number}.{$ext}"] = $data['bytes'];
                    $this->mediaByBytes[$key][] = $media;
                }
            }
            if ($inline) {
                $this->inlineMedia[$src] = $media;
            }
        }
        if ($media === null) {
            return null;
        }

        // Relationships remain per use and cannot collide with layout/notes.
        $this->mediaCounter++;

        return ['relId' => 'rIdImage' . $this->mediaCounter] + $media;
    }

    /**
     * @return array{bytes: string, mime: string}|null
     */
    private function loadImageBytes(string $src): ?array
    {
        // Consumer-supplied resolver gets first crack at any src (asset:N,
        // s3://, http without the allowHttpImages flag, …). Returning bytes
        // short-circuits; returning null falls through to the built-in handling.
        if ($this->images !== null) {
            $resolved = $this->images->resolve($src);
            if (is_string($resolved) && $resolved !== '') {
                return ['bytes' => $resolved, 'mime' => $this->guessMimeFromBytes($resolved, $src)];
            }
        }

        // data: URI — decode inline.
        if (preg_match('/^data:([^;,]+)(?:;base64)?,(.*)$/s', $src, $m) === 1) {
            $mime = $m[1];
            $payload = $m[2];
            $bytes = str_contains($src, ';base64,') ? base64_decode($payload, true) : urldecode($payload);
            if ($bytes === false) {
                return null;
            }

            return ['bytes' => $bytes, 'mime' => $mime];
        }

        // Local pictures are a host capability, never granted by document data.
        if (str_starts_with($src, 'file://') || ! str_contains($src, '://')) {
            return \DarkSlide\Images\LocalImageSource::read($src, $this->allowLocalImages);
        }

        // http(s) URLs are fetched only when the caller opted in via the
        // `allowHttpImages` flag — fetching remote URLs is a security
        // boundary. When OFF, returning null falls back to a placeholder.
        if ($this->allowHttpImages && preg_match('#^https?://#i', $src) === 1) {
            $bytes = @file_get_contents($src);
            if ($bytes === false || $bytes === '') {
                return null;
            }

            return ['bytes' => $bytes, 'mime' => $this->guessMimeFromBytes($bytes, $src)];
        }

        return null;
    }

    /**
     * Best-effort MIME detection for fetched bytes: inspect the decoded
     * image header, falling back to the URL extension.
     */
    private function guessMimeFromBytes(string $bytes, string $src): string
    {
        $info = @getimagesizefromstring($bytes);
        if (is_array($info) && isset($info['mime']) && is_string($info['mime'])) {
            return $info['mime'];
        }
        $path = parse_url($src, PHP_URL_PATH);

        return is_string($path) ? $this->guessMimeFromPath($path) : 'image/png';
    }

    private function guessMimeFromPath(string $path): string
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

    private function extensionForMime(string $mime): ?string
    {
        return match ($mime) {
            'image/png' => 'png',
            'image/jpeg' => 'jpg',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
            'image/webp' => 'webp',
            default => null,
        };
    }

    // ─── Slide rels ───────────────────────────────────────────────────────

    private function buildSlideRels(int $slideNumber, bool $hasNotes, int $layoutNumber = 1): string
    {
        $rels = '';
        // Required: slide → layout (the one matching the slide's layout).
        $rels .= '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slideLayout" Target="../slideLayouts/slideLayout' . $layoutNumber . '.xml"/>';
        $nextRelNum = 2;

        // Optional: slide → notesSlide.
        if ($hasNotes) {
            $rels .= '<Relationship Id="rId' . $nextRelNum . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/notesSlide" Target="../notesSlides/notesSlide' . $slideNumber . '.xml"/>';
            $nextRelNum++;
        }

        // Media + hyperlink rels (set during slide build via $pendingSlideRels).
        // External targets (hyperlinks) carry TargetMode="External".
        foreach ($this->pendingSlideRels[$slideNumber] ?? [] as $rel) {
            $mode = (($rel['mode'] ?? null) === 'External') ? ' TargetMode="External"' : '';
            $rels .= '<Relationship Id="' . Xml::attr($rel['id']) . '" Type="' . Xml::attr($rel['type']) . '" Target="' . Xml::attr($rel['target']) . '"' . $mode . '/>';
        }

        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . '</Relationships>';
    }

    // ─── Notes slides ─────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $slide
     */
    private function buildNotesSlideXml(array $slide, int $slideNumber): string
    {
        $notes = (string) ($slide['notes'] ?? '');
        $paragraphs = '';
        foreach (explode("\n", self::newlines($notes)) as $line) {
            $paragraphs .= '<a:p><a:r><a:rPr lang="en-US" sz="1200"/><a:t>' . Xml::text($line) . '</a:t></a:r></a:p>';
        }

        return Xml::declaration()
            . '<p:notes xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" '
            . 'xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships" '
            . 'xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main">'
            . '<p:cSld>'
            . '<p:spTree>'
            . '<p:nvGrpSpPr><p:cNvPr id="1" name=""/><p:cNvGrpSpPr/><p:nvPr/></p:nvGrpSpPr>'
            . '<p:grpSpPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="0" cy="0"/><a:chOff x="0" y="0"/><a:chExt cx="0" cy="0"/></a:xfrm></p:grpSpPr>'
            . '<p:sp>'
            . '<p:nvSpPr>'
            . '<p:cNvPr id="2" name="Notes Placeholder"/>'
            . '<p:cNvSpPr><a:spLocks noGrp="1"/></p:cNvSpPr>'
            . '<p:nvPr><p:ph type="body"/></p:nvPr>'
            . '</p:nvSpPr>'
            . '<p:spPr><a:xfrm><a:off x="685800" y="1700213"/><a:ext cx="5772150" cy="3679371"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></p:spPr>'
            . '<p:txBody><a:bodyPr/><a:lstStyle/>'
            . $paragraphs
            . '</p:txBody>'
            . '</p:sp>'
            . '</p:spTree>'
            . '</p:cSld>'
            . '</p:notes>';
    }

    private function buildNotesSlideRels(int $slideNumber): string
    {
        return Xml::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/slide" Target="../slides/slide' . $slideNumber . '.xml"/>'
            . '</Relationships>';
    }
}
