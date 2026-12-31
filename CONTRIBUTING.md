# Contributing to particle-academy/dark-slide (PHP)

Notes for anyone, human or agent, working ON this package's code. How to USE the
package is in [AGENTS.md](./AGENTS.md); what it is, is in [README.md](./README.md).
`CLAUDE.md` is a symlink to this file, so Claude Code reads these notes when it
works in this repo.

This file describes **this repository's code**: its API, its invariants, and the
traps in it. Process rules — release lifecycle, publishing, version policy,
backports — live in the envelope's `RULES.md` and must never be copied here; a
copy on a maintenance branch would freeze a rule that has since changed, with
nothing to flag it.

## What this is

A `.pptx` writer + reader with **no runtime dependencies** beyond `ext-zip`,
`ext-dom` and `ext-libxml`. It is one of three engines that must produce the
same document from the same deck:

| | |
|---|---|
| PHP | this repo — **the reference** |
| Node | `@particle-academy/dark-slide` |
| Python | `fancy-dark-slide` |

The deck model is plain arrays and `Schema\Validator` is the gate. Loose agent
JSON is the *input format*; `Agent::validateAndRepair()` exists to rescue it.

## The invariant everything else serves

> **This engine's OOXML parts are the reference the other two are diffed
> against.**

`dark-slide-js/tests/parity.test.ts` and `dark-slide-py/tests/test_parity_php.py`
both run THIS package as a subprocess and compare every part. So:

- **Never build XML with `DOMDocument` on the write side.** Attribute order,
  self-closing style and the absence of inter-element whitespace are all part of
  the output. `Helpers\Xml` is an escaper, not a serialiser, and the writer
  concatenates strings.
- **A change here breaks two other repos** until they are ported. Land all
  three, or land none.
- The reader is different: nothing is serialised on the read side, so
  `Reader\PptxReader` uses SimpleXML freely, through `Archive\PartXml`.
- **Every XML part is parsed through `Archive\PartXml`, which refuses a
  `DOCTYPE`.** A presentation part never carries one, and an internal DTD subset
  is the entry point for entity expansion. A refusal looks like malformed XML, so
  each caller keeps its own handling of a part it cannot read. A part read with
  patterns rather than parsed goes through `readablePart()`, for the same reason.
  The exception is `[Content_Types].xml`, whose declarations decide which other
  refusals apply: a `DOCTYPE` there refuses the package with `ArchiveRefused`. A
  test fails if `src/` parses XML anywhere else. Don't replace this with a search
  of the bytes: `DoctypeRefusalTest` holds the cases.
- **`read()` is a PURE function of its bytes**, and that is a contract rather
  than an observation. The same package read twice — in the same second or a
  year apart, on any machine — returns an identical structure, down to every
  generated id, because consumers store reads and DIFF them: one clock- or
  RNG-derived field turns a diff of unchanged content into a whole-deck replace.
  The deck id is CRC-32 over a canonical encoding of the deck itself; an element
  whose `<p:cNvPr>` carries no `name` is numbered by its position in the file.
  (Our own writer names every `<p:cNvPr>` the reader consults — measured across
  10 fixtures and 27 such nodes — so our decks never reach that fallback; files
  from other producers are what reach it.) Nothing on the read
  side may put the clock, a random number or the environment into a returned
  value. Guarded by `tests/Unit/ReaderIsPureTest.php`.

  Both parity suites used to DELETE the deck id before comparing, so neither
  could see this — a comparison that drops the field it cannot explain asserts
  nothing about it, and all three engines had the same bug, which a suite that
  only detects disagreement will never report.

  **The id is a digest of the CONTENT, and that took three releases to get
  right.** 0.10.1 hashed the whole package, so it followed the writer's clock.
  0.10.2 excluded the clock-bearing `docProps/core.xml`, which removed ONE source
  of byte variance and left the rest — a deck with a shape or a code block
  re-serialises to different `ppt/slides/slideN.xml` bytes, so the id still moved
  while the structure sat perfectly still. Bytes were simply the wrong basis: a
  digest of bytes identifies a SERIALISATION, and no exclusion list makes two
  serialisations of one deck byte-equal.

  **And the id is therefore NOT something a differ reconciles.** An id can be
  *equal across serialisations* or *stable across edits*; no derivation gives
  both, and a content digest is the first by construction. `Differ::diff()`
  excludes the top-level `id` from its whole-deck verification, no op carries it,
  and a granular result keeps the SOURCE deck's id — stale on purpose, because
  only a read may mint one. Comparing it there made every edit fail verification
  and fall back to a whole-deck `deck.replace` (v0.10.3, caught by a consumer).
  Slide and element ids are not derived and stay in every comparison: they are
  the identity the granular ops are keyed on.

  The suite could not see it because every dataset in the round-trip test pinned
  one id — it varied titles, themes, elements and slides, and never the one field
  that moves on every real edit. `Differ`, `Reducer` and `DeckOpSchema` are
  **PHP-only**; the Node and Python engines have no twin to port this to.

  **The canonical encoding is a cross-engine contract, not an implementation
  detail.** Three engines must digest one structure to one value, so the encoding
  is written out in full in each reader and must be changed in all three at once.
  The traps it exists to close: number TYPE differs by language (`int/int` is an
  int in PHP, always a float in Python, always a double in JS) and float
  RENDERING depends on PHP's `serialize_precision` ini, so numbers go in as raw
  IEEE-754 bits; PHP cannot tell an empty list from an empty map, so both
  collapse to one marker; keys are sorted, and every key a read deck contains is
  machine-generated ASCII, which the purity suite CHECKS rather than assumes.

  **`tests/fixtures/foreign-libreoffice.pptx` is the first `.pptx` fixture any of the three repos
  ever had.** Every other fixture is written by our own writer at test time,
  which is one blind spot shared by all three — the reader's RNG path went
  unexercised the same way. It is produced with LibreOffice; regenerate it with
  the command in the purity suite's docblock.

## Layout

```
src/
  Agent.php                 the public façade (validate / write / toBytes / read / lint)
  Lint.php                  layout findings from the deck alone; messages are byte-identical
                            across the three engines (the tests pin the strings)
  Schema/                   Schema · Validator · Repairer
  Writer/PptxWriter.php     string building; the byte contract lives here
  Reader/PptxReader.php     SimpleXML; best-effort, degrades rather than raises
  Table/TableResolver.php   loose table element -> fully-decided cells
  Table/Composites.php      kpiBand / metadataGrid -> a table element
  Text/BoxDecoration.php    a text box's fill, outline, radius, insets, accent bar
  Helpers/                  Xml · Color · Emu · MarkdownInline · SyntaxHighlighter
                            · ChartTranslator
```

## The table model

`Table\TableResolver` is a **pure function**: a loose table element and a theme
go in, a table whose every cell carries every decision comes out. The writer
serialises what it is handed and makes no styling choices of its own.

Its output is in **points and 6-digit hex, never EMU**, deliberately: the same
decisions are what `last-word` needs for docx (`w:tcBorders` / `w:tcMar` /
`w:vAlign` / `w:gridSpan`), and a model expressed in one format's units cannot
be shared. The decisions are pinned cross-language in `fancy-conformance` as
`dark-slide/table-cell-model`.

**Precedence is the design**, and it is the half that byte parity cannot reach:

```
cell > row > column > band (header|stripe|body) > table > theme > default
```

**An absent key and a `false` key are different.** Absent falls through to the
next layer; `false` STOPS the chain and means off. That is why the resolver uses
`array_key_exists` rather than `??` in the places it does, and it is the most
likely thing for a port to get wrong — `?? ` passes the common case and fails
every "turn this one off" case.

## Traps

### 1. `<a:tcPr>` has a fixed child order

`lnL, lnR, lnT, lnB, …, fill`. Emitting the fill first parses fine and produces
a file whose **fill is dropped on the floor** by the reader. Found by rendering,
not by reading the spec.

### 2. `gridSpan` / `rowSpan` / `hMerge` / `vMerge` belong on `<a:tc>`

Not on `<a:tcPr>`. On `tcPr` they are well-formed and **silently ignored**, so
the table renders unmerged with no error anywhere.

### 3. "No border" is STATED, never omitted

An absent `<a:lnL>` is not an absent rule — it is an *unspecified* one, and a
reader fills it in from its own default table style. LibreOffice draws a full
grid over a table carrying no line elements at all, which is exactly how a
`borders: false` metadata panel came back fully ruled. Emit
`<a:lnL><a:noFill/></a:lnL>`.

The same shape applies to shapes: `<a:ln w="0">` is a **hairline** in every
renderer tested, not an absence. "No outline" is `<a:ln><a:noFill/></a:ln>`.

### 4. A left accent bar is a gradient, not a second shape

DrawingML has no per-side border on a shape — `<a:ln>` is all four sides or
none. `<a:gradFill>` with two stops at ADJACENT positions is a hard edge, so
`Text\BoxDecoration` paints a bar and a flat tint in ONE shape. The alternative
(a background rect plus a thin rect plus a text box) costs three elements, a
z-order the author has to get right, and two extra shape ids for the animation
builder to renumber.

### 5. Every length is a design pixel, converted in ONE place

`Helpers\DesignUnits::toPt()` is `px * 720 / designWidth`, where `designWidth` is
`theme.slideWidth ?? 1920` and 720 is the 10in slide in points. `fontSize: 96` is
36pt, which is 5% of the slide width in PowerPoint and in fancy-slides alike.

- It applies to every AUTHORED length: `fontSize`, `strokeWidth`, `letterSpacing`,
  `spaceBefore`/`spaceAfter`, `padding`, `radius`, border and accent-bar widths,
  table row heights, and the composites' own defaults.
- It does NOT apply to PowerPoint-native defaults that were never authored: the
  7.2pt / 3.6pt insets, a 1pt box outline, a 0.75pt table rule, 40pt / 30pt
  minimum rows, a 4pt accent bar, the 8pt gutter. A deck that never sets those is
  unaffected, which is the point.
- Compute it in exactly that order (`px * 720 / width`) in every engine. The EMU
  and hundredths-of-a-point values are rounded from it, and a different operation
  order can move a result across a rounding boundary.
- `theme.aspectRatio` shapes the slide height (`DesignUnits::slideHeightEmu()`),
  so every Y conversion takes `$this->slideHeightEmu`, never the 16:9 default.

**Until 0.10 this was a halving** (`fontSize / 2`, 8pt floor) with every other
length taken as points, on a 720pt slide. That made PowerPoint text a third larger
than the fancy-slides preview, `Layout::fit` assumed a third canvas (1280), and one
style object mixed two units. `theme.slideWidth: 1440` reproduces the old
halving exactly; `tests/fixtures/reference-deck.json` uses it, with its
former point lengths doubled, so the acceptance deck still renders as it did.

### 6. Composites are sugar and are read back as their expansion

`kpiBand` and `metadataGrid` become a `table` in `buildElementXml` before
anything is serialised. That keeps the OOXML surface and the reader shape
unchanged, and keeps `@particle-academy/fancy-slides` able to render the schema.
The cost is a one-way loss: read a deck back and a composite is the table it
became. Documented rather than hidden — a reader inventing intent it cannot
recover is worse.

### 7. The reader must not assume a header row

Whether row 0 is a header is declared by `<a:tblPr firstRow="1">`. Assuming it
promoted a row of DATA to column labels and dropped it from the rows. Every
`metadataGrid` and `kpiBand` is a header-less table, so this is the common case.

### 8. A read must be a fixed point of write-then-read

The reader recovers the theme, a text element's style and a shape's paint
(0.17), and `ReaderKeepsStylingTest` writes what it read and demands the same
slide and theme parts. Two rules keep that true, and both are easy to undo:

- **State "none".** A shape with `<a:noFill/>` reads as `fill: "transparent"`,
  never as an absent key: an absent `fill` writes the default tint, so leaving
  it out ADDS paint on the next write.
- **Do not report what the writer would add anyway.** The writer records
  Consolas as the mono face when a deck names none, so the reader reports
  `fonts.mono` only when it is something else. Reporting the default made a
  foreign deck gain a key on its first trip through ours and change its id,
  which `ReaderIsPureTest`'s foreign-fixture case caught.
- **What the writer expresses, the reader returns.** `round-trip-cases.json` has
  a case for every field of the schema, or a reason in `notRecoverable`, and a
  test fails for a field with neither. Add the case with the field. The file is
  generated once and copied to all three engines; the copies must stay the same.
- **A near match is left out.** An effect, transition, dash or bullet the schema
  has no word for gives no key. Mapping it to a similar one would change a
  person's deck on the next write.
- **A code block is only read as `code` while it is still one.** The writer
  leaves a note in the shape's `p:extLst`; the reader highlights the words again
  and wants the same runs, colours and face. Any edit makes it a plain text box.
  So a change to the highlighter turns the code blocks of older files into text.

### 9. A relationship id is used once in a part

A slide's own relationships are `rId1` (layout) and `rId2` (notes). Everything
else on it has a named id: `rIdImage1`, `rIdLink3`, `rIdChart1`. Files written
before that gave a picture `rId1` too; the reader still opens them, because the
later entry in the part wins (`relationship-ids.json` holds one).

### 10. A deck opens no address by itself

A deck is hostile input. Only `data:` pictures work unconditionally. A local file
needs `allowLocalImages` and `http(s)` needs `allowHttpImages`, both from the
caller. Local files go through `Images\LocalImageSource` and nowhere else: it
follows links before it judges the folder, refuses names on other computers,
embeds only bytes that are a picture, and gives one answer for "not allowed",
"not there" and "not a picture". `tests/fixtures/local-image-policy.json` is
shared with the Python package.

## What PPTX cannot express

Worth knowing before designing around it:

- **A table header row that repeats across a break.** DOCX has `w:tblHeader`;
  PPTX has no pagination at all, so a table taller than its frame is clipped,
  not continued. Author it as two tables on two slides.
- **Anything else pagination-derived** — running headers keyed to a page number,
  "continued" labels, orphan/widow control. (A slide *number* via `<a:fld>` is a
  different thing and is reachable.)
- **Producer-computed auto-fit.** `<a:normAutofit fontScale="…">` exists, but the
  scale has to be computed from text metrics this package does not have and will
  not grow. PowerPoint recomputes on edit; on first open it honours whatever is
  stored, so emitting a guess is worse than emitting nothing.
- **Row height as "auto".** `<a:tr h>` is required. It behaves as a minimum in
  every renderer tested, which is close enough, but there is no declarative
  "fit the content".

## Embedded fonts (`Fonts\`)

Opt-in through the write options (`fonts: typeface => [variant => path|bytes]`),
never through the deck: an agent names a face, the host supplies the licensed file.

- **`.fntdata` is an EOT, not a `.ttf`.** Verified by rendering in LibreOffice 26:
  an uncompressed EOT renders the embedded face; the same font stored raw, or
  GUID-obfuscated as Word does, falls back. `FontEmbeddingTest`'s render case
  (`DARK_SLIDE_RENDER=1`) goes red if the wrapper is dropped.
- **Uncompressed.** LibreOffice's libeot here cannot read MicroType Express.
- **TrueType outlines only** (`OTTO` and `ttcf` are refused). LibreOffice renders a
  CFF font too, but PowerPoint's acceptance is unverified.
- **The licence is enforced here or nowhere.** LibreOffice renders a font whose
  `fsType` forbids embedding, so `EmbeddedFonts` refuses Restricted License
  (without a less restrictive bit) and bitmap-only.
- **Refusals throw, together, before anything is written.** A skipped font is a
  deck in a substitute face with nothing saying so.
- **No font supplied means no byte changes**, which keeps both parity suites green.
  `embedTrueTypeFonts="1"` REPLACES `saveSubsetFonts="1"` only when a font is
  embedded: that flag declares subsets, and these are whole fonts.
- **PowerPoint and Google Slides are not verified.** Neither is installed here.
- Tests use `tests/Support/GeneratedFont`, a TrueType font built in memory, so no
  third-party font file is ever committed.

Also worth recording: **LibreOffice Impress does not honour `hMerge` on import.**
It draws the split rule and both cell texts. The construction is spec-correct and
is what PowerPoint expects, but it cannot be verified by rendering in Impress, so
nothing in the reference deck depends on merging for its look.

## The agent guide is shipped surface

`agent-guide/professional-decks.md` is what `Agent::guide()` returns and what a
model builds from, so it is part of the API. Release checklist:

- [ ] guide reviewed against this release's CHANGELOG

`AgentGuideCoversTheApiTest` fails on a public `Agent` method the guide never
names; it cannot tell whether a new option or behaviour is described, which is
what the review is for. Edit all three copies, then all three hash constants.

## Testing

```bash
composer install
vendor/bin/pest
```

`tests/fixtures/reference-deck.json` is the acceptance artifact — nine slides
covering every rich construct — and is loaded by the Node and Python parity
suites from this repo, so the three engines are compared on the same bytes
rather than on three transcriptions of the same intent. Do not move it without
updating both.
