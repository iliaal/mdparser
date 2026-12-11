--TEST--
toInlineHtml parses links, raw HTML and code spans that span lines like toHtml
--EXTENSIONS--
mdparser
--FILE--
<?php

$safe = new MdParser\Parser();
$unsafe = new MdParser\Parser(new MdParser\Options(unsafe: true, tagfilter: false));

$cases = [
    ['title on next line', $safe, "[t](/u\n\"ti\ntle\")", "<a href=\"/u\" title=\"ti\ntle\">t</a>"],
    ['closing paren on next line', $safe, "[t](/u \"x\"\n)", '<a href="/u" title="x">t</a>'],
    ['image title on next line', $safe, "![i](/p\n'q')", "<img src=\"/p\" alt=\"i\" title=\"q\" />"],
    ['image closing paren on next line', $safe, "![i](/p 'q'\n)", "<img src=\"/p\" alt=\"i\" title=\"q\" />"],
    ['emphasis delimiters at line starts', $safe, "x\n___&amp;\n___\$", "x\n___&amp;\n___\$"],
    ['code span edge spaces', $safe, "x ``\nnope\n``", 'x <code>nope</code>'],
    ['tag attribute on next line', $unsafe, "<a\nhref=\"x\">y</a>", "<a\nhref=\"x\">y</a>"],
    ['comment end on next line', $unsafe, "a <!-- c\n--> b", "a <!-- c\n--> b"],
    ['processing instruction', $unsafe, "a <?p\nq?> b", "a <?p\nq?> b"],
    ['safe mode escapes the tag', $safe, "<a\nhref=\"x\">", "&lt;a\nhref=&quot;x&quot;&gt;"],
];
foreach ($cases as [$label, $p, $src, $want]) {
    $got = $p->toInlineHtml($src);
    $html = $p->toHtml($src);
    $same = $html === "<p>$want</p>\n";
    echo ($got === $want && $same ? 'OK' : 'FAIL: ' . var_export($got, true)), ": $label\n";
}

// Block syntax on later lines still stays literal.
var_dump($safe->toInlineHtml("a\n# h\n- b\n> c\n[l]: /u\n[l]"));
// Literal line-leading semicolons survive in both renderers.
var_dump($safe->toInlineHtml(";a\n;b"), $safe->toHtml(";a\n;b"));

?>
--EXPECT--
OK: title on next line
OK: closing paren on next line
OK: image title on next line
OK: image closing paren on next line
OK: emphasis delimiters at line starts
OK: code span edge spaces
OK: tag attribute on next line
OK: comment end on next line
OK: processing instruction
OK: safe mode escapes the tag
string(28) "a
# h
- b
&gt; c
[l]: /u
[l]"
string(5) ";a
;b"
string(13) "<p>;a
;b</p>
"
