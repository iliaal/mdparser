--TEST--
Smart punctuation still finds markers at every offset within an eight-byte chunk
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(smart: true));
$markers = [
    ['---', "\u{2014}"],
    ['...', "\u{2026}"],
    ["'s", "\u{2019}s"],
    ['"q"', "\u{201D}q\u{201D}"],
    ['-b.c', '-b.c'],
    ['& done', '&amp; done'],
];

foreach ($markers as [$source, $rendered]) {
    for ($offset = 0; $offset < 8; $offset++) {
        $prefix = str_repeat('a', 16 + $offset);
        $input = $prefix . $source . ' ending text';
        $expected = $prefix . $rendered . ' ending text';
        if ($p->toHtml($input) !== "<p>{$expected}</p>\n"
            || $p->toInlineHtml($input) !== $expected) {
            throw new RuntimeException("Incorrect output for {$source} at offset {$offset}");
        }
    }
}
echo "OK\n";
?>
--EXPECT--
OK
