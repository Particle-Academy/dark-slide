<?php

declare(strict_types=1);

namespace DarkSlide;

use DarkSlide\Exceptions\SchemaException;
use DarkSlide\Fonts\EmbeddedFonts;
use DarkSlide\Fonts\FontEmbeddingException;
use DarkSlide\Reader\PptxReader;
use DarkSlide\Schema\Repairer;
use DarkSlide\Schema\Schema;
use DarkSlide\Schema\Validator;
use DarkSlide\Writer\PptxWriter;

/**
 * Agent — the structured-tool surface for DarkSlide.
 *
 * Designed for LLM tool-use: validate-then-write semantics, structured
 * error format, JSON Schema export for tool definitions. Every method is
 * static for the simplest possible call shape from agent infrastructure.
 *
 * Mirrors {@see \HolySheet\Agent} so the two libraries feel like sibling
 * tools — "write me an xlsx" and "write me a pptx" take the same code
 * shape on the caller side.
 */
final class Agent
{
    /**
     * Validate a deck without writing anything. Returns a structured error
     * list — empty when the deck is valid. Pass the JSON Schema from
     * {@see jsonSchema()} to your LLM tool registration to give the agent
     * field-level hints up front.
     *
     * @param  array<string, mixed>  $deck
     * @return list<array{path: string, expected: string, got: string, value: mixed, hint: string}>
     */
    public static function validate(array $deck): array
    {
        return (new Validator())->validate($deck);
    }

    /**
     * Validate + apply heuristic repairs. Returns:
     *
     *   - `ok: true, schema: array, errors: []`     — deck was valid as-is
     *   - `ok: true, schema: array, errors: [...]`  — deck had recoverable issues; the returned schema is the repaired version, errors lists what changed
     *   - `ok: false, schema: array, errors: [...]` — deck couldn't be repaired safely
     *
     * Designed for agentic feedback loops: hand the agent back the errors
     * if !ok so it can correct its next emission.
     *
     * @param  array<string, mixed>  $deck
     * @return array{ok: bool, schema: array<string, mixed>, errors: list<array<string, mixed>>}
     */
    public static function validateAndRepair(array $deck): array
    {
        $errors = self::validate($deck);
        if (empty($errors)) {
            return ['ok' => true, 'schema' => $deck, 'errors' => []];
        }
        $repaired = (new Repairer())->repair($deck);
        $remaining = self::validate($repaired);

        return [
            'ok' => empty($remaining),
            'schema' => $repaired,
            'errors' => $remaining,
        ];
    }

    /**
     * Write a deck to disk as a PPTX file. Throws SchemaException on
     * unrecoverable validation errors.
     *
     * Options:
     *   - `tempDir` (string): override the temp dir used to assemble the
     *     archive (for hosts where the system temp isn't writable).
     *   - `allowHttpImages` (bool, default false): when true, `http(s)://`
     *     image sources are fetched and embedded. Off by default — fetching
     *     remote URLs is a security boundary the caller must opt into.
     *   - `limits` (array): of {@see Limits}, `maxLinkLength` applies here. A
     *     longer `href` is left out, as is one {@see Helpers\Link} does not allow.
     *
     * @param  array<string, mixed>  $deck
     * @param  array{tempDir?: ?string, allowHttpImages?: bool, limits?: array<string, int>}  $options
     * @return array{path: string, bytes: int, slides: int}
     *
     * @throws SchemaException
     */
    public static function write(array $deck, string $path, array $options = []): array
    {
        $errors = self::validate($deck);
        if (!empty($errors)) {
            throw new SchemaException(
                'Deck failed schema validation. Call Agent::validateAndRepair() for a recoverable form.',
                $errors,
            );
        }

        return self::makeWriter($options)->write($deck, $path);
    }

    /**
     * Return the PPTX bytes for a deck (no temp file). Same validation
     * semantics + options as {@see write()}.
     *
     * @param  array<string, mixed>  $deck
     * @param  array{tempDir?: ?string, allowHttpImages?: bool, limits?: array<string, int>}  $options
     *
     * @throws SchemaException
     */
    public static function toBytes(array $deck, array $options = []): string
    {
        $errors = self::validate($deck);
        if (!empty($errors)) {
            throw new SchemaException(
                'Deck failed schema validation. Call Agent::validateAndRepair() for a recoverable form.',
                $errors,
            );
        }

        return self::makeWriter($options)->toBytes($deck);
    }

    /**
     * Stream the PPTX bytes as a readable PHP stream resource — the streaming
     * counterpart to {@see toBytes()}, so a controller can return a streamed
     * response instead of buffering the whole body:
     *
     *   $stream = Agent::toStream($deck);
     *   return response()->stream(
     *       fn () => fpassthru($stream),
     *       200,
     *       ['Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
     *        'Content-Disposition' => 'attachment; filename="deck.pptx"'],
     *   );
     *
     * Returns a PHP `resource` (not a PSR `StreamInterface`) to keep dark-slide
     * dependency-free; wrap it in your framework's stream type if you need one.
     *
     * @param  array<string, mixed>  $deck
     * @param  array{tempDir?: ?string, allowHttpImages?: bool, images?: ImageResolver}  $options
     * @return resource
     *
     * @throws SchemaException
     */
    public static function toStream(array $deck, array $options = [])
    {
        $bytes = self::toBytes($deck, $options);
        $stream = fopen('php://temp', 'r+b');
        if ($stream === false) {
            throw new \RuntimeException('Agent::toStream: could not open a temp stream.');
        }
        fwrite($stream, $bytes);
        rewind($stream);

        return $stream;
    }

    /**
     * Construct a writer from the shared options array.
     *
     * `fonts` embeds typefaces in the file: `typeface => [variant => path or
     * bytes]`, variants `regular`, `bold`, `italic`, `boldItalic`. See
     * {@see EmbeddedFonts}. A font that cannot be embedded throws
     * {@see FontEmbeddingException} before anything is written.
     *
     * @param  array{tempDir?: ?string, allowHttpImages?: bool, images?: ImageResolver, charts?: ChartRenderer, fonts?: array<string, array<string, string>>, source?: 'bytes'|'path', limits?: array<string, int>}  $options
     */
    private static function makeWriter(array $options): PptxWriter
    {
        $images = $options['images'] ?? null;
        $charts = $options['charts'] ?? null;
        $fonts = $options['fonts'] ?? [];

        return new PptxWriter(
            $options['tempDir'] ?? null,
            (bool) ($options['allowHttpImages'] ?? false),
            $images instanceof ImageResolver ? $images : null,
            $charts instanceof ChartRenderer ? $charts : null,
            is_array($fonts) && $fonts !== [] ? EmbeddedFonts::fromOptions($fonts, array_intersect_key($options, ['source' => true])) : null,
            Limits::from($options)['maxLinkLength'],
            array_key_exists('allowLocalImages', $options) ? $options['allowLocalImages'] : false,
        );
    }

    /**
     * Read a PPTX file back into the Deck schema. Every field this
     * package writes and the file holds comes back. What another program put
     * there comes back where the schema has a field for exactly that; anything
     * else (masters, other animation effects) is left out, never an error.
     *
     * `limits` changes what an untrusted file can make this do; the defaults are
     * safe. {@see Limits} lists them all:
     *
     *   Agent::read($path, ['limits' => ['maxArchiveBytes' => 200_000_000]]);
     *
     * @param  array{limits?: array<string, int>}  $options
     * @return array<string, mixed>
     */
    public static function read(string $path, array $options = []): array
    {
        return (new PptxReader())->read($path, $options);
    }

    /**
     * Turn a PowerPoint `.potx` template into its `.pptx` twin, or back. `$to`
     * is `document`, `template`, or null to flip whichever it is.
     *
     * Only the main part's content-type value in `[Content_Types].xml` is
     * rewritten; every other zip member is copied as its original record, byte
     * for byte. No reader or writer is in the path, so nothing is reflowed.
     *
     * Macro-enabled packages (.potm, .pptm) are refused, never converted, and
     * so are OpenDocument presentations: dark-slide does not read them.
     *
     * @param  array{limits?: array<string, int>, source?: 'bytes'|'path'}  $options  see {@see Limits::ARCHIVE}
     *
     * @throws \DarkSlide\Exceptions\OfficeTemplateRefused
     * @throws \DarkSlide\Exceptions\ArchiveRefused
     */
    public static function convertTemplate(string $bytesOrPath, ?string $to = null, array $options = []): string
    {
        $limits = Limits::archive(Limits::from($options));
        // Explicit bytes never probe the filesystem; omitted source keeps local guessing.
        $isPath = \DarkSlide\Helpers\InputSource::isPath($bytesOrPath, $options);
        $bytes = $isPath ? \DarkSlide\Archive\SourceArchive::fromPath($bytesOrPath, $limits)->toBytes() : $bytesOrPath;

        return \DarkSlide\Archive\OfficeTemplate::convert($bytes, $to, $limits);
    }

    /**
     * Layout problems that will show on the slides: text that will wrap past its
     * box, text running into another element, boxes off the slide, KPI values too
     * wide for their cells, text too small to read when projected. Read-only.
     *
     * Hand the findings back to the agent that built the deck and let it write
     * again; see {@see Lint} for the metrics and why they are conservative.
     *
     * @param  array<string, mixed>  $deck
     * @return list<array{code: string, slide: int, element: string, message: string}>
     */
    public static function lint(array $deck): array
    {
        return Lint::deck($deck);
    }

    /**
     * Plain-text summary of a deck — slide count, layouts, element counts
     * per type. Useful as an agent tool that "describes" a deck without
     * dumping the full JSON back to the model.
     *
     * @param  array<string, mixed>  $deck
     */
    public static function describe(array $deck): string
    {
        $title = (string) ($deck['title'] ?? 'Untitled');
        $themeName = (string) ($deck['theme']['name'] ?? Schema::DEFAULT_THEME_NAME);
        $slides = $deck['slides'] ?? [];
        $slideCount = count($slides);

        $elementCounts = [];
        foreach ($slides as $slide) {
            foreach (($slide['elements'] ?? []) as $element) {
                $type = (string) ($element['type'] ?? 'unknown');
                $elementCounts[$type] = ($elementCounts[$type] ?? 0) + 1;
            }
        }

        $lines = [
            "Deck: {$title}",
            "Theme: {$themeName}",
            "Slides: {$slideCount}",
        ];
        if (!empty($elementCounts)) {
            $parts = [];
            foreach ($elementCounts as $type => $n) {
                $parts[] = "{$n} {$type}";
            }
            $lines[] = 'Elements: ' . implode(', ', $parts);
        }

        return implode("\n", $lines);
    }

    /**
     * JSON Schema export for LLM tool-use registration. Pass this to your
     * MCP server / agent SDK so the model gets typed field hints.
     *
     * @return array<string, mixed>
     */
    public static function jsonSchema(): array
    {
        return Schema::jsonSchema();
    }

    /**
     * Apply one or more canonical DeckOps to a deck, returning a new deck. The
     * server-authoritative twin of fancy-slides' `reduceDeck` — route
     * `<DeckEditor>`'s `onOp` through this to keep a single reducer.
     *
     * @param  array<string,mixed>  $deck
     * @param  array<string,mixed>|list<array<string,mixed>>  $opOrOps  one DeckOp or a list of them
     * @return array<string,mixed>
     */
    public static function reduce(array $deck, array $opOrOps): array
    {
        $isList = $opOrOps === [] || array_is_list($opOrOps);
        $ops = $isList && (isset($opOrOps[0]) ? is_array($opOrOps[0]) : true) ? $opOrOps : [$opOrOps];

        return Reducer::applyAll($deck, $ops);
    }

    /**
     * Produce the op list that transforms `$a` into `$b`, in the canonical
     * DeckOp vocabulary — broadcastable, replayable, auditable. Guarantees the
     * round-trip property `reduce($a, diff($a, $b)) == $b`.
     *
     * @param  array<string,mixed>  $a
     * @param  array<string,mixed>  $b
     * @return list<array<string,mixed>>
     */
    public static function diff(array $a, array $b): array
    {
        return Differ::diff($a, $b);
    }

    /**
     * JSON Schema for a single canonical DeckOp — ship aligned with
     * fancy-slides' `deckOpSchema()`. Use to validate ops on the wire or to
     * register the op vocabulary as an LLM tool definition.
     *
     * @return array<string,mixed>
     */
    public static function opSchema(): array
    {
        return DeckOpSchema::jsonSchema();
    }

    /**
     * The agent guide: what makes this kind of file professional, and the schema
     * idioms that produce it, distilled from rubric-judged builds. Give it to a
     * model with the schema; it works with any agent loop. The same bytes ship in
     * the Node and Python packages (each pins the hash).
     */
    public static function guide(): string
    {
        $path = dirname(__DIR__).'/agent-guide/professional-decks.md';
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new \RuntimeException('[dark-slide] agent-guide/professional-decks.md is missing from this install.');
        }

        return $text;
    }
}
