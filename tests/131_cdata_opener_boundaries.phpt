--TEST--
Complete CDATA openers at line and document boundaries are recognized without accepting truncated ones
--EXTENSIONS--
mdparser
--FILE--
<?php
use MdParser\Options;
use MdParser\Parser;

$raw = new Parser(new Options(unsafe: true, tagfilter: false));
$safe = new Parser();
function check(string $name, mixed $actual, mixed $expected): void {
    if ($actual !== $expected) {
        throw new RuntimeException($name . ': ' . json_encode($actual) . ' != ' . json_encode($expected));
    }
}
$open = '<![CDATA[';
$close = ']]>';
$inner = '*c* & <x>';
$html = "$open\n$inner\n$close";
$escaped = '&lt;![CDATA[' . "\n*c* &amp; &lt;x&gt;\n" . ']]&gt;';
foreach (["\n", "\r\n", "\r"] as $eol) {
    foreach (['', ' ', 'x'] as $tail) {
        $source = "a $open$tail$eol$inner$eol$close *b*";
        $literal = "$open$tail\n$inner\n$close";
        $escapedLiteral = "&lt;![CDATA[$tail\n*c* &amp; &lt;x&gt;\n]]&gt;";
        check('unsafe HTML', $raw->toHtml($source), "<p>a $literal <em>b</em></p>\n");
        check('unsafe inline', $raw->toInlineHtml($source), "a $literal <em>b</em>");
        check('safe HTML', $safe->toHtml($source), "<p>a $escapedLiteral <em>b</em></p>\n");
        check('safe inline', $safe->toInlineHtml($source), "a $escapedLiteral <em>b</em>");
    }
}
/* The raw span ends at the closer; its contents are opaque in every format. */
$source = "a $html *b*";
$kids = $raw->toAst($source)['children'][0]['children'];
$parts = array_column(array_filter($kids, fn($n) => $n['type'] === 'html_inline'), 'literal');
check('AST literal', implode('', $parts), $html);
check('AST types', array_column($kids, 'type'), ['text','html_inline','html_inline','html_inline','html_inline','html_inline','text','emph']);
$xml = $raw->toXml($source);
preg_match_all('~<html_inline xml:space="preserve">(.*?)</html_inline>~s', $xml, $matches);
check('XML literal', implode('', $matches[1]), $escaped);
check('XML suffix', substr_count($xml, '<emph>'), 1);
check('nested inline', $raw->toHtml("> a $open\n> *c*\n> $close *b*"), "<blockquote>\n<p>a $open\n*c*\n$close <em>b</em></p>\n</blockquote>\n");

/* A type-5 block need not have a closing marker before EOF. */
foreach (['', "\n", "\r\n", "\r"] as $eol) {
    check('block unsafe', $raw->toHtml($open . $eol), "$open\n");
    check('block safe', $safe->toHtml($open . $eol), "&lt;![CDATA[\n");
    check('block AST', $raw->toAst($open . $eol)['children'], [['type'=>'html_block','literal'=>"$open\n"]]);
    check('block XML', str_contains($raw->toXml($open . $eol), "<html_block xml:space=\"preserve\">&lt;![CDATA[\n</html_block>"), true);
}
check('nested EOF quote', $raw->toHtml("> $open"), "<blockquote>\n$open\n</blockquote>\n");
check('nested EOF list', $raw->toHtml("- $open"), "<ul>\n<li>\n$open\n</li>\n</ul>\n");
check('block followed by Markdown', $raw->toHtml("$open\n*c*\n$close\n*b*"), "$open\n*c*\n$close\n<p><em>b</em></p>\n");
check('same-line closed inline', $raw->toHtml("a $open$inner$close b"), "<p>a $open$inner$close b</p>\n");

/* Reject incomplete/misspelled openers even when the exact closer follows. */
foreach (['<![CDATA', '<![CDAT', '<![cdata[', '<![CDATAx'] as $partial) {
    $source = "a $partial\n*c*\n$close b";
    $expected = 'a ' . htmlspecialchars($partial, ENT_QUOTES) . "\n<em>c</em>\n]]&gt; b";
    check('partial HTML', $raw->toHtml($source), "<p>$expected</p>\n");
    check('partial inline', $raw->toInlineHtml($source), $expected);
    check('partial block', $raw->toHtml($partial), '<p>' . htmlspecialchars($partial, ENT_QUOTES) . "</p>\n");
}
check('unclosed inline', $raw->toHtml("a $open\n*c*"), "<p>a &lt;![CDATA[\n<em>c</em></p>\n");
check('unclosed nested inline', $raw->toHtml("> a $open\n> *c*"), "<blockquote>\n<p>a &lt;![CDATA[\n<em>c</em></p>\n</blockquote>\n");
check('split closer inline', $raw->toInlineHtml("a $open\n*c*\n]]\n> b"), "a &lt;![CDATA[\n<em>c</em>\n]]\n&gt; b");
check('inline EOF is not block', $raw->toInlineHtml($open), '&lt;![CDATA[');

/* A stream of unmatched complete openers must keep the shared scan horizon. */
$unmatched = str_repeat("prefix $open\n", 4000) . "*tail*";
check('unmatched opener stream', $raw->toHtml($unmatched),
    "<p>" . str_repeat("prefix &lt;![CDATA[\n", 4000) . "<em>tail</em></p>\n");

echo "OK\n";
?>
--EXPECT--
OK
