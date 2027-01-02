# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- Heading anchors now stop on a deferred memory-limit error during slug
  expansion or duplicate-suffix allocation, freeing incomplete heading
  buffers and preserving PHP shutdown handlers.
- AST link and image destinations and titles, fenced-code info, wiki-link
  targets and admonition types now stop on a deferred memory-limit error
  during attribute decoding or storage instead of allocating another copy
  or materializing preceding text. Incomplete nodes are released before
  returning to PHP, preserving shutdown handlers.
- When PHP defers a memory-limit error, inline raw HTML NUL replacement now
  stops allocating and releases the incomplete AST literal instead of
  continuing to the engine's hard limit and skipping shutdown handlers.
- A bare URL, `www.` address or email in link text or an image description stays text: `[see https://a.io now](/u)` renders one `<a>`, not one inside the other. `toAst()` and `toXml()` no longer report a link node there.
- With `autolink`, a bare `http://`, `https://` or `ftp://` URL is linked right after punctuation, a digit or a non-ASCII character too, as on GitHub: `"https://a.io"`, `ref:https://a.io`, `见https://a.io`. After an ASCII letter or a `>` in text it stays text.
- With `autolink`, a bare URL or `www.` address with non-ASCII letters in its host is linked, as on GitHub: `https://münchen.de`, `https://例え.jp/a`. For `https://www.österreich.at`, only `https://www` was linked before. Letters right after a host join it, as on GitHub: `https://a.io见`. After a full stop they stay out of a host such as `a.io`, as before: `https://a.io.然后`, `www.www.com.然后`. Invisible characters, superscripts, fractions and the parts of a keycap emoji such as 1️⃣ are never part of a host: `https://a.io` right before one stays text, as before. A zero-width joiner or non-joiner is, between two non-ASCII letters.
- With `autolink`, a bare URL, `www.` address or email with two or more hyphens in a row in its host is linked: `https://xn--mnchen-3ya.de`, `https://preview--site.example.com`.
- With `autolink`, a bare URL without a path, query or fragment is linked before a dash, a quotation mark, an ellipsis, or common CJK and Arabic punctuation, which stays outside the link: `https://a.io。`, `（https://a.io）`.
- With `autolink`, an email address is linked next to quotes, colons, commas and CJK text too, as on GitHub: `"me@a.io"`, `me@a.io: hi`, `邮箱：me@a.io`. A host that ends in a digit, as in `pkg@1.2.3`, is no longer an email link.
- With `autolink`, an email address immediately after `@` stays text. For example, `a@ab@x.io` no longer links `ab@x.io`.
- With `unsafe` and `autolink`, a bare URL, `www.` address or email between a raw `<a href="...">` and its `</a>` stays text: `<a href="/u">see https://a.io</a>` and `<a href="mailto:me@a.io">Email me@a.io</a>` render one `<a>`, not one inside the other. `toAst()` and `toXml()` no longer report a link node there with `unsafe` on.
- With `footnotes`, as in `Options::github()`, a footnote reference in a table cell is counted once, not twice. A lone one now has the id `fnref-1-1`, not `fnref-1-2`, and the footnote no longer gets extra `↩` links that point nowhere.
- With `footnotes`, a footnote referenced only in a table cell past the last column, which is not rendered, is no longer listed, as on GitHub. `toAst()` and `toXml()` no longer report its definition.
- With `footnotes` and `latexMath`, `[^n]` inside math is not counted as a footnote reference: it no longer adds a `↩` link that points nowhere, or lists a footnote that nothing else refers to.

### Performance

- With `unsafe: true` and `tagfilter: true`, the HTML renderer dispatches
  raw tag names by their first ASCII letter instead of checking all nine
  blocked names. Rendering a generated 512-row shipment status report
  containing raw HTML details, summaries, links and status spans used
  44.3% less CPU; 512 generated one-row HTML tables with similarly prefixed tags
  used 38.3% less (median paired reductions across seven alternating
  pinned process pairs, PHP 8.4.28 on Linux x86-64). Inline-heavy
  Markdown and unfiltered/safe/plain controls showed no reliable gain.
  All blocked-name and terminator behavior, rendered bytes and peak
  PHP memory are unchanged.
- The shared entity decoder matches the six complete, case-sensitive named
  references `&lt;`, `&gt;`, `&amp;`, `&quot;`, `&apos;` and `&nbsp;`
  directly in `toHtml()`, `toInlineHtml()`, `toAst()` and `toXml()`.
  Other names and numeric references keep their existing paths. Rendering
  512 generated shipment paragraphs containing a mixture of named entities
  used 20.0% less CPU; 512 generated escaped part-status paragraphs used
  39.7% less for HTML, 31.8% for AST and 35.5% for XML (median paired
  reductions across nine alternating pinned process pairs of 800 renders,
  PHP 8.4.28, AMD EPYC 9V74 Linux x86-64). Rare-name, numeric and plain-text
  controls were noisy; output and incremental peak PHP memory were unchanged.
- For input of at least 1 KiB, `toAst()` also reuses ordinary tight list
  items and paragraphs containing a single borrowed plain-text run of 25–128
  bytes. The separate cache stops probing after 64 eligible blocks if it
  finds fewer than two hits. Generated 800-block shipment-status lists and
  paragraphs used 25,824 instead of 853,504 bytes and 25,448 instead of
  852,912 bytes of incremental peak PHP memory (97.0% less each, PHP 8.4.28,
  AMD EPYC 9V74 Linux x86-64). A half-unique list used 46.0% less; unique
  and out-of-range controls used unchanged memory. AST values and independent
  edits are unchanged.

- For input of at least 1 KiB, `toAst()` reuses simple link, image and wikilink nodes with equal decoded destinations/titles shorter than 32 bytes and a single borrowed plain-text run of 1–24 bytes. Sharing stops if the first 64 eligible nodes produce fewer than two hits. A generated 600-shipment dispatch report with repeated tracking-guide links, status icons and warehouse wiki links used 1,771,520 instead of 3,487,224 bytes of incremental peak PHP memory (49.2% less; PHP 8.4.28, Linux x86-64). Unique-destination controls used unchanged memory; AST values and copy-on-write semantics are unchanged.
- For input of at least 1 KiB, `toAst()` reuses heading nodes with the same level and simple task-item nodes with the same checked state when each has a single borrowed plain-text run of 1–24 bytes and no materialized children. A generated 600-shipment dispatch checklist used 1,041,488 instead of 2,495,624 bytes of incremental peak PHP memory (58.3% less); a 600-section warehouse report with repeated headings used 1,750,344 instead of 3,158,808 bytes (44.6% less), on PHP 8.4.28, AMD EPYC 9V74 Linux x86-64. Unique-label controls used unchanged memory. AST values and copy-on-write semantics are unchanged.
- For inputs of at least 1 KiB, `toAst()` reuses completed raw HTML and code block nodes with identical normalized literals of at most 128 bytes (code blocks also require identical decoded info strings shorter than 32 bytes). A generated 600-shipment dispatch handoff report with repeated command blocks and HTML comments used 643,688 instead of 1,199,152 bytes of incremental peak PHP memory (46.3% less), on PHP 8.4.28, AMD EPYC 9V74 Linux x86-64. Unique-block controls used unchanged memory and AST values and copy-on-write semantics are unchanged.

## [0.10.0] - 2026-12-28

### Fixed

- Only one optional space after a block quote marker (`>`) belongs to the quote prefix; additional spaces or tabs are preserved for nested lists, opening code fences, and raw HTML blocks (`>   -\n>       code` renders paragraph text inside the list item rather than an indented code block, and an indented fenced code block inside a quote no longer gains extra leading spaces).
- Complete link reference definitions, including multiline labels, destinations, and titles, no longer keep a paragraph open before an indented code block, a non-1 or empty list item, or a type-7 raw HTML block (`[x]: /url\n2. item` renders an ordered list starting at 2 instead of a paragraph, including indented code starting with quotes or `(` after a titled definition and indented code or type-7 HTML leaving a quote or list).
- `toXml()` preserves carriage returns decoded from Markdown character references in text as XML character references, so XML readers do not normalize them to line feeds.
- `toHtml()` and `toInlineHtml()` preserve brackets around IPv6 hosts in link and image URLs. Brackets in paths, queries, and fragments remain percent-encoded.
- A line that starts with an HTML tag, comment or other raw HTML block opener and is indented four or more columns no longer ends the paragraph above it. Markdown after it, such as `*emphasis*`, is parsed again. With `noIndentedCodeBlocks` enabled, such a line still ends the paragraph.
- A table delimiter row indented four or more columns no longer turns the paragraph line above it into a table, as in cmark-gfm.
- A table can follow paragraph text without a blank line, as on GitHub: the line above the delimiter row becomes the header if it has the same number of cells, and the lines above it stay a paragraph. The whole table was shown as text before.
- An ATX heading, a fenced code block or a raw HTML block right after a table ends the table, as on GitHub, instead of becoming a table row. This includes a row that starts with `# ` and an HTML comment between two rows.
- After a list item or block quote that ends inside an unclosed code fence, the next line keeps its leading backticks or tildes when it is parsed. A code block opened with ` ```js ` there was shown as a paragraph, and a lone `` ` `` was dropped. A bare closing fence there still ends the code block.
- `\|` in a table cell is a plain pipe inside code spans, raw HTML and autolinks too, as on GitHub: a cell with `` `a\|b` `` renders `<code>a|b</code>`, not `<code>a\|b</code>`. To show `\|` in such code, write `\\|`. The same goes for `toAst()` and `toXml()`. Math (`latexMath`) keeps `\|`, which is a TeX command.
- Tabs around the info string of a fenced code block are trimmed like spaces, so a tab between the fence and `php` no longer drops the `language-php` class. `toAst()` and `toXml()` report `info` without those tabs.
- An empty list item with spaces or tabs after its marker, such as `1. `, no longer ends the paragraph above it.
- A blank line before an empty list item, or before an empty block quote in an item, makes the list loose: `- a`, a blank line and `-` render `<li><p>a</p></li>`, not `<li>a</li>`. `toAst()` reports `list_tight` as `false` and `toXml()` reports `tight="false"`.
- A blank line after an indented code block or a raw HTML block such as `<div>` in a list item makes the list loose when more of the list follows. Unless another blank line made it loose, its paragraphs had no `<p>` tags before, and `toAst()` and `toXml()` reported it as tight.
- A blank line at the end of a list inside a block quote no longer makes the list around that quote loose: for `- a`, `- > - c`, `  >` and `- b` on four lines, `a` and `b` had `<p>` tags, and `toAst()` and `toXml()` reported the outer list as loose.
- Inline `<!--` and `<?` at the end of a line now open raw HTML that closes on a later line. Such a multi-line comment was shown as text with `unsafe` enabled, and `toAst()` and `toXml()` reported it as text.
- `<!--` as the last bytes of a document starts an HTML block instead of a paragraph.
- Inline `<![CDATA[` at the end of a line now opens raw HTML when its closer is on a later line; the same opener at the end of a document starts an HTML block. HTML, XML and AST treat the CDATA content as raw HTML rather than parsing it as Markdown; safe HTML still escapes it.
- `toInlineHtml()` now parses a link or image title or closing `)` on a later line, a raw HTML tag whose attributes continue on the next line, emphasis delimiters at the start of a line, and the edge spaces of a multiline code span the same way `toHtml()` does when those lines are not indented. Its per-line `;` sentinel broke them.
- With `smart` enabled, `toHtml()` and `toInlineHtml()` keep backslash-escaped quotes straight: `5\'10\"` renders as `5'10&quot;`, not `5’10”`.
- With `smart` enabled, a closing quote or apostrophe right after another closing quote no longer renders as an opening one: `"She said 'hi'"` renders as `“She said ‘hi’”`, not `“She said ‘hi’“`, and `"Hi"'s` as `“Hi”’s`, not `“Hi”‘s`.
- With `smart` enabled, a double quote between ASCII punctuation, a dash, an ellipsis or common CJK punctuation and a letter or digit opens when no double quote is open in the block: `He said--"yes"` renders as `He said–“yes”`, not `He said–”yes”`. So do the quotes in `key="v"`, `—"yes"` and `他说："你好"`. It opens before an emoji or a symbol such as `€` too, where cmark 0.31 closes it.

### Changed

- For inputs of at least 1 KiB, `toAst()` shares nodes for repeated
  single-byte ASCII text. Within the same parse, it also reuses identical
  single-chunk text runs of 2–24 bytes and table cells containing only
  identical single-chunk text runs of 1–24 bytes while the matching entry
  remains in its respective cache slot. An 800-row, six-column inventory
  table with repeated workflow labels used 1,816,008 instead of 4,562,968
  bytes of incremental peak PHP memory (AMD EPYC 9V74 Linux x86-64,
  PHP 8.4.28). Earlier incremental peak PHP memory measurements during
  these changes on the same system: a 1,000-row single-byte inventory table
  used 4,582,656 instead of 6,460,024 bytes; a 1,000-row shipment-status
  and warehouse table used 3,015,368 instead of 3,627,992 bytes without a
  clear time change; a 260-row, 12-column inventory table used 1,241,712
  instead of 2,676,216 bytes and parsed in 0.448 instead of 0.550 ms.
  Returned arrays are unchanged.
- On SSE2 builds, `toXml()` escapes each scanned 16-byte chunk in one pass when the output buffer has room for its worst-case expansion. Rendering a fenced 320-line inventory export took 28.23 µs instead of 34.04 µs on Linux x86-64 (AMD EPYC 9V74), with identical XML.
- A NUL byte inside inline raw HTML, such as `<span title="a\0b">`, is now replaced with U+FFFD in `toHtml()` and `toInlineHtml()` with `unsafe` enabled and in `toAst()` `html_inline` literals; it was passed through raw. Raw HTML blocks and `toXml()` already replaced it.
- AST rendering uses less memory for repeated thematic breaks and, with `preserveBlankLines` enabled, blank-line markers. Peak memory for `toAst()` on the `large.md` benchmark corpus dropped from 3,144,016 to 2,579,264 bytes (18%). The returned arrays are unchanged.
- With smart punctuation enabled, `toHtml()` and `toInlineHtml()` scan
  16 bytes of normal text at a time on SSE2 builds and jump to the first
  possible dash, period, or quote. Scalar builds retain the eight-byte scan.
  On AMD EPYC 9V74 Linux x86-64 (PHP 8.4.28), rendering a 240-paragraph
  inventory report with `toHtml()` took 87.45 µs instead of 118.17 µs with
  identical output.
- `toInlineHtml()` scans LF-only multiline text faster. Rendered output is unchanged.
- `toInlineHtml()` uses bounded byte searches for multiline input containing carriage returns. On Linux x86-64, rendering 24 documentation excerpts with CRLF endings went from 2.53 to 2.17 µs per excerpt; with CR-only endings it went from 2.50 to 2.13 µs. Output is unchanged.
- Six local md4c patches speed up mark collection and analysis, inline analysis of lines with no marks, line classification, NUL replacement, attribute building, and link-destination scanning. Parse events are byte-identical; five of the patches are proposed upstream as mity/md4c#484 to #488.
- md4c copies plain byte runs in one `memcpy()` when an attribute, such as a link destination or title, contains `&`, `\` or NUL; an attribute without them, such as `?q=one`, already reused the input and is unchanged. A 300-item list of links whose query strings hold `&` rendered by `toHtml()` in 208 µs instead of 260 µs (20% less time, median of 7 runs of 41 rounds of 200 calls) on Linux x86-64 (Intel Xeon Processor @ 2.30GHz). Output is unchanged.
- `toHtml()`, `toInlineHtml()`, `toXml()`, and `toAst()` do less work per call: small documents parse in a stack arena instead of the heap, HTML, URL, and XML escaping scan 16 bytes at a time with SSE2 or NEON, and `Options` and `Parser` read their properties through offsets cached at startup. Output and `mdparser.parse_memory_limit` accounting are unchanged.
- With `headingAnchors` enabled, `toHtml()` writes the initial ASCII portion of each heading slug into its reserved buffer. A 1,000-heading generated reference index rendered in 314 µs instead of 372 µs (16% faster, median) on Linux x86-64. Rendered output is unchanged.
- For inputs of at least 1 KiB, `toAst()` reuses identical decoded
  attribute strings of 32–256 bytes within one parse while the matching
  cache entry remains in its slot. A 400-row shipment-reference table with
  two recurring URLs and titles used 1,637,568 instead of 1,944,000 bytes
  of incremental peak PHP memory (AMD EPYC 9V74 Linux x86-64, PHP 8.4.28).
  Returned arrays are unchanged; elapsed time did not clearly change.
- `toAst()` shares the node for empty GFM table cells, including padded cells. A 1,000-row inventory table with five empty cells per row used 5,502,320 bytes of peak PHP memory before and 3,622,696 bytes after on Linux x86-64. Returned arrays are unchanged.
- On x86 builds with SSE2, HTML escaping finishes each scanned 16-byte chunk when the output buffer can hold its worst-case expansion. Rendering a fenced 320-line XML export with `toHtml()` took 29.46 µs instead of 41.73 µs on Linux x86-64 (AMD EPYC 9V74). Rendered output is unchanged.
- For inputs of at least 1 KiB, `toAst()` can reuse inline code nodes for
  identical single-chunk literals of 1–64 bytes within the same parse while
  the matching entry remains in its cache slot. A generated 320-section
  shipment reference used 562,976 instead of 968,368 bytes of incremental
  peak PHP memory (AMD EPYC 9V74 Linux x86-64, PHP 8.4.28). Returned arrays
  are unchanged; elapsed time did not clearly change.

### Performance

- For inputs of at least 1 KiB, `toAst()` can reuse identical formatting
  spans (emphasis, strong, strikethrough, insert, underline, highlight,
  superscript, subscript, spoiler and math) containing only a single
  plain-text run of 1–24 bytes while the matching entry remains in its
  cache slot. An 800-row shipment-status table used 3,036,496 instead of
  4,528,760 bytes of incremental peak PHP memory (AMD EPYC 9V74 Linux
  x86-64, PHP 8.4.28). Returned arrays are unchanged; elapsed time did not
  clearly change.
- For inputs of at least 1 KiB, `toAst()` also shares identical paragraphs
  and ordinary tight list items containing only one plain-text run of 1–24
  bytes while their per-parse cache entry remains present. An 800-item
  dispatch status list used 214,976 instead of 497,200 bytes of incremental
  peak PHP memory (PHP 8.4.28, AMD EPYC 9V74 Linux x86-64); a mixed task and
  status list used 566,576 instead of 631,360 bytes. Task state, complex
  children and returned arrays are unchanged. Timing ranges overlapped.
- For inputs of at least 1 KiB, `toAst()` reuses identical inline raw HTML
  fragments of up to 64 bytes without NULs while their per-parse cache
  entry remains present. An 800-row synthetic shipment-status table
  with repeated span and line-break tags used 3,239,360 instead of
  4,230,120 bytes of incremental peak PHP memory (PHP 8.4.28, AMD EPYC
  9V74 Linux x86-64). Returned arrays are unchanged; unique tags and
  plain text retain their previous memory use.

## [0.9.1] - 2026-11-20

### Fixed

- The 0.9.0 prebuilt Linux and macOS binaries refused to start on PHP 8.4.27 and 8.5.12, which provide everything they need. The 0.9.1 binaries run on PHP 8.4.27+ or 8.5.12+; on an older 8.4 or 8.5 patch the extension still refuses to start with a warning, so build from source there.

## [0.9.0] - 2026-11-20

### Added

- Prebuilt binaries for PHP 8.6: Windows DLLs (TS/NTS, x86/x64) and Linux x86_64/arm64 (NTS). macOS users on 8.6 build from source through PIE.

### Changed

- `validateUtf8` now checks input 64 bytes at a time with SSSE3 on x86-64 or NEON on ARM64, so `toHtml()` runs about twice as fast on mostly non-ASCII text such as Chinese or Russian; ASCII-heavy input parses at the same speed.
- PHP now refuses to start with a clear warning when mdparser was compiled against a newer patch release of the same PHP minor than the one running, such as a build for 8.4.27 loaded on 8.4.26. Previously such a build loaded and then killed the process with an `undefined symbol` error on the first call that needed a newer engine function. Requires PHP 8.3 or later headers; older builds are unchanged.
- Prebuilt Linux and macOS binaries are compiled against the newest PHP patch release again (8.4.28 and 8.5.13), so the 0.8.1 early stop at deferred memory-limit errors applies to them too. They now require PHP 8.4.28+ or 8.5.13+; on an older 8.4 or 8.5 patch the extension refuses to start with a warning, so build from source there. Builds from source are unaffected.

## [0.8.2] - 2026-10-26

### Fixed

- The 0.8.1 prebuilt Linux and macOS binaries failed on PHP 8.4.1 through 8.4.26 and 8.5.0 through 8.5.11 with an `undefined symbol: smart_str_ferealloc` (or `_femalloc`) error, because they were compiled against the newest PHP patch release. Prebuilt binaries are now compiled against the oldest patch release of each PHP minor (8.4.1 and 8.5.0) and tested on the oldest and newest patch before upload. Builds from source were unaffected. Because prebuilt binaries now use the older engine API, the 0.8.1 early stop at deferred memory-limit errors applies only to builds from source.

## [0.8.1] - 2026-10-26

### Fixed

- Stop parsing soon after `memory_limit` is crossed on PHP builds that defer memory-limit errors until an internal call returns, such as PHP 8.2.35 and 8.4.27. Previously the parse kept allocating past the limit, and a parse that reached PHP's hard limit (by default twice `memory_limit`, or `memory_limit` plus 1 GiB above 1 GiB) killed the process without running shutdown functions. The parse now stops at the next md4c callback, and the escaping and copy loops inside a callback stop at their next step, so PHP reports its usual memory-limit fatal error. The `validateUtf8` copy, which can reach three times the input size, now fails at `memory_limit` instead of crossing it. Peak memory can still exceed `memory_limit` by the allocation in flight when the limit is crossed, such as the output buffer growth for one long text run.
- Link bare URLs whose path, query, or fragment contains a colon, a semicolon, a nested URL, balanced parentheses, an unmatched opening parenthesis, an entity reference, or a backslash escape. Previously, with `autolink` enabled, such a URL rendered as plain text or the link stopped at that character.
- Leave trailing punctuation after a bare URL's path or query, such as a sentence-ending `.` or `:`, outside the link.
- Stop linking `http://` and `https://` URLs with an empty host, such as `https://.`.

### For contributors

- Refreshed vendored md4c to `0.6.0+gitf9e5eb23` and dropped six local patches now present upstream.

## [0.8.0] - 2026-10-13

### Changed

- Generated heading IDs now start with `user-content-`; update links to existing heading fragments when enabling `headingAnchors`.

### Fixed

- Harden list parsing against pathological nesting.
- Use only the first decoded ASCII-whitespace-delimited token of a code fence's info string as its HTML class.
- Bound sparse-table cell expansion in `toAst()` and `toXml()` with `MdParser\Exception` instead of exhausting PHP memory.
- Keep heading ID deduplication fast for collision-heavy documents.
- Keep inline marks in a full-reference link label from pairing with text outside that label.
- Remove internal line markers from multiline link and image attributes in `toInlineHtml()`.
- Treat an empty `mdparser.parse_memory_limit` value as the default `128M`; explicit `0` and negative values remain unlimited.
- Ignore wikilink callbacks when `wikiLinks` is disabled.
- Keep nested footnote references working when definitions are listed out of reference order.
- Preserve ordinary links and balanced spans after an unresolved footnote label.
- Parse HTML block tags using their full names, so false prefixes no longer consume later Markdown.
- Keep indented paragraphs inside nonempty list items after two blank lines, including reference-only items.
- Preserve paragraphs inside nested blockquotes after an empty list item closes.

### For contributors

- Refreshed vendored md4c to `0.6.0+git58c55b69` and dropped two local patches now present upstream.
- Test on macOS 15 in CI, matching the release binary build.

## [0.7.0] - 2026-09-29

### Changed

- Refreshed vendored md4c from `0.5.3+git61f5ce7` to `0.6.0+gitc7ba975` (32 commits). CommonMark conformance is unchanged at 652/652. On a release build, `large.md` parses 4.3% faster in `toHtml()` and 3.2% in `toAst()`, and `links.md` 1.5% faster in `toHtml()`; small and medium inputs move by 1.7% or less.
- In GFM tables, a run of pipes such as `||` now yields empty cells instead of being skipped, so later cells no longer shift left (mity/md4c#419).
- With `spoilers`, only an exact `||` delimits a spoiler, so `||||` stays literal instead of rendering an empty spoiler (mity/md4c#419).
- Footnote labels longer than 76 characters no longer define or reference a footnote (mity/md4c#421).
- A `---` line directly after a link reference definition renders as `<hr />` instead of paragraph text (mity/md4c#414).
- A list item that opens with an empty line and then a thematic break keeps its later paragraphs instead of ending at the next blank line (mity/md4c#413).
- `<!` starts an HTML block only when an ASCII letter follows, per CommonMark 0.31, so `<!1` and lowercase `<![cdata[` now parse as paragraph text (mity/md4c#435).
- With `autolink`, an email address written with a `mailto:` or `xmpp:` prefix is now autolinked, prefix included; before, it stayed plain text (mity/md4c#372).

### Fixed

- With `spoilers` and `wikiLinks` both on, a `||` inside a wiki-link target no longer closes a spoiler that never opened and emits a stray `</span>`; only a single `|` separates target and label (mity/md4c#419).

### For contributors

- Dropped the five out-of-memory error-path patches and the cached `memchr` end-of-line patch; upstream md4c now carries the same fixes (`b630227`, `fa0efb8`, `47f8f4c`) and its own linear `memchr` scan (mity/md4c#442).
- Added a local md4c patch that restores the `||` length test for spoilers, which upstream `c933a91` dropped: with `spoilers` and `wikiLinks` both on, single pipes vanished and spoiler spans opened or closed unbalanced.

## [0.6.2] - 2026-09-28

### Changed

- md4c's end-of-line scan uses `memchr` and its link-destination scan uses a two-comparison byte test, as two local vendor patches with byte-identical parse events. Measured `toHtml()` on a release build: `links.md` −5.3%, `large.md` −2.7%, `medium.md` −1.4%, `small.md` flat; CR-only input stays linear.
- `toAst()` interns its node field keys and shares one array per parse for `softbreak` and `linebreak` leaves. Retained trees shrink 7–20% on the bench corpora and 47% on softbreak-dense input, and `toAst()` runs 8–10% faster. A shared leaf is still an independent PHP value: writing to one copy separates it.
- `toHtml()` and `toXml()` results no longer carry the output reserve as dead capacity. The retained `toHtml()` string for the CommonMark spec shrinks 11%, and a code-heavy `toXml()` result 49%, with no measurable time cost.

### Fixed

- GFM tables with 65,536 or more columns no longer wrap md4c's 16-bit column bit-field back to zero and render an empty skeleton; the over-wide underline is rejected before the count is narrowed.
- `headingAnchors` now includes LaTeX math text in heading slugs when `latexMath` is enabled.

## [0.6.1] - 2026-09-03

### Added

- `tests/084_review_followups.phpt` pins the empty-input contracts of all four entry points, the `githubPreLang` true/false identical-output invariant, and a dynamic stub-vs-runtime Options default agreement check with no hard-coded counts.
- The input-size suite now renders an exactly-256-MiB input on all four entry points instead of trusting the cap comparison; each `029_regressions.phpt` section names its originating commit.
- The OOM sweep fault-injects the callback layer too: a refused callback allocation discards partial state and aborts with a distinct sentinel, covered over the full corpus.

### Changed

- AST text coalescing stages fragments in a geometric buffer, linearizing fragment-dense input; entity decoding avoids per-entity temp allocations in AST/XML; the XML escaper shares the HTML unrolled scan. Measured entity-dense AST −18%, literal-heavy XML −25%.
- `toInlineHtml()` normalization is extracted to `mdparser_inline_normalize()` and the HTML slug code to `mdparser_md4c_slug.c`, with byte-identical output proven by differential runs. No behavior change.
- Genuine libc allocation failures now report the memory error instead of the parse error; all three memory-error messages share one wording naming the failed allocation or the `parse_memory_limit` budget.
- The benchmark harness records its environment (PHP build, OPcache/JIT), defaults to 300 iterations for sub-KB corpora, and reports median/p95 with an empty-closure baseline subtracted.
- Docs refresh: supported-versions table, vendor-patch inventory, spec-baseline attribution, parity counts, and the prior `.review/` notes against the md4c tree; inert Options flags are annotated in the stub.

### Fixed

- `config.w32` gains `mdparser_md4c_slug.c`, matching `config.m4` after the renderer split.
- CI: the Linux build step no longer masks make failures; per-job skip budgets name their test; the ZTS canary uses the documented selector with an in-job assert; the OOM sweep is a blocking job; Windows lanes smoke-test the packaged DLL.

### For contributors

- md4c refresh deferred: upstream `master` is one no-op commit ahead (`bed011f`, drops the C89 `inline` shim); see `.upstream/md4c.yml` for the audit and re-check date.


## [0.6.0] - 2026-08-30

### Added

- `Options::$insert` maps md4c's `MD_FLAG_INSERT`: `++text++` renders as `<ins>`, the counterpart to strikethrough's `<del>`. Off by default.
- `Options::$preserveBlankLines` maps md4c's `MD_FLAG_PRESERVEBLANKLINES`: blank-line runs between blocks are reported rather than discarded, as `<blank />` in `toXml()` and a `blank` node in `toAst()`. HTML output is unchanged. Off by default.
- `mdparser.parse_memory_limit` (default `128M`, `PHP_INI_ALL`, `0` or negative for unlimited) caps the libc working set of a single parse. md4c's memory is invisible to `memory_limit`, and Markdown amplifies it (about 76-87 bytes per `[` byte and 45-52 per `>` byte in measured release builds); without the budget, a 16 MiB `[`-dense input could request more than 1 GiB. Crossing the limit throws `MdParser\Exception`.

### Security

- Fixed a double free in md4c's attribute builder: `md_free_attribute()` keyed its frees on `substr_alloc`, so a failed growth realloc had `md_build_attribute()` and its caller both free the same three buffers. The same test also leaked when the first growth realloc failed.
- Fixed a double free of a link reference definition's label when the multiline-title merge ran out of memory; the hashtable already owns the label and frees it at parse end.
- Out-of-memory errors from `md_add_label_def()` and both `md_end_current_block()` call sites are now propagated instead of being reported as "not a reference definition" or dropped outright.

### Changed

- `validateUtf8` now replaces invalid UTF-8 with one U+FFFD per maximal subpart rather than one per byte, matching the Unicode, W3C, and WHATWG policy. A truncated `E2 82` or `F0 9F` yields one replacement character instead of several; out-of-range second bytes such as `E0 9F` still split per offending byte. Applies to `toHtml()`, `toXml()`, and `toAst()` alike.
- Refreshed vendored md4c from `0.5.3+git10c0158` to `0.5.3+git61f5ce7` (21 commits). CommonMark conformance is unchanged at 652/652.

### For contributors

- Added `tests/oom/`, an ASAN sweep that fails md4c's n-th allocation over a corpus. It reaches every out-of-memory path a document can hit, rather than only the ones near a `mdparser.parse_memory_limit` boundary.

## [0.5.0] - 2026-07-27

### Changed

- Enabled GitHub-style alerts as well as footnotes in `Options::github()`.
- Bare URLs containing a percent sign now autolink (`http://a.com/x%20y`), matching GFM; previously the percent ended the scan and the URL stayed literal text.
- Adjacent AST text fragments are now coalesced into one `text` node, reducing callback-driven array overhead.
- HTML output now seeds a ~1.25× smart_str reserve (still capped at 1 MiB) so ordinary documents reallocate less; sparse input no longer reserves output it never produces, while dense input past the cap grows by doubling and can peak above an exact reserve.
- Documented that AST/XML link URLs are entity-decoded (not source-byte-verbatim), that AST flattens `footnote_section` while XML keeps it, and that AST/XML depth caps count different nesting units.
- `toInlineHtml()` multiline normalization bulk-appends content runs instead of appending one byte at a time.
- Heading-anchor side buffers are released as soon as each heading is flushed into the main output.

### Fixed

- Fixed SmartyPants quote context after decoded entities.
- Avoided repeated 100,000-suffix scans after heading ID exhaustion and reduced scratch memory for large headings.
- Reduced peak HTML, XML, and AST memory for sparse input and large code or HTML literals.
- `toInlineHtml()` now preserves line-leading inline delimiters and literal U+200B while using less memory on multiline input; its per-line sentinel no longer surfaces inside code or LaTeX spans that cross a line break.
- HTML, XML, and AST output now replace embedded NUL exactly once; XML also preserves attribute whitespace and replaces forbidden XML 1.0 scalars.
- AST and XML code blocks retain full info strings, and deeply nested XML bounds indentation without truncating structure.
- Zend memory-limit bailouts now release md4c's libc allocations before the request aborts.
- Fenced code info that entity-decodes to a `language-` prefix no longer gets a second `language-` prepended (`language&#45;php` → `class="language-php"`).
- `nofollowLinks` fragment exception now trims the same leading C0/space bytes as the URL scheme filter.
- HTML footnote/ol open tags append via `strlen` of the snprintf buffer (same truncation-safe pattern as headings).
- Body HTML hex-entity nibble decoding now matches the shared util alphabet (`0-9A-Fa-f` only).

### For contributors

- Refreshed vendored md4c to master `10c0158`, dropping the local code-span line-break patch now that upstream carries it and picking up a bounds guard on the table-alignment dash scan.
- Made CI reject crashed, unloadable, and all-skipped PHPT runs.
- Made benchmark and release helpers reject invalid or inconsistent inputs with a nonzero status.
- Added the PHP 8.2 floor and warnings-as-errors development mode to Windows builds.
- Unix release jobs now verify the requested tag and load-test each packaged binary before upload.
- CI now rejects warned, incomplete, or unexpectedly skipped PHPT runs, and PIE smoke failures no longer fall back to manual builds.

## [0.4.3] - 2026-07-09

### Changed

- `Options::permissive()` no longer sets the inert `liberalHtmlTag` flag;
  the preset is now just `unsafe: true` plus `tagfilter: false`.

### Fixed

- `toInlineHtml()` no longer leaks block-level tables or swallows link
  reference definitions on continuation lines.
- Raw HTML in image alt text is now attribute-escaped under `unsafe: true`,
  closing an `alt="..."` breakout.
- Heading-anchor slugs now treat soft and hard line breaks as word
  separators.
- The AST and XML renderers fail closed on a broken md4c enter/leave
  callback contract instead of emitting a partial tree.
- Raw entity and attribute decoding is shared across the HTML, XML, and
  AST paths, unifying URL filtering on one decoder.
- Docs corrected to match the md4c backend: URL scheme filtering,
  `validateUtf8: false`, spoiler syntax, footnotes, PHP version, license.

## [0.4.2] - 2026-07-03

### Changed

- `toAst` and `toInlineHtml` are faster on multi-line input (interned AST metadata strings; per-line zero-width-space insertion is skipped when no line can open a block). Output is byte-identical.

### Fixed

- The CommonMark XML serializer (`toXml`) no longer overflows a fixed 64-byte stack buffer on an ordered list with a wide start number; the `<list>`, `<heading>`, and footnote tags now stream directly instead of through a truncating `snprintf`. Wide starts previously truncated the tag, embedded a NUL byte, and (at the widest md4c parses) read past the buffer into stack memory.
- SmartyPants (`smart` option) now opens a quote at the start of a block instead of inheriting the previous block's trailing character.
- SmartyPants (`smart` option) now treats a trailing multibyte Unicode space (U+00A0 and friends) before a quote as a space, so the quote opens.
- The UTF-8 validation pre-pass sizes its sanitized buffer to the exact output instead of up to 3x the input length.
- A hard line break inside image alt text now renders as a space instead of literal `<br />` markup in the attribute value.
- SmartyPants (`smart` option) now opens a quote at the start of a line under `toInlineHtml`; the zero-width-space line sentinel is treated as a space rather than flipping the quote to a closing one.
- `toInlineHtml` now renders a tilde-fenced code block (`~~~`) on a continuation line as literal text instead of leaking a block-level `<pre><code>`; backtick fences were already suppressed.

## [0.4.1] - 2026-06-17

### Added

- New `admonitions` option enables md4c GitHub-style alert blocks (`> [!NOTE]` through `> [!CAUTION]`); off by default.

### Fixed

- Strip a leading UTF-8 BOM before parsing; it was leaking into output verbatim and displacing the first line, so `# Heading` rendered as text instead of `<h1>`.

## [0.4.0] - 2026-06-17

### Changed

- Parsing backend swapped from cmark-gfm to md4c, a single-file
  streaming CommonMark + GFM parser compiled into the extension. The
  public API (`MdParser\Parser`, `MdParser\Options`, and the four
  render methods) is unchanged. md4c brings native CommonMark 0.31
  conformance and removes the cmark-gfm dependency.
- `headingAnchors` and `nofollowLinks` are now applied in-stream as the
  renderer emits each node instead of in a string pass over the
  finished HTML. They act only on Markdown-derived headings and links;
  raw HTML passed through under `unsafe: true` is emitted verbatim and
  never rewritten. This resolves the 0.3.0 byte-collision limitation: a
  raw `<h1>x</h1>` and a later Markdown `# x` no longer fight over the
  `id`.
- Source positions are gone (md4c exposes none). `sourcepos` and a few
  former cmark renderer options (`githubPreLang`, `liberalHtmlTag`,
  `strikethroughDoubleTilde`, `tablePreferStyleAttributes`,
  `fullInfoString`) are accepted for API compatibility but inert.

### Added

- md4c dialect options, each opt-in and default off: `latexMath`
  (`$inline$` and `$$block$$`), `wikiLinks` (`[[target]]`), `spoilers`
  (`||text||`), `underline`, `highlight` (`==text==`), `superscript`
  (`^text^`), and `subscript` (`~text~`). Each surfaces in `toXml()` and
  `toAst()` as its own node type.
- Parser-behavior toggles mapping to md4c flags: `noIndentedCodeBlocks`,
  `permissiveAtxHeadings`, and `collapseWhitespace`.
- PHP 8.2 support (lowered the minimum from 8.3).

### Fixed

- Code spans whose interior line ends in whitespace now render the
  correct number of spaces, bringing CommonMark 0.31 conformance to a
  clean 652/652. Carried as a local md4c patch (`vendor/VENDOR.md`),
  submitted upstream as mity/md4c#378.
- `toXml()` and `toAst()` cap nesting depth at `MDPARSER_MAX_AST_DEPTH`
  (1000), so deeply nested input cannot exhaust their structural stacks.
  The depth cap does not bound output from broad structures, and `toHtml()`
  has no renderer depth cap.
- `toXml()` and `toAst()` entity-decode attribute bytes (link/image
  URLs, titles) instead of leaking `&amp;`-encoded text, and `toXml()`
  replaces XML-1.0-illegal control characters with U+FFFD so the output
  stays well-formed.
- `headingAnchors` slugs now include entity-decoded heading text, so
  `# &copy;` and `# Caf&eacute;` produce the expected slug.

### Performance

- The HTML, XML, and AST renderers consume md4c's callbacks directly,
  with a precomputed HTML-escape map, an ASCII fast path in UTF-8
  validation, pre-sized output buffers, a scratch-free decode path for
  plain attribute URLs (HTML and XML), and a single-line fast path for
  `toInlineHtml()`.
- `toAst()` interns the recurring node keys (`type`, `children`) and the
  node-type values once at module init instead of allocating and hashing
  them per node (about 15% faster on a 200 KB document on a clean
  optimized build).

## [0.3.0] - 2026-05-06

### Added

- `MdParser\Options::headingAnchors`: when true, every rendered
  `<hN>` gets an `id` attribute holding a GitHub-style slug of the
  heading's text. Slugs lowercase ASCII, replace whitespace runs with
  a single `-`, drop other ASCII punctuation, preserve UTF-8
  multibyte bytes, and dedupe collisions with `-1`, `-2`, ...
  Headings whose text slugifies to nothing (pure punctuation) emit
  `<hN>` with no id rather than `id=""`. Coexists with `sourcepos`:
  the `id` lands before `data-sourcepos`.
- `MdParser\Options::nofollowLinks`: when true, every emitted
  `<a href="...">` gets `rel="nofollow noopener noreferrer"` injected
  for inline links, reference links, and autolinks. Applies to
  `toHtml()` and `toInlineHtml()`. Anchors inside fenced or inline
  code are left untouched because cmark escapes them before reaching
  the postprocess step. In-document fragment anchors (`href="#..."`,
  i.e. footnote references and backrefs) are skipped.
  Raw `<script>` / `<style>` regions under `unsafe: true` are emitted
  verbatim so anchor-shaped substrings inside JavaScript or CSS are
  not corrupted.
- Linux and macOS prebuilt binaries are now attached to every
  GitHub release (x86_64 + arm64 glibc Linux, x86_64 + arm64
  macOS, PHP 8.4 and 8.5, NTS). PIE picks the matching `.so` first
  and only falls back to a source build for combinations not
  covered by an asset (e.g. PHP 8.3, Alpine/musl, ZTS).
  `composer.json` declares
  `download-url-method: ["pre-packaged-binary", "composer-default"]`
  to opt into the prebuilt path.

Both new HTML-postprocess flags default to `false` and don't affect
XML or AST output. The static `Parser::html()` / `Parser::xml()`
shortcuts use the module defaults and apply neither transform.

Heading anchors are placed by rendering each AST heading standalone
and locating its exact bytes in the document HTML. Under
`unsafe: true`, raw HTML headings normally don't consume slugs meant
for Markdown headings. Known limitation: if a raw HTML heading's bytes
match a later Markdown heading (`<h1>same</h1>` then `# same`), the raw
heading takes the `id` and the Markdown heading gets none. Fixing this
needs renderer-level heading ids; until then, `unsafe: true` callers
shouldn't rely on heading-id stability when raw and Markdown headings
can collide. Pinned in `tests/030_anchor_unsafe_collision.phpt`.

### Changed

- `Parser` now caches one cmark_parser per instance and reuses it
  across `toHtml` / `toXml` / `toAst` / `toInlineHtml` calls.
  `cmark_parser_finish` resets it on every successful render, so no
  state carries over from prior input; after an unclean render the
  parser is rebuilt. Pinned in `tests/033_parser_reuse_isolation.phpt`.
- cmark allocations now route through a Zend MM-backed `cmark_mem`
  (`ecalloc` / `erealloc` / `efree`), so `memory_limit` and
  `memory_get_usage()` see them and Zend MM frees them on bailout.
  Out-of-memory now raises PHP's `Allowed memory size exhausted` fatal
  instead of cmark's `abort()`.
- AST node-type, list type / delim, and table alignment values are
  now permanent interned strings created at MINIT, saving ~1 emalloc
  + memcpy per AST node on `toAst()`.
- AST key strings (`type`, `children`, `literal`, `level`, ...) are
  now permanent interned strings created at MINIT via
  `zend_string_init_interned(..., true)` instead of persistent strings
  lazily built on the first `toAst()` call. Interned strings skip
  refcount mutation in `zend_hash_add_new`, so concurrent `toAst()`
  calls on ZTS builds no longer race a non-atomic shared refcount.
- AST node array preallocation raised from `array_init_size(out, 8)`
  to 16. A list with `sourcepos: true` carries 10 keys, so 8 forced a
  rehash on every list; 16 covers every supported node shape.
- HTML postprocess failure messages now distinguish the AST depth cap
  (heading text exceeded `MDPARSER_MAX_AST_DEPTH`) from cmark
  iterator/render allocation failure instead of reporting all three as
  "HTML postprocess allocation failure".

### Fixed

- `Parser::toInlineHtml()` no longer lets block-level markers (`#`,
  `-`, `>`, `1.`, four-space indent, fenced/HTML blocks, thematic
  breaks) fire on lines after the first. The source rewrite
  normalizes `\r\n` and lone `\r` to `\n`, collapses newline runs,
  trims leading/trailing newlines, and prefixes every line with a
  U+200B sentinel that the output stripper removes.
- PHP 8.6 compatibility: replaced `XtOffsetOf` with `offsetof`, since
  php-src master removed the macro from `zend_portability.h`.
- `config.w32` now lists `mdparser_html_postprocess.c` so Windows
  builds link successfully.

### Security

- HTML postprocess no longer splices into raw-HTML attribute values,
  comments, CDATA, or escapable-raw-text element bodies. Under
  `unsafe: true, tagfilter: false, nofollowLinks: true`, an
  `<a href="` inside `<title>`, `<textarea>`, `<iframe>`, `<noscript>`,
  `<xmp>`, `<noembed>`, `<noframes>`, `<plaintext>`, `<!-- … -->`,
  `<![CDATA[ … ]]>`, or a quoted attribute value like
  `<div title='<a href="x">…'>` was rewritten, producing malformed HTML
  that could splice attributes onto the surrounding tag. The skip-region
  scanner now covers all of these, and apply_transforms walks
  tag-by-tag with quoted-attribute awareness. The heading-anchor search
  in `resolve_heading_offsets` uses the same logic, closing the comment
  / CDATA / textarea slug-hijack vector. Pinned in
  `tests/031_postprocess_attribute_safety.phpt`.
- Heading slugs now percent-encode invalid UTF-8 byte sequences
  (lone continuation bytes, overlong leads, truncated multi-byte
  sequences) instead of letting them land verbatim in `id="…"`.
  Valid UTF-8 multi-byte sequences (e.g. `日本語`) still pass
  through. Reachable when callers turn off `validateUtf8`.
- `Parser::toInlineHtml()` no longer pre-allocates `4 * src_len + 3`
  for its scratch buffer, which made newline-heavy input fatal under a
  tight `memory_limit` (40 MB of `\n` allocated ~168 MB for an empty
  result). The buffer now grows on demand via `smart_str`. Pinned in
  `tests/037_toinlinehtml_memory_limit.phpt`.
- `Options` objects built via
  `ReflectionClass::newInstanceWithoutConstructor()` are now
  rejected at `Parser::__construct()` with
  `MdParser\Exception`. Uninitialized typed properties read as
  `IS_NULL`, so the parser cached an all-false mask (including
  `validateUtf8: false` and `tagfilter: false`). The constructor now
  bails before publishing `$options`. Regression test in
  `tests/029_regressions.phpt`.
- Linux build compiled with `-fvisibility=hidden`. Vendored cmark
  symbols (`cmark_parser_new`, `cmark_release_plugins`,
  `CMARK_DEFAULT_MEM_ALLOCATOR`, ...) and wrapper internals no
  longer appear in `mdparser.so`'s dynamic symbol table; only
  `get_module` is exported, avoiding collisions with other extensions
  that vendor or link cmark.
- Windows release workflow pins `php/php-windows-builder/*`
  references to a commit SHA instead of the mutable `@v1` tag, so a
  moved or compromised tag can't push DLLs into a release.

## [0.2.0] - 2026-04-11

### Added

- `MdParser\Parser::html(string)`, `MdParser\Parser::xml(string)`,
  and `MdParser\Parser::ast(string)`: static one-shot shortcuts that
  parse with the default Options, like michelf/php-markdown's
  `Markdown::defaultTransform()`.
- `MdParser\Parser::toInlineHtml(string)`: renders inline-only HTML
  with no `<p>` wrapper, for short strings such as chat messages, table
  cells, and display names. Block-level markers (`#`, `-`, `>`, `1.`,
  4-space indents) become literal text. Matches Parsedown's `line()`
  and cebe/markdown's `parseParagraph()`. A leading U+200B forces
  paragraph context and is stripped with the `<p>` wrapper.
- `MdParser\Options::strict()`, `MdParser\Options::github()`, and
  `MdParser\Options::permissive()`: static presets. `strict()` is the
  defaults plus `autolink: false`, so bare URLs stay plain text.
  `github()` adds `footnotes: true` to match github.com. `permissive()`
  sets `unsafe: true` and `tagfilter: false` for trusted input.
- Hard cap on input size (`MDPARSER_MAX_INPUT_SIZE`, 256 MiB). Inputs
  past the cap throw `MdParser\Exception` at the wrapper boundary
  instead of reaching cmark's `int32_t` `bufsize_t` limit.
- Hard cap on `toAst()` recursion depth (`MDPARSER_MAX_AST_DEPTH`,
  1000 levels). Deeply nested markdown like `> ` × 50000 now throws
  `MdParser\Exception` instead of overflowing the C stack.
  `toHtml()` and `toXml()` were already safe because cmark's renderers
  are iterative.

### Changed

- Per-parse extension attachment is now a bitmask loop over
  `cmark_syntax_extension*` pointers resolved once at MINIT, replacing
  five `cmark_find_syntax_extension()` lookups per call. MINIT now
  fails if a default-on extension (notably `tagfilter`) is missing from
  the cmark-gfm registry.
- `Options` default masks are cached in `mdparser_default_cmark_options`
  / `mdparser_default_extension_mask` at MINIT. `mdparser_options_default_masks`
  collapses to a two-word copy.
- `Parser` and `Options` are both marked `ZEND_ACC_NOT_SERIALIZABLE`.
  Default serialization dropped `Parser`'s cached `cmark_options` /
  `extension_mask` ints, so `unserialize($parser)` ran on defaults
  regardless of the original `Options`. `Options` is blocked for
  consistency. `MdParser\Exception` stays serializable so monolog,
  queue workers, and PHPUnit can log it. Clone was already blocked on
  `Parser`.
- AST walker: `array_init_size(out, 8)` per node, interned key strings
  inserted with precomputed hashes via `zend_hash_add_new`, and
  extension detection via `cmark_node_get_syntax_extension()` instead
  of a 6-way `strcmp` chain. The key strings are built on the first
  `toAst()` call, so `toHtml()`/`toXml()`-only users skip the setup.
- `toHtml`/`toXml`/`toAst` migrated from `Z_PARAM_STRING` to
  `Z_PARAM_STR`, matching modern `ext/standard` / `ext/dom` usage.
- Exception messages from `cmark_parser_finish` and renderer null
  returns now include the source length.

### Fixed

- `toAst()` no longer emits `'type' => '<unknown>'` for footnotes.
  cmark-gfm's `cmark_node_get_type_string()` doesn't cover
  `CMARK_NODE_FOOTNOTE_REFERENCE` or `CMARK_NODE_FOOTNOTE_DEFINITION`;
  the walker now maps them to `"footnote_reference"` /
  `"footnote_definition"`, puts the label in `literal`, and recurses
  into the definition body.

### Security

- Parser and Options serialization blocked (see above), preventing
  silent state loss across a serialize/unserialize round trip.
- `toAst()` on deeply-nested markdown now throws cleanly at
  `MDPARSER_MAX_AST_DEPTH` instead of segfaulting via C stack
  exhaustion. Regression test in `tests/022_limits.phpt`.

## [0.1.1] - 2026-04-11

Release infrastructure only; no extension behavior change from 0.1.0.
The 0.1.0 tag predates `composer.json`, so Packagist skipped it and PIE
couldn't resolve `iliaal/mdparser` without `:@dev`. 0.1.1 is the first
tag with `composer.json`.

### Added

- Root-level `composer.json` with `type: "php-ext"` and a full
  `configure-options` schema for PIE resolution. Mirrors the
  `iliaal/php_excel` conventions.
- README badges: Tests workflow, Windows Build workflow, GitHub
  release version, PHP-3.01 license, Follow @iliaa.
- `CONTRIBUTING.md` with requirements, bug-report guidance, PR
  workflow, test guidelines, code-style notes, and a vendored-cmark
  cherry-pick procedure.
- `.github/dependabot.yml` to auto-PR monthly updates for the
  `github-actions` ecosystem and the `bench/` composer dependencies.
- `scripts/pie-smoke.sh`: end-to-end build, install, and smoke test in
  a clean `php:8.4-cli` Docker container, including the `bison` and
  `libtool-bin` packages PIE needs. Verifies the install path in
  `docs/installation.md`.

### Documented

- `pie install iliaal/mdparser` verified end-to-end in a clean
  `php:8.4-cli` Docker container: PIE downloads from Packagist,
  runs phpize + configure + make + install, and auto-enables the
  extension. Transcript and working command shown in
  `docs/installation.md`.
- PIE 1.4.0 requires `bison` and `libtool-bin` beyond a minimal
  PHP install; apt-get / brew install commands added to
  `docs/installation.md`.
- Narrow window after a new release tag where Packagist hasn't
  crawled the tag yet: documented the `pie install
  iliaal/mdparser:@dev` fallback that installs the master branch,
  and the Packagist "Force Update" button for manual refresh.

### Removed

- Legacy `pie.json` manifest. PIE now resolves via the canonical
  `composer.json` at the repo root.

### Fixed

- Windows release workflow's tag trigger was `['v*']`, which did not
  match SemVer tags without a leading `v` prefix. Widened to accept
  both `[0-9]*.[0-9]*.[0-9]*` and `v[0-9]*.[0-9]*.[0-9]*` forms.
- `release` job in `windows.yml` now has an explicit
  `permissions: contents: write` block. The default `GITHUB_TOKEN` on
  new GitHub repos has read-only contents scope, which blocked
  `php-windows-builder/release@v1` from creating the GitHub release.
- Dropped PHP 8.2 from the matrix. 8.2 lacks
  `zend_class_entry.default_object_handlers`, which `mdparser_parser.c`
  uses. `php_excel` already targets 8.3+; mdparser now matches.
- Added a static-inline compat shim for
  `zend_register_internal_class_with_flags` (added in PHP 8.4) so
  gen_stub's emitted arginfo compiles cleanly on 8.3.
- `.gitattributes` forcing LF on source files and `binary` on
  `tests/fixtures/commonmark-spec.txt` and every
  `tests/parity/**/fixtures/*` file so Windows runners don't
  autocrlf-convert the exact-byte comparison corpora.
- Windows tag trigger widened from `['v*']` to
  `['[0-9]*.[0-9]*.[0-9]*', 'v[0-9]*.[0-9]*.[0-9]*']` so both bare
  SemVer and v-prefixed tags fire the release build.

[0.1.1]: https://github.com/iliaal/mdparser/releases/tag/0.1.1

## [0.1.0] - 2026-04-11

First release. Native C CommonMark + GFM parser for PHP 8.3+.

### Added

- `MdParser\Parser`: final class holding a precomputed cmark options
  bitmask and extension mask, with three entry points:
  - `toHtml(string $source): string`
  - `toXml(string $source): string`
  - `toAst(string $source): array`
- `MdParser\Options`: final readonly class, 17 bool fields:
  - Core cmark options: `sourcepos`, `hardbreaks`, `nobreaks`, `smart`,
    `unsafe`, `validateUtf8`, `githubPreLang`, `liberalHtmlTag`,
    `footnotes`, `strikethroughDoubleTilde`, `tablePreferStyleAttributes`,
    `fullInfoString`
  - GFM extension toggles: `tables`, `strikethrough`, `tasklist`,
    `autolink`, `tagfilter`
  - Safe defaults: `unsafe = false`, `validateUtf8 = true`,
    `tagfilter = true`, all GFM extensions on.
- `MdParser\Exception`: final, extends `\RuntimeException`.
- AST output: nested PHP arrays keyed by node type, with per-type fields
  (level, url, title, literal, list_type, list_start, list_tight,
  list_delim, alignments, is_header, checked) and optional sourcepos
  (start_line, start_column, end_line, end_column).
- Embedded cmark-gfm 0.29.0.gfm.13 (commit 587a12b) plus four targeted
  cherry-picks from cmark upstream for CommonMark 0.31 spec compliance
  (see `vendor/VENDOR.md` "Local modifications"). Compiled directly into
  the extension shared object. No external runtime dependency.
- 12 test suites covering smoke, options, option effects, XML, exception
  hierarchy, CommonMark 0.31 spec conformance (652/652, 100%), AST
  walker, parity against Parsedown / cebe-markdown / michelf-markdown,
  XSS/security regression, and footnotes.
- GitHub Actions CI: Linux matrix (PHP 8.3-8.5), macOS (8.3-8.4), ASAN
  job on 8.4, Windows build matrix via php/php-windows-builder.
- PECL `package.xml` manifest (PIE manifest added in 0.1.1-dev via
  the canonical `composer.json`).
- Full reference documentation under `docs/` (installation, parser,
  options, AST format, security, spec coverage).
- Runnable examples under `examples/` covering basic usage, options,
  AST walking, GFM features, footnotes, and safe-mode XSS handling.
- Benchmark harness under `bench/` comparing against Parsedown,
  cebe/markdown, and michelf/php-markdown; mdparser measures ~15-30x
  faster across 200 B / 1.8 KB / 200 KB corpora.

### Known limitations

- No `toCommonmark()` round-trip renderer yet.
- No streaming parse API. Source is parsed as a single buffer.
- No custom userland render hooks. Use `toAst()` if you need to walk
  the tree and emit custom output.

[Unreleased]: https://github.com/iliaal/mdparser/compare/0.10.0...HEAD
[0.10.0]: https://github.com/iliaal/mdparser/releases/tag/0.10.0
[0.9.1]: https://github.com/iliaal/mdparser/releases/tag/0.9.1
[0.9.0]: https://github.com/iliaal/mdparser/releases/tag/0.9.0
[0.8.2]: https://github.com/iliaal/mdparser/releases/tag/0.8.2
[0.8.1]: https://github.com/iliaal/mdparser/releases/tag/0.8.1
[0.8.0]: https://github.com/iliaal/mdparser/releases/tag/0.8.0
[0.7.0]: https://github.com/iliaal/mdparser/releases/tag/0.7.0
[0.6.2]: https://github.com/iliaal/mdparser/releases/tag/0.6.2
[0.6.1]: https://github.com/iliaal/mdparser/releases/tag/0.6.1
[0.6.0]: https://github.com/iliaal/mdparser/releases/tag/0.6.0
[0.5.0]: https://github.com/iliaal/mdparser/releases/tag/0.5.0
[0.4.3]: https://github.com/iliaal/mdparser/releases/tag/0.4.3
[0.4.2]: https://github.com/iliaal/mdparser/releases/tag/0.4.2
[0.4.1]: https://github.com/iliaal/mdparser/releases/tag/0.4.1
[0.4.0]: https://github.com/iliaal/mdparser/releases/tag/0.4.0
[0.3.0]: https://github.com/iliaal/mdparser/releases/tag/0.3.0
[0.2.0]: https://github.com/iliaal/mdparser/releases/tag/0.2.0
[0.1.0]: https://github.com/iliaal/mdparser/releases/tag/0.1.0
