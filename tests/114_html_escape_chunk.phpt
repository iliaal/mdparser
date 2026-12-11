--TEST--
HTML escaping keeps bytes and order across wide escaped chunks
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser();
function escaped(string $s): string {
    return htmlspecialchars(str_replace("\0", "\u{FFFD}", $s), ENT_COMPAT, 'UTF-8');
}

$ok = true;
for ($offset = 0; $offset < 16; $offset++) {
    $text = str_repeat('a', $offset) . str_repeat('<line id="7">R&D café</line>', 41)
        . "\0" . str_repeat('<>&"', 45) . "tail\n";
    $ok = $ok && $p->toHtml("~~~\n" . $text . "~~~\n") ===
        "<pre><code>" . escaped($text) . "</code></pre>\n";
}
var_dump($ok);

$title = str_repeat('a<>& ', 40) . 'café';
var_dump($p->toInlineHtml('[link](/docs "' . $title . '")') ===
    '<a href="/docs" title="' . escaped($title) . '">link</a>');
?>
--EXPECT--
bool(true)
bool(true)
