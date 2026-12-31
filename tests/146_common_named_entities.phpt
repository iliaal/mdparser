--TEST--
Common named entity shortcuts preserve exact case-sensitive spelling and all renderer policies
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(smart: true, headingAnchors: true));
$cases = [
    '&lt;' => '<', '&gt;' => '>', '&amp;' => '&',
    '&quot;' => '"', '&apos;' => "'", '&nbsp;' => "\u{a0}",
    '&LT;' => '<', '&GT;' => '>', '&AMP;' => '&', '&QUOT;' => '"',
    '&Lt;' => "\u{226a}", '&Gt;' => "\u{226b}",
    '&pi;' => "\u{3c0}", '&Pi;' => "\u{3a0}",
    '&ast;' => '*', '&cap;' => "\u{2229}", '&cup;' => "\u{222a}",
    '&copy;' => "\u{a9}", '&nbspx;' => '&nbspx;', '&nbsq;' => '&nbsq;',
    '&quox;' => '&quox;', '&apox;' => '&apox;', '&amx;' => '&amx;',
    '&ltx;' => '&ltx;', '&gX;' => '&gX;', '&LT' => '&LT',
    '&NotEqualTilde;' => "\u{2242}\u{338}", '&#38;' => '&',
    '&#x3C;' => '<', '&#0;' => "\u{fffd}",
];
foreach ($cases as $entity => $raw) {
    $html = strtr($raw, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;']);
    $xml = strtr($raw, ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;']);
    $link = '[x](/a "' . $entity . '")';
    $ok = $p->toHtml($entity) === "<p>$html</p>\n"
        && $p->toInlineHtml($entity) === $html
        && str_contains($p->toXml($entity), '<text xml:space="preserve">' . $xml . '</text>')
        && $p->toAst($entity)['children'][0]['children'][0]['literal'] === $raw
        && str_contains($p->toHtml($link), 'title="' . $html . '"')
        && str_contains($p->toXml($link), 'title="' . $html . '"')
        && $p->toAst($link)['children'][0]['children'][0]['title'] === $raw;
    if (!$ok) echo "FAIL $entity\n";
}
echo "done\n";
?>
--EXPECT--
done
