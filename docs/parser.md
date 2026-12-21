# MdParser\Parser

`final class MdParser\Parser`

The main entry point. It offers four rendering methods (`toHtml`,
`toXml`, `toAst`, `toInlineHtml`) and three static shortcuts that render
with the default Options. The constructor translates Options into an
md4c parser-flags bitmask and a renderer-options bitmask once, so no
parse call re-reads the options.

## Synopsis

```php
namespace MdParser;

final class Parser
{
    public readonly Options $options;

    public function __construct(?Options $options = null);

    public function toHtml(string $source): string;
    public function toXml(string $source): string;
    public function toAst(string $source): array;
    public function toInlineHtml(string $source): string;

    public static function html(string $source): string;
    public static function xml(string $source): string;
    public static function ast(string $source): array;
}
```

## Constructor

```php
public function __construct(?Options $options = null);
```

Creates a parser. If `$options` is `null`, an `Options` instance with
default values is created and attached. The options are translated to
md4c's parser-flags and renderer-options bitmasks once, then frozen.

The `options` property is readonly. Create a new `Parser` if you need
different options.

```php
$default = new Parser();
$strict  = new Parser(new Options(unsafe: false, smart: false));
$github  = new Parser(new Options(
    smart: true,
    footnotes: true,
));
```

## `toHtml(string $source): string`

Renders `$source` (CommonMark + GFM markdown) to HTML. Returns a
UTF-8 string including trailing newline.

```php
$parser = new Parser();

echo $parser->toHtml('# Hello');
// <h1>Hello</h1>

echo $parser->toHtml("a *b* c");
// <p>a <em>b</em> c</p>

echo $parser->toHtml("| a | b |\n|---|---|\n| 1 | 2 |\n");
// <table>
// <thead>
// <tr>
// <th>a</th>
// <th>b</th>
// </tr>
// </thead>
// <tbody>
// <tr>
// <td>1</td>
// <td>2</td>
// </tr>
// </tbody>
// </table>
```

In Markdown-derived HTML links and images, brackets around a valid IPv6 host
stay literal. Brackets elsewhere in the URL are percent-encoded.

### Safe mode (default)

By default, dangerous URL schemes (`javascript:`, `vbscript:`,
`data:text/html`, ...) are stripped to empty `href`/`src`, and raw HTML
is HTML-escaped so it renders as visible text rather than live markup.

```php
$parser = new Parser();
echo $parser->toHtml('[xss](javascript:alert(1))');
// <p><a href="">xss</a></p>

echo $parser->toHtml('<script>alert(1)</script>');
// &lt;script&gt;alert(1)&lt;/script&gt;
```

Safe mode uses a blocklist, not an allowlist: `javascript:`,
`vbscript:`, `file:`, and non-image `data:` URLs are stripped. Other
schemes, including custom application schemes, pass through. The only
`data:` URLs accepted are `data:image/{png,jpeg,gif,webp}` image
sources (`<img src>`), never link (`<a href>`) destinations. See
`docs/security.md` for the full policy and residual risk.

### Unsafe mode

Pass `Options(unsafe: true)` to disable the URL and raw-HTML
sanitization. Use this only for input you trust.

```php
$parser = new Parser(new Options(unsafe: true));
echo $parser->toHtml('<b>bold</b>');
// <p><b>bold</b></p>
```

The `tagfilter` option stays active in unsafe mode unless you pass
`tagfilter: false`. It escapes `<script>`, `<iframe>`, and a few other
dangerous tags.

## `toXml(string $source): string`

Renders the same parse result as CommonMark XML, for XSLT or other
external tooling, or for inspecting the document structure.

```php
$parser = new Parser();

echo $parser->toXml("# hi");
// <?xml version="1.0" encoding="UTF-8"?>
// <!DOCTYPE document SYSTEM "CommonMark.dtd">
// <document xmlns="http://commonmark.org/xml/1.0">
//   <heading level="1">
//     <text xml:space="preserve">hi</text>
//   </heading>
// </document>
```

The XML is CommonMark XML (the `commonmark.org/xml/1.0` schema shown
above), emitted by a streaming serializer in this extension. md4c
exposes no source positions, so the `<document>` tree carries no
`sourcepos` attributes.

## `toAst(string $source): array`

Parses `$source` and returns a nested PHP array representation of the
document tree. `docs/ast.md` documents the fields of every node type.

> Security note: AST and XML output are not sanitized. Raw HTML
> literals are preserved byte-for-byte. Link / image URLs and titles are
> entity-decoded but not scheme-filtered. The `unsafe`, `tagfilter`, and
> URL-scheme defenses operate only on the HTML paths (`toHtml`,
> `toInlineHtml`); `toAst` and `toXml` are structural views and apply
> none of them. A consumer that emits HTML from the AST or XML must
> apply its own URL scheme allowlist and HTML sanitization. For example,
> a `link` node's `url` (and the XML `<link destination>`) can hold
> `javascript:alert(1)`, and an `html_block` `literal` can hold a
> literal `<script>`.

```php
$parser = new Parser();
$ast = $parser->toAst("# Hi\n\n- one\n- two");

// [
//   'type' => 'document',
//   'children' => [
//     ['type' => 'heading', 'level' => 1, 'children' => [
//        ['type' => 'text', 'literal' => 'Hi'],
//     ]],
//     ['type' => 'list', 'list_type' => 'bullet', 'list_start' => 0,
//      'list_tight' => true, 'list_delim' => 'none', 'children' => [...]],
//   ],
// ]
```

Walk the tree to extract headings for a TOC, collect links, filter
nodes, or emit your own format.

## `toInlineHtml(string $source): string`

Renders `$source` as inline-only HTML: no `<p>` wrapper and no
block-level constructs. Block markers (`#`, `-`, `>`, `1.`) are emitted
as literal text rather than parsed, matching `Parsedown::line()` /
`cebe\markdown::parseParagraph()` semantics.

```php
echo $parser->toInlineHtml("a *b* `c`");
// a <em>b</em> <code>c</code>
```

`toInlineHtml` is a snippet renderer for short single-line inputs (chat
messages, table cells, display names). It runs a per-line normalization
pass that `toHtml` doesn't, so use `toHtml` for large multi-line
documents. `headingAnchors` is a no-op here (no headings are emitted);
`nofollowLinks` still applies.

## Error model

All render methods can throw `MdParser\Exception` (final, extends
`\RuntimeException`) in these cases:

- Wrapper validation guards. Inputs over `MDPARSER_MAX_INPUT_SIZE`
  (256 MiB) throw before md4c sees them. `toAst()` builds the node
  array on a fixed-depth stack and throws if nesting exceeds
  `MDPARSER_MAX_AST_DEPTH` (1000), as with `> ` × 50000. `toXml()` applies
  the same structural depth cap and limits visual
  indentation to 32 levels, preserving the complete tree without letting
  whitespace grow quadratically near the cap. Both structural renderers
  also throw after 65,536 table cells across a parse. `toHtml()` streams
  md4c's callbacks straight to output and has no renderer depth or table-cell
  cap; its output remains subject to `memory_limit`.
- md4c or renderer failure. If `md_parse()` reports failure or the
  renderer returns `NULL`, the exception names the renderer failure.
- Reflection-bypassed Options. Constructing a Parser with an
  `Options` object built via
  `ReflectionClass::newInstanceWithoutConstructor()` (uninitialized
  typed properties) throws before any parser state is cached.
- Cloning or serializing. Parser blocks both via Zend ACC flags;
  `clone $parser` and `serialize($parser)` raise the engine's standard
  Error.

md4c parses any byte sequence to something, so rendering malformed
input doesn't need a try/catch. The exception path covers hostile inputs
and resource limits.

```php
try {
    $html = $parser->toHtml($source);
} catch (\MdParser\Exception $e) {
    // input-size or parse-memory cap; md4c/render failure
    error_log("mdparser failed: " . $e->getMessage());
}
```

### Memory: two limits, one for each side of the parse

md4c allocates its own working memory with libc `malloc`/`free`, not Zend MM,
so that memory is not counted against PHP's `memory_limit` and does not show up
in `memory_get_usage()`. The wrapper's output buffers, meaning the rendered
HTML or XML string and the AST arrays, use Zend MM and are accounted normally.

Each side has its own bound:

| Side | Bound | On breach |
|---|---|---|
| md4c tracked live allocations (libc) | `mdparser.parse_memory_limit`, default `128M` | `MdParser\Exception` |
| Rendered output (Zend MM) | `memory_limit` | PHP's usual memory-limit fatal |
| Input | `MDPARSER_MAX_INPUT_SIZE`, 256 MiB, compiled in | `MdParser\Exception` |

`mdparser.parse_memory_limit` caps the tracked size of the allocations a
single parse holds live at once: the bytes md4c requests plus the registry
header each allocation carries. It is not a hard cap on the libc working set. Measured on x86-64, `[`-dense input needed 73-105 bytes of tracked
md4c state per input byte, and `>`-dense input 52-67 bytes of container
and block records, varying with input size. Without a parse budget, a 16 MiB `[`-dense input can request
more than 1 GiB of libc memory that `memory_limit` never sees. When a parse
crosses the limit, the allocation is refused, md4c unwinds, and you get
`MdParser\Exception` with the message
`mdparser: parse out of memory (allocation failed or mdparser.parse_memory_limit exceeded)`.

The budget is per parse, not per process. Concurrent parses in separate
request threads (FrankenPHP, other ZTS servers) or worker processes (PHP-FPM)
each get their own, so the tracked bytes held at once can reach the number of
concurrent parses times `mdparser.parse_memory_limit`, outside every
thread's `memory_limit`. That product bounds requested bytes, not the libc
working set: allocator overhead comes on top, and when a buffer grows, libc
may allocate the larger block and copy into it while the old one is still
live, so a parse can briefly hold more than its limit.

The setting is `PHP_INI_ALL`, accepts the usual `128M` / `1G` shorthand, and
treats an empty value as the default `128M`; explicit `0` or any negative
value is unlimited. The count includes the registry header each md4c
allocation carries, so it bounds what the parse asks libc for
rather than only the payload md4c sees. Raise it if you render very large
documents; lower it if you render untrusted markdown in long-lived workers.

`memory_limit` can still interrupt a parse when an output buffer or AST
allocation crosses it. On PHP builds that bail out of the failing allocation,
the wrapper catches that bailout at md4c's parse frame, frees md4c's libc
allocations, cleans up renderer state, then resumes the PHP bailout. On PHP
builds that queue the memory-limit error and raise it after the internal call
returns, the wrapper stops md4c at the next parser callback, and the escaping
and copy loops inside a callback stop at their next step. It then frees the
partial output and returns without throwing, so PHP reports its usual
memory-limit fatal error. The `validateUtf8` copy, which can reach three times
the input size, fails at `memory_limit` instead of crossing it. Without these
stops, the parse would keep allocating until PHP's hard limit terminated the
process. That limit is set by `memory_hard_limit_percent`; by default it is
twice `memory_limit`, or `memory_limit` plus 1 GiB when `memory_limit` exceeds
1 GiB. The stops do not bound the allocation in flight when the limit is
crossed, such as the output buffer growth for one long text run, so peak memory
can still exceed `memory_limit` by that amount.

If you accept markdown from untrusted callers, cap the input length in your
application as well. Bounding what reaches the parser is cheaper than bounding
what the parser does with it.

## Reusing parsers

Parsers are cheap to construct, but when you render many documents with
the same options, reuse one instance: the md4c flag bitmasks are computed
once at construction. Each call still runs an independent
`md_parse()` over its own input; md4c keeps no state between calls, so
reference-link definitions resolve within a single document and never
leak across separate calls.

```php
$parser = new Parser(new Options(smart: true));
foreach ($documents as $doc) {
    $out[$doc->id] = $parser->toHtml($doc->body);
}
```

Thread safety: each `Parser` instance is single-threaded, but different
instances in different threads (ZTS builds) are safe. md4c holds no
global state; every parse runs from the per-instance flag bitmasks and
the input you pass.
