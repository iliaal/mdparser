--TEST--
Indented HTML and table lines and blank list markers continue a paragraph, and raw HTML openers may end a line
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

/* HTML block types 1 to 6: three spaces of indentation interrupt a paragraph,
 * four or five spaces or a tab do not. */
$openers = ['<pre>', '<!-- c -->', '<?x?>', '<!X>', '<!' . '[CDATA[c]]>', '<div>'];
foreach ($openers as $html) {
    check("indent 3 $html", $parser->toHtml("a\n   $html\n"), "<p>a</p>\n   $html\n");
    foreach (['    ', '     ', "\t"] as $indent) {
        check('indent ' . json_encode($indent) . " $html",
            $parser->toHtml("a\n$indent$html\n*b*\n"), "<p>a\n$html\n<em>b</em></p>\n");
    }
    check("code $html", $parser->toHtml("a\n\n    $html\n"),
        "<p>a</p>\n<pre><code>" . htmlspecialchars($html) . "\n</code></pre>\n");
}

/* Indentation counts from the container's content. */
check('list indent 3', $parser->toHtml("- a\n     <div>\n"), "<ul>\n<li>a\n   <div>\n</li>\n</ul>\n");
check('list indent 4', $parser->toHtml("- a\n      <div>\n"), "<ul>\n<li>a\n<div></li>\n</ul>\n");
check('lazy quote', $parser->toHtml("> a\n    <div>\n"), "<blockquote>\n<p>a\n<div></p>\n</blockquote>\n");

$noCode = new Parser(new Options(unsafe: true, tagfilter: false, noIndentedCodeBlocks: true));
check('noIndentedCodeBlocks', $noCode->toHtml("a\n    <div>\n"), "<p>a</p>\n    <div>\n");
check('safe mode', (new Parser())->toHtml("a\n    <div>\n*b*\n"), "<p>a\n&lt;div&gt;\n<em>b</em></p>\n");
check('AST', implode(',', array_column($parser->toAst("a\n    <div>\n")['children'], 'type')), 'paragraph');

/* A table's delimiter row follows the same limit. */
$table = "<table>\n<thead>\n<tr>\n<th>a</th>\n<th>b</th>\n</tr>\n</thead>\n</table>\n";
check('table indent 3', $parser->toHtml("a|b\n   -|-\n"), $table);
check('table indent 4', $parser->toHtml("a|b\n    -|-\n"), "<p>a|b\n-|-</p>\n");
check('table tab', $parser->toHtml("a|b\n\t-|-\n"), "<p>a|b\n-|-</p>\n");

/* An empty item does not interrupt a paragraph, whatever blanks follow its marker.
 * A lone "-" is a setext heading underline instead. */
check('setext underline', $parser->toHtml("a\n-  \n"), "<h2>a</h2>\n");
foreach (['*', '+', '1.', '1)'] as $marker) {
    foreach (['', ' ', '  ', "\t", " \t "] as $blanks) {
        foreach (['', "\n", "\r\n"] as $eol) {
            check(json_encode("$marker$blanks$eol"), $parser->toHtml("a\n$marker$blanks$eol"), "<p>a\n$marker</p>\n");
        }
    }
    $list = strlen($marker) === 1 ? 'ul' : 'ol';
    check("$marker with text", $parser->toHtml("a\n$marker  b\n"), "<p>a</p>\n<$list>\n<li>b</li>\n</$list>\n");
    check("$marker after a blank line", $parser->toHtml("a\n\n$marker  \n"), "<p>a</p>\n<$list>\n<li></li>\n</$list>\n");
    check("$marker after a quote", $parser->toHtml("> a\n$marker  \n"),
        "<blockquote>\n<p>a</p>\n</blockquote>\n<$list>\n<li></li>\n</$list>\n");
    check("$marker second item", $parser->toHtml("$marker a\n$marker  \n"), "<$list>\n<li>a</li>\n<li></li>\n</$list>\n");
}
check('empty quote', $parser->toHtml("a\n>  \n"), "<p>a</p>\n<blockquote>\n</blockquote>\n");

/* Inline raw HTML whose opener is the last thing on its line. */
foreach (['<!--' => '-->', '<?' => '?>'] as $open => $close) {
    foreach (["\n", " \n", "x\n"] as $break) {
        $html = "$open{$break}*c*\n$close";
        check(json_encode($html), $parser->toHtml("a $html b\n"), "<p>a $html b</p>\n");
    }
    check("inline $open", $parser->toInlineHtml("a $open\nc\n$close b"), "a $open\nc\n$close b");
    $escaped = htmlspecialchars($open);
    check("unclosed $open", $parser->toHtml("a $open\n*c*\n"), "<p>a $escaped\n<em>c</em></p>\n");
    check("unclosed $open at the end", $parser->toHtml("a $open"), "<p>a $escaped</p>\n");
    check("block $open at the end", $parser->toHtml($open), "$open\n");
}
$comment = "a <!--\nc\n--> b\n";
check('inline AST', $parser->toAst($comment)['children'][0]['children'][1]['type'] ?? '', 'html_inline');
check('inline XML', str_contains($parser->toXml($comment), '<html_inline xml:space="preserve">&lt;!--</html_inline>') ? 'yes' : 'no', 'yes');
check('short comment opener', $parser->toHtml("a <!-\n-->\n"), "<p>a &lt;!-\n--&gt;</p>\n");

echo $failed === 0 ? "OK\n" : "$failed failed\n";

?>
--EXPECT--
OK
