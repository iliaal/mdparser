--TEST--
Shared entity scalar encoding preserves HTML, XML and AST sink policies
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(smart: true, headingAnchors: true));
$cases = [
    'ASCII' => ['&#x41;', 'A'],
    'ASCII ceiling' => ['&#x7f;', "\u{7f}"],
    'two-byte start' => ['&#x80;', "\u{80}"],
    'two-byte end' => ['&#x7ff;', "\u{7ff}"],
    'three-byte start' => ['&#x800;', "\u{800}"],
    'before surrogates' => ['&#xd7ff;', "\u{d7ff}"],
    'first surrogate' => ['&#xd800;', "\u{fffd}"],
    'last surrogate' => ['&#xdfff;', "\u{fffd}"],
    'after surrogates' => ['&#xe000;', "\u{e000}"],
    'four-byte start' => ['&#x10000;', "\u{10000}"],
    'Unicode ceiling' => ['&#x10ffff;', "\u{10ffff}"],
    'above ceiling' => ['&#x110000;', "\u{fffd}"],
    'zero' => ['&#0;', "\u{fffd}"],
    'replacement' => ['&#xfffd;', "\u{fffd}"],
    'named pair' => ['&NotEqualTilde;', "\u{2242}\u{338}"],
    'ampersand' => ['&amp;', '&'],
    'less than' => ['&lt;', '<'],
    'greater than' => ['&gt;', '>'],
    'quote' => ['&quot;', '"'],
];
foreach ($cases as $label => [$entity, $raw]) {
    $html = strtr($raw, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']);
    $xml = strtr($raw, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    $link = '[x](/a "' . $entity . '")';
    $ok = $p->toHtml($entity) === "<p>$html</p>\n"
        && str_contains($p->toXml($entity), '<text xml:space="preserve">' . $xml . '</text>')
        && $p->toAst($entity)['children'][0]['children'][0]['literal'] === $raw
        && str_contains($p->toHtml($link), 'title="' . $html . '"')
        && str_contains($p->toXml($link), 'title="' . $html . '"')
        && $p->toAst($link)['children'][0]['children'][0]['title'] === $raw;
    echo ($ok ? 'OK' : 'FAIL'), ": $label\n";
}
echo $p->toHtml("x\0y") === "<p>x\u{fffd}y</p>\n" ? "OK: raw NUL\n" : "FAIL: raw NUL\n";
echo $p->toHtml('--- -- ... "x"') === "<p>\u{2014} \u{2013} \u{2026} \u{201c}x\u{201d}</p>\n"
    ? "OK: smart punctuation\n" : "FAIL: smart punctuation\n";
echo str_contains($p->toHtml('# A&amp;B &#x43;'), 'id="user-content-ab-c"')
    ? "OK: decoded heading slug\n" : "FAIL: decoded heading slug\n";
?>
--EXPECT--
OK: ASCII
OK: ASCII ceiling
OK: two-byte start
OK: two-byte end
OK: three-byte start
OK: before surrogates
OK: first surrogate
OK: last surrogate
OK: after surrogates
OK: four-byte start
OK: Unicode ceiling
OK: above ceiling
OK: zero
OK: replacement
OK: named pair
OK: ampersand
OK: less than
OK: greater than
OK: quote
OK: raw NUL
OK: smart punctuation
OK: decoded heading slug
