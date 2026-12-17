--TEST--
Every heading level md4c reports (ATX 1-6, setext 1-2) renders through the fixed tag tables
--EXTENSIONS--
mdparser
--FILE--
<?php

$plain   = new MdParser\Parser();
$anchors = new MdParser\Parser(new MdParser\Options(headingAnchors: true));
$loose   = new MdParser\Parser(new MdParser\Options(permissiveAtxHeadings: true));

for ($n = 1; $n <= 6; $n++) {
    $src = str_repeat('#', $n) . " L$n";
    $ok = $plain->toHtml($src) === "<h$n>L$n</h$n>\n"
        && $anchors->toHtml($src) === "<h$n id=\"user-content-l$n\">L$n</h$n>\n"
        && str_contains($plain->toXml($src), "<heading level=\"$n\">\n");
    echo ($ok ? 'OK' : 'FAIL'), ": ATX level $n\n";
}

foreach (['=' => 1, '-' => 2] as $ch => $n) {
    $src = "S$n\n" . str_repeat($ch, 3);
    $ok = $plain->toHtml($src) === "<h$n>S$n</h$n>\n"
        && $anchors->toHtml($src) === "<h$n id=\"user-content-s$n\">S$n</h$n>\n"
        && str_contains($plain->toXml($src), "<heading level=\"$n\">\n");
    echo ($ok ? 'OK' : 'FAIL'), ": setext level $n\n";
}

// Seven markers are never a heading, permissive or not.
var_dump($plain->toHtml('####### x'));
var_dump($loose->toHtml('#######x'));
var_dump(str_contains($plain->toXml('####### x'), '<heading'));
?>
--EXPECT--
OK: ATX level 1
OK: ATX level 2
OK: ATX level 3
OK: ATX level 4
OK: ATX level 5
OK: ATX level 6
OK: setext level 1
OK: setext level 2
string(17) "<p>####### x</p>
"
string(16) "<p>#######x</p>
"
bool(false)
