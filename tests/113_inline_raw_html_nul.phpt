--TEST--
NUL inside inline raw HTML is replaced with U+FFFD in HTML and AST output
--EXTENSIONS--
mdparser
--FILE--
<?php

$r = "\u{FFFD}";
$src = "x <span title=\"a\0b\">y</span> <!-- c\0d -->\n";
$multi = "x <a title=\"a\nb\0c\">\n";

$unsafe = new MdParser\Parser(new MdParser\Options(unsafe: true));
$nofilter = new MdParser\Parser(new MdParser\Options(unsafe: true, tagfilter: false));
$safe = new MdParser\Parser();

function show(string $label, string|array $out): void {
    if (is_array($out)) {
        $out = serialize($out);
    }
    echo $label, ': ', str_contains($out, "\0") ? 'raw NUL' : 'no NUL', "\n";
}

var_dump($unsafe->toHtml($src) === "<p>x <span title=\"a{$r}b\">y</span> <!-- c{$r}d --></p>\n");
var_dump($unsafe->toInlineHtml($src) === "x <span title=\"a{$r}b\">y</span> <!-- c{$r}d -->");
var_dump($nofilter->toHtml($src) === $unsafe->toHtml($src));
var_dump($unsafe->toHtml($multi) === "<p>x <a title=\"a\nb{$r}c\"></p>\n");
// The tag filter still runs on the replaced bytes.
var_dump($unsafe->toHtml("x <textarea title=\"\0\">\n") === "<p>x &lt;textarea title=\"{$r}\"></p>\n");

$ast = $safe->toAst($src)['children'][0]['children'];
var_dump($ast[1] === ['type' => 'html_inline', 'literal' => "<span title=\"a{$r}b\">"]);
var_dump($ast[5] === ['type' => 'html_inline', 'literal' => "<!-- c{$r}d -->"]);

foreach (['unsafe' => $unsafe, 'nofilter' => $nofilter, 'safe' => $safe] as $name => $p) {
    foreach (['toHtml', 'toInlineHtml', 'toXml', 'toAst'] as $m) {
        show("$name $m", $p->$m($src . $multi));
    }
}

?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
unsafe toHtml: no NUL
unsafe toInlineHtml: no NUL
unsafe toXml: no NUL
unsafe toAst: no NUL
nofilter toHtml: no NUL
nofilter toInlineHtml: no NUL
nofilter toXml: no NUL
nofilter toAst: no NUL
safe toHtml: no NUL
safe toInlineHtml: no NUL
safe toXml: no NUL
safe toAst: no NUL
