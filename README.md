# DarkSlide

[![Fancified](art/fancified.svg)](https://particle.academy)

PHP package for reading and writing presentation files (`.pptx`) from a
JSON-friendly schema. Framework-agnostic core with an optional Laravel
adapter. Designed to round-trip with the
[`@particle-academy/fancy-slides`](https://github.com/Particle-Academy/fancy-slides)
JS package's `Deck` schema — what the JS editor emits, DarkSlide writes
to a real Office Open XML file that opens in PowerPoint, Keynote,
Google Slides, and LibreOffice Impress.

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/dark-slide/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->

## Pictures in a deck you did not write

A deck is somebody's input, so a picture address in it opens no file and makes
no request unless your app allows it. Pictures sent as `data:` addresses always
work. If your decks name local pictures, say which folder they are in:

```php
Agent::toBytes($deck, ['allowLocalImages' => '/srv/app/pictures']);
```

- A list of folders works too. A relative name is looked up in the first one.
- `..` and links are followed first, and the file must really be inside a folder
  you named and be a PNG, JPEG, GIF, WebP or SVG picture.
- `true` allows any local picture. Use it only for decks your own code writes.
- `allowHttpImages` does the same for web addresses, and is off too.
- A picture that is not allowed, not there or not a picture becomes an
  `[image: …]` placeholder.

Never let a model or an upload choose these options.

## Source selection belongs to the host

For PHP's `convertTemplate`, the app must pin `{"source":"bytes"}`
when it passes user-supplied contents. A trusted local file may use
`{"source":"path"}`; a missing explicit path is an error. Omission keeps legacy
local guessing, but never selects a `scheme://` URL as a path. An upload or the
model must never choose this setting. APIs that distinguish bytes from a path
by their input type already avoid this guessing: pass bytes for contents.

Host-supplied fonts use the same choice: pass `['source' => 'bytes']` with
`fonts` to `write`, `toBytes` or `toStream`, or as the second argument of
`Fonts\EmbeddedFonts::fromOptions`. It applies to every supplied font. To mix
trusted local fonts and uploaded fonts, load the authorized local files in the
app first and pass all fonts as bytes. Font options do not come from deck JSON.

## Why

Archive reads enforce [limits you can set](#limits): 64 MiB input/part, 256 MiB
expanded data, 16,384 members and 1000:1 expansion by default. Corrupt, duplicate, unsafe or unsupported
ZIP entries raise `DarkSlide\Exceptions\ArchiveRefused` with a constant `reason`.
These archive checks do not promise support for every PowerPoint XML construct.

Sister project to [`holy-sheet`](https://github.com/Particle-Academy/holy-sheet)
(XLSX writer). The two share an "agent emits JSON, PHP writes a real
document" pattern:

| Document type | JS authoring | PHP writing |
|---|---|---|
| Spreadsheets | fancy-sheets | holy-sheet |
| Presentations | fancy-slides | **dark-slide** |

## Quickstart

```php
use DarkSlide\Agent;

$deck = [
    'id' => 'demo',
    'title' => 'My deck',
    'theme' => ['name' => 'default'],
    'slides' => [
        [
            'id' => 's1',
            'layout' => 'title',
            'elements' => [
                [
                    'id' => 'e1',
                    'type' => 'text',
                    'x' => 0.1, 'y' => 0.4, 'w' => 0.8, 'h' => 0.2,
                    'content' => 'Welcome to dark-slide',
                    'format' => 'plain',
                    'style' => ['fontSize' => 56, 'weight' => 'bold', 'align' => 'center'],
                ],
            ],
        ],
    ],
];

// Validate before writing — catches malformed agent output
$errors = Agent::validate($deck);
if (!empty($errors)) {
    foreach ($errors as $e) {
        echo "{$e['path']}: expected {$e['expected']}, got {$e['got']}\n";
    }
    exit(1);
}

// Write to disk
$result = Agent::write($deck, '/tmp/my-deck.pptx');
// $result === ['path' => '/tmp/my-deck.pptx', 'bytes' => 18432, 'slides' => 1]

// Or get the bytes in memory (no temp file)
$bytes = Agent::toBytes($deck);
```

## Laravel

```php
use DarkSlide\Laravel\Facades\DarkSlide;

DarkSlide::write($deck, storage_path('app/decks/demo.pptx'));

return response(DarkSlide::toBytes($deck), 200, [
    'Content-Type' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'Content-Disposition' => 'attachment; filename="demo.pptx"',
]);
```

## Schema

Mirrors `@particle-academy/fancy-slides`'s `Deck` shape exactly, and draws it
the same size.

- **Position and size** (`x`, `y`, `w`, `h`) are 0..1 fractions of the slide.
- **Every length** (`fontSize`, `strokeWidth`, `letterSpacing`, `spaceBefore`,
  `spaceAfter`, `padding`, `radius`, border and accent-bar widths, table row
  heights) is a design pixel on a canvas `theme.slideWidth` wide (1920 by
  default), and keeps its share of the slide: `points = px × 720 / slideWidth`.
  `fontSize: 96` is 36pt, 5% of the slide width, exactly as fancy-slides shows it.
- **`theme.aspectRatio`** (width / height, 16/9 by default) shapes the slide,
  which is always 10 inches wide.

`Agent::jsonSchema()` is the full reference: every field carries a description
with its unit and a worked example, and that is what an LLM tool definition
should be given.

### Upgrading from 0.9

0.9 halved `fontSize` into points and took the other lengths as points. To keep
0.9's output exactly, set `theme.slideWidth` to `1440` and double every length
that was in points (`padding`, `letterSpacing`, `spaceBefore`, `spaceAfter`,
`radius`, border and accent-bar widths, row heights, `strokeWidth`). Font sizes
stay as they are.

## Element coverage (v0.5)

| Element | Writer | Reader |
|---|:-:|:-:|
| text   | ✅ markdown spans + headings (`# / ## / ###`) | ✅ markdown spans, headings, bullets, spacing, box decoration |
| image  | ✅ data URI, local files and HTTP when the app allows them; `fit` (fill/cover/contain/scale-down) + `crop` | ✅ as data URI, with `fit`, `crop` and `alt` |
| shape  | ✅ (rect, rounded-rect, ellipse, triangle, line, arrow) | ✅ with `radius`, stroke and label |
| code   | ✅ syntax-highlighted runs (JS/TS, PHP, JSON, bash, CSS, Python, HTML) | ✅ as `code`; as text once somebody edited it |
| table  | ✅ real `<a:tbl>` (header + striped body rows) | ✅ columns, rows, cell styles, borders and spans |
| background | ✅ solid color, gradient (`linear-gradient(…)`), image | ✅ solid, gradient, image-as-data-URI |
| chart  | ✅ native OOXML chart parts (bar / line / area / pie / scatter) from an ECharts-style `option`; graceful image / placeholder fallback | ✅ native charts, as `option` |
| embed  | not representable in pptx | n/a |
| transitions | ✅ per-slide `transition` (fade / slide / zoom) + deck `defaultTransition` | ✅ per slide |
| animations | ✅ per-element `animation` (fade / fly-in / zoom / wipe) → `<p:timing>` build steps | ✅ the same four effects; any other is left out |

`rotation` and `href` are written and read on every element PowerPoint can put
them on.

**What a read cannot give back**, because the file does not hold it: the ids of
the deck and its slides, the theme's name, `theme.slideWidth`, `narration`,
slide `metadata`, a background's `imageFit`, and an element's `z`, `locked` and
`hidden`. `theme.defaultTransition` comes back on each slide, `html` text as
the plain text it was written as, and a `kpiBand` or `metadataGrid` as the table it became. The whole
list, with the reason for each, is `notRecoverable` in
`tests/fixtures/round-trip-cases.json`.

**Files from other programs.** A deck states lengths on a canvas 1920 wide, so a
length is read as its share of the slide it is on: 18pt on PowerPoint's 13.33 inch
slide is `fontSize: 36`. The slide this package writes is always 10 inches wide, with
the shape the deck has. Colours given by the theme's names read as the colours
they stand for, with `lumMod`, `lumOff`, `tint`, `shade` and `alpha` applied. What a
shape takes from a style, a placeholder or the master (its size of type, for one)
is not looked up, and is left out.

### What is lost without a word

These changes happen without a word: no error, and nothing in the result says so.
If one matters to your app, keep the original file, and show a deck you did not
write as read-only.

In a deck this package wrote itself:

- An SVG picture with `contain`, `cover` or `scale-down` is stretched, and reads as `fill`.
- A background's `imageFit` is ignored: the picture is stretched.
- `weight` is bold or not. 600 comes back as 700; 300 and 500 are lost.
- An `accentBar` at the top or bottom becomes one at the left.
- An outline, an accent bar and the fill or rules of a table cell are written solid, however see-through they were.

In a deck from another program:

- Everything on the master and the layout: a template comes back without its artwork.
- Shapes other than `rect`, `rounded-rect`, `ellipse`, `triangle`, `line` and `arrow`, connectors, SmartArt, ink and comments. A shape with words keeps the words.
- A gradient or pattern becomes its first or foreground colour. A picture as a fill is no fill.
- Colours and sizes a shape, a placeholder or a table takes from a style. Text that states no size or colour is written at 28 pixels in the deck's text colour, and a shape that states no outline gets one in the accent colour.
- A link, colour, size or typeface on part of a text. The text takes the look of its first words.
- The sizes of text in a chart.
- Numbering starts again after an item with a line break in it, and its later lines lose their indent.
- Shadows and other effects, and transitions other than fade, push and circle and entrances other than fade, fly-in, zoom and wipe.
- The size of the slide. It is written 10 inches wide, in the same shape.

### Reading is deterministic

`Agent::read()` is a **pure function of its bytes.** The same `.pptx` read
twice — in the same second or a year apart, on this machine or another —
returns an identical structure, down to every generated id. Reads can therefore
be stored and diffed: two reads of unchanged bytes diff to nothing.

The deck `id` is `imported-<crc32 of the deck>`, and an element whose
`<p:cNvPr>` carries no `name` to borrow one from gets `imported-<slide>-<nth>`
from its position in the file.

The CRC-32 is taken over the **deck this returns**, not over the package bytes.
That distinction is the whole point: a digest of bytes identifies a
*serialisation*, and two serialisations of one deck are never byte-equal — a
re-save rewrites `ppt/slides/slideN.xml` for a deck carrying a shape or a code
block, quite apart from the save timestamp. So the guarantee is:

> **Any two byte layouts that read to the same structure get the same id.**

Read that precisely. It does **not** say that a file from another producer and
one of ours "of the same deck" share an id — that holds only as far as `read()`
normalises them to the same structure, which is not promised.

Before 0.10.1 the first came from `time()` and the second from `random_int()`. 0.10.1 and 0.10.2
both derived it from the package bytes, which is why 0.10.3 is the third attempt
at one defect.

### What's new in v0.5

- **Element entrance animations**. Add `animation: { effect, trigger?, direction?, duration?, delay?, order? }` to any element (`effect`: `fade` / `fly-in` / `zoom` / `wipe`). `direction` is the side it comes from: `left` = from the left edge, `right` = from the right edge, `up` = from the bottom edge moving up, `down` = from the top edge moving down. The default is `left`. Slides with animations emit a real `<p:timing>` tree: builds are sorted by `(order, index)` and grouped into click steps (`on-click` opens a step; `with-prev` / `after-prev` attach to it), mirroring fancy-slides' build sequencer. Each build targets its shape by the exact `<p:cNvPr id>` it was emitted with; animated shapes start hidden and reveal when their build fires. Elements without `animation` are unaffected.

### What's new in v0.4

- **Slide transitions**. Add `transition: { kind, duration?, direction? }` to a slide (`fade` / `slide` / `zoom`), or a deck-wide `theme.defaultTransition`. `direction` means the same as for an animation; the default is `right`.
- **Image fit + crop**. `fit` is honoured (`fill` / `cover` centre-crop / `contain` & `scale-down` letterbox) and an explicit `crop: {x,y,w,h}` maps to `<a:srcRect>`. Opt-in remote fetch via `Agent::write($deck, $path, ['allowHttpImages' => true])` (off by default).
- **Native charts**. `chart` elements emit real `ppt/charts/chartN.xml` parts (no embedded workbook — literal caches) translated from an Apache ECharts-style `option`. Unsupported options fall back to a pre-rendered image or a titled placeholder.
- **Theme + layouts**. `theme.colors` / `theme.fonts` map into the pptx clrScheme + fontScheme, and all 8 layouts ship as real `slideLayoutN.xml` parts so PowerPoint recognises each slide's layout role.

### What's new in v0.3

- **Markdown headings**. `# / ## / ###` paragraph prefixes in `format: "markdown"` text elements emit larger bold runs in the pptx.
- **Syntax-highlighted code blocks**. The `code` element now ships one `<a:r>` per token, colored by kind (keyword / string / comment / number / builtin / punctuation). Pure-PHP tokenizer, zero third-party deps. Languages: `javascript`, `typescript`, `jsx`, `tsx`, `php`, `json`, `bash`, `css`, `python`, `html`.
- **Reader fidelity for v0.2 features**. Tables, gradients, embedded images, and inline bold/italic/code spans now round-trip back to the Deck schema.

## PowerPoint templates (.potx)

A `.potx` is a `.pptx` whose main part is declared a template.
`Agent::read()` reads one exactly as its twin and adds
`"sourceKind": "template"` (the deck `id` is unchanged by it: it digests
content, and the content is the same). A presentation read has no
`sourceKind` key.

```php
Agent::read('brand.potx');            // [..., 'sourceKind' => 'template']
Agent::convertTemplate('brand.potx'); // .pptx bytes ('document' | 'template' | null = flip)
```

```
vendor/bin/dark-slide template:convert brand.potx brand.pptx
vendor/bin/dark-slide template:convert deck.pptx deck.potx --to=template
```

Conversion rewrites only the content-type value in `[Content_Types].xml`;
every other zip member is copied as its original record, byte for byte.
Refused with `DarkSlide\Exceptions\OfficeTemplateRefused` (constant `reason`):
`.potm` (`macro_enabled`; never read, never converted, and a `.pptm` is not
converted either) and a package declaring another family's template
(`family_mismatch`). The archive guards apply first. OpenDocument `.otp` /
`.odp` are not handled: dark-slide has no ODF presentation reader.

### Limits

A file can come from anyone, so a read is bounded. Every bound is yours to set:
raise one for files you trust, lower one to be stricter.

```php
$deck = Agent::read('huge.pptx', ['limits' => ['maxArchiveBytes' => 200_000_000]]);
```

| Limit | Default | Past it |
| --- | --- | --- |
| `maxArchiveBytes` | 67108864 | the file is refused: its size |
| `maxEntries` | 16384 | the file is refused: how many parts it holds |
| `maxPartBytes` | 67108864 | the file is refused: one part, expanded |
| `maxExpandedBytes` | 268435456 | the file is refused: stored expanded parts plus additional content uses and derived text beyond what its source stores |
| `maxCompressionRatio` | 1000 | the file is refused: how much a part expands |
| `maxAttributes` | 256 | the file is refused: attributes on one XML element |
| `maxNamespaceLookups` | 250000000 | the file is refused: namespace declarations in scope, added up over its elements and attributes |
| `maxGroupDepth` | 32 | what is in a deeper group is left out |
| `maxLinkLength` | 8192 | the link is left out, by the writer too |
| `maxCodeCharacters` | 500000 | later code blocks in the file read as text |
| `maxCodeLineLength` | 5000 | the code block reads as text |
| `maxCodeLanguageLength` | 64 | the code block reads as text |
| `maxBlankChartPoints` | 100000 | points the file claims but does not hold are left out |
| `maxAnimationDepth` | 4 | an effect nested deeper below its click is left out |

The expanded-byte budget is shared across the whole file. A stored part
counts once; additional uses as content (including notes and charts)
count again. Borrowing cached layout, master or theme metadata adds no byte
charge. Chart text derived beyond the text stored in that series shares
the same budget. Counts start fresh for each read.

A picture used many times is encoded once and held once in memory per read;
its uses share the same data URI and add no repeated-byte charge. An app
that serializes the deck as JSON writes that picture out at every use.
If you do that with files from other people, limit your own output size.

When writing, identical picture bytes with the same extension share one media
part across image elements, backgrounds and chart images. Inline sources are
decoded once per write; handling of other sources is unchanged. Part names
follow the first use, while relationship IDs remain per use.
The writer has no picture-count or picture-byte cap: archive limits apply to
reading the resulting file, where each stored media part counts once. Fonts
and link limits are unchanged.

Lengths of text are UTF-8 bytes. `convertTemplate()` takes the first seven, and `write()` and `toBytes()`
take `maxLinkLength`. A name that is not in the table, or a value that is not a
whole number, raises `ArchiveRefused` with the reason `archive_limits`.

## Agent tool-use surface

`Agent::validateAndRepair($schema)` returns `['ok' => bool, 'schema' => array, 'errors' => list]` — wire it into your LLM tool to give the agent structured feedback on its emitted decks. Mirrors holy-sheet's pattern.

## License

MIT

---

## ⭐ Star Fancy Dev Kit

If this package is useful to you, a quick ⭐ on the repo really helps us build a better kit. Thank you!
