# Vendored parser sources

mdparser compiles [md4c](https://github.com/mity/md4c) into the
extension's shared object, so everything needed to parse CommonMark +
GFM ships inside `mdparser.so` with no external runtime dependency.

md4c is a single-pass streaming parser. It does not build a document
tree; it emits block/span/text events through callbacks. mdparser's
HTML, XML, and AST output paths are stateless consumers of those events
(`mdparser_md4c_html.c`, `mdparser_md4c_xml.c`, `mdparser_md4c_ast.c`).

## Layout

```
vendor/
├── VENDOR.md      (this file)
└── md4c/          md4c source, built by config.m4
    ├── md4c.c / md4c.h          the parser
    ├── md4c-html.c / md4c-html.h  md4c's own HTML renderer (see note)
    ├── entity.c / entity.h      HTML named-entity table
    └── LICENSE.md               MIT
```

`config.m4` compiles `entity.c` directly and compiles `md4c.c` through
`mdparser_md4c_vendor.c`. The wrapper supplies a Zend-bailout guard plus an
intrusive per-parse registry for md4c's libc allocations. The guard lets md4c
run its normal cleanup; the registry catches function-local temporary buffers
that a longjmp bypasses. `md4c-html.c` is vendored for refresh parity but
not compiled; mdparser uses its own callback renderer for `toHtml()`
(safe-mode URL filtering, heading anchors, nofollow, SmartyPants).
`entity.c` provides named-entity decoding for the mdparser renderers.

## Pins

| Component | Version | Notes |
|---|---|---|
| mity/md4c | `0.6.0+gitf9e5eb23` | The C source compiled into `mdparser.so`. Tracked in `MDPARSER_MD4C_VERSION` (`php_mdparser.h`); reported by `php --ri mdparser`. |
| CommonMark spec fixture | 0.31 `spec.txt` | Shipped at `tests/fixtures/commonmark-spec.txt`; `tests/005_commonmark_spec.phpt` pins md4c's conformance against it. |

md4c targets CommonMark 0.31 natively, so the parser pin and the spec
fixture are on the same spec version.

If you refresh the fixture (drop in a newer `spec.txt`), update the row
above, the baseline in `tests/005_commonmark_spec.phpt`, and the version
statement in `docs/spec-coverage.md`.

## Local modifications

Local behavior patches, embedding hooks, and portable hot-path performance
patches are carried in `md4c/md4c.c` and `md4c/md4c.h`. Every change site is
marked with an `mdparser local patch` or `mdparser local integration hook`
comment.

The table-cell callback detail carries a local `is_empty` flag, set after
trimming header and body cells (including padded cells). The AST renderer
uses it to share the field-less node for empty cells. HTML and XML ignore
the flag; event ordering and cell limits are unchanged.

### Performance (upstreamable to `mity/md4c`)

Six portable C hot-path patches sit in `md4c/md4c.c` without changing parser
semantics or allocation lifecycles (all validated by `tests/oom/run.sh`):

- **128-bit `MD_MARK_MASK` in `md_analyze_marks()`** (mity/md4c#484): Replaces
  `strchr()` palette lookups with precomputed `{ uint64_t lo, hi; }` masks built
  once in `md_build_mark_char_map()`, and replaces small fixed-palette
  `ISANYOF()` sites (`"-_*"`, `"-+*"`, `"xX "`, `"@:."`, `"({["`, `"/?#"`,
  `"-+*.)"`) with inline `ISANYOF3`/`ISANYOF2` checks.
- **Mark-free paragraph fast exit in `md_analyze_inlines()`** (mity/md4c#485):
  Returns early when `ctx->n_marks <= 1` (only the trailing `ch == 127` dummy
  sentinel), skipping the mark passes, bracket resolver, and 20-stack reset
  loop.
- **Prose-line fast path in `md_analyze_line()`** (mity/md4c#486): Lines
  starting with an ASCII letter or non-ASCII byte (outside `MD_LINE_TABLE` and
  below `code_indent_offset`) skip all punctuation-initiated block checks
  directly to `MD_LINE_TEXT`.
- **`md_memchr()` NUL scan in `md_text_with_null_replacement()`**: Replaces the
  byte-by-byte `'\0'` loop on verbatim code/HTML lines with `md_memchr()`.
- **`md_build_attribute()` & `md_enter_leave_span_*()`** (mity/md4c#487): Adds
  a `raw_size == 0` fast path, uses an 8-byte SWAR scan for `'\\'`, `'&'`, and
  `'\0'` on 8-bit builds, and avoids redundant zero-initialization of
  `MD_ATTRIBUTE_BUILD` while preserving `md_free_attribute()` safety on abort.
  When an attribute does contain one of those bytes, a local addition (not in
  #487) copies each run of other bytes with one `memcpy()` instead of one byte
  per loop iteration; on 8-bit builds the same SWAR test finds the run's end.
- **Table-driven 4-wide skip in `md_is_link_destination_B()`** (mity/md4c#488):
  Reduces branch density across ordinary URL runs on 8-bit builds.

Drop any of these once equivalent optimizations land upstream in `mity/md4c`.

### Table column-count guard

`md_is_table_underline` counts GFM table columns before the count is copied
into `MD_BLOCK::data`, a 16-bit bit-field. The patch rejects underlines with
more than `UINT16_MAX` columns before that narrowing can wrap the count to
zero or a small value. Tables at the 16-bit boundary remain supported; wider
underlines are treated as ordinary text instead of rendering an empty or
mis-shaped table skeleton. Upstream's pipe-handling rework (mity/md4c#419)
changed how body rows split into cells but left `md_is_table_underline` and
its `unsigned` counter as they were, so the guard still applies. Re-apply it
on refresh and run `tests/085_table_column_count.phpt` at the
65,535/65,536/65,537 boundaries.

### Behavior

The new-container branch of `md_analyze_line` consumes only one optional
space after a block quote marker. Additional indentation belongs to the
content, including nested lists and opening code fences. Re-apply this
patch until a refreshed md4c passes `tests/135_quote_list_indentation.phpt`.

Before recognizing indented code, a non-1 or empty list item, or type-7 HTML,
`md_analyze_line` checks whether the current paragraph consists entirely of
complete link definitions, including multiline labels, destinations, and
titles. A syntax-only probe checks definitions without publishing them and
reports whether the last definition already has a title. It remembers the
verified prefix and scans unfinished labels and titles incrementally for their
closing delimiter; a failed probe is cached to bound repeated checks. Definitions
no longer prevent these block starts, including indented code starting with `"`,
`'`, or `(` after a titled definition and indented code or type-7 HTML exiting
a block quote or list. Potential titles on an untitled definition in the same
container, unfinished definitions, lazy text continuations, footnotes, and table
candidates retain block finalization. Re-apply this patch until a refreshed
md4c passes `tests/134_reference_definition_block_boundary.phpt` and
`tests/136_reference_definition_multiline_boundary.phpt`.

The NUL patch is in `md_text_with_null_replacement`. Stock md4c emits the
`MD_TEXT_NULLCHAR` callback but advances only the local offset, leaving the
input pointer and remaining size on the same NUL. The following callback then
receives that byte a second time. The patch consumes one character from
`str`/`size` after the replacement callback, so every embedded NUL produces
exactly one replacement event. Still unfixed upstream as of `f9e5eb23`. Drop
this patch when a refreshed md4c contains the equivalent pointer/size
advance.

The paragraph-continuation patches are in `md_analyze_line`. A raw HTML
block start and a table delimiter row need less than four columns of
indentation, like the other block starts there, so a deeper line continues the
paragraph. An empty list item is also recognized when only spaces or tabs
follow its marker (`md_is_blank_to_eol`), so it does not interrupt a paragraph.

The raw HTML opener patches relax length checks that were one byte too strict.
In `md_is_html_comment`, `md_is_html_processing_instruction` and
`md_is_html_cdata`, the complete inline `<!--`, `<?` and `<![CDATA[` openers
can be the last thing on their line. In `md_is_html_block_start_condition`,
`<!--` and `<![CDATA[` can end the document. The CDATA boundaries are
covered by `tests/131_cdata_opener_boundaries.phpt`.

Both sets are still unfixed upstream as of `f9e5eb23`. Drop each one when a
refreshed md4c contains the equivalent check;
`tests/126_paragraph_continuation_lines.phpt` covers them.

The code-fence patches cover two spots. `md_is_closing_code_fence` moves the
caller's offset only when the line closes the fence. Stock md4c also moves it
past the fence characters of a line that does not. When that line is outside the
list item or block quote that holds the code block, the block checks in
`md_analyze_line` then start after those characters. `md_setup_fenced_code_detail`
trims tabs as well as spaces from both ends of the info string. A bare closing
fence outside the container still closes the block, as in stock md4c; cmark
opens a new block there. Both spots are still unfixed upstream as of `f9e5eb23`.
Drop the patches when a refreshed md4c passes `tests/129_fence_boundaries.phpt`.

The loose-list patches cover four spots in `md_analyze_line`. A blank line
followed by an empty list item or an empty block quote in the list now makes
that list loose; stock md4c treats the empty line after the mark as one more
blank line. A blank line after an indented code block, or one that ends a raw
HTML block (types 6 and 7), now counts as a blank line for the list; stock md4c
ignores both. Blank lines between two chunks of one indented code block still
do not count. A blank line in a list inside a block quote no longer loosens a
list around that quote: `md_push_container` counts the quotes, and
`md_list_loosening_effect` passes the count to the next line. These spots are
still unfixed upstream as of `f9e5eb23`. Drop the patches when a refreshed md4c
passes `tests/134_loose_list_blank_lines.phpt`.

The table-boundary patches follow cmark-gfm. In `md_analyze_line`, the table
continuation check moved below the ATX heading, code fence and raw HTML checks,
so those blocks end a table. `md_is_last_line_table_header` lets the last line
of a longer paragraph be the header when its cell count matches the delimiter
row, and `md_process_line` then splits the paragraph. A paragraph that fails
this check once is marked `MD_BLOCK_NO_TABLE` and stays text, as in cmark-gfm,
which also bounds the work. A header that is the whole paragraph keeps md4c's
rule: its cell count can differ. Drop them when a refreshed md4c passes
`tests/128_table_block_boundaries.phpt`.

The escaped-pipe patch follows cmark-gfm, which turns `\|` into `|` in a whole
table cell before it parses the cell. Stock md4c does so only where a backslash
escape works. `md_process_table_block_contents` sets `unescape_pipes` for a
table with a backslash in it, and `md_process_inlines` then drops the backslash
of `\|` in code spans, raw HTML and autolinks. The AST renderer keeps pointers
to text, so text goes out as slices of the input; raw HTML goes through
`ctx->buffer` to stay one event. Known differences from cmark-gfm: TeX math
keeps `\|`, and a reference label or an email autolink with `\|` in a cell is
matched with its backslash. Drop the patch when a refreshed md4c passes
`tests/132_table_cell_escaped_pipes.phpt`.

The autolink-boundary patches follow cmark-gfm. In
`md_analyze_permissive_autolink`, a URL with a scheme can follow anything but an
ASCII letter or `>`, and an e-mail address anything but `>` and the characters
of a longer address (`md_is_email_autolink_start`); stock md4c wants whitespace,
an opening bracket or an opening mark. An e-mail can end before any character
but `-`, `_` and `@`, and its host must end in a letter. In
`md_analyze_permissive_autolink_segment`, a URL host can hold non-ASCII letters,
digits and marks, and a URL or e-mail host can hold `--`; stock md4c stops at
both. A URL host also ends before the punctuation in `md_is_url_end_punct`, and
an ASCII host with a dot in it (`www.` aside) before a full stop or `_` and
non-ASCII text. `md_is_never_in_host` lists the other characters that can't be
in a host, by their general category in Unicode 15.1, and `md_is_host_joiner`
allows U+200C and U+200D only between two non-ASCII host characters. ASCII letters and digits are taken first, for speed.
Where a host runs into the scheme of another URL, the first URL or e-mail stays
text.
Known differences from cmark-gfm: nothing is linked right after `>`, no e-mail
right after `@`, no e-mail with `--` in the user name, and no e-mail before the
first `@` of a URL that md4c leaves as text. cmark-gfm takes non-ASCII
punctuation, symbols and the characters in `md_is_never_in_host` after a host
into the link; here the first can end it and any other leaves the URL as text.
It also takes non-ASCII text after `https://a.io.` and `https://a.io_` into the
link.
`md_analyze_link_contents` takes `allow_autolinks`, which is false for link
text, image descriptions and wiki links; stock md4c nests a link there unless
the URL is the whole text. With `MD_FLAG_RAWANCHORS`, which the `unsafe` option
sets, `md_drop_autolinks_in_raw_anchors` drops the bare links between a raw
`<a href="...">` and the next `</a>` in the same inline content, where cmark-gfm
and stock md4c nest them; an `<a>` without `href` or without `</a>` drops none.
These spots are still unfixed upstream as of `f9e5eb23`. Drop the patches when a
refreshed md4c passes `tests/137_autolink_boundaries.phpt`,
`tests/139_raw_anchor_autolinks.phpt`,
`tests/141_autolink_international_hosts.phpt` and
`tests/145_autolink_host_neighbours.phpt`.

The footnote-count patch numbers a reference when it is reported.
`md_resolve_bracket_footnote` only stores the index of the definition, and
`md_enter_leave_span_footnote_ref` assigns the footnote's number and counts the
reference. Stock md4c does both while it resolves brackets, which happens twice
for a table row (once to split it, once per cell) and also for a reference that
ends up inside TeX math or in a cell past the last column. A reference in an
image description is still reported, so it counts, as in cmark-gfm. Still
unfixed upstream as of `f9e5eb23`. Drop the patch when a refreshed md4c passes
`tests/144_footnote_reference_counts.phpt`.

The embedding hook is in `md_parse`. When `MD_PARSER_BAILOUT_GUARD` is
defined, the call to `md_process_doc` runs inside the wrapper-provided guard.
A Zend memory-limit bailout can otherwise jump past md4c's cleanup and leak
its libc buffers. Catching at this exact frame keeps the stack-owned `MD_CTX`
valid while the unchanged cleanup frees reference definitions, footnotes,
buffers, marks, block storage, and containers. Standalone md4c builds do not
define the macro and compile the stock path.

The line-sentinel hook adds `MD_FLAG_LINESENTINEL` in `md4c.h`. Only
`toInlineHtml()` sets it, after its normalization puts one `;` at the start of
every retained line so that no line can open a block. In
`md_process_leaf_block`, after block analysis and reference-definition
consumption, the hook moves each paragraph line's `beg` past that `;`, so
inline parsing never sees it. Links, titles, raw HTML and code spans that
cross an unindented line break then parse as they do in `toHtml()`. Re-apply the hook on
refresh and run `tests/097_inline_attribute_sentinel.phpt` and
`tests/115_inline_multiline_constructs.phpt`.

### Dropped at the `f9e5eb23` refresh

Five behavior patches are gone because upstream merged them. With comments
stripped, the upstream code matches the local patch line for line:

- `e2c6766`: `md_resolve_bracket_link` disables every mark in a consumed
  full-reference label. `tests/096_reference_link_label_marks.phpt` covers it.
- `f353ad6`: `md_process_footnote_defs` emits definitions through the
  `footnote_order` pointer array, so the label hash table keeps its targets,
  and a reference first found inside a footnote body appends its definition.
  `tests/099_footnote_definition_lookup_after_ordering.phpt` covers it.
- `ae821cb`: `md_resolve_bracket_footnote` widens the opener over `^` only
  after the definition lookup succeeds. `tests/103_failed_footnote_probe.phpt`
  covers it.
- `e313f46`: `md_is_html_block_start_condition` checks the terminator after a
  type 1 name, excludes self-closing type 1 names from type 7, and keeps
  scanning type 6 names after a shorter prefix fails.
  `tests/100_html_block_tag_boundaries.phpt` covers it.
- `205b7f7`, `157e9fc`, and `60e8065`: `MD_CONTAINER` records
  `li_block_byte_end` and `li_has_content`, and closing an empty item after
  two blank lines adds the item's content indent back to the line.
  `tests/101_two_blank_line_list_item.phpt` covers it.

The linked block-quote lookup (`first_quote_container`,
`last_quote_container`, `next_quote_container`) is gone too. Upstream
`ff1cd9f` and `be8a0fe` (GHSA-582f-rcwc-x4mp) fix the same blank-line
container scan differently: `md_analyze_line` caches the range of implicit
list parents from the previous line and jumps to its end when the next blank
line starts inside that range. Both mechanisms yield the index of the next
block quote, or `n_containers`, for the same input. Only blank lines keep the
cache, and a blank line closes only containers past its own result, so the
cached range still names open list containers. A blank line that starts
outside the range pays for the scan with bytes of its own or of the previous
line, so the total stays linear. `tests/091_deep_list_blank_scaling.phpt`
passes on the upstream code.

This upstream source also reworks the permissive autolink URL tail
(`f895c2b`, `1645761`, `6240bca`, `775e87e`) and stops rescanning a failed
tail (`f9e5eb2`, mity/md4c#464).

### Dropped at the `58c55b69` refresh

Upstream `89a9bf4` restored the `||` length check in `md_analyze_marks` for
spoiler delimiters, so the local patch was removed. The single-pipe cases in
`tests/089_spoiler_wikilink_single_pipe.phpt` protect the behavior.

Upstream `45ec7ac` and `ec89a39` changed `md_is_link_destination_B` to the
same two-comparison test for whitespace and control bytes, so the local
performance patch was removed. The byte-set equivalence was checked for all
256 byte values with signed and unsigned `char` when the local patch landed.

This upstream source also changes the bracket-resolution queue (`c6008fb`),
permissive autolinks (`3da1937`), and verbatim tab indentation (`2671f25`).
`entity.c` has a trailing-whitespace-only upstream line normalized for the
repository's `git diff --check` gate.

### Dropped at the `c7ba975` refresh

The end-of-line scan patch in `md_analyze_line` (a cached `memchr` for `'\n'`
plus a bounded `'\r'` search, with `newline_cache_*` fields in `MD_CTX`) is
gone. Upstream `a25ed43` and `11e0b30` (mity/md4c#442) replace the same loop
with two `memchr` scans that keep a `cr_horizon` and an `lf_horizon` in
`MD_CTX` and look at most 2,048 bytes ahead. Each horizon only moves forward,
so CR-only input stays linear; `tests/088_cr_only_line_endings.phpt` passes
on the upstream code.

The five out-of-memory error-path patches are gone as well. Upstream merged
each one, and the merged code matches the local patch line for line apart
from comments:

- `b630227`: `md_free_attribute` keys its frees on `build->substr_types !=
  build->trivial_types` and clears all five fields afterwards, which fixes
  both the double free after a failed growth realloc and the leak when the
  first growth realloc fails.
- `fa0efb8`: the `abort` label of `md_is_link_reference_definition` no longer
  frees the label and title of a `def` that `ctx->ref_def_hashtable` already
  owns.
- `47f8f4c`: both `md_add_label_def` out-of-memory branches set `ret = -1`,
  and `md_process_doc` and `md_enter_child_containers` wrap
  `md_end_current_block()` in `MD_CHECK`.

`tests/oom/run.sh` passes on the refreshed tree over all 16 corpus documents.
`16-refdef-hr-and-pipe-runs.md` covers the failure path of the per-pipe
`cell_begs` buffer that mity/md4c#419 added to `md_process_table_row` (gcov:
3 of its 11 fault points land there). It does not reach the `return -1` after
the `MD_BLOCK_HR` push that mity/md4c#414 added to
`md_consume_link_reference_definitions`, and no document can: the push
follows the removal of at least two `MD_LINE` records (8 bytes each) and adds
one 8-byte `MD_BLOCK`, so `md_push_block_bytes` never has to grow the buffer
there.

All local parser changes are confined to `md4c.c` and `md4c.h`; md4c is
otherwise self-contained C (no CMake, no re2c, no generated headers to maintain).

## Refresh

md4c is a small, self-contained library, so a refresh is a drop-in:

1. Copy `md4c.c`, `md4c.h`, `md4c-html.c`, `md4c-html.h`, `entity.c`,
   `entity.h`, and `LICENSE.md` from the new md4c release into
   `vendor/md4c/`.
2. Update `MDPARSER_MD4C_VERSION` in `php_mdparser.h`.
3. Check the system headers `md4c.c` includes against the pre-include list
   in `mdparser_md4c_vendor.c`; its `malloc`/`realloc`/`free` macros are safe
   only while every one of them is included first.
4. Rebuild and run `make test`.
5. Re-apply or drop each behavior patch and the two embedding hooks (see
   Local modifications). If the new release already
   carries an upstream fix, the copy in step 1 removes that patch. Confirm
   005 still passes 652/652, run `tests/088_cr_only_line_endings.phpt` for
   the end-of-line scan's CR-only linearity, `tests/070_nul_replacement.phpt`
   for the NUL behavior, `tests/085_table_column_count.phpt` for the column
   guard, `tests/089_spoiler_wikilink_single_pipe.phpt` for the spoiler
   length test, `tests/091_deep_list_blank_scaling.phpt` for bounded
   blank-line container lookup, `tests/096_reference_link_label_marks.phpt`
   for consumed reference-label marks, `tests/097_inline_attribute_sentinel.phpt`
   and `tests/115_inline_multiline_constructs.phpt` for the line sentinel, `tests/100_html_block_tag_boundaries.phpt`
   for HTML block starts, `tests/101_two_blank_line_list_item.phpt`
   for list-item blank-line boundaries,
   `tests/126_paragraph_continuation_lines.phpt` for paragraph continuation and
   raw HTML openers, `tests/128_table_block_boundaries.phpt` for where tables
   start and end, and `tests/oom/run.sh` for the out-of-memory error paths. Run
   `tests/099_footnote_definition_lookup_after_ordering.phpt` for footnote
   definition lookup after first-reference ordering,
   `tests/103_failed_footnote_probe.phpt` for failed footnote probes, and
   `tests/144_footnote_reference_counts.phpt` for footnote reference counts.
   That sweep is the only gate on most of them;
   `mdparser.parse_memory_limit` reaches only the paths near its own
   boundary.
6. If `tests/005_commonmark_spec.phpt` moves, explain the delta in the
   commit message (a new md4c release may change conformance in either
   direction). Re-baseline the pinned list only after confirming the
   change is an intentional upstream behavior shift.

To surface a new md4c block or span type, add the case to all three
renderers (`mdparser_md4c_html.c`, `mdparser_md4c_xml.c`,
`mdparser_md4c_ast.c`) and a matching `Options` flag; the parser flags
live in `MD_FLAG_*` (`md4c.h`).

## History

mdparser embedded cmark-gfm before 0.4.0; a cmark-gfm rebase prompted the
switch to md4c.
