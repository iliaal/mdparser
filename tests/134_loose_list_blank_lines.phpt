--TEST--
Blank lines before empty list items and after code or raw HTML blocks make a list loose
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser(new Options(unsafe: true));
$failed = 0;

function check(string $name, string $got, string $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

/* [source, HTML without line breaks, tight flag of each list in document order] */
$cases = [
    /* An empty item or quote after a blank line. */
    'empty last item' => ["- a\n\n-\n", '<ul><li><p>a</p></li><li></li></ul>', 'L'],
    'empty last item, no newline' => ["- a\n\n-", '<ul><li><p>a</p></li><li></li></ul>', 'L'],
    'empty last item, trailing tab' => ["- a\n\n-\t\n", '<ul><li><p>a</p></li><li></li></ul>', 'L'],
    'empty last item, CRLF' => ["- a\r\n\r\n-\r\n", '<ul><li><p>a</p></li><li></li></ul>', 'L'],
    'two blank lines' => ["- a\n\n\n-\n", '<ul><li><p>a</p></li><li></li></ul>', 'L'],
    'empty middle item' => ["1. x\n\n2.\n3. y\n", '<ol><li><p>x</p></li><li></li><li><p>y</p></li></ol>', 'L'],
    'empty items only' => ["-\n\n-\n", '<ul><li></li><li></li></ul>', 'L'],
    'in a block quote' => ["> - a\n>\n> -\n", '<blockquote><ul><li><p>a</p></li><li></li></ul></blockquote>', 'L'],
    'empty nested item' => ["- a\n\n  -\n", '<ul><li><p>a</p><ul><li></li></ul></li></ul>', 'LT'],
    'empty nested ordered item' => ["- a\n\n  1.\n", '<ul><li><p>a</p><ol><li></li></ol></li></ul>', 'LT'],
    'empty quote in the item' => ["- a\n\n  >\n", '<ul><li><p>a</p><blockquote></blockquote></li></ul>', 'L'],
    'empty quote in a new item' => ["- a\n\n- >\n", '<ul><li><p>a</p></li><li><blockquote></blockquote></li></ul>', 'L'],
    'after a nested list' => ["- a\n  - b\n\n-\n", '<ul><li><p>a</p><ul><li>b</li></ul></li><li></li></ul>', 'LT'],
    'only the list in the quote' => ["- a\n- > - c\n  >\n  > - d\n- b\n", '<ul><li>a</li><li><blockquote><ul><li><p>c</p></li><li><p>d</p></li></ul></blockquote></li><li>b</li></ul>', 'TL'],
    'outer list of the same quote' => ["> - a\n>   - c\n>\n> - b\n", '<blockquote><ul><li><p>a</p><ul><li>c</li></ul></li><li><p>b</p></li></ul></blockquote>', 'LT'],
    'blank line after the quote' => ["- a\n- > - c\n\n- b\n", '<ul><li><p>a</p></li><li><blockquote><ul><li>c</li></ul></blockquote></li><li><p>b</p></li></ul>', 'LT'],
    /* A blank line after an indented code block. */
    'item after code' => ["- a\n-     c\n\n- b\n", '<ul><li><p>a</p></li><li><pre><code>c</code></pre></li><li><p>b</p></li></ul>', 'L'],
    'text after code' => ["-     c\n\n  b\n", '<ul><li><pre><code>c</code></pre><p>b</p></li></ul>', 'L'],
    'code of the outer item' => ["1. a\n2. 10000.     c\n\n       b\n", '<ol><li><p>a</p></li><li><ol start="10000"><li><pre><code>c</code></pre></li></ol><pre><code>b</code></pre></li></ol>', 'LT'],
    'code after text' => ["- a\n\n      c\n", '<ul><li><p>a</p><pre><code>c</code></pre></li></ul>', 'L'],
    /* A blank line that ends a raw HTML block. */
    'item after HTML' => ["- a\n- <div>\n\n- b\n", '<ul><li><p>a</p></li><li><div></li><li><p>b</p></li></ul>', 'L'],
    'text after HTML' => ["- <div>\n\n  b\n", '<ul><li><div><p>b</p></li></ul>', 'L'],
    'item after a custom tag' => ["- <x-y>\n\n- b\n", '<ul><li><x-y></li><li><p>b</p></li></ul>', 'L'],
    'item after nested HTML' => ["- a\n  - <div>\n\n- b\n", '<ul><li><p>a</p><ul><li><div></li></ul></li><li><p>b</p></li></ul>', 'LT'],
    /* These lists stay tight. */
    'blank lines inside code' => ["- a\n-     c\n\n\n      d\n", '<ul><li>a</li><li><pre><code>cd</code></pre></li></ul>', 'T'],
    'code ends the list' => ["- a\n-     c\n\nb\n", '<ul><li>a</li><li><pre><code>c</code></pre></li></ul><p>b</p>', 'T'],
    'HTML ends the list' => ["- a\n- <div>\n\nb\n", '<ul><li>a</li><li><div></li></ul><p>b</p>', 'T'],
    'trailing blank lines' => ["- a\n-     c\n\n\n", '<ul><li>a</li><li><pre><code>c</code></pre></li></ul>', 'T'],
    'two blank lines end the list' => ["- a\n- b\n\n\nc\n", '<ul><li>a</li><li>b</li></ul><p>c</p>', 'T'],
    'code in a quote in the item' => ["- a\n- >     c\n  >\n  b\n", '<ul><li>a</li><li><blockquote><pre><code>c</code></pre></blockquote>b</li></ul>', 'T'],
    'HTML in a quote in the item' => ["- a\n- > <div>\n  >\n  b\n", '<ul><li>a</li><li><blockquote><div></blockquote>b</li></ul>', 'T'],
    'code in a list in a quote' => ["- a\n- > -     c\n  >\n- b\n", '<ul><li>a</li><li><blockquote><ul><li><pre><code>c</code></pre></li></ul></blockquote></li><li>b</li></ul>', 'TT'],
    'HTML in a list in a quote' => ["- a\n- > - <div>\n  >\n- b\n", '<ul><li>a</li><li><blockquote><ul><li><div></li></ul></blockquote></li><li>b</li></ul>', 'TT'],
    'text in a list in a quote' => ["- a\n- > - c\n  >\n- b\n", '<ul><li>a</li><li><blockquote><ul><li>c</li></ul></blockquote></li><li>b</li></ul>', 'TT'],
    'text after a list in a quote' => ["- a\n- > - c\n  >\n  b\n", '<ul><li>a</li><li><blockquote><ul><li>c</li></ul></blockquote>b</li></ul>', 'TT'],
    'empty item after a list in a quote' => ["- a\n- > - c\n  >\n-\n", '<ul><li>a</li><li><blockquote><ul><li>c</li></ul></blockquote></li><li></li></ul>', 'TT'],
    'list in a quote in a quote' => ["> - a\n> - > - c\n>   >\n> - b\n", '<blockquote><ul><li>a</li><li><blockquote><ul><li>c</li></ul></blockquote></li><li>b</li></ul></blockquote>', 'TT'],
    'text after an empty nested item' => ["- a\n  - x\n  -\n  b\n", '<ul><li>a<ul><li>x</li><li></li></ul>b</li></ul>', 'TT'],
    'code before the list' => ["    c\n\n- a\n", '<pre><code>c</code></pre><ul><li>a</li></ul>', 'T'],
    'HTML before the list' => ["<div>\n\n- a\n", '<div><ul><li>a</li></ul>', 'T'],
    'other list type' => ["- a\n\n1.\n", '<ul><li>a</li></ul><ol><li></li></ol>', 'TT'],
    'quote outside the list' => ["- a\n\n>\n", '<ul><li>a</li></ul><blockquote></blockquote>', 'T'],
    'empty item, no blank line' => ["- a\n-\n- b\n", '<ul><li>a</li><li></li><li>b</li></ul>', 'T'],
];

function flags(array $node): string
{
    $out = $node['type'] === 'list' ? ($node['list_tight'] ? 'T' : 'L') : '';
    foreach ($node['children'] ?? [] as $child) {
        $out .= flags($child);
    }
    return $out;
}

foreach ($cases as $name => [$source, $html, $tight]) {
    check($name, str_replace("\n", '', $parser->toHtml($source)), $html);
    check("$name AST", flags($parser->toAst($source)), $tight);
    preg_match_all('~<list [^>]*tight="(true|false)"~', $parser->toXml($source), $m);
    check("$name XML", strtr(implode('', $m[1]), ['true' => 'T', 'false' => 'L']), $tight);
}

echo $failed === 0 ? "OK\n" : "$failed failed\n";

?>
--EXPECT--
OK
