# Changelog

## [Unreleased]

## [0.26.2] - 2027-01-01

### Security

- A small crafted presentation could consume far more memory or time than
  its size suggests. Additional notes, charts and derived text share the existing
  configurable expanded-byte budget, and sparse tables avoid unnecessary
  work. Shared pictures are encoded and held once per read, without a
  per-use picture charge. Stored first uses remain unchanged. **Consumer action:** upgrade
  if you read presentations from other people; raise a limit only for
  trusted files after measuring them.

### Fixed

- Saving a deck with repeated pictures now stores identical bytes with the same
  extension once per file, including backgrounds and chart images. Each slide
  keeps its own relationships. Decks without repeated pictures keep the same
  output bytes. **Consumer action:** none.

- A deck that supplies `metadata.created` and `metadata.modified` always gives the same bytes. The files
  inside the `.pptx` still carried the time of writing, so two writes more than two seconds apart differed
  although the contents were the same. **Consumer action:** none.


## [0.26.1] - 2026-12-31

### Fixed

- Reading slides that share notes or a chart parses each of those parts once
  per read. Slide-specific chart colours, returned data and read limits stay the
  same. **Consumer action:** none.

## [0.26.0] - 2026-12-31

### Security

- **BREAKING: a picture in a deck no longer opens a local file unless your app allows it.** Until now the
  writer read any path or `file://` address a deck named, whatever kind of file it was, and put its contents
  in the presentation. Anybody who could send you a deck could read files your app can read.
  **Update now if a user, a model or another program writes any part of your decks.** All earlier versions
  are affected.
  **Consumer action:** pictures sent as `data:` addresses need nothing. If your decks name local pictures,
  say where they are: `Agent::toBytes($deck, ['allowLocalImages' => '/srv/app/pictures'])`, or a list of
  folders. `write()`, `toStream()`, the `DarkSlide` class and its Laravel facade take it too. `true` allows
  any local picture and is only for decks your own code writes. Only PNG, JPEG, GIF, WebP and SVG files are
  embedded, known by their contents and not by their name.
- **BREAKING: `LocalFileImageResolver` returns only pictures, and only from inside its folder.** `..` and
  absolute paths used to lead out of it. Nothing to do if your pictures are in the folder you gave it.
- For user-supplied contents, the app must select `source: "bytes"`; use `path`
  only for a trusted local file. The explicit mode never falls back to the
  other interpretation. Omitted source keeps local guessing, except scheme
  URLs are never paths. Upgrade and pin the input mode at upload boundaries.
- Host-font options accept the same source choice; apps supplying uploaded
  fonts should select bytes for every supplied font.

## [0.25.0] - 2026-12-30

### Security

- **BREAKING: a small hostile file can no longer keep a reader busy for minutes.** A file with more than 256
  attributes on one XML element is refused with `ArchiveRefused`: `reason` is `archive_limit`, and the new
  `limit`, `max` and `actual`, and the message, name the limit `maxAttributes`, its value and what the file
  needs. A part in an encoding that these files do not use (UTF-7 or EBCDIC, say) is refused too, with the
  reason `archive_unsupported`. Files from Office, LibreOffice and this package are far below the limit and
  read as before.
  **Consumer action:** none. If a file you trust is refused, raise the limit:
  `Agent::read($file, ['limits' => ['maxAttributes' => 1000]])`. `convertTemplate()` takes it too.
- **BREAKING: a small hostile file can no longer keep a reader busy, second limit.** The namespace
  declarations in scope, added up over the elements and attributes of a file, may be 250 million. Past that
  the file is refused as above, with the limit `maxNamespaceLookups`. Files from Office, LibreOffice and this
  package are far below it.
  A layout, a master and a theme are parsed once however many slides use them.
  **Consumer action:** none. If a file you trust is refused, raise the limit:
  `Agent::read($file, ['limits' => ['maxNamespaceLookups' => 1_000_000_000]])`, wherever `maxAttributes` goes.

## [0.24.0] - 2026-12-30

### Added

- **`read()` returns a slide's transition and its elements' entrance animations.** `slide.transition` and `element.animation` used to be lost, so writing a read deck again removed every one. PowerPoint's own files read too, where the effect is one the deck has: fade, push and circle transitions; fade, fly-in, wipe and zoom entrances. Any other effect is left out, not replaced by a similar one. Nothing to do.
  - A transition's `duration` is exact when the file states it, as PowerPoint's files do and ours do from this version on. A file that only says slow or fast reads as 700 or 250, and one that says neither has no `duration`.
  - A deck-wide `theme.defaultTransition` comes back as the same transition on each slide.
- **`read()` returns the rest of what this package writes.** Each of these used to be lost, so reading a deck and writing it again removed it. All are new keys; nothing to do.
  - On any element: `rotation`, and `href`. A link is read only with the schemes `http`, `https`, `mailto` and `tel`, or with none; a `javascript:` link in a file never reaches you.
  - On text: headings (`#`, `##`, `###`), bullets, line height, spacing, capitals, padding, border, corner radius and accent bar. An empty text box comes back as an empty text element.
  - On a shape: `radius`, dashes, and its label with the label's style.
  - On a table: merged cells, row heights, borders, padding and the styles of single cells.
  - On a chart: the colours of a scatter chart, and of an area.
  - On the slide and the deck: `layout`, where it is one of this package's own, and `metadata.author`.
- **Code blocks are written with a small note that says they are code, and its language.** It sits in the place the format keeps for such notes, and PowerPoint ignores it.
- **Every limit on reading a file can be set.** `read()` takes `limits`: the archive's sizes, how deep groups may nest, how long a link or a line of code may be, and more. The README lists them with their defaults, which are the values used until now. The writer and `convertTemplate()` take the ones that apply to them. An unknown name or a value that is not a whole number is refused. Nothing to do.

### Changed

- **BREAKING: `fit` on a picture read from a file now says how the picture really sits in its box.** It was always `contain`. A stretched picture now reads as `fill`, one cropped to fill its box as `cover`, one cropped any other way as `fill` with a `crop`, and one in a box with its own proportions still as `contain`. What to do: if you draw `fit` as given, nothing. If you relied on every picture being `contain`, set it yourself after reading, and drop `crop`.
- **BREAKING: a code block now reads as a `code` element.** It was a text element full of backticks. What to do: if you handle elements by `type`, handle `code` (`code`, `language`, `style.fontSize`). Only blocks written from this version on are recognised, and only while nobody has edited them; any other still reads as text.
- **BREAKING: a text box set entirely in the deck's code typeface reads as plain text with `style.fontFamily`.** Every line of it used to be wrapped in backticks. What to do: nothing, unless you looked for the backticks.
- **BREAKING: a shape with words on it reads as a `shape` with `content`.** It was a text element, so its outline and form were lost. What to do: if you collect a deck's words, take `content` from shapes too. A text box is still `text`.
- **BREAKING: `direction` means the same everywhere, and the same as in fancy-slides.** `left` = from the left edge, `right` = from the right edge, `up` = from the bottom edge moving up, `down` = from the top edge moving down. In the file a slide transition and a wipe had left and right the wrong way round, and a fly-in had up and down. PowerPoint now plays a deck the way fancy-slides shows it.
  - What to do: if you chose a direction by how the deck looked in fancy-slides, nothing. If you chose it by how it looked in PowerPoint, swap `left` and `right` on slide transitions and wipes, and `up` and `down` on fly-ins.
  - A file written by an earlier version still plays in PowerPoint as it always did, and now reads as what it plays: a slide transition written as `left` reads as `right`, a wipe the same, and a fly-in written as `up` reads as `down`. Write such a deck again from its own data, not from the old file, to get the direction you asked for.
  - A wipe with no direction now comes from the left; it came from the right. A slide transition with none still comes from the right, and reads as `right`.
- **BREAKING: lengths read from a slide that is not 10 inches wide are in proportion to it.** PowerPoint's own default slide is 13.33 inches wide, and its text sizes, padding, borders, corners, spacing and table heights read a third too large next to the slide. 18pt on such a slide now reads as `fontSize: 36`, not 48. Slides 10 inches wide, which is what this package writes, read as before.
  - What to do: if you scaled the lengths of such decks yourself, stop. If you stored reads, read the files again. If you want the point size PowerPoint shows, work it out from the slide's width in the file.
  - The slide written from a read deck is still 10 inches wide, and as high as its shape asks for. The whole slide is smaller, so it looks the same on a screen. The original size is not kept.
  - A 13.33 by 7.5 inch slide no longer adds `theme.aspectRatio`: it is 16:9, which is what a deck without one means.
- **BREAKING: a shape whose fill cannot be read has `fill: "transparent"`.** The key was left out, and writing the deck again painted the shape in this package's own violet tint. It applies to a picture as a fill, to a colour that cannot be worked out, and to a shape that states no fill because a style gives it one. What to do: nothing, unless you looked for a missing `fill`; look for `transparent` instead. A shape you author without a `fill` still gets the tint.
- **BREAKING: a border's `style` reads as `dashed` or `dotted` where the file says `dash` or `sysDot`,** on text boxes and tables. Both words can now be written too; a text box lost its dashes to them, and a table drew a solid rule. PowerPoint's own names (`dash`, `sysDot`, `dot`, `lgDash` and so on) are still written as they are. What to do: if you compare a style you read with `dash` or `sysDot`, compare with `dashed` or `dotted`. fancy-slides up to 0.28.0 draws `dotted` as dashes.
- **BREAKING: see-through text and text box fills are written see-through.** `rgba(…)` and `#RRGGBBAA` as a text's `color`, in a table cell too, or as a text box's `fill` were written solid, and read back solid. What to do: if a deck states such a colour and you want it solid, state it without the transparency. Text with the `color` `transparent` or `none` can no longer be seen.
- **The id of a read deck changes once if the file has anything this version newly reads.** The id is made from what `read()` returns, and it now returns more. If you compare stored reads, read the stored files again rather than comparing across versions.
- **An empty text box reads as `text` with empty `content`.** It was a rectangle nobody drew. Nothing to do.
- A size read from a file is the simplest number that writes the same file, so a `fontSize` of 29.01 is now 29. Nothing to do.
- Characters that would read as markdown are escaped in text read from a file, and only there: `2*3*4` in a file stays `2*3*4` on a slide. Nothing to do.
- **Colours a file takes from its theme are read.** A fill, text, border, background, table or chart colour given as "accent 1", or as a lighter, darker or see-through version of one, was left out, and the writer then used its own. It now reads as the colour the slide shows. A shape whose fill and outline were both given that way, and which has words on it, now reads as a `shape` with `content`. Nothing to do.
- **Gradient and pattern fills of shapes, text boxes and table cells are read as one colour:** the gradient's first, or the pattern's foreground. They were left out. A shape with words and such a fill now reads as a `shape` with `content`. Nothing to do.
- Tests: the pinned fancy-conformance fixtures are now 0.72.0. No change to the package; nothing to do.

### Fixed

- **A read deck keeps the order things are drawn in.** Elements used to come back with every shape and text box first, then every picture, then every table and chart, so writing the deck again put pictures on top of whatever had been drawn over them. They now come back in the file's own order. Nothing to do, unless you relied on the old grouping: filter on `type` instead.
- **Shapes inside a group are read where the slide shows them.** Their position and size came back in the group's own coordinates. Nothing to do.
- **Content a file offers in two versions is read once.** PowerPoint stores some objects twice, for new and for older programs, and both came back, one on top of the other. Nothing to do.
- An element with no name in the file is numbered in the order it is drawn, so its generated id can differ from the one an earlier version gave it. If you store reads and compare them, expect one change per such deck.
- **Writing a read picture again no longer reshapes it.** A stretched or cropped picture came back letterboxed. Its crop now comes back too, as `crop`. Nothing to do.
- A picture's alternative text comes back as `alt`. Nothing to do.
- A `contain` picture whose box already has the picture's proportions, to within a tenth of a point, keeps that box exactly instead of moving by a rounding error. Nothing to do.
- **A rotated picture, table or chart is written rotated.** On a picture `rotation` was ignored; on a table or chart it put stray text in the slide. If you had set it, it now takes effect.
- **Line ends of the Windows and old Mac kind no longer reach the file as stray characters** in text, code and notes, and an animation by paragraph counts its paragraphs right. Nothing to do.
- **Italic words that end in punctuation, or that are bold too, end where you ended them.** `*really!* now` left a star on the slide and slanted the rest of the line. Nothing to do.
- An outline another program states as solid is no longer read as dashed. Nothing to do.
- A chart part that claims a huge number of empty points can no longer make a read return them all: 100,000 blank points a file is the limit. Nothing to do.
- A border style with special characters in it can no longer break the slide it is written to. Nothing to do.
- An element whose name in the file is empty reads with a generated id, `imported-<slide>-<number>`, like one with no name. The PHP and Node packages gave it an empty `id`, which fancy-slides does not accept. Nothing to do.
- **`fill: "transparent"` on a text box writes no fill.** It painted the box white. Nothing to do.
- **The writer leaves out a link that `read()` would refuse.** Only `http`, `https`, `mailto`, `tel` and addresses without a scheme are written; the element is written without a link otherwise. If you link to anything else, use a page address instead.
- **A star or underscore that marks nothing stays in the text.** `2 * 3` lost its
  star and slanted what followed, and an unclosed `**` made the rest of the line
  bold. Now a marker counts only when a partner further on ends it. As in CommonMark, except that `2*3*4` stays a product and `**Label: **value` is still bold. If you relied on an unclosed `**` making the rest of the line bold, close it.
- Bold text that starts or ends with a space reads with the space outside the markers. It looks the same. Nothing to do.
- **Line breaks and fields in text are read.** A break inside a paragraph joined the words on either side of it and is now a new line. A field, such as a slide number or a date, was left out and is now the text it showed. Nothing to do.
- **The first picture in a deck could be missing in other programs.** It shared a
  relationship id with the slide's layout (or, on the second slide, its notes),
  so a program could look up the wrong one. Every picture now has its own id.
  Files written earlier still read in full here; write them again to repair them.
- **Slides are read in the order the deck shows them.** They came back in the order the file stores them, which differs once someone has moved a slide. A slide the deck does not show is no longer read. Nothing to do.
- **Speaker notes keep their lines.** A paragraph whose words were styled in parts came back broken into several lines, empty lines were lost, and the page number, header, footer and date of the notes page were mixed in. Nothing to do.
- **A line break in a table cell is a line break.** Reading a cell with several paragraphs joined their words, and writing one with a line break did not start a new line. Nothing to do.
- Slides and notes that a file names by their full path in it are found. Nothing to do.
- **A slide with `transition: {"kind": "none"}` has no transition, whatever `theme.defaultTransition` is.** The theme's transition was written instead. fancy-slides already showed none. If you relied on it, leave `transition` out of the slide.
- `bullet: true` is the round bullet. It was written as the characters `1` or `true`. Nothing to do.
- Fly-ins in files saved by LibreOffice are read. Nothing to do.
- **A slide transition keeps its exact `duration`.** Only slow, medium or fast was written, so 2000 came back as 700 and 500 not at all. The time is now written the way PowerPoint 2010 and later do it, with the old speed beside it for programs that do not know it. Nothing to do.

### Security

- **A long run of spaces in a background gradient could keep the writer busy for a long
  time.** A colour stop took quadratic time, about 7 seconds for 100 KB. Every version
  from 0.3.0 to 0.23.0. It now takes a few milliseconds. The reader was not affected.
  **What to do:** upgrade. No code changes, and the same files and decks give the same result.

## [0.23.1] - 2026-12-25

This version was never published on its own. Its changes first ship in 0.24.0.

### Changed

- fancy-conformance range moved to ^0.64.0 (dev-only; was 0.62). Test-only; no runtime change, nothing to do.
- Conformance fixtures 0.62.0: the `dark-slide/table-cell-model` rows are now pinned at fancy-conformance 0.62.0 (was 0.34). Test-only; no runtime change, nothing to do.

### Fixed

- **A corrupt archive entry always gives the typed `archive_corrupt` refusal.** PHP warns about such an entry, and a host whose error handler ignores `@` got its own exception instead. Nothing to do.

## [0.23.0] - 2026-11-19

### Changed

- **BREAKING:** Laravel 13 is the minimum; an app on Laravel 12 or older can no longer install this; upgrade Laravel. On Laravel 13, or without Laravel at all, do nothing.
- composer.json now declares `conflict: laravel/framework <13.0, illuminate/support <13.0`; the core stays framework-free. The package description, the `illuminate/support` suggest and the Boost guideline no longer claim Laravel 10-12 support.

- Tests run on Pest `^5.0`; `orchestra/testbench` and `phpunit/phpunit` removed from `require-dev` (nothing used testbench; the four `collect()` calls in the suite are plain arrays now). No runtime change; nothing to do.
- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` is now the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). The contributor notes it held moved to `CONTRIBUTING.md`, and `CLAUDE.md` is now a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224

## [0.22.3] - 2026-11-10

### Changed

- **The agent guide (`Agent::guide()`) catches up with 0.20 to 0.22.** It was
  last touched at 0.19.0. New: a "Reading and editing an existing deck" section
  (`read`, charts and styled tables coming back, `describe`, `.potx` templates
  and `convertTemplate`, `ArchiveRefused` as final, `diff` / `reduce` /
  `opSchema`, `toStream`), `validateAndRepair` in the build loop, and markdown
  backslash escapes. Byte-identical in dark-slide-js and fancy-dark-slide (new
  SHA-256 in all three). **What to do:** nothing; guide text only, a patch.
- Dev only: `AgentGuideCoversTheApiTest` fails when a public `Agent` method is
  not named in the guide and not on its allowlist (each entry carries a
  reason). `phpunit.xml` now forces sqlite `:memory:`, env and server.

## [0.22.2] - 2026-11-04

### Security

- **The reader now refuses a `DOCTYPE` in every XML part of a pptx.** Most parts
  were parsed with no such check, so a crafted file could define its own entities
  and have them expanded into the text the reader returned. The checks that
  already existed now use the same gate, because they did not hold in every case.
  No file contents were reachable this way and no external file was loaded.
  **What to do:** upgrade if you read files you did not write. No code changes.
  Real decks carry no `DOCTYPE`, so they read as before. A part with one is read
  as absent, the handling each has always had for a part it cannot parse: a
  refused slide comes back with no elements, a refused chart is dropped, and a
  refused `docProps/core.xml` gives the default title.
- **A package whose `[Content_Types].xml` carries a `DOCTYPE` is now refused.**
  It was treated as declaring nothing, so the checks that depend on what a
  package declares did not run on it. Reading or converting one now throws
  `ArchiveRefused` with reason `archive_unsupported`.
  **What to do:** nothing, unless you read decks without catching
  `RuntimeException`, which `ArchiveRefused` extends.

### Fixed

- **Text that only looks like a `DOCTYPE` no longer loses a chart.** A chart title
  whose CDATA holds an HTML page dropped the whole chart. It now reads.

## [0.22.1] - 2026-10-27

### Fixed

- **Markdown text now honours CommonMark backslash escapes.** In a
  `format: "markdown"` text element, a backslash before any ASCII punctuation
  character makes that character literal and is removed, so `\*\*not bold\*\*`
  writes the literal text `**not bold**` and `` \`not code\` `` writes a literal
  backtick pair. Before, the backslash printed into the `.pptx` AND the
  character still acted as a marker (an escaped asterisk opened italics, an
  escaped backtick opened a code span). A backslash before anything else (a
  letter, a digit, a space, non-ASCII, the end of a line) is still a literal
  backslash, so `C:\path` is unchanged, and a backslash inside a code span is
  always literal. `\#` and `\-` at the start of a line now write a literal `#`
  or `-` instead of keeping the backslash. Plain-format text is unaffected.
  Identical in dark-slide-js and fancy-dark-slide.
  **What a consumer must do:** a deck that relied on a backslash before
  punctuation printing literally, such as `\*` meant to show both characters,
  now loses that backslash. Double it: `\\*` writes `\*`. Nothing else changes.

## [0.22.0] - 2026-10-27

### Added

- **PowerPoint `.potx` templates.** `Agent::read()` / `PptxReader::fromBytes()`
  read one exactly as its `.pptx` twin and add `"sourceKind": "template"`. The
  key is stamped AFTER the content digest, so a `.potx` and its `.pptx` read to
  the same deck `id`. Presentation reads are unchanged and carry no
  `sourceKind` key: nothing to do unless you want to tell the two apart.
- **`Agent::convertTemplate($bytesOrPath, $to = null)`** and the
  `vendor/bin/dark-slide template:convert <in> <out> [--to=document|template] [--force]`
  CLI turn a `.potx` into its `.pptx` twin and back. Only the main part's
  content-type value in `[Content_Types].xml` is rewritten; every other zip
  member is copied as its original record, byte for byte.
- `DarkSlide\Exceptions\OfficeTemplateRefused` with a constant `reason`.
- OpenDocument presentations (`.otp` / `.odp`) are NOT supported: dark-slide
  has no ODF presentation reader, so the converter refuses them as
  `not_convertible` and reading one is unchanged.

### Changed

- **A macro-enabled template (`.potm`) is now refused** with
  `OfficeTemplateRefused('macro_enabled')`; it used to be read with its VBA
  silently ignored. So is a `.potx` carrying a `vbaProject.bin`. A `.pptm`
  still reads as before but is never converted. Re-save a `.potm` as `.potx`.
- A package that declares a Word or Excel template type, or a template type on
  a part other than `/ppt/presentation.xml`, is refused with `family_mismatch`
  instead of being read as whatever its parts looked like.

## [0.21.1] - 2026-10-26

### Security

- Bound PPTX archive and file reads before allocation and reject excessive
  expansion, duplicate or unsafe member names, corrupt sizes/CRC, inconsistent
  ZIP metadata and truncated archives with `DarkSlide\Exceptions\ArchiveRefused`.
  Both `Agent::read()` and `PptxReader::fromBytes()` use the strict reader.
  Valid fixture payloads and reader projections remain unchanged; no new dependency.

## [0.21.0] - 2026-10-19

### Changed

- **`read()` keeps a table's styling**, as the cell model that writes it: the
  header row's look becomes `style.header` (`fill`, `color`, `bold`, and a
  `fontSize` when it differs), the colour and size every body cell shares
  become the table's `style.color` / `style.fontSize`, the band on every second
  body row becomes `style.stripe: {fill}`, and a cell is an object
  (`{text, fill, color, bold, italic, fontSize, align, fontFamily}`) only where
  it differs from all of that. A table used to come back as bare text, so a
  viewer drew a status scorecard with no status colours and an edit-and-write
  printed it in the defaults. Writing what was read reproduces the slide.
  **What to do:** a table that was read back as plain strings still is, unless
  its cells were styled; a styled cell now reads as an object, and the table
  gains a `style`. Borders, merged cells and a per-column header style are not
  read back yet.

## [0.20.0] - 2026-10-19

### Changed

- **`read()` brings native charts back** as the ECharts `option` that writes
  them: the kind (an area chart is a line with `areaStyle`), the title, the
  category labels, each series' name, values, colour (`itemStyle.color`) and
  smoothing, single-point colours (`data[i].itemStyle`), data labels
  (`label.show`) and the legend. Charts used to vanish on read, so every viewer
  of a read-back deck showed an empty slide where the chart was, and an
  edit-and-write lost it. Writing what was read reproduces the chart part byte
  for byte. **What to do:** a deck with charts now reads back with one more
  element per chart, and, as with any change to what a read contains, its
  content-digest id differs from the previous version's.

### Fixed

- **Table text and stripes follow the theme.** Body text was always the
  light-theme `#0F172A` and stripes `#F8FAFC`, so on a dark deck every
  unstriped row printed navy on navy and read as empty, in PowerPoint and
  LibreOffice alike. Body text now takes `theme.colors.text` (as a text box
  does), and the stripe band takes `theme.colors.surface`, or on a dark
  background without one, the background blended 8% toward the text colour.
  **What to do: nothing.** A light deck that sets no text colour is
  byte-identical; one that does now gets that colour in its tables.

## [0.19.1] - 2026-10-19

### Fixed

- **A bar or column chart's value axis starts at zero** when every plotted value
  is zero or more. Left to the renderer, an axis over values like 90-97 started
  near 88, so a three-point gap read as a collapse; reviewers gated an
  agent-built deck for exactly that. A chart with a negative value, and a line
  chart, keep the renderer's own scaling. **What to do: nothing**; bar charts
  you already write now carry `<c:min val="0"/>` on the value axis.

## [0.19.0] - 2026-10-19

### Added

- **An agent guide ships with the package: `agent-guide/professional-decks.md`, and
  `DarkSlide\Agent::guide()` returns it.** What makes a deck professional and the schema
  idioms that produce it, distilled from rubric-judged agent builds in the
  Fancy document lab: every rule in it moved a measured score. Give it to a
  model together with the JSON schema; it works with any agent loop. The same
  bytes ship in the PHP, Node and Python packages (a test in each pins the
  hash). **Nothing to do**; nothing else changed.

## [0.18.1] - 2026-10-19

### Fixed

- **`Agent::lint` wraps text by WORD, as a renderer does.** It counted
  characters (total width over line width), so "Q3 Business Review" at 150px
  in a 0.54-wide box measured two lines and was not flagged. No renderer breaks
  inside a word and "Q3 Business" does not fit, so it is three lines, and the
  title ran into the subtitle on an agent-built cover slide. Lines are now
  wrapped greedily by word, in integer arithmetic so the three engines agree; a
  word longer than a line still breaks across lines. **What to do: nothing.**
  More findings can appear for text that genuinely will not fit.

## [0.18.0] - 2026-10-19

### Added

- **Chart colours, as ECharts states them.** Charts took every colour from the
  writer's own palette and read none of the option's, so an agent could not
  highlight the bar a slide was about, and a pie's second slice was a stock
  hot pink whatever the brand. Reviewers marked both down on every comparison
  deck. Three ECharts keys are honoured now:
  - `option.color`: the palette, series by series (slice by slice for a pie);
  - `series[].itemStyle.color`: one series' colour;
  - `series[].data[i].itemStyle.color`: one point, the bar, line marker or
    slice the slide is about (a DrawingML data point).
  All three are published in the deck schema.
- **`Agent::lint` names markdown that will print as typed** (`literal-markdown`):
  `**bold**` or a `# heading` in a text or shape whose `format` is not
  `"markdown"`. A launch deck reviewed with "**The problem.**" on three slides
  is what this catches.
- **Nothing to do**: a chart that names no colour writes the bytes it always did.

## [0.17.0] - 2026-10-19

### Changed

- **`read()` keeps the styling a deck was written with.** It used to return
  geometry and text only, so an agent editing a branded deck (read it, change
  one slide, write it) shipped every slide in default 28px text, default
  colours and a purple tint on every panel, with nothing reporting the loss.
  It now recovers:
  - `theme.colors` (`background`, `text`, `accent`, `muted`, `surface`) and
    `theme.fonts` (`heading`, `body`, and `mono` when the deck named one);
  - a text element's `style`: `fontSize` (design pixels on the 1920 canvas),
    `weight: 700` / `italic` / `underline` when every run has them, `color`,
    `fontFamily`, `align` and `verticalAlign`;
  - a shape's `fill`, `stroke`, `strokeWidth` and `dashed`. "No fill" and
    "no outline" are stated as `"transparent"`, because an absent key writes
    the default paint.

  Writing what was read reproduces the slide and theme parts byte for byte for
  everything above (pinned by a round-trip test in all three engines).
- **A bold paragraph inside an otherwise plain box comes back bold.** Bold and
  italic used to be decided per paragraph, so a paragraph whose every run was
  bold read as "bold is the default" and lost it. They are decided per element
  now, and a bold lead line reads as `**Lead line**`.
- **What to do: nothing, unless you STORE read decks and compare their ids.**
  A read now contains more, so the content-digest id of a deck read with this
  version differs from the id the previous version gave the same file. Re-read
  stored decks once if you compare ids across versions. The id is still a pure
  function of the bytes, and identical across the three engines.

  Still not recovered: a text box's own fill and border, paragraph spacing,
  line height, a rounded corner's radius, markdown headings, and a composite
  (`kpiBand`, `metadataGrid`), which reads back as the table it became.

## [0.16.0] - 2026-10-19

### Added

- **`Agent::lint($deck)`: layout problems that will show on the slides, from the
  deck alone.** Returns `[{code, slide, element, message}]` for text that will
  wrap past its box (`text-overflow`), text running into another element
  (`overlap`, ignoring a panel behind the text), boxes off the slide
  (`off-slide`), KPI values too wide for their cells (`kpi-overflow`, with the
  size that fits) and text under 12pt when projected (`small-text`). Read-only;
  `Layout::fit` is the one that changes a slide. Hand the findings back to the
  agent that built the deck and let it write again: measured in fancy-labs,
  decks whose title wrapped onto the accent rule under it were gated by a
  reviewer 2 runs in 2, and 0 in 2 with lint findings returned from the write.
  The metrics are conservative on purpose (a viewer without the brand font gets
  a wider substitute). Messages are identical in all three engines;
  `@particle-academy/dark-slide` 0.14.0 and `fancy-dark-slide` 0.9.0 ship the
  same function. **Nothing to do**: nothing calls it for you.

## [0.15.0] - 2026-10-19

Native charts now look like the chart fancy-slides draws from the same option.
Found by rendering agent-built decks for review: every chart had a legend for
its one series, a dense rule of minor ticks and no values, and reviewers marked
all three as "default styling". Lands with `@particle-academy/dark-slide` 0.13.0
and `fancy-dark-slide` 0.8.0; parity holds.

### Changed

- **A chart draws a legend only when `option.legend` is set** (and `show` is not
  `false`), which is when ECharts draws one. It used to draw one always.
  **To keep a legend, add `"legend": {}` to the option.** A single-series chart
  usually reads better without one: the slide title and series name already say
  what is plotted.
- **A shape's outline defaults to `theme.colors.accent`**, as fancy-slides draws
  it, instead of a fixed purple `#8B5CF6`. An orange brand's accent rules no
  longer carry a purple edge. Set `stroke` (or `strokeWidth: 0`) to choose.
- **Axes state their tick marks**: major ticks out on the category axis, none on
  the value axis, no minor ticks. Left unstated, LibreOffice drew minor ticks
  ECharts never draws. Nothing to do.

### Added

- **Data labels**: `series[].label: {"show": true}` draws each value on the chart
  (bars above the bar, lines above the point, pie slices best fit), as ECharts
  does. Off by default. Both new keys are in the published schema.

## [0.14.1] - 2026-10-18

### Fixed

- **Text with no `style.color` now takes `theme.colors.text`**, as fancy-slides
  draws it. It used a fixed `#0F172A`, so on any dark theme every unstyled text
  box was near-black on a dark background: the deck previewed correctly and
  exported with no visible text. Found by rendering a dark reference deck in
  LibreOffice. An explicit `style.color` still wins, and a theme with no `text`
  colour keeps `#0F172A`. **Nothing to do** unless you relied on unstyled text
  ignoring your theme; to keep that look, set `style.color: "#0F172A"`. Landed
  with the same fix in `@particle-academy/dark-slide` 0.12.1 and
  `fancy-dark-slide` 0.7.1, so the three engines stay byte-identical.

## [0.14.0] - 2026-10-07

### Added

- **`metadata.created` / `metadata.modified` now set `docProps/core.xml`'s
  timestamps** (dark-slide#10). `modified` falls back to `created`, and `created`
  to `gmdate()`. Non-strings and the empty string are ignored rather than written,
  because `0` in a W3CDTF field produces a document a reader can reject.

### Fixed

- **`toBytes()` is now a pure function of its deck when the deck says when it was
  made.** It embedded `gmdate()` unconditionally, so two calls one second apart
  produced different bytes. Nothing was wrong with the document; the problem is
  what reads it — a content-addressed store or a byte-level diff saw a change in
  a save that changed nothing.

  **Nothing for a consumer to do.** With no `metadata.created` the clock is still
  used and the bytes are what they always were. This only adds a way to pin it.

  The sibling Python engine has honoured these two keys since its first release,
  so the spelling is not new; what was missing was any way to reach it from PHP
  or Node. A consumer writes ONE deck for three engines, so a second spelling
  would have been the same defect one layer out.

### Security

- **A deck-supplied timestamp is XML-escaped.** The value used to come from
  `gmdate()` and is consumer input now, so an unescaped one could close
  `<dcterms:created>` early and rewrite the rest of `docProps/core.xml`. Not
  reachable before this release, since there was no way to supply a value.

## [0.13.0] - 2026-10-07

### Changed

- **`option.categories` is now honoured on its own**, as this file's docblock has
  promised the whole time and as the Node engine has always done. It was read only
  when an `xAxis` was present WITHOUT `data`, because the candidate list was seeded
  `[]` -- already an array, so the fallback could not fire -- and a chart authored
  with `categories` alone silently got `1, 2, 3 ...` labels.

  **This changes rendered output**: a chart relying on `categories` gains its real
  labels. Nothing else moves, and `xAxis.data` still wins where both are given.
  Owner ruling, 2026-10-07. The matching change ships in the Node and Python
  engines, which now agree with this one on all 14 probed option shapes.

  The schema describes `categories` as of this release -- it was withheld while
  the three disagreed, since a contract that is false somewhere should not be
  published.

### Added

- **This engine now RUNS the shared `dark-slide/table-cell-model` conformance
  suite** (`tests/Conformance/TableCellModelTest.php`), 33 rows green. The suite's
  manifest has named three implementations since 0.7.0 and only Python actually
  ran it -- a claim about three engines, checked on one, which reads as coverage.
  Owner ruling, 2026-10-07.

  Byte parity already compares every OOXML part of the nine-slide reference deck,
  but that deck walks ONE path through the resolution chain per cell: a collapsed
  precedence layer emits identical bytes for it and is wrong for every deck taking
  another order. The harness is sabotage-tested -- a 0.1pt change to the default
  padding turns 28 of 33 rows red.

- `particle-academy/fancy-conformance` 0.34 as a dev dependency, pinned exactly,
  like every other engine in the trio.

## [0.12.0] - 2026-10-07

### Added

- **The published schema now describes a chart `option`.** It exported
  `['type' => 'object']` and nothing more, so a tool vocabulary generated from
  `Agent::jsonSchema()` could not teach an author what a chart needs -- and the
  failure at the end of that is silent in both directions: the React renderer hands
  `option` to ECharts, which draws an EMPTY CANVAS for a shape it does not
  recognise, and this writer hands it to `ChartTranslator`, which returns null for
  anything it cannot read and leaves a titled PLACEHOLDER the same size as the
  chart. Neither raises anything.

  Described: `series` and its item shape (`type` with the four supported kinds,
  `name`, `data` with all four accepted point forms, `smooth`, `areaStyle`),
  `xAxis.data` for category labels, and `title.text`. And the part no author could
  have known -- **what an option this writer cannot translate BECOMES**: the
  element's `image` / `src` data URI if there is one, then a titled placeholder.
  Asked for in the fancy-slides#14 thread.

- **`Agent::validate()` flags a chart element with no `option` object at all**, in
  the same place it already requires `content` on a text element and `src` on an
  image.

  **Deliberately narrow.** An option the translator cannot read is NOT flagged: the
  placeholder is a supported, tested fallback, and `Agent::write()` throws on any
  validator error, so flagging it would turn documented behaviour into a hard
  failure. It did exactly that while this was being written, and `V04FeaturesTest`
  caught it -- now pinned by a test of its own.

### Fixed

- **The class docblock claimed `categories` was a third place to put category
  labels. It is not** -- `extractCategories()` seeds its candidate list with `[]`,
  which is already an array, so that fallback fires only when an `xAxis` is present
  WITHOUT `data`. A chart authored with a standalone `categories` silently gets
  `1, 2, 3 ...` labels here.

  **The Node engine honours it**, so this is a real three-way split on a silent
  path, measured 2026-10-07 and invisible until now because the reference deck
  carries no chart -- byte parity has never once exercised the translator. Pinned
  by a test in each engine and recorded in `dark-slide-py/AGENTS.md`; which way to
  resolve it changes existing decks and is the owner's call. The published schema
  documents `xAxis.data`, which works everywhere, and omits `categories`.

## [0.11.0] - 2026-10-07

### Added

- **The published schema now carries the ITEM shape of a table's `columns` and
  `rows`.** It exported `columns: {type: array}, rows: {type: array}` and nothing
  more, so a tool vocabulary generated from `Agent::jsonSchema()` -- which is the
  point of publishing it -- could not teach an author that a column's `key` is what
  every row is keyed BY. That fact was readable only from the resolver's source.

  `columns.items` now describes `key`, `label`, `width`, `align` and `anchor`, with
  the two width modes stated. `rows.items` describes both accepted forms. Reported
  as fancy-slides#14.

- **`Agent::validate()` flags a table row that matches no column.** Every cell
  resolves to nothing and the table still draws at full size, which is the same
  class of silent wrong as the items-less composite it sits beside. A positional
  row, a partially-filled row and a row carrying only style are NOT flagged; the
  hint names the keys that would have worked.

### Changed

- **A table row given as a LIST is now read in COLUMN ORDER**, so
  `rows: [["Starter", "$49"]]` means `[{"plan": "Starter", "price": "$49"}]` given
  columns `[{key: "plan"}, {key: "price"}]`. It previously resolved every cell to
  nothing.

  **Nothing a consumer did stops working**: a keyed row is unchanged, and a list
  row produced an empty row of cells before. Surplus values past the last column
  are dropped; columns past the last value stay empty, exactly as a missing key
  does.

  The three engines disagreed on this input and nothing noticed: this one kept the
  row and emptied it, while Node and Python dropped the row from the deck ENTIRELY.
  One deck, a different row count per engine. Now pinned cross-language by
  `fancy-conformance` 0.34.0 rows 0029-0033.

- `TableResolver::STYLE_KEYS` and `ROW_KEYS` are public, so the validator reads the
  same list the resolver does rather than a second copy of it.

### Added

- **A threshold-free guard on the differ: *does the diff mention the part that
  did not change?*** A surgical edit cannot; a whole-deck replace must. Ported
  from the consumer who found the v0.10.4 regression, at their suggestion — it
  belongs on the producer rather than one consumer downstream, and it is the
  check that would have caught v0.10.3 here.

  **It deliberately has no threshold.** The guard it replaces on their side
  asked for "at most N operations and fewer bytes than the file", and both were
  true of every whole-deck replace v0.10.3 emitted: a `deck.replace` really is
  one operation and a two-slide deck really does serialise smaller than its own
  zip. That suite ran 715 green while every edit stored the entire document.
  Anything phrased as a bound is eventually satisfied by a replace.

  Verified in both directions rather than asserted: red on the v0.10.3 code path
  (4 of 5 cases), green on v0.10.4. A guard nobody has watched fail is not yet a
  guard.

## v0.10.4 — 2026-09-16

### Fixed

**`Differ::diff()` no longer collapses every edit to a whole-deck
`deck.replace`.** v0.10.3 fixed the id and broke the differ; if you are on it,
take this one.

The two are the same fact seen from opposite ends. From v0.10.0 the deck `id` is
a digest of the deck's **content**, so two reads either side of *any* edit differ
in it by construction — that is what "derived from content" means. `diff()`
verified its granular ops by replaying them and comparing the whole deck, id
included, so the comparison could never match and the fallback fired every time.

Measured across a real write → read → edit → write → read cycle:

| | v0.10.0 | v0.10.3 | v0.10.4 |
|---|---|---|---|
| headline edit | `element.update` | **`deck.replace`** | `element.update` |
| rename | `deck.setTitle` | **`deck.replace`** | `deck.setTitle` |

Reported by a consumer who measured it; the op stream had silently become whole
decks while every suite stayed green.

**The rule this settles.** An id can be *equal across serialisations* or *stable
across edits*. No derivation gives both, so the id is not content a differ
reconciles — it is metadata about a read. It is now excluded from the whole-deck
verification, no op carries it, and only `Reader\PptxReader` mints one.

Slide and element ids are **unaffected**: those are not derived, they are the
identity the granular ops are keyed on, and they stay in every comparison.

### Changed

- **The round-trip property is now stated over content.**
  `Reducer::applyAll($a, Differ::diff($a, $b))` equals `$b` in everything except
  the top-level `id`. After a granular diff the result keeps `$a`'s id, which is
  deliberately stale — an id describes the bytes a read came from, so re-read to
  obtain the new one. (`deck.replace` carries `$b` whole and so does carry `$b`'s
  id.) **What to do:** nothing, unless you compared deck ids to decide whether
  content changed — a content digest cannot answer that across an edit, and
  could not in v0.10.3 either.

### Added

- Differ cases that vary the derived id. Every dataset in the existing
  round-trip suite pinned `id => 'd1'`, so the suite could not see this: it
  varied titles, themes, elements and slides, never the one field that moves on
  every real edit. The new cases fail against v0.10.3.

## v0.10.3 — 2026-09-16

**The third attempt at one defect, and the one that changes its basis.** The
history matters if you are deciding whether to upgrade:

| | id derived from | how it failed |
|---|---|---|
| `v0.10.0` | `time()` at READ time | intermittent — same file, two reads, ~1 in 5 |
| `v0.10.1` | CRC-32 of the whole package | the package embeds a save timestamp, so it followed the WRITER's clock: every save, every time |
| `v0.10.2` | CRC-32 of the package minus `docProps/core.xml` | removed the clock, kept a bytes-derived id |
| **v0.10.3** | **CRC-32 of the deck `read()` returns** | — |

v0.10.2 removed one source of byte variance and left the others. Two
serialisations of one deck are simply not byte-equal: re-saving a deck that
carries a shape or a code block rewrites `ppt/slides/slideN.xml` whatever the
timestamp says. **Bytes were the wrong basis** — a digest of bytes identifies a
serialisation, not a deck — and no exclusion list was going to fix that.

The guarantee now, stated precisely because the loose version is wrong:

> **Any two byte layouts that read to the same structure get the same id.**

It does **not** say a file from another producer and one of ours "of the same
deck" share an id. That holds only as far as `read()` normalises them to the
same structure, which is not promised and is not what this fixes.

Measured on the case that survived v0.10.2: a deck whose only element is a shape,
written, read, and written again. The two packages differ in
`ppt/slides/slide1.xml`; before this release the ids differed with them, and now
they do not. `read(foreign) vs read(toBytes(read(foreign)))` on a
LibreOffice-produced file — 19644 bytes in, 14168 out — likewise now agrees.

All three engines ship it together: `@particle-academy/dark-slide` 0.8.3 and
`fancy-dark-slide` 0.3.3, and all three derive the id identically (verified by
reading one file with all three).

### Added

- **`tests/fixtures/foreign-libreoffice.pptx` — the first `.pptx` fixture this
  package has ever had.** Every other fixture is generated by our own writer at
  test time, so nothing exercised a foreign serialisation: the same blind spot
  left the reader's `random_int()` path unexercised for several releases. It is
  produced with LibreOffice (an independent producer, not PowerPoint) and the
  regeneration command is in the purity suite's docblock.

### Changed

- **Renaming a deck changes its id again.** v0.10.2 had it not change, as a side
  effect of excluding `docProps/core.xml` whole — `<dc:title>` lives in that
  part. A title is content: `read()` returns it, so it counts. If you shipped
  against v0.10.2 and relied on a rename being id-neutral, it no longer is.

- **If you PERSISTED diffs, this is a data-format change** — the same clause as
  v0.10.2, now with one more scheme in the window. Read this only if you store
  diffs as rows; if you diff transiently, or do not diff at all, there is nothing
  to do.

  Ordinary edits emit targeted ops, which carry no deck id and are unaffected.
  But **a diff taken while two ids had diverged emits a whole-deck `replace`, and
  that payload carries the id.** Those rows are already written and we cannot
  rewrite them. Replaying one restores a deck bearing an old-scheme id, so the
  next diff against a freshly-read deck sees a mismatch and emits another full
  replace.

  **It is not corruption.** The op carries everything it needs, so a restore
  still returns the correct bytes — this degrades **storage**, not correctness.
  It is self-limiting to the window in which a diverging id was live.

  **What to do:** nothing is a legitimate choice — you keep paying full price for
  that window and nothing breaks. If you would rather reclaim it, re-baseline the
  affected chains (re-read, re-diff) and compactness returns. There is no
  migration script and there will not be one: those rows live in your store, in
  your shape, and anything generic we shipped would be guessing at both.

### Fixed

- **A deck saved and re-read keeps its id, whatever moved in the bytes.** The
  digest is over a canonical encoding of the deck itself. That encoding is a
  cross-engine contract — all three engines implement the same one and the
  reader-parity suites compare the resulting id — and it is written out in full
  in each reader: numbers as raw IEEE-754 bits (the three languages disagree
  about a number's TYPE, and PHP's float rendering depends on a `php.ini`
  setting a consumer can change), length-prefixed strings, one marker for an
  empty list or map (PHP cannot tell them apart), and sorted keys.

## v0.10.2 — 2026-09-16

**A fix to a fix: 0.10.1 moved this defect rather than removing it.** That release
made the deck id CRC-32 of the whole package — and the package embeds a
write-time stamp in `docProps/core.xml`, so the clock read moved out of the
reader and into the writer. Two reads of one buffer agreed, which is why every
test passed, but a deck saved and re-read got a **different id every single
time** instead of one time in five.

That is strictly worse than what it replaced: an intermittent flake became a
deterministic break. It took out **pptx version history in a consumer's shipped
product** — a feature, not a format unit test — because every version in the
chain was serialised at a different moment.

The id is now derived from the package's entries **excluding
`docProps/core.xml`**. Measured, not guessed: of a 43-entry package written
either side of a second boundary, that is the only entry that differs. Saving a
deck that changed nothing now yields the same id. Everything else about the id
is unchanged — CRC-32, same algorithm in all three engines, same cross-engine
agreement.

All three engines ship it together: `@particle-academy/dark-slide` 0.8.2 and
`fancy-dark-slide` 0.3.2.

### Changed

- **A deck's `<dc:title>` is outside the id, so renaming a deck does not change
  it.** `<dc:title>` shares `docProps/core.xml` with the save timestamp, and the
  exclusion is the whole part. The returned `title` still changes, so a differ
  still sees a rename; only the id holds still. Narrowing the exclusion to the
  two `<dcterms:*>` elements would change this, at the cost of regexing XML
  inside the digest path in three engines — measured as unnecessary and
  deliberately not done. Pinned by a test so it stays a decision.

- **If you PERSISTED diffs, this is a data-format change.** Read this only if
  you store diffs as rows; if you diff transiently, or do not diff at all, there
  is nothing to do.

  Ordinary edits emit targeted ops, which carry no deck id and are unaffected.
  But **a diff taken while two ids had diverged emits a whole-deck `replace`,
  and that payload carries the id.** Those rows are already written and we
  cannot rewrite them. After this fix, replaying one restores a deck bearing an
  old-scheme id, so the next diff against a freshly-read deck sees a mismatch
  and emits another full replace.

  **It is not corruption.** The op carries everything it needs, so a restore
  still returns the correct bytes — this degrades **storage**, not correctness.
  It is also self-limiting: only diffs captured while the bug was live carry an
  id, so the window bounds itself, and history written before or after stays
  compact.

  **What to do:** nothing is a legitimate choice — you keep paying full price
  for that window and nothing breaks. If you would rather reclaim it, re-baseline
  the affected chains (re-read, re-diff) and compactness returns. There is no
  migration script and there will not be one: those rows live in your store, in
  your shape, and anything generic we shipped would be guessing at both.

### Fixed

- **`read()` is a pure function of its bytes, including across a save.**
  Previously the id was CRC-32 of the whole package, so it followed
  `gmdate()` at write time. ``tests/Unit/ReaderIsPureTest.php`` covers it
  with the case the earlier tests all missed: a deck serialised, read,
  re-serialised a second later and re-read must come back identical. Every test
  in that file had read ONE buffer twice, which is exactly the blind spot a
  defect one serialisation away sits in.

## v0.10.1 — 2026-09-16

**`read()` is a pure function of its bytes again.** Reading the same `.pptx`
twice returned two different structures, so a consumer diffing two reads of an
unchanged file saw the whole deck replaced — a save that changed nothing storing
the entire deck. Reported as
[#9](https://github.com/Particle-Academy/dark-slide/issues/9).

All three engines had it, identically, and all three are fixed:
`@particle-academy/dark-slide` 0.8.1 and `fancy-dark-slide` 0.3.1 ship the same
change.

### Changed

- **Generated import ids have a new shape.** The deck id is now
  `imported-<crc32>` — eight hex digits of the file's own CRC-32 — and an element
  whose `<p:cNvPr>` carries no `name` to borrow one from is
  `imported-<slide>-<nth>`, its position in the file.

  **What to do: almost certainly nothing.** The old values came from `time()`
  and `random_int()`, so no import id was ever reproducible and nothing could
  have been keyed on one. Only code that PARSES an import id — expecting exactly
  six hex digits after `imported-`, say — needs a look.

- **The tag workflow is now `.github/workflows/publish.yml`, named `Publish`**
  (it was `release-gate.yml`, "Release gate"). Every Particle-Academy package
  publishes from that file under that name. What it does is unchanged: on a
  `v*` tag it checks that `CHANGELOG.md` has an entry for the version and that
  the entry is the newest one. Packagist syncs from the tag and never reads the
  workflow file, so nothing about how a release reaches Composer changes.

  **What you must do:** nothing. Only a script that looks up runs by the old
  file (`gh run list --workflow=release-gate.yml`) needs `publish.yml` instead.

### Fixed

- **The deck id came from the clock.** `Reader\PptxReader` minted it as
  `'imported-' . dechex(time() & 0xFFFFFF)`, so the same file read either side of
  a second boundary came back with a different id. It also COLLIDED: every deck
  imported in the same second shared one id.

- **An element with no `<p:cNvPr>` `name` got a random id** —
  `random_int(1000, 9999)`, redrawn on EVERY read rather than only across a tick,
  and therefore the worse half. A deck DarkSlide wrote always names its shapes,
  so its own output never reached this path and no round-trip test could see it;
  files from other producers reach it constantly.

- **Neither parity suite could catch either one**, because both DELETED the deck
  id before comparing the two engines. A comparison that drops the field it
  cannot explain asserts nothing about it, and a parity suite only ever detects
  DISAGREEMENT — three ports with the same bug agree perfectly. Both suites now
  compare the id like every other field, and a new `ReaderIsPureTest` asserts the
  property directly, including for elements that have no name to borrow.

## v0.10.0 — 2026-09-13

**BREAKING, for how big things are, not for any API.** Pre-1.0, so this lands in
a minor.

### Changed

- **BREAKING: decks are drawn at the size fancy-slides draws them.** Every length
  in a deck is now a design pixel on a canvas `theme.slideWidth` wide (1920 by
  default) and converts as `points = px × 720 / slideWidth`. `fontSize: 96` is
  36pt, 5% of the slide width, which is what fancy-slides shows.

  Before, `fontSize` was halved into points with an 8pt floor (96 → 48pt, a third
  larger than the preview) and every other length was taken as points, so one
  style object mixed two units and text fitted in the preview overflowed in
  PowerPoint. Now converted identically: `fontSize`, `strokeWidth`,
  `letterSpacing`, `spaceBefore`, `spaceAfter`, `padding`, `radius`, border and
  accent-bar widths, and table row heights. The floor is 1pt (PPTX's minimum).
  Built-in defaults that are PowerPoint's own (text insets, a 1pt outline, a
  0.75pt table rule, minimum row heights, a 4pt accent bar) stay in points.

  **What to do:** nothing, if your decks were designed in fancy-slides; they now
  match it. To keep a 0.9 deck's output exactly, set `theme.slideWidth: 1440` and
  double every length you had written in points (the list above, minus
  `fontSize`). Composites (`kpiBand`, `metadataGrid`) already did this to their
  own defaults, so at 1440 they render as before.

- **The text default is 28 design px** (10.5pt), fancy-slides' own default,
  instead of 24.

- **Code blocks take `style.fontSize`**, default 32 design px (12pt, the size
  they were fixed at).

- **`Layout::fit` estimates on the same canvas as the writer**: `slideWidth`
  defaults to 1920 instead of 1280, and a new `aspectRatio` option replaces a
  fixed 16:9. Text that fits in the preview is no longer shrunk.

### Fixed

- **`theme.aspectRatio` shapes the slide.** It was validated, published in the
  schema and ignored, so a 4:3 deck came out stretched onto 16:9. The slide stays
  10in wide; 16:9, 16:10 and 4:3 get PowerPoint's named `<p:sldSz type>`, any
  other ratio a custom size.

- **Rounded corners are the radius you ask for, not twice it.** DrawingML's
  `roundRect` corner radius is `min(w, h) * adj / 100000`, read off LibreOffice's
  own preset table (`share/filter/oox-drawingml-cs-presets`). A decorated text
  box's `adj` was computed against HALF the shorter side, so every
  `style.radius` drew corners twice as round as requested.

- **A `rounded-rect` shape takes its `radius`** (design pixels, default 8, as in
  fancy-slides). It was ignored, and every rounded rectangle got PowerPoint's
  default corner whatever the deck said.

- **A `rounded-rect` whose `radius` is not a number keeps the default corner**
  instead of casting to 0 and drawing square corners; and the element `radius`
  is described in the published schema.

- **The reader reads geometry against the file's own slide size** (`<p:sldSz>`)
  instead of assuming 16:9, and returns `theme.aspectRatio` (always a float) for
  any other shape. A 4:3 deck's `y` of 0.5 used to read back as 0.667.

- **`Layout::fit` no longer needs `ext-mbstring`.** It called `mb_strlen`, which
  this package never declared.

- **The README linked to `docs/schema.md`, which does not exist.** It now
  describes the unit model and points to `Agent::jsonSchema()`, the actual
  reference.

### Added

- **Embed the host's fonts in the file**, so brand typography survives machines
  that do not have it installed. Pass `fonts` in the write options (`write`,
  `toBytes`, `toStream`):

  ```php
  Agent::write($deck, $path, ['fonts' => [
      'Bebas Neue' => ['regular' => '/fonts/BebasNeue-Regular.ttf'],
      'Inter' => ['regular' => $bytes, 'bold' => '/fonts/Inter-Bold.ttf'],
  ]]);
  ```

  Each variant (`regular`, `bold`, `italic`, `boldItalic`) is a path or the font
  bytes. The deck itself never carries a font, so an agent can name a typeface
  but never make the writer read a file.

  Fonts are written as uncompressed Embedded OpenType in `ppt/fonts/fontN.fntdata`,
  with `<p:embeddedFontLst>` and `embedTrueTypeFonts="1"`. **Verified by rendering
  in LibreOffice 26**: the embedded face renders, and the same deck without it
  falls back. **Not verified in PowerPoint or Google Slides**, which are not
  available here.

  Refused, all at once and before anything is written, with
  `FontEmbeddingException`: fonts whose licence (`fsType`) forbids embedding or
  allows bitmaps only, CFF-outline `.otf` and `.ttc` collections, and a file whose
  family name is not the typeface it was supplied for (the deck would never use
  it).

  `Agent::read()` reports embedded typefaces and variants in
  `metadata.embeddedFonts`, never the bytes.

  **Nothing changes for a deck written without `fonts`**: same parts, same bytes.

## v0.9.2 — 2026-09-13

### Fixed

- **The published schema says what unit every `style` field is in.**
  `Agent::jsonSchema()` exported `style` as a bare `{type: object}`, so a model
  filling it in had only the key names, and `fontSize` reads as points. It is
  design pixels on the 1920px fancy-slides canvas, halved into points with an
  8pt minimum. In the fancy-labs document lab an agent described its headline as
  232pt, and the file it wrote carried 116pt.

  The style object also mixes units, which no key name conveys: `letterSpacing`,
  `spaceBefore`, `spaceAfter`, `padding`, `radius` and the border and accent-bar
  widths are already points, and `lineHeight` is a multiple. Every field the
  writer reads now carries a description with a worked example, and `x`, `y`,
  `w` and `h` say they are fractions of the slide.

  **Upgrade and do nothing.** Descriptions and permissive types only: the
  validator never reads this export and the writer's bytes are unchanged, so no
  deck validates or renders differently. If you register the schema as an LLM
  tool, the model now sees the units.

  `SchemaDescribesStyleUnitsTest` scans the writer for every `$style['…']` key
  and fails if one is undescribed, and checks each worked example against the
  XML the writer emits. The Node and Python ports publish the identical schema
  and diff theirs against this one.

## v0.9.1 — 2026-09-10

### Fixed

- **`version()` reports the version this package actually ships as.** It
  returned `0.6.0` from a 0.9.x release. The constant had drifted because
  nothing compared it to the packaging metadata — the same shape as every other
  two-copies-of-one-number failure in this estate.

  `VersionIsSingleSourcedTest` / `version.test.ts` now pins it, so the class is
  closed rather than the instance fixed. `dark-slide-py` already had that
  assertion and was the only engine in the family to catch itself.


## v0.9.0 — 2026-09-10

Rich document constructs: per-cell table control, decorated text boxes,
paragraph controls, text inside shapes, and two composite elements. Pre-1.0, so
this lands in a MINOR.

### Added

- **Per-cell table control.** A `table` element resolves through a documented
  precedence chain — `cell > row > column > band (header|stripe|body) > table >
  theme > default` — and every cell now carries its own decisions:

  - **Borders**, per side, with a width in points, a colour and a
    `solid`/`dash`/`dot` style. Shorthands: a bare `{width,color}` for all four
    sides, `all`, and `outer` / `inner` which resolve by the cell's position in
    the grid. Any side can be switched off with `false`.
  - **Insets** (`style.padding`), a number for all four sides or a map naming
    the ones you want.
  - **Vertical anchor** (`style.anchor`: `top` / `middle` / `bottom`).
  - **Merging**: `colSpan` and `rowSpan` on a cell. Spans are clamped to the
    grid, and the cells a span covers are still emitted as continuations — a row
    with fewer cells than the grid declares is a corrupt file, not a narrow
    table.
  - **Column widths** (`width` on a column). Values `<= 1` are fractions of the
    table and columns without one share the remainder; any value `> 1` makes
    them all weights. Widths are accumulated and differenced so they sum to the
    table's width EXACTLY.
  - **Per-row and per-cell styling**: a row may be written as
    `{cells: {...}, fill, color, bold, align, anchor, fontSize, letterSpacing,
    caps, padding, borders, height}`, and any cell value may be an object
    carrying the same keys plus `text`.
  - **Band configuration**: `style.header` (or `false` for no header row),
    `style.body`, `style.stripe` (or `false` for no striping), `style.rowHeight`.

- **Decorated text boxes.** A `text` element's `style` takes `fill`, `border`,
  `padding`, `radius`, and `accentBar` — a coloured bar down one edge, drawn as
  a hard-stop `<a:gradFill>` so the bar and the tint are ONE shape. DrawingML
  has no per-side border on a shape, so this construct previously meant stacking
  a background rect, a thin rect and a text box in the right z-order.

- **Paragraph and run controls** on any text body: `lineHeight` (a multiple),
  `spaceBefore` / `spaceAfter` (points), `letterSpacing` (points), `caps`
  (`small` / `all`), and `bullet` — a literal character (which is all a
  check-mark list is), `none`, or `number`.

- **Text inside shapes.** A `shape` element takes `content`, `format` and
  `style`. Its text body used to be unconditionally empty.

- **Composite elements `kpiBand` and `metadataGrid`.** Authoring sugar: each
  expands into an ordinary `table` before anything is serialised, so they add no
  new OOXML and no new reader shape. A composite read back comes back as the
  table it became.

- **A reference deck fixture and its acceptance test.** A nine-slide deck built
  from the construct classes of a real paginated business document — metadata
  grid, KPI band, accent-bar callouts, tables with a highlighted total row,
  check-mark lists, a three-column comparison. It is the shared fixture for all
  three engines, compared byte-for-byte.

- **A cross-language conformance suite**, `dark-slide/table-cell-model` in
  `fancy-conformance`, pinning the resolver's decisions. Byte parity proves the
  engines agree on the inputs it runs; these rows walk the precedence chain one
  layer at a time, which byte parity on a single deck cannot.

### Changed

Six changes alter emitted bytes. Five need nothing from you; one can.

- **Table header fill and zebra derive from `theme.colors.accent`** instead of a
  hardcoded violet. `#8B5CF6` is the default accent, so a deck that sets no
  accent is unchanged. **What you must do:** nothing — unless your deck sets an
  accent and you wanted the violet, in which case set `style.header.fill`.

- **Table cells now state their borders.** Previously no line elements were
  emitted at all, which is not "no rules" — it is "unspecified", and each reader
  drew its own default table style. The default is now an explicit 0.75pt
  `#D9DEE4` grid, and "no border" is emitted as an explicit empty line rather
  than by omission. **What you must do:** nothing — unless you want no rules, in
  which case `style: {borders: false}`.

- **Cell insets and vertical anchor moved from `<a:bodyPr>` to `<a:tcPr>`**,
  which is where the schema puts them for a table cell. **What you must do:**
  nothing.

- **The table style id changed** from Medium Style 2 Accent 1 to No Style, No
  Grid. Every fill and rule is now stated per cell, so a built-in style is a
  second opinion layered on ours rather than a default to fall back on. **What
  you must do:** nothing — unless you relied on PowerPoint's own banding, which
  is now baked per cell and configurable.

- **`strokeWidth: 0` or `stroke: "none"` on a shape emits no outline.** It used
  to emit `<a:ln w="0">`, which every renderer draws as a hairline, so "no
  outline" was not sayable. **What you must do:** nothing — unless you relied on
  the hairline, in which case give `strokeWidth` a real value.

- **An object-valued table cell is now read as a cell SPEC** when it carries any
  of the spec keys (`text`, `fill`, `color`, `bold`, `italic`, `underline`,
  `align`, `anchor`, `fontSize`, `letterSpacing`, `caps`, `fontFamily`,
  `padding`, `borders`, `colSpan`, `rowSpan`). It used to be JSON-stringified
  into the cell text. **What you must do:** if you were deliberately displaying
  the JSON of an object that happens to carry one of those keys, wrap it —
  `{"text": "<the json>"}`. An object with NONE of those keys still stringifies
  exactly as before, so most callers are unaffected.

### Fixed

- **`theme.fonts.mono` now reaches the code it names.** It was accepted by the
  validator, published in the JSON Schema handed to an LLM as the tool
  definition, and described in the writer's own docblocks as the font code runs
  switch to — and applied nowhere. Both places that render code (block elements
  and inline `` `code` `` spans) hardcoded `Consolas`, so a brand deck asking for
  JetBrains Mono got Consolas, rendered perfectly, and was quietly off-brand.

  All three engines had it, identically, which is why no parity test caught it:
  **parity detects disagreement, and they agreed.**

  **What you must do: nothing.** A deck that sets no `fonts.mono` still renders
  in Consolas, byte for byte as before.

- **A code run written in a brand mono font reads BACK as code.** The reader
  identified code by looking for "consola", "mono" or "courier" in the typeface
  name — sound while the writer always emitted Consolas, and not sound once a
  deck can name its own font, since "Fira Code" and "Cascadia" contain none of
  those words. The deck's mono typeface is now recorded in `theme1.xml`'s
  `<a:extLst>` (there is no third slot in `<a:fontScheme>` for it) and matched
  exactly on read; the name sniff remains the fallback for files written by
  anything else, including earlier versions of this package.

- **A highlighted line no longer comes back shredded into one span per token.**
  A syntax highlighter emits one run per token and every one of them is code, so
  the reader emitted a marker per run: `const deck = 1;` returned with each pair
  of adjacent backticks closing one span and opening the next, meaning a
  re-parse yields the INVERSE of the emphasis it was preserving. Adjacent runs
  carrying the same decoration are now merged before anything is emitted, so the
  output no longer depends on how many runs the writer split the text into.

- **The reader dropped the first data row of a header-less table.** It assumed
  row 0 was always a header; whether it is one is declared by
  `<a:tblPr firstRow="1">`. Header-less tables only became ordinary with this
  release — every `metadataGrid` and `kpiBand` is one — so the bug is new
  surface rather than an old one, but the reader now honours the declaration.

- **Column widths declared on a column were discarded**, and every table was an
  equal split. The reader also now recovers widths as fractions.

## v0.8.0 — 2026-08-07

### Changed

- **BREAKING — PHP 8.2 is no longer supported.** `require.php` moves from `^8.2` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.2, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- CI now tests PHP 8.4 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.

## v0.7.0 — 2026-06-09

A "felt-while-using" follow-up surfaced by Decksmith's adoption of the 0.6 API.

### Added
- **Strict-mode `Reducer`** (#8) — `Reducer::strictApply($deck, $op)` (and an
  `apply($deck, $op, ['onMissing' => 'throw'])` opts arg) throws
  `InvalidArgumentException` naming the missing slide/element when an op targets
  one that isn't on the deck, instead of silently returning the deck unchanged.
  The default stays silent-skip (resilient broadcast replay); strict mode is the
  signal agent/MCP tool paths need so a typo'd `slideId` doesn't report success.
  `applyAll` forwards the opts. Twin of `@particle-academy/fancy-slides`'
  `reduce(deck, op, { onMissing: 'throw' })`. Fully backward-compatible.

## v0.6.0 — 2026-06-08

The "agent kit, not just a writer" release — resolving the whole open issue set
(filed from Decksmith) and the shared op contract with `@particle-academy/fancy-slides`.

### Added — the shared op spine
- **`DarkSlide\Reducer::apply($deck, $op)`** — the server-authoritative twin of
  fancy-slides' `reduceDeck`; applies a canonical `DeckOp` and returns a new
  deck. Route `<DeckEditor>`'s `onOp` straight through it — one reducer in
  whichever language hosts the deck. (#1)
- **`Agent::diff($a, $b): DeckOp[]`** — the op list that turns `$a` into `$b`, in
  the shared vocabulary. Verify-and-fallback guarantees the round-trip property
  `reduce($a, diff($a, $b)) == $b`. Plus `Agent::reduce()`. (#5)
- **`DeckOpSchema` / `Agent::opSchema()`** — the DeckOp JSON Schema of record,
  byte-aligned with fancy-slides' `deckOpSchema()`. (#1)

### Added — export DX
- **`ImageResolver`** (+ `Images\LocalFileImageResolver`, `Images\CallbackImageResolver`)
  — defer image-byte resolution to the host; pass via the `images` write option.
  No more walking the deck to inline data URIs before export. (#2)
- **`DarkSlide\Layout::fit($slide, $opts)`** — opt-in snap-to-grid, overlap
  reflow, and fit-text for machine-authored slides. Pure; never automatic. (#3)
- **`Agent::toStream($deck): resource`** — streamed-export counterpart to
  `toBytes()` for `response()->stream(...)` (returns a PHP stream resource to
  stay dependency-free). (#6)
- **Chart export strategy** — `chart.mode = 'png' | 'native'` (default `'png'`):
  PNG renders via a consumer `ChartRenderer` (or a pre-rendered `chart.image`) so
  the .pptx matches the editor; degrades to the native OOXML chart when no PNG
  source is available, so existing decks are unaffected. Pass a renderer via the
  `charts` write option. (#4)
- **`slide.narration`** schema field — plain-text narration for AI-narrated decks
  (opaque to the writer); `notes` documented as Markdown. (#7, partial — reading
  arbitrary non-fancy-slides `.pptx` remains future/experimental.)

### Compatibility
- Additive. No breaking changes; existing schemas + exports behave identically.
- Still zero third-party runtime deps.

## v0.5.2 — 2026-05-29

### Writer — emit whole-element hyperlinks

- An element's `href` now exports as a real pptx hyperlink: the writer injects
  `<a:hlinkClick r:id="…">` into the shape's `<p:cNvPr>` and registers an
  external slide relationship (`TargetMode="External"`) pointing at the URL.
  Completes the `href` support added to the schema in 0.5.1 (no longer carried
  only in the deck JSON). Works for every element type (text / image / shape /
  code / table / chart). Inline links inside text via markdown `[label](url)`
  continue to export as before.

## v0.5.1 — 2026-05-29

### Schema — keep lockstep with fancy-slides

- Accept an optional `element.href` (whole-element hyperlink) in the schema /
  validator so it survives `validateAndRepair` and round-trips through the deck
  JSON. Mirrors `fancy-slides` `ElementBase.href` (added in fancy-slides 0.9.0).
  The writer does not yet emit `<a:hlinkClick>` for it — whole-element href is
  carried in the deck JSON for the host, while inline links inside text via
  markdown `[label](url)` continue to export as real hyperlinks.

## v0.5.0 — 2026-05-29

### Element entrance animations → OOXML `<p:timing>`

- New optional `element.animation` — `{ effect: fade|fly-in|zoom|wipe,
  trigger?: on-click|with-prev|after-prev, direction?: left|right|up|down,
  duration?: ms, delay?: ms, order?: number }`. Mirrors the shape
  `@particle-academy/fancy-slides` emits, so build steps authored in the
  editor now export to PowerPoint.
- Slides with any animated element emit a real `<p:timing>` tree (last child
  of `<p:sld>`, after any `<p:transition>`, per CT_Slide's element order). The
  tree is a `tmRoot` `<p:par>` → `mainSeq` `<p:seq>` with one click-step
  `<p:par>` per build step. Builds are stable-sorted by `(order ?? 0)` then
  array index, then grouped exactly like fancy-slides' `buildSteps()`: the
  first build and every `on-click` build open a new step (gated by
  `<p:cond delay="indefinite"/>`); `with-prev` attaches with begin 0;
  `after-prev` begins after the lead build's duration.
- Each build targets its shape via `<p:spTgt spid="N">`, where `N` is the exact
  `<p:cNvPr id>` assigned when the shape was emitted (captured during body
  emission, never recomputed — so the target always matches even when the
  shape-id counter skips elements that render to nothing).
- Effect mapping: `fade` → `<p:animEffect transition="in" filter="fade">`;
  `fly-in` → `<p:anim>` translating `ppt_x`/`ppt_y` from off-slide to final;
  `zoom` → a `<p:animScale>` growing from a point (`<p:from x="0" y="0"/>` →
  `<p:to x="100000" y="100000"/>`) run concurrently with a fade `<p:animEffect>`
  — a generic `<p:anim>` on `ppt_w`/`ppt_h` pops rather than grows, so the
  dedicated scale behavior is required for PowerPoint to render the grow;
  `wipe` → `<p:animEffect filter="wipe(dir)">` keyed to direction. Each
  entrance pairs with a `style.visibility` `<p:set>`.
- **By-paragraph builds.** A text element's `animation` may set
  `byParagraph: true` (PowerPoint "By paragraph"): the writer splits its
  `content` into paragraphs the SAME way the text body does (`explode("\n")`,
  so paragraph index *i* lines up with `<a:p>` index *i* in `<p:txBody>`) and
  emits ONE build node per paragraph, each scoped to that single line via
  `<p:spTgt spid="N"><p:txEl><p:pRg st="i" end="i"/></p:txEl></p:spTgt>`. The
  hide-until-built `<p:set>` is paragraph-scoped too, so each line stays hidden
  until its own build fires. The element's first paragraph keeps the element's
  `trigger` (and its place from `order`); every later paragraph is its own
  `on-click` step (one line per click). Non-text elements and text without
  `byParagraph` are unchanged (whole-shape `<p:spTgt spid="N"/>`).
- Schema: `animation` gains an optional `byParagraph: boolean`.
- Animated shapes are hidden at slide load (an instantaneous visibility→hidden
  `<p:set>` group that fires before the first click) and re-shown when their
  build fires, so a not-yet-built element never pre-shows. Elements with no
  `animation` are untouched — always visible, no timing node.
- Schema: added `ANIMATION_EFFECTS` / `ANIMATION_TRIGGERS` /
  `ANIMATION_DIRECTIONS` constants and an `animation` object in
  `jsonSchema()`'s element properties. Validation stays liberal.

## v0.4.2 — 2026-05-29

### Fixed
- `zoom` transition now actually animates. Modern PowerPoint dropped the legacy
  `<p:zoom>` transition from its render engine entirely (the 0.4.1 `dir="in"`
  attempt still didn't play), so `zoom` now maps to `<p:circle/>` — an iris
  grow-from-centre, the closest effect to a zoom that reliably animates.

## v0.4.1 — 2026-05-29

### Fixed
- Attempted zoom fix via `<p:zoom dir="in"/>` (superseded by 0.4.2 — modern
  PowerPoint does not render `<p:zoom>` at all).

## v0.4.0 — 2026-05-29

A complete presentation: slide transitions, image fit/crop, native charts,
and pptx theme + layout styling.

### Slide transitions
- New optional `slide.transition` — `{ kind: none|fade|slide|zoom,
  duration?: ms, direction?: left|right|up|down }`. Emits a real
  `<p:transition>` per slide: `fade` → `<p:fade/>`, `slide` →
  `<p:push dir="l|r|u|d"/>`, `zoom` → `<p:zoom/>`. Speed (`spd`) derives
  from `duration` (>=700 slow / <=250 fast / else med). Falls back to
  `theme.defaultTransition` when a slide has none; `none` is omitted.

### Images — fit + crop
- `fit` is now honoured. `fill` (default) stretches; `cover` fills the box
  and centre-crops the overflowing axis via a computed `<a:srcRect>`;
  `contain` / `scale-down` letterbox inside the box (shrunk `<a:off>`/
  `<a:ext>`, no crop). Intrinsic dimensions read via
  `getimagesizefromstring`.
- Explicit `crop: {x,y,w,h}` (0..1 of source) → `<a:srcRect>` in
  thousandths-of-percent; takes precedence over `fit`.
- Opt-in HTTP(S) image fetch — `new PptxWriter($tempDir, allowHttpImages:
  true)` or `Agent::write($deck, $path, ['allowHttpImages' => true])`.
  OFF by default (security boundary); when OFF, remote URLs keep the
  text-placeholder fallback.

### Charts — native OOXML chart parts
- `chart` elements now emit a real `ppt/charts/chartN.xml` part referenced
  by a `<p:graphicFrame>`, with the `[Content_Types].xml` override + slide
  relationship wired up. New pure-PHP `ChartTranslator` reads an ECharts-
  style `option` (categories from `xAxis.data` / `xAxis[0].data` /
  `categories`; series from `series[]`).
- Series types: `bar` → `<c:barChart>`, `line` → `<c:lineChart>`
  (honours `smooth`), `line` + `areaStyle` → `<c:areaChart>`, `pie` →
  `<c:pieChart>` (colored `<c:dPt>` slices), `scatter` →
  `<c:scatterChart>`. Literal caches (`<c:strLit>` / `<c:numLit>`) — no
  embedded workbook required. Series colored from the theme accent + a
  small palette.
- Graceful fallback: an untranslatable / unsupported option embeds a
  pre-rendered `image` / `src` data-URI as a picture, else a tidy titled
  placeholder box. Never crashes.

### Theme + layouts
- `theme1.xml` maps `theme.colors` into the clrScheme more sensibly
  (`muted` → dk2, `surface` → lt2, accent ramp from `accent`) and
  `theme.fonts` into major/minor fonts.
- Ships all 8 real `slideLayoutN.xml` parts (blank / title / title-content
  / two-column / section-divider / image-text / text-image / quote) with
  the right `type=`, registered in the master's `<p:sldLayoutIdLst>` and
  content types. Each slide references the layout matching its
  `slide.layout` (falls back to blank). Elements stay absolutely placed —
  layouts drive PowerPoint's theme/reset UI, not re-flow.

### Testing
- 39 Pest cases / 151 assertions, all green (was 23). New v0.4 cases cover
  transition emission (push/fade/zoom), image cover `<a:srcRect>`, contain
  letterbox, explicit crop, a well-formed bar chart with the right `<c:ser>`
  count, pie chart, untranslatable-chart fallback, the 8 layout parts, and
  per-slide layout references.

## v0.3.0 — 2026-05-26

Markdown headings, syntax-highlighted code, and reader fidelity for the
v0.2 features.

### Writer
- Paragraph-leading `# / ## / ###` in markdown text elements render as
  larger bold runs in PPTX (level→multiplier: 1.8× / 1.45× / 1.2×).
- Code elements now ship one `<a:r>` per highlighted token (keyword /
  string / comment / number / builtin / punctuation). Pure-PHP
  `SyntaxHighlighter` helper with built-in support for JS/TS, PHP, JSON,
  bash, CSS, Python, HTML — zero third-party deps.

### Reader fidelity for v0.2 features
- Real `<a:tbl>` graphicFrames round-trip back to `type: "table"` with
  columns + rows preserved.
- Solid / gradient / image backgrounds round-trip via
  `parseBackground()`. Gradients reconstruct CSS `linear-gradient(...)`
  from `<a:gradFill>` stops + PPTX clockwise-from-east angles.
- Embedded image bytes resolve through slide rels and emit as data URIs
  in the read-back `src` field (previously placeholder).
- Inline markdown spans (bold / italic / code) reconstruct from
  drawingML rPr decoration. Uniform-bold or uniform-italic paragraphs
  collapse to the paragraph default so the element's `style.weight`
  doesn't double-wrap.

### Testing
- 23 Pest cases / 96 assertions, all green.
- New v0.3 cases cover markdown headings, code highlighting, table
  round-trip, gradient round-trip, embedded image round-trip, and
  markdown span round-trip.

## v0.2.0

Inline markdown spans, real tables, gradient backgrounds. See git
history.

## v0.1.0

Initial release. Validate / write / toBytes / read / describe surface
plus the minimal writer (text / image / shape / notes / multi-slide).
