--TEST--
XML preserves entity-decoded carriage returns in text
--EXTENSIONS--
mdparser
--FILE--
<?php

$p = new MdParser\Parser();

function checkText(MdParser\Parser $p, string $label, string $input, string $expected, int $references): void {
    $xml = $p->toXml($input);
    $ok = substr_count($xml, '&#xD;') === $references && !str_contains($xml, "\r");
    if (class_exists(DOMDocument::class)) {
        $doc = new DOMDocument();
        $ok = $doc->loadXML($xml, LIBXML_NONET) && $ok;
        $text = '';
        foreach ($doc->getElementsByTagName('text') as $node) {
            $text .= $node->textContent;
        }
        $ok = $ok && $text === $expected;
    }
    echo ($ok ? 'OK' : 'FAIL'), ": $label\n";
}

checkText($p, 'decimal', 'invoice&#13;total', "invoice\rtotal", 1);
checkText($p, 'hexadecimal', 'shipment&#x0D;date', "shipment\rdate", 1);
checkText($p, 'adjacent whitespace', 'a&#9;&#10;&#13;&#xD;b', "a\t\n\r\rb", 2);
checkText($p, 'link label and title', '[ship&#13;date](/orders "a&#13;b")', "ship\rdate", 2);
checkText($p, 'image label', '![ship&#13;date](/orders.png)', "ship\rdate", 1);
checkText($p, 'ordinary text and entities', 'a&amp;&NotEqualTilde;b', "a&\u{2242}\u{0338}b", 0);

$ast = $p->toAst('invoice&#13;total');
echo $ast['children'][0]['children'][0]['literal'] === "invoice\rtotal" ? "OK: AST retains CR\n" : "FAIL: AST retains CR\n";
$xml = $p->toXml("`a&#13;b`");
echo str_contains($xml, '<code xml:space="preserve">a&amp;#13;b</code>') ? "OK: code keeps literal reference\n" : "FAIL: code keeps literal reference\n";
$xml = $p->toXml("invoice\rtotal");
echo str_contains($xml, '<softbreak />') && !str_contains($xml, '&#xD;') ? "OK: raw CR remains a line break\n" : "FAIL: raw CR remains a line break\n";
?>
--EXPECT--
OK: decimal
OK: hexadecimal
OK: adjacent whitespace
OK: link label and title
OK: image label
OK: ordinary text and entities
OK: AST retains CR
OK: code keeps literal reference
OK: raw CR remains a line break
