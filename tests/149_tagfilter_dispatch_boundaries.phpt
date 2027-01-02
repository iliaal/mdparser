--TEST--
GFM tagfilter matches every blocked tag case-insensitively at exact name boundaries
--EXTENSIONS--
mdparser
--FILE--
<?php
$filtered = new MdParser\Parser(new MdParser\Options(unsafe: true, tagfilter: true));
$raw = new MdParser\Parser(new MdParser\Options(unsafe: true, tagfilter: false));
$blocked = ['title', 'textarea', 'style', 'xmp', 'iframe', 'noembed', 'noframes', 'script', 'plaintext'];
$allowed = ['div', 'a', 'span', 'small', 'time', 'input', 'table', 'tbody', 'tr', 'td', 'summary', 'details', 'picture', 'x'];
$ends = ['>', '/>', ' class="x">', "\t>", "\n>", "\r>", "\f>", ''];
$nonends = ['-x>', '1>', 'x>', ':x>', "_x>", "\v>", "\x01>", "\0>", "é>"];
$count = 0;
foreach (array_merge($blocked, $allowed) as $tag) {
    $mixed = '';
    for ($i = 0; $i < strlen($tag); ++$i) {
        $mixed .= $i % 2 ? strtoupper($tag[$i]) : $tag[$i];
    }
    foreach ([$tag, strtoupper($tag), ucfirst($tag), $mixed] as $name) {
        foreach (['<', '</'] as $start) {
            foreach (array_merge($ends, $nonends) as $end) {
                $source = "<div>\n" . $start . $name . $end . "\n</div>\n";
                $expected = str_replace(["\r", "\0"], ["\n", "\u{FFFD}"], $source);
                if ($raw->toHtml($source) !== $expected) {
                    echo "raw mismatch ", bin2hex($source), "\n";
                }
                $expectedFiltered = $expected;
                // Raw block NUL splits the parser callback at the tag name.
                if (in_array($tag, $blocked, true) && (in_array($end, $ends, true) || $end === "\0>")) {
                    $expectedFiltered = substr_replace($expected, '&lt;', strlen("<div>\n"), 1);
                }
                if ($filtered->toHtml($source) !== $expectedFiltered) {
                    echo "filtered mismatch ", bin2hex($source), "\n";
                }
                ++$count;
            }
        }
        $inline = "a <$name>x</$name> b";
        $expected = in_array($tag, $blocked, true)
            ? "<p>a &lt;$name>x&lt;/$name> b</p>\n"
            : "<p>a <$name>x</$name> b</p>\n";
        if ($filtered->toHtml($inline) !== $expected) {
            echo "inline mismatch ", bin2hex($inline), "\n";
        }
        if ($filtered->toInlineHtml($inline) !== substr($expected, 3, -5)) {
            echo "inline API mismatch ", bin2hex($inline), "\n";
        }
        ++$count;
    }
}
echo "$count cases\n";
?>
--EXPECT--
3220 cases
