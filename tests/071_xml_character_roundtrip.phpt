--TEST--
toXml emits XML 1.0-safe characters and round-tripping attribute whitespace
--EXTENSIONS--
mdparser
--FILE--
<?php

$p = new MdParser\Parser();

function ok(string $label, bool $condition): void {
    echo ($condition ? "OK" : "FAIL"), ": $label\n";
}

$xml = $p->toXml("\u{FFFE}\u{FFFF}");
ok("forbidden XML scalars become replacements",
    !str_contains($xml, "\u{FFFE}")
    && !str_contains($xml, "\u{FFFF}")
    && substr_count($xml, "\u{FFFD}") === 2);

$xml = $p->toXml('[x](target "a&#9;b&#10;c&#13;d")');
ok("attribute whitespace uses character references",
    str_contains($xml, 'title="a&#x9;b&#xA;c&#xD;d"'));

// The literal is long enough to take the buffered chunk path, with
// two adjacent escapes before and after the multi-byte replacement.
foreach ([13, 14, 15, 16] as $offset) {
    $prefix = str_repeat('x', $offset - 2);
    $tail = str_repeat('<&>"', 32);
    $xml = $p->toXml("```xml\n{$prefix}<&\u{FFFF}{$tail}\n```\n");
    $expected = $prefix . "&lt;&amp;\u{FFFD}" . str_repeat('&lt;&amp;&gt;"', 32);
    ok("literal at offset $offset", str_contains($xml, $expected . "\n</code_block>"));
}

$target = 'https://example.test/export?' . str_repeat('x=1&y=2&', 16) . 'z=3';
$xml = $p->toXml("[x]($target)");
ok("adjacent attribute chunks",
    str_contains($xml, 'destination="' . str_replace('&', '&amp;', $target) . '"'));

?>
--EXPECT--
OK: forbidden XML scalars become replacements
OK: attribute whitespace uses character references
OK: literal at offset 13
OK: literal at offset 14
OK: literal at offset 15
OK: literal at offset 16
OK: adjacent attribute chunks
