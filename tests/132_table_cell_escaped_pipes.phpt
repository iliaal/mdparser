--TEST--
An escaped pipe in a table cell is a pipe in code spans, raw HTML and autolinks
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser(new Options(unsafe: true));
$failed = 0;

function check(string $name, mixed $got, mixed $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

function table(string $head, string $cell): string
{
    return "| $head |\n|---|\n| $cell |\n";
}

/* HTML of the only header or body cell. */
function cell(Parser $parser, string $cell, string $tag = 'td'): string
{
    $html = $parser->toHtml($tag === 'td' ? table('h', $cell) : table($cell, 'd'));
    preg_match("~<$tag>(.*)</$tag>~s", $html, $m);
    return $m[1] ?? $html;
}

/* cmark-gfm gives the same HTML for each of these. */
$cells = [
    '`x\|y`' => '<code>x|y</code>',
    '`\|`' => '<code>|</code>',
    '`\|\|`' => '<code>||</code>',
    '`` a \| ` ``' => '<code>a | `</code>',
    '`x\\\\|y`' => '<code>x\|y</code>',
    '`x\y`' => '<code>x\y</code>',
    '`x\`' => '<code>x\</code>',
    '`x\|`' => '<code>x|</code>',
    '`a\|b` c\|d `e\|f`' => '<code>a|b</code> c|d <code>e|f</code>',
    '**`a\|b`**' => '<strong><code>a|b</code></strong>',
    '[`a\|b`](/u\|v "t\|u")' => '<a href="/u%7Cv" title="t|u"><code>a|b</code></a>',
    '<b title="x\|y">z</b>' => '<b title="x|y">z</b>',
    '<b title="x\y\|">z</b>' => '<b title="x\y|">z</b>',
    '<!-- \|a\\\\|b\| -->' => '<!-- |a\|b| -->',
    '<http://e.f/x\|y>' => '<a href="http://e.f/x%7Cy">http://e.f/x|y</a>',
    '<http://e.f/x\|>' => '<a href="http://e.f/x%7C">http://e.f/x|</a>',
    'http://e.f/x\|y' => '<a href="http://e.f/x%7Cy">http://e.f/x|y</a>',
    'www.e.f/x\|y' => '<a href="http://www.e.f/x%7Cy">www.e.f/x|y</a>',
    '<u@e.f> `a\|b`' => '<a href="mailto:u@e.f">u@e.f</a> <code>a|b</code>',
    '\|' => '|',
];
foreach ($cells as $cell => $want) {
    check("body $cell", cell($parser, $cell), $want);
    check("header $cell", cell($parser, $cell, 'th'), $want);
}

/* Unlike cmark-gfm, md4c keeps a bare pipe in a code span in the cell, and ends
 * the cell at a pipe after two backslashes outside one. */
check('bare pipe in code', cell($parser, '`x|y\|z`'), '<code>x|y|z</code>');
check('two backslashes', cell($parser, 'http://e.f/x\|y\\\\|'), '<a href="http://e.f/x%7Cy%5C%5C">http://e.f/x|y\\\\</a>');

/* GFM spec, example 200. */
check('GFM example 200', $parser->toHtml("| f\\|oo  |\n| ------ |\n| b `\\|` az |\n| b **\\|** im |\n"), <<<'HTML'
<table>
<thead>
<tr>
<th>f|oo</th>
</tr>
</thead>
<tbody>
<tr>
<td>b <code>|</code> az</td>
</tr>
<tr>
<td>b <strong>|</strong> im</td>
</tr>
</tbody>
</table>

HTML);

/* Outside a table the backslash stays, also right after one. */
$outside = [
    '`x\|y`' => '<p><code>x\|y</code></p>',
    '<b title="x\|y">z</b>' => '<p><b title="x\|y">z</b></p>',
    '<http://e.f/x\|y>' => '<p><a href="http://e.f/x%5C%7Cy">http://e.f/x\|y</a></p>',
];
foreach ($outside as $text => $want) {
    check("paragraph $text", $parser->toHtml("$text\n"), "$want\n");
    $html = $parser->toHtml(table('h', '`a\|b`') . "\n$text\n");
    check("after a table $text", substr($html, -strlen($want) - 1), "$want\n");
}

/* \| is a TeX command, so math keeps it. */
$math = new Parser(new Options(latexMath: true));
check('math', cell($math, '$\|x\|$ `\|`'), '<span class="math">\|x\|</span> <code>|</code>');

/* Text that starts with a pipe right after an escaped backslash. */
$spoilers = new Parser(new Options(spoilers: true));
check('spoiler mark', cell($spoilers, 'a\\\\||b'), 'a\||b');

/* AST and XML: one code or raw HTML node with the plain pipe. The long link
 * makes the parser's own buffer grow after the earlier text was reported. */
$path = str_repeat('p', 300);
$source = table('h', '`a\|b\|c` <http://e.f/g\|h> <i title="j\|k"> <http://e.f/' . $path . '\|m>');
$cell = $parser->toAst($source)['children'][0]['children'][1]['children'][0]['children'];
$found = [];
foreach ($cell as $node) {
    $found[] = $node['type'] === 'link'
        ? [$node['url'], array_column($node['children'], 'literal')]
        : [$node['type'], $node['literal']];
}
check('ast', $found, [
    ['code', 'a|b|c'],
    ['text', ' '],
    ['http://e.f/g|h', ['http://e.f/g|h']],
    ['text', ' '],
    ['html_inline', '<i title="j|k">'],
    ['text', ' '],
    ["http://e.f/$path|m", ["http://e.f/$path|m"]],
]);

$xml = $parser->toXml($source);
check('xml code', substr_count($xml, '<code xml:space="preserve">a|b|c</code>'), 1);
check('xml html', substr_count($xml, '<html_inline xml:space="preserve">&lt;i title="j|k"&gt;</html_inline>'), 1);
check('xml link', substr_count($xml, ' destination="http://e.f/g|h" '), 1);
check('xml backslash', str_contains($xml, '\\'), false);

echo $failed === 0 ? "OK\n" : "$failed failed\n";
?>
--EXPECT--
OK
