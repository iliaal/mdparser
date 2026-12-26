--TEST--
Tables can follow paragraph text, and a heading, fence or HTML block ends them
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser(new Options(unsafe: true, tagfilter: false));
$failed = 0;

function check(string $name, string $got, string $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

/* First row is the header. */
function table(array ...$rows): string
{
    $html = "<table>\n";
    foreach ($rows as $i => $row) {
        $tag = $i === 0 ? 'th' : 'td';
        $html .= $i === 0 ? "<thead>\n" : ($i === 1 ? "<tbody>\n" : '');
        $html .= "<tr>\n";
        foreach ($row as $cell) {
            $html .= "<$tag>$cell</$tag>\n";
        }
        $html .= "</tr>\n" . ($i === 0 ? "</thead>\n" : '');
    }
    return $html . (count($rows) > 1 ? "</tbody>\n" : '') . "</table>\n";
}

$ab = table(['a', 'b'], ['1', '2']);

/* The last paragraph line is the header. */
check('one line above', $parser->toHtml("x\n| a | b |\n|---|---|\n| 1 | 2 |\n"), "<p>x</p>\n$ab");
check('two lines above', $parser->toHtml("*x*\ny  \na | b\n--|--\n1 | 2"), "<p><em>x</em>\ny</p>\n$ab");
check('CRLF', $parser->toHtml("x\r\na | b\r\n--|--\r\n1 | 2\r\n"), "<p>x</p>\n$ab");
check('nothing after', $parser->toHtml("x\na | b\n--|--"), "<p>x</p>\n" . table(['a', 'b']));
check('quote', $parser->toHtml("> x\n> a | b\n> --|--\n> 1 | 2\n"), "<blockquote>\n<p>x</p>\n$ab</blockquote>\n");
check('list', $parser->toHtml("- x\n  a | b\n  --|--\n  1 | 2\n"), "<ul>\n<li>x\n$ab</li>\n</ul>\n");
check('lazy delimiter row', $parser->toHtml("> x\na | b\n--|--\n"), "<blockquote>\n<p>x\na | b\n--|--</p>\n</blockquote>\n");
check('indented delimiter row', $parser->toHtml("x\na | b\n    --|--\n"), "<p>x\na | b\n--|--</p>\n");
check('link definition above', $parser->toHtml("[r]: /u\na | b\n--|--\n1 | 2\n\n[r]\n"), "$ab<p><a href=\"/u\">r</a></p>\n");
check('definition and text above', $parser->toHtml("[r]: /u\n[r]\na | b\n--|--\n1 | 2\n"), "<p><a href=\"/u\">r</a></p>\n$ab");

/* Cells of the header line, counted as cmark-gfm does. */
$headers = [
    'a' => 1, '| a' => 1, 'a |' => 1, '| a |' => 1, '|  a  |  ' => 1, '|| a' => 2, '| |' => 1, '|' => 0,
    '||' => 1, 'a | b' => 2, 'a | b |' => 2, 'a || b' => 3, "a |\f" => 1, 'a \| b' => 1, 'a \| b | c' => 2, 'a|b|c' => 3,
];
foreach ($headers as $header => $cells) {
    foreach ([1, 2, 3] as $columns) {
        $delimiter = '|' . str_repeat('-|', $columns);
        check("$header over $columns", (string) substr_count($parser->toHtml("x\n$header\n$delimiter\n"), '<th>'),
            (string) ($cells === $columns ? $columns : 0));
    }
}
/* As in cmark-gfm, a paragraph gets one try. */
check('second try', $parser->toHtml("x\na\n-|-\na | b\n-|-\n"), "<p>x\na\n-|-\na | b\n-|-</p>\n");
/* A header that is the whole paragraph can have fewer or more cells. */
check('short header', $parser->toHtml("a\n-|-\n"), table(['a', '']));
check('long header', $parser->toHtml("a | b | c\n-|-\n"), table(['a', 'b']));

/* Footnote definitions keep their lines. */
$notes = new Parser(new Options(footnotes: true));
foreach (["[^1]: n\na | b\n--|--", "[r]: /u\n[^1]: n\na | b\n--|--", "x\n[^1]: a | b\n--|--"] as $source) {
    check(json_encode($source), (string) substr_count($notes->toHtml("$source\n\n[^1] [r]\n"), '<table>'), '0');
}
foreach (["[^1] n\na | b\n--|--", "[^]: n\na | b\n--|--", "[1]: n o\na | b\n--|--", "[ab]: n o\na | b\n--|--", "(^1]: n\na | b\n--|--"] as $source) {
    check(json_encode($source), (string) substr_count($notes->toHtml("$source\n"), '<table>'), '1');
}
check('footnotes off', (string) substr_count($parser->toHtml("[^1]: n o\na | b\n--|--\n"), '<table>'), '1');

/* Blocks that end a table, right after the delimiter row and after a body row. */
$blocks = [
    '# h' => "<h1>h</h1>\n",
    '   ## h | i' => "<h2>h | i</h2>\n",
    "```\nc | d\n```" => "<pre><code>c | d\n</code></pre>\n",
    "~~~ x | y\nc\n~~~" => "<pre><code class=\"language-x\">c\n</code></pre>\n",
    '<!-- c | d -->' => "<!-- c | d -->\n",
    '<div>' => "<div>\n",
    '<b>' => "<b>\n",
];
foreach ($blocks as $source => $html) {
    check("$source after header", $parser->toHtml("a | b\n--|--\n$source\n"), table(['a', 'b']) . $html);
    check("$source after row", $parser->toHtml("a | b\n--|--\n1 | 2\n$source\n"), $ab . $html);
}
check('rows after a comment', $parser->toHtml("a | b\n--|--\n1 | 2\n<!-- c -->\n3 | 4\n"), "$ab<!-- c -->\n<p>3 | 4</p>\n");

/* Lines that only look like those blocks stay rows. */
foreach (['#h' => '#h', '`c`' => '<code>c</code>', '``` c ```' => '<code>c</code>', '<b>x</b>' => '<b>x</b>', '&lt;b>' => '&lt;b&gt;', 'x' => 'x'] as $cell => $html) {
    check("row $cell", $parser->toHtml("a | b\n--|--\n$cell | 2\n"), table(['a', 'b'], [$html, '2']));
}

/* The other renderers see the same blocks. */
$types = fn(string $source): string => implode(',', array_column($parser->toAst($source)['children'], 'type'));
check('AST', $types("x\na | b\n--|--\n1 | 2\n# h\n"), 'paragraph,table,heading');
preg_match_all('~^  <(\w+)~m', $parser->toXml("x\na | b\n--|--\n1 | 2\n# h\n"), $m);
check('XML', implode(',', $m[1]), 'paragraph,table,heading');
$text = "x\na | b\n--|--\n# h";
check('inline', $parser->toInlineHtml($text), $text);
check('tables off', (new Parser(new Options(tables: false)))->toHtml("x\na | b\n--|--\n"), "<p>x\na | b\n--|--</p>\n");

echo $failed === 0 ? "OK\n" : "$failed failed\n";

?>
--EXPECT--
OK
