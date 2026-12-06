--TEST--
toInlineHtml retains text and indentation with LF and mixed line endings
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser();
$expected = "<em>one</em>\n  <code>two three</code>\n;literal";
$lf = "\n \t \n*one*\n\n\t \n  `two\nthree`\n;literal\n \t\n";
$mixed = "\n*one*\r\n\t \r  `two\nthree`\r;literal\r\n \t\r\n";
var_dump($p->toInlineHtml($lf) === $expected);
var_dump($p->toInlineHtml($mixed) === $expected);
var_dump($p->toInlineHtml("\n\n \t \n") === "");
$long = str_repeat('x', 4096);
var_dump($p->toInlineHtml("\n$long\n**tail**") === "$long\n<strong>tail</strong>");
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
