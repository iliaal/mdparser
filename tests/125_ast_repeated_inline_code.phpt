--TEST--
AST reuses bounded repeated inline code nodes without changing literals or independent edits
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser();
function check(string $message, bool $ok): void {
    echo $ok ? "OK: $message\n" : "FAIL: $message\n";
}
function retained(MdParser\Parser $p, int $length, bool $repeat): int {
    $md = '';
    for ($i = 0; $i < 256; $i++) {
        $code = str_pad(sprintf('field%04d', $repeat ? 0 : $i), $length, 'X');
        $md .= "`$code`\n\n";
    }
    $before = memory_get_usage();
    $ast = $p->toAst($md);
    if (count($ast['children']) !== 256) {
        throw new RuntimeException('Missing paragraphs');
    }
    return memory_get_usage() - $before;
}
foreach ([63, 64, 65] as $len) {
    $repeat = retained($p, $len, true);
    $unique = retained($p, $len, false);
    check("$len-byte boundary", $len <= 64 ? $repeat * 10 < $unique * 8 : $repeat >= $unique * 0.98);
}
// The low four hash bits collide for equal-length A/Q and for a string
// followed by 'P' (80 is a multiple of 16). Try longer before shorter.
$codes = ['field_A', 'field_Q', 'field_A', 'prefixP', 'prefix', 'prefixP', "café", "café", '&amp;', 'a b'];
$md = implode("\n\n", array_map(static fn($x) => "`$x`", $codes));
$md .= "\n\n`a\nb`\n\n`a\0b`\n\n```php\nfield_A\n```\n\n" . str_repeat("`field_A`\n\n", 140);
$ast = $p->toAst($md);
$literal = static fn($s) => ['type' => 'code', 'literal' => $s];
foreach (array_merge($codes, ['a b', "a\u{FFFD}b"]) as $i => $code) {
    if ($ast['children'][$i]['children'][0] !== $literal($code)) {
        throw new RuntimeException("Wrong code literal at $i");
    }
}
check('collisions, non-ASCII, entity and multichunk literals', true);
check('block code remains distinct', $ast['children'][12] === ['type' => 'code_block', 'info' => 'php', 'literal' => "field_A\n"]);
$ast['children'][0]['children'][0]['literal'] = 'edited';
$ast['children'][13]['children'][0]['flag'] = true;
check('copy-on-write', $ast['children'][2]['children'][0] === $literal('field_A') && $ast['children'][14]['children'][0] === $literal('field_A'));
check('parse isolation', $p->toAst('`field_A`')['children'][0]['children'][0] === $literal('field_A'));

function refs(array $n): int {
    ob_start();
    debug_zval_dump($n);
    $text = ob_get_clean();
    preg_match('/^array\(2\) refcount\((\d+)\)/', $text, $matches);
    return (int) $matches[1];
}
$tree = $p->toAst(str_repeat("`part one`\n\n`part\none`\n\npart one\n\n", 40));
$single = $tree['children'][0]['children'][0];
$multi = $tree['children'][1]['children'][0];
$plain = $tree['children'][2]['children'][0];
check('multi-chunk code falls back without sharing', $single === $multi && refs($single) > 10 && refs($multi) < 10);
check('plain text is not code', $plain === ['type' => 'text', 'literal' => 'part one']);
// 'pp' hashes into the same slot as an empty byte slice. A normalized
// multiline code span must not evict it via the empty borrowed slice.
$tree = $p->toAst(str_repeat("`pp`\n\n`part\none`\n\n", 100));
check('multi-chunk code does not displace a borrowed literal', refs($tree['children'][0]['children'][0]) > 10);
foreach ([1023, 1024, 1025] as $len) {
    $doc = str_repeat("`code123`\n\n", 30);
    $doc = str_pad($doc, $len, ' ');
    $tree = $p->toAst($doc);
    check("$len-byte document boundary", (refs($tree['children'][0]['children'][0]) > 10) === ($len >= 1024));
}
?>
--EXPECT--
OK: 63-byte boundary
OK: 64-byte boundary
OK: 65-byte boundary
OK: collisions, non-ASCII, entity and multichunk literals
OK: block code remains distinct
OK: copy-on-write
OK: parse isolation
OK: multi-chunk code falls back without sharing
OK: plain text is not code
OK: multi-chunk code does not displace a borrowed literal
OK: 1023-byte document boundary
OK: 1024-byte document boundary
OK: 1025-byte document boundary
