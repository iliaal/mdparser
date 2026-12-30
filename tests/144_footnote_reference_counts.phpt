--TEST--
footnotes: references in table cells and math are counted as they are reported
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$github = new Parser(Options::github());
$math = new Parser(new Options(footnotes: true, latexMath: true));

/* Reference ids in document order, then the back links of each footnote. */
function links(Parser $parser, string $markdown): string
{
    $html = $parser->toHtml($markdown);
    preg_match_all('~ id="fnref-([\d-]+)"~', $html, $refs);
    preg_match_all('~<li id="fn-(\d+)">\n(\w*).*?</li>~s', $html, $notes, PREG_SET_ORDER);
    $out = 'refs ' . (implode(' ', $refs[1]) ?: 'none');
    foreach ($notes as [$item, $id, $text]) {
        preg_match_all('~href="#fnref-([\d-]+)"~', $item, $backs);
        $out .= " | $id $text: " . implode(' ', $backs[1]);
    }
    return $out;
}

$note = "\n[^n]: note\n";
$cases = [
    'header cell' => "| a[^n] | b |\n|---|---|\n| c | d |\n$note",
    'body cell' => "| a | b |\n|---|---|\n| c[^n] | d |\n$note",
    'every row' => "| a[^n] | b |\n|---|---|\n| c | d[^n] |\n| [^n] | f |\n$note",
    'two in one cell' => "| a |\n|---|\n| c[^n][^n] |\n$note",
    'around a table' => "x[^n]\n\n| a[^n] |\n|---|\n\ny[^n]\n$note",
    'pipe right after' => "| a | b |\n|---|---|\n| [^n](u|v) |\n$note",
    'code and escape' => "| a | b |\n|---|---|\n| `[^n]` | \\[^n] |\n$note",
    'extra cell only' => "| a |\n|---|\n| c | d[^n] |\n$note",
    'extra cell first' => "| a |\n|---|\n| c | d[^x] |\n| e[^n] |\n$note\n[^x]: other\n",
    'image description, as in cmark-gfm' => "!" . "[a[^n]](u) b[^n]\n$note",
];
foreach ($cases as $name => $markdown) {
    echo "$name: ", links($github, $markdown), "\n";
}

echo 'math first: ', links($math, "\$x[^n]\$ y[^n]\n$note"), "\n";
echo 'math only: ', links($math, "\$\$x[^n]\$\$\n$note"), "\n";
echo 'math in a cell: ', links($math, "| a |\n|---|\n| \$x[^n]\$ y[^n] |\n$note"), "\n";

$extra = $cases['extra cell only'];
echo 'AST blocks: ', implode(' ', array_column($github->toAst($extra)['children'], 'type')), "\n";
echo 'XML definition: ';
var_dump(str_contains($github->toXml($extra), '<footnote_definition'));

echo $github->toHtml($cases['body cell']);
?>
--EXPECT--
header cell: refs 1-1 | 1 note: 1-1
body cell: refs 1-1 | 1 note: 1-1
every row: refs 1-1 1-2 1-3 | 1 note: 1-1 1-2 1-3
two in one cell: refs 1-1 1-2 | 1 note: 1-1 1-2
around a table: refs 1-1 1-2 1-3 | 1 note: 1-1 1-2 1-3
pipe right after: refs 1-1 | 1 note: 1-1
code and escape: refs none
extra cell only: refs none
extra cell first: refs 1-1 | 1 note: 1-1
image description, as in cmark-gfm: refs 1-2 | 1 note: 1-1 1-2
math first: refs 1-1 | 1 note: 1-1
math only: refs none
math in a cell: refs 1-1 | 1 note: 1-1
AST blocks: table
XML definition: bool(false)
<table>
<thead>
<tr>
<th>a</th>
<th>b</th>
</tr>
</thead>
<tbody>
<tr>
<td>c<sup><a href="#fn-1" id="fnref-1-1">1</a></sup></td>
<td>d</td>
</tr>
</tbody>
</table>
<section class="footnotes">
<ol>
<li id="fn-1">
note<a href="#fnref-1-1" class="footnote-backref">&#8617;</a>
</li>
</ol>
</section>
