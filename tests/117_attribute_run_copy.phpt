--TEST--
md4c attribute builder copies byte runs around &, \ and NUL unchanged
--EXTENSIONS--
mdparser
--FILE--
<?php

function eq(string $label, string $got, string $want): void {
    echo ($got === $want ? 'OK' : 'FAIL: ' . var_export($got, true)), ": $label\n";
}

$p = new MdParser\Parser();
$w = new MdParser\Parser(new MdParser\Options(wikiLinks: true));

eq('ampersands between runs',
   $p->toInlineHtml("[a](/search?q=one&lang=en&page=2)"),
   "<a href=\"/search?q=one&amp;lang=en&amp;page=2\">a</a>");
eq('runs of 7, 8 and 9 bytes before &',
   $p->toInlineHtml("[a](/abcdef&x) [b](/abcdefg&x) [c](/abcdefgh&x)"),
   "<a href=\"/abcdef&amp;x\">a</a> <a href=\"/abcdefg&amp;x\">b</a> <a href=\"/abcdefgh&amp;x\">c</a>");
eq('run after an entity, escaped quote in title',
   $p->toInlineHtml("[a](/u?a=&amp;rest-of-the-url \"say \\\"hi\\\" now\")"),
   "<a href=\"/u?a=&amp;rest-of-the-url\" title=\"say &quot;hi&quot; now\">a</a>");
eq('escapes in a title',
   $p->toInlineHtml("[a](/u \"a\\*b\\_c\\\\d plain text\")"),
   "<a href=\"/u\" title=\"a*b_c\\d plain text\">a</a>");
eq('NUL in a title',
   $p->toInlineHtml("[a](/u \"before\0after-the-nul\")"),
   "<a href=\"/u\" title=\"before�after-the-nul\">a</a>");
eq('& as the last byte (40-byte path)',
   $p->toInlineHtml("[a](/abcdefghijklmnopqrstuvwxyz0123456789ab&)"),
   "<a href=\"/abcdefghijklmnopqrstuvwxyz0123456789ab&amp;\">a</a>");
eq('\\ as the last byte of a 16-byte title',
   $p->toInlineHtml("[a](/u \"abcdefghijklmn\\\\\")"),
   "<a href=\"/u\" title=\"abcdefghijklmn\\\">a</a>");
eq('angle autolink keeps \\',
   $p->toInlineHtml("<https://example.com/a\\b?x=1&y=2>"),
   "<a href=\"https://example.com/a%5Cb?x=1&amp;y=2\">https://example.com/a\\b?x=1&amp;y=2</a>");
eq('image title with &amp; and &',
   $p->toInlineHtml("![i](/img.png \"Tom &amp; Jerry & friends\")"),
   "<img src=\"/img.png\" alt=\"i\" title=\"Tom &amp; Jerry &amp; friends\" />");
eq('fence info in the HTML class',
   $p->toHtml("```py&amp;x\\y\nc\n```"),
   "<pre><code class=\"language-py&amp;x\\y\">c\n</code></pre>\n");
eq('XML link destination and title',
   $p->toXml("[a](/p?x=1&y=2 \"t&amp;u\\\\v\")"),
   "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE document SYSTEM \"CommonMark.dtd\">\n<document xmlns=\"http://commonmark.org/xml/1.0\">\n  <paragraph>\n    <link destination=\"/p?x=1&amp;y=2\" title=\"t&amp;u\\v\">\n      <text xml:space=\"preserve\">a</text>\n    </link>\n  </paragraph>\n</document>\n");
eq('XML fence info',
   $p->toXml("```lang&x\\y more\nc\n```"),
   "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE document SYSTEM \"CommonMark.dtd\">\n<document xmlns=\"http://commonmark.org/xml/1.0\">\n  <code_block info=\"lang&amp;x\\y more\" xml:space=\"preserve\">c\n</code_block>\n</document>\n");
eq('AST wikilink url',
   $w->toAst("[[Some Page&Title\\x]]")['children'][0]['children'][0]['url'],
   "Some Page&Title\\x");
eq('AST image title with NUL',
   $p->toAst("![i](/x \"long-title\0u&v\")")['children'][0]['children'][0]['title'],
   "long-title�u&v");
eq('AST fence info with NUL',
   $p->toAst("```python\0info&x\nc\n```")['children'][0]['info'],
   "python�info&x");

?>
--EXPECT--
OK: ampersands between runs
OK: runs of 7, 8 and 9 bytes before &
OK: run after an entity, escaped quote in title
OK: escapes in a title
OK: NUL in a title
OK: & as the last byte (40-byte path)
OK: \ as the last byte of a 16-byte title
OK: angle autolink keeps \
OK: image title with &amp; and &
OK: fence info in the HTML class
OK: XML link destination and title
OK: XML fence info
OK: AST wikilink url
OK: AST image title with NUL
OK: AST fence info with NUL
