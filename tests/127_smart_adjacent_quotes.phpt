--TEST--
Smart quotes next to punctuation and other quotes
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(smart: true));

foreach ([
    '"She said \'hi\'" and \'she said "hi"\'',
    '("\'a\'") and "the dogs\'"',
    '"Hi"\'s "" and ""a',
    '"6\\\'" tall',
    '\'"Hi," she said\' and \'"**Hi**"\'',
    '"\'Hi,\' she said"',
    'He said--"yes"--loudly',
    '"a","b" key="v" ("c"):"d"',
    '"a""b" "a"-"b"',
    '"Wait--" and "wait--"',
    'closes!" here',
    'closes!"',
    '"closes!"*x* *closes."*',
    '5\'10" 6"x 5\'\' wide',
    '"Yes,"he said',
    'left--\'yes\' and x=\'y\'',
    'open "one--',
    '**"two"**--"three"',
    '一："二"',
    '&#8212;"q" &euro;"q" &amp;"q"',
    "--\"\xF0\x90\x90\x80\" --\"\xF0\x9F",
    'He said--"😀 yes" and x="€5", then "hi."😀 --"、',
    "- \"open\n- --\"new item\"",
] as $source) {
    $html = $p->toHtml($source);
    echo $html;
    if ($source[0] !== '-' && $html !== '<p>' . $p->toInlineHtml($source) . "</p>\n") {
        echo "toInlineHtml() differs\n";
    }
}

/* An invalid sequence is no punctuation, and the last quote has no next byte. */
$raw = new MdParser\Parser(new MdParser\Options(smart: true, validateUtf8: false));
foreach (["\xC0\xAC\"a\"", "\xE2\x80\"a\"", ".\"\xE2\x80", '."'] as $source) {
    echo bin2hex(trim($raw->toHtml($source))), "\n";
}

/* ASCII punctuation before a quote lets it open; letters and digits don't. */
for ($cp = 0x21; $cp <= 0x7E; $cp++) {
    if (str_contains($p->toInlineHtml("x&#$cp;\"a"), "\u{201C}a") === (bool) preg_match('/[a-z0-9]/i', chr($cp))) {
        printf("wrong after %02X\n", $cp);
    }
}

/* Characters above U+007F that let a quote open: written before it as text or
 * as a reference, or after it, where they keep it closed. */
$before = $reference = $after = [];
for ($cp = 0xA0; $cp <= 0xFFFF; $cp++) {
    if ($cp >= 0xD800 && $cp <= 0xDFFF) {
        continue;
    }
    $char = mdparser_test_chr($cp);
    if (str_contains($p->toInlineHtml("x$char\"a"), "\u{201C}a")) $before[] = $cp;
    if (str_contains($p->toInlineHtml("x&#$cp;\"a"), "\u{201C}a")) $reference[] = $cp;
    if (!str_contains($p->toInlineHtml("x.\"$char"), ".\u{201C}")) $after[] = $cp;
}
function mdparser_test_chr(int $cp): string {
    return $cp < 0x800
        ? chr(0xC0 | $cp >> 6) . chr(0x80 | $cp & 63)
        : chr(0xE0 | $cp >> 12) . chr(0x80 | $cp >> 6 & 63) . chr(0x80 | $cp & 63);
}
var_dump($before === $reference, $before === $after);
$ranges = [];
foreach ($before as $cp) {
    if ($ranges && end($ranges)[1] === $cp - 1) {
        $ranges[count($ranges) - 1][1] = $cp;
    } else {
        $ranges[] = [$cp, $cp];
    }
}
foreach ($ranges as [$first, $last]) {
    echo $first === $last ? sprintf('%04X ', $first) : sprintf('%04X-%04X ', $first, $last);
}
?>
--EXPECT--
<p>“She said ‘hi’” and ‘she said “hi”’</p>
<p>(“‘a’”) and “the dogs’”</p>
<p>“Hi”’s “” and ““a</p>
<p>“6'” tall</p>
<p>‘“Hi,” she said’ and ‘“<strong>Hi</strong>”’</p>
<p>“‘Hi,’ she said”</p>
<p>He said–“yes”–loudly</p>
<p>“a”,“b” key=“v” (“c”):“d”</p>
<p>“a”“b” “a”-“b”</p>
<p>“Wait–” and “wait–”</p>
<p>closes!” here</p>
<p>closes!”</p>
<p>“closes!”<em>x</em> <em>closes.”</em></p>
<p>5’10” 6”x 5’’ wide</p>
<p>“Yes,”he said</p>
<p>left–’yes’ and x=’y’</p>
<p>open “one–</p>
<p><strong>“two”</strong>–“three”</p>
<p>一：“二”</p>
<p>—“q” €”q” &amp;“q”</p>
<p>–“𐐀” –“�</p>
<p>He said–“😀 yes” and x=“€5”, then “hi.”😀 –”、</p>
<ul>
<li>“open</li>
<li>–“new item”</li>
</ul>
3c703ec0ace2809d61e2809d3c2f703e
3c703ee280e2809d61e2809d3c2f703e
3c703e2ee2809ce2803c2f703e
3c703e2ee2809d3c2f703e
bool(true)
bool(true)
00A0-00A1 00AB 00BB 00BF 1680 2000-200B 2010-2015 2018-201F 2026 2028-2029 202F 2039-203A 205F 3000-3002 3008-3011 FF01 FF08-FF09 FF0C FF1A-FF1B FF1F
