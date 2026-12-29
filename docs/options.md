# MdParser\Options

`final readonly class MdParser\Options`

Holds 32 bool toggles that control parser and renderer behavior:
core parser options, GFM extension toggles, HTML output flags (heading
anchors, nofollow), parser-behavior toggles, and md4c dialect extensions.
All fields are readonly after construction, and the class is `final`.
Use named arguments to set only the fields you need.

## Defaults

```php
new Options(
    // Core parser options
    sourcepos: false,
    hardbreaks: false,
    nobreaks: false,
    smart: false,
    unsafe: false,
    validateUtf8: true,
    githubPreLang: true,
    liberalHtmlTag: false,
    footnotes: false,
    strikethroughDoubleTilde: false,
    tablePreferStyleAttributes: false,
    fullInfoString: false,

    // GFM extension toggles
    tables: true,
    strikethrough: true,
    tasklist: true,
    autolink: true,
    tagfilter: true,

    // HTML output flags (heading anchors, nofollow)
    headingAnchors: false,
    nofollowLinks: false,

    // Parser behavior toggles
    noIndentedCodeBlocks: false,
    permissiveAtxHeadings: false,
    collapseWhitespace: false,

    // md4c dialect extensions (non-CommonMark, non-GFM)
    underline: false,
    highlight: false,
    superscript: false,
    subscript: false,
    spoilers: false,
    latexMath: false,
    wikiLinks: false,
    admonitions: false,
    insert: false,
    preserveBlankLines: false,
);
```

The defaults suit rendering untrusted input as GitHub-style markdown: safe
URL filtering, tag filter, UTF-8 validation, GFM extensions enabled, no
heading anchors or nofollow. Fenced code with a language renders as
`<pre><code class="language-X">` whatever `githubPreLang` is set to.

## Core parser options

### `sourcepos: bool = false`

Accepted but inert. md4c exposes no source positions, so no
`data-sourcepos` attributes are emitted regardless of this value. Kept
for API compatibility; a future major version may remove it.

```php
echo (new Parser(new Options(sourcepos: true)))->toHtml("# hi\n");
// <h1>hi</h1>   (sourcepos has no effect)
```

### `hardbreaks: bool = false`

In ordinary paragraph text, `true` turns a single newline into a `<br />`.
When `false` (default, spec-compliant), single newlines are soft breaks
emitted as literal newlines in the HTML output. Set `nobreaks: true` to
render these soft breaks as spaces instead.

```php
$md = "line one\nline two";
echo (new Parser(new Options(hardbreaks: false)))->toHtml($md);
// <p>line one
// line two</p>

echo (new Parser(new Options(hardbreaks: true)))->toHtml($md);
// <p>line one<br />
// line two</p>
```

### `nobreaks: bool = false`

When `true`, soft line breaks inside paragraphs become literal spaces
instead of passing through as newlines. If both `hardbreaks` and
`nobreaks` are true, `hardbreaks` wins because md4c emits hard line
break callbacks, not soft break callbacks.

### `smart: bool = false`

Smart punctuation. Converts:

- `--` → en-dash (`–`)
- `---` → em-dash (`—`)
- `...` → ellipsis (`…`)
- `"quoted"` → curly double quotes (`“quoted”`)
- `'quoted'` → curly single quotes (`‘quoted’`)
- Apostrophes (`it's`) → curly right quote (`it’s`)

A double quote after punctuation such as a dash, `=` or `,` closes the
double quote that is still open in the same block. If none is open, it
opens before a letter or digit: `key="v"` renders as `key=“v”`. It also
opens before any other non-ASCII character that is neither a space nor
such punctuation, for example an emoji or `€`; cmark 0.31 closes it before
those two. A single quote after such punctuation renders as `’`.

A backslash-escaped quote stays straight: `5\'10\"` renders as `5'10&quot;`.

```php
echo (new Parser(new Options(smart: true)))
    ->toHtml("--dashes-- and \"quoted\"");
// <p>–dashes– and “quoted”</p>
```

### `unsafe: bool = false`

Security-relevant. When `false` (default), dangerous URL schemes in
links and images are stripped to empty, and raw HTML in markdown is
HTML-escaped (rendered as visible text). When `true`, raw HTML and all
URL schemes pass through verbatim.

Use `true` only for input you trust. See `docs/security.md` for
the threat model.

### `validateUtf8: bool = true`

When `true` (default), invalid UTF-8 byte sequences are replaced with
U+FFFD (�) before parsing. When `false`, invalid bytes are passed
through to the parser and can appear unchanged in output.

Leave on unless you know your input is pre-validated UTF-8.

### `githubPreLang: bool = true`

Accepted but inert. md4c always renders a fenced code block with a
language as `<pre><code class="language-X">` (the CommonMark spec form).
Kept for API compatibility.

```php
echo (new Parser())->toHtml("```php\necho 1;\n```");
// <pre><code class="language-php">echo 1;
// </code></pre>
```

### `liberalHtmlTag: bool = false`

Accepted but inert. md4c has no equivalent, so the value is ignored.
Kept for API compatibility.

### `footnotes: bool = false`

Enables the `[^ref]` / `[^ref]: body` footnote syntax (not part of
CommonMark core, an md4c extension via `MD_FLAG_FOOTNOTES`).

```php
$md = "A claim[^1] follows.\n\n[^1]: See source.\n";
echo (new Parser(new Options(footnotes: true)))->toHtml($md);
// <p>A claim<sup><a href="#fn-1" id="fnref-1-1">1</a></sup> follows.</p>
// <section class="footnotes">
// <ol>
// <li id="fn-1">
// See source.<a href="#fnref-1-1" class="footnote-backref">&#8617;</a>
// </li>
// </ol>
// </section>
```

Definition bodies are emitted tight, without a `<p>` wrapper, and the
backref anchor follows the body text directly.

When `false`, `[^1]` and `[^1]: ...` parse as literal text.

### `strikethroughDoubleTilde: bool = false`

Accepted but inert. md4c's strikethrough has no single-vs-double-tilde
toggle, so tildes render the same whether this is `true` or `false`.
`strikethrough` and `subscript` decide. By default `~text~` renders as
`<del>`, and with `strikethrough: false` it stays literal. With
`subscript: true`, a single tilde can only be subscript: `~text~`
renders as `<sub>`, and a run that can't open or close a subscript
stays literal even with `strikethrough` on (`~one ~` stays `~one ~`).
Kept for API compatibility.

### `tablePreferStyleAttributes: bool = false`

Accepted but inert. Table cell alignment always renders as
`align="..."`. Kept for API compatibility.

### `fullInfoString: bool = false`

Accepted but inert. The full info string is not exposed as a
`data-meta` attribute. Kept for API compatibility.

## GFM extension toggles

Each toggle enables one GFM feature. All default to `true`.

### `tables: bool = true`

GFM pipe tables (`| a | b |`...). Write a pipe inside a cell as `\|`, in
code spans too. With `latexMath`, `\|` inside math stays the TeX command.

### `strikethrough: bool = true`

`~~strike~~` → `<del>strike</del>`. A single-tilde pair, `~strike~`,
also renders as `<del>` unless `subscript` is on. Then a single tilde
never renders `<del>`: it forms `<sub>` or stays literal.

### `tasklist: bool = true`

`- [ ] todo` and `- [x] done` become `<li><input type="checkbox" .../>
todo</li>`.

### `autolink: bool = true`

Bare URLs like `https://example.com`, `www.example.com` and email addresses
become `<a>` links without requiring `<angle bracket>` wrapping. As on GitHub,
a URL with a scheme can follow punctuation or CJK text directly
(`"https://example.com"`, `见https://example.com`), and an email address can
have either on both sides. The host of a URL can have non-ASCII letters
(`https://münchen.de`), so letters right after it become part of the link:
`https://example.com见` is linked whole, as on GitHub. Unlike on GitHub, a URL
without a path, query or fragment ends before a dash, a quotation mark, an
ellipsis, or common CJK and Arabic punctuation (`https://example.com。`). An
ASCII host with a dot in it, not counting `www.`, also ends before a full stop
and non-ASCII text (`https://example.com.然后`). A URL with an emoji, a footnote
mark such as `¹` or an invisible character such as a right-to-left mark in or
right after its host stays text. Neither is linked right after a
`>` in text, and an email address is not linked right after an `@`. An email
needs a dotted host that ends in a letter; `pkg@1.2.3` stays text. Bare URLs
and emails in link text and image descriptions are not linked. With
`unsafe: true`, neither are those between a raw `<a href="...">` and its `</a>`
in the same paragraph, heading or table cell.

### `tagfilter: bool = true`

GitHub's tag filter: escapes `<title>`, `<textarea>`, `<style>`,
`<xmp>`, `<iframe>`, `<noembed>`, `<noframes>`, `<script>`, and
`<plaintext>` tags even when raw HTML is otherwise allowed, so under
`unsafe: true` these tags still don't pass through.

## HTML output flags (heading anchors, nofollow)

The HTML renderer applies these two flags in-stream as md4c emits its
events. They act only on nodes md4c parses from the Markdown source; raw
HTML in the document (under `unsafe: true`) passes through verbatim. They affect `toHtml()` (and
`toInlineHtml()` where applicable). XML and AST output are unaffected.
The static `Parser::html()` / `Parser::xml()` shortcuts use the module
defaults and do not apply either transform.

### `headingAnchors: bool = false`

When `true`, Markdown headings get an `id` attribute when their slug is
nonempty and the collision limit has not been reached. The id has a
`user-content-` prefix followed by a GitHub-style slug derived from the
heading's text. Slugs lowercase ASCII letters and keep digits and `_`. Each
run of spaces, tabs, line breaks and `-` becomes a single `-`, with leading
and trailing `-` dropped, so `a--b` and `a - b` both give `a-b`. Every other
ASCII character is dropped. UTF-8 multibyte characters are kept as is, a NUL
becomes U+FFFD, and with `validateUtf8: false` an invalid byte becomes `%xx`.
Slugs dedupe collisions with `-1`, `-2`, ... (up to 100,000 collisions for a
single base slug; beyond that the heading falls back to no id). Headings whose text
slugifies to nothing (pure punctuation), and entity-only headings that
decode to nothing, emit `<hN>` with no id rather than `id=""`. A raw
`<hN>` block written directly in the source (only possible under
`unsafe: true, tagfilter: false`) is raw HTML, not a parsed heading
node, so it is emitted untouched and gets no id.

```php
echo (new Parser(new Options(headingAnchors: true)))->toHtml("# Hello World\n");
// <h1 id="user-content-hello-world">Hello World</h1>

echo (new Parser(new Options(headingAnchors: true)))->toHtml("# Foo\n## Foo\n");
// <h1 id="user-content-foo">Foo</h1>
// <h2 id="user-content-foo-1">Foo</h2>
```

Because ids are attached as md4c emits each heading node, a raw HTML
heading and a later Markdown heading with the same text don't collide:
the raw one (`<h1>same</h1>`) stays plain and the Markdown one (`# same`)
gets `id="user-content-same"`. `tests/030_anchor_unsafe_collision.phpt`
pins this. The prefix keeps generated ids separate from footnote ids and
common DOM named properties. Links to generated headings must use the
prefixed fragment, such as `#user-content-foo`; existing `#foo` links need
updating.

`headingAnchors` is off by default. For untrusted Markdown, enable it only
when generated heading links are needed: each heading adds slug and dedupe
work, and its text determines the resulting id. Allowing raw HTML with
`unsafe: true` still lets the source supply its own ids; sanitize that HTML
separately.

### `nofollowLinks: bool = false`

When `true`, every link md4c parses from the Markdown source gets
`rel="nofollow noopener noreferrer"`. Applies to inline links, reference
links, and autolinks across `toHtml()` and `toInlineHtml()`. In-document
fragment anchors (`href="#..."`, including footnote references and
backrefs) are skipped. Anchors inside fenced or inline code never
become links. A raw `<a href="...">` in the source (under `unsafe: true`)
is emitted verbatim.

```php
echo (new Parser(new Options(nofollowLinks: true)))
    ->toHtml("[ext](https://example.com)");
// <p><a rel="nofollow noopener noreferrer" href="https://example.com">ext</a></p>
```

## Parser behavior toggles

These map directly to md4c parser flags. They change how the source is
parsed, add no new HTML tags, and default off.

### `noIndentedCodeBlocks: bool = false`

When `true`, 4-space-indented blocks are parsed as regular text instead
of code blocks. Only fenced code (```` ``` ````) produces `<pre><code>`.
Useful for content where leading indentation is common prose, not code.

### `permissiveAtxHeadings: bool = false`

When `true`, ATX headings no longer require a space after the `#`, so
`###hi` becomes `<h3>hi</h3>`. Standard CommonMark requires the space
and renders `###hi` as a paragraph.

### `collapseWhitespace: bool = false`

When `true`, runs of non-trivial whitespace inside normal text collapse
to a single space (`a      b` → `a b`). Does not affect code spans or
code blocks.

## Dialect extensions

These md4c extensions fall outside the CommonMark and GFM specs. They
default off, and spec conformance holds only with all of them off. Most
render as HTML elements. `preserveBlankLines` produces markers only in
the structural outputs. See [the AST node inventory](ast.md#dialect-extension-node-types)
for the node types emitted by `toAst()`.

### `underline: bool = false`

When `true`, `_text_` renders as `<u>text</u>`. This disables `_` as an
emphasis delimiter (md4c semantics); use `*text*` and `**text**`
for emphasis and strong when underline is on. `__text__` becomes nested
underline (`<u><u>text</u></u>`), not strong emphasis.

### `highlight: bool = false`

When `true`, `==text==` renders as `<mark>text</mark>`.

### `superscript: bool = false`

When `true`, `^text^` renders as `<sup>text</sup>`.

### `subscript: bool = false`

When `true`, `~text~` renders as `<sub>text</sub>`. This coexists with
GFM strikethrough: `~~text~~` still renders as `<del>`, while a single
`~` is only ever subscript. A run that can't close a subscript, such as
`~one ~`, stays literal rather than falling back to `<del>`.

### `spoilers: bool = false`

When `true`, `||text||` renders as `<span class="spoiler">text</span>`.
Style or script the `.spoiler` class downstream to hide/reveal the
content.

### `latexMath: bool = false`

When `true`, `$x$` renders as `<span class="math">x</span>` and `$$x$$`
as `<span class="math display">x</span>`. The TeX source is emitted
verbatim (HTML-escaped, never smart-punctuated) inside the span; wire up
KaTeX or MathJax against the `.math` class to typeset it.

### `wikiLinks: bool = false`

When `true`, `[[target]]` renders as
`<a class="wikilink" href="target">target</a>`, and `[[target|label]]`
uses `label` as the link text. The target runs through the same URL
scheme filter as a normal link (decode → check → emit), so a
`[[javascript:...]]` target is neutralized to an empty `href` in safe
mode. `nofollowLinks` applies to wiki links as it does to other links.

### `admonitions: bool = false`

When `true`, GitHub-style alert blocks are recognized:

```
> [!NOTE]
> Body text.
```

The block type is one of `note`, `tip`, `important`, `warning`, or
`caution`. It renders as
`<div class="admonition-note"><p class="admonition-title">note</p>…</div>`
(the type in the `class` and the title); style the `.admonition-*`
classes downstream. In `toXml()` it is `<admonition type="note">`; in
`toAst()` it is an `admonition` node carrying an `admonition_type`
field. With the option off, `> [!NOTE]` stays a plain blockquote.

### `insert: bool = false`

When `true`, `++inserted++` becomes `<ins>inserted</ins>`, the
counterpart to strikethrough's `<del>`. In `toXml()` it is `<insert>`;
in `toAst()` it is an `insert` node. With the option off the plus signs
stay literal text.

### `preserveBlankLines: bool = false`

When `true`, the block parser reports blank-line runs. A run can be
between blocks, at a document edge, the only content of a blank-only
document, or inside a block quote or list item. A blank line inside fenced
or indented code stays part of the code text, not a separate marker.

Raw HTML follows the block parser's termination rules. In HTML block types
1–5 (`<pre>`, `<script>`, `<style>`, and `<textarea>` blocks; comments;
processing instructions; declarations; and CDATA sections), an interior
blank line stays in the `html_block` literal. A blank line ends HTML block
types 6 and 7 (recognized block tags such as `<div>` and other complete
tags on their own line, respectively). The terminating run is a separate
`blank` marker, not part of the HTML literal.

`toHtml()` output is unchanged. `toXml()` emits `<blank />` and `toAst()`
emits a `blank` leaf at the run's position in the block tree. Each marker
records that a run occurred, not how many blank lines it held. It cannot
reconstruct exact vertical spacing.

These AST and XML distinctions do not depend on the HTML rendering options
`unsafe` and `tagfilter`.

## Patterns

### GitHub comment rendering (GFM)

```php
Options::github();
```

### Strict spec compliance

```php
new Options(
    unsafe: true,           // spec tests exercise raw HTML
    tables: false,          // strip GFM extras for pure spec
    strikethrough: false,
    tasklist: false,
    autolink: false,
    tagfilter: false,
    // githubPreLang is accepted-but-inert; omit it
);
```

### Editor with live preview

```php
new Options(
    smart: false,           // keep authored text byte-exact
    hardbreaks: false,
);
```

md4c exposes no source positions, so mdparser can't emit
`data-sourcepos` for editor click-to-jump. If you need source mapping,
use a different parser.

### Rendering trusted internal docs

```php
new Options(
    unsafe: true,           // raw HTML OK in our own content
    smart: true,
    footnotes: true,
);
```
