--TEST--
HTML renders IPv6 host brackets without changing escaping in other URL components
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser();
$changed = [
    ['[docs](http://[2001:db8::1]:8080/docs?a[0]=1&b=2)', 'href="http://[2001:db8::1]:8080/docs?a%5B0%5D=1&amp;b=2"'],
    ['[docs](//[::1]/docs[0]#part[0])', 'href="//[::1]/docs%5B0%5D#part%5B0%5D"'],
    ['[docs](https://reader@[::ffff:192.0.2.1]#intro)', 'href="https://reader@[::ffff:192.0.2.1]#intro"'],
    ['[docs](https://[ffff:ffff:ffff:ffff:ffff:ffff:255.255.255.255])', 'href="https://[ffff:ffff:ffff:ffff:ffff:ffff:255.255.255.255]"'],
    ['<http://[2001:DB8::1]/docs>', 'href="http://[2001:DB8::1]/docs"'],
    ["[docs][ref]\n\n[ref]: http://[2001:db8::1]/docs", 'href="http://[2001:db8::1]/docs"'],
    ['![diagram](https://[::1]/image[0].png)', 'src="https://[::1]/image%5B0%5D.png"'],
    ['[docs](https://&#91;::1&#93;?page=1)', 'href="https://[::1]?page=1"'],
];
foreach ($changed as [$markdown, $expected]) {
    echo str_contains($p->toHtml($markdown), $expected) ? "ok " : "FAIL ";
    // A reference definition needs CommonMark block parsing.
    echo str_contains($markdown, "\n") || str_contains($p->toInlineHtml($markdown), $expected)
        ? "ok\n" : "FAIL\n";
}

$unchanged = [
    ['/docs/[::1]', '/docs/%5B::1%5D'],
    ['https://example.test/path/@[::1]', 'https://example.test/path/@%5B::1%5D'],
    ['https://example.test?mail=@[::1]', 'https://example.test?mail=@%5B::1%5D'],
    ['https://example.test#mail=@[::1]', 'https://example.test#mail=@%5B::1%5D'],
    ['https://name@@[::1]', 'https://name@@%5B::1%5D'],
    ['https://prefix[::1]', 'https://prefix%5B::1%5D'],
    ['https://[not-an-ip]', 'https://%5Bnot-an-ip%5D'],
    ['https://[12345::1]', 'https://%5B12345::1%5D'],
    ['https://[192.0.2.1]', 'https://%5B192.0.2.1%5D'],
    ['https://[::1]:http/docs', 'https://%5B::1%5D:http/docs'],
    ['https://[::1]suffix', 'https://%5B::1%5Dsuffix'],
    ['https://[::1', 'https://%5B::1'],
    ['https://%5B::1%5D/docs', 'https://%5B::1%5D/docs'],
    ['1https://[::1]', '1https://%5B::1%5D'],
    ['h_ttp://[::1]', 'h_ttp://%5B::1%5D'],
    ['http:/[::1]', 'http:/%5B::1%5D'],
    ['http:/user@[::1]', 'http:/user@%5B::1%5D'],
];
foreach ($unchanged as [$url, $expected]) {
    $markdown = "[docs]($url)";
    $html = '<a href="' . $expected . '">docs</a>';
    if ($p->toHtml($markdown) !== "<p>$html</p>\n" || $p->toInlineHtml($markdown) !== $html) {
        echo "FAIL ", $url, "\n";
    }
}
echo "other URL escaping preserved\n";
$wiki = new MdParser\Parser(new MdParser\Options(wikiLinks: true));
echo $wiki->toHtml('[[http://&#91;::1&#93;/docs|docs]]');
echo $wiki->toInlineHtml('[[http://&#91;::1&#93;/docs|docs]]'), "\n";
echo str_contains($p->toXml('[docs](http://[::1]/docs)'), 'destination="http://[::1]/docs"')
    ? "XML destination unchanged\n" : "FAIL XML destination\n";

echo $p->toAst('[docs](http://[::1]/docs)')['children'][0]['children'][0]['url'], "\n";
?>
--EXPECT--
ok ok
ok ok
ok ok
ok ok
ok ok
ok ok
ok ok
ok ok
other URL escaping preserved
<p><a class="wikilink" href="http://[::1]/docs">docs</a></p>
<a class="wikilink" href="http://[::1]/docs">docs</a>
XML destination unchanged
http://[::1]/docs
