--TEST--
AST reuses bounded identical raw inline HTML nodes without changing literals or independent edits
--EXTENSIONS--
mdparser
--FILE--
<?php
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    preg_match('/^array\(2\) refcount\((\d+)\)/', ob_get_clean(), $m);
    return (int) $m[1];
}
function html(string $s): array {
    return ['type' => 'html_inline', 'literal' => $s];
}
function check(string $label, bool $ok): void {
    echo ($ok ? 'OK: ' : 'FAIL: ') . $label . "\n";
}
$p = new MdParser\Parser();
foreach ([63, 64, 65] as $len) {
    $tag = '<span title="' . str_repeat('x', $len - 15) . '">';
    check("literal bytes $len", strlen($tag) === $len);
    $doc = str_repeat("Status $tag READY</span>\n\n", 100);
    $tree = $p->toAst($doc);
    $node = $tree['children'][0]['children'][1];
    check("sharing at $len bytes", $node === html($tag) && (refs($node) > 80) === ($len <= 64));
}
foreach ([1023, 1024, 1025] as $len) {
    $doc = str_pad(str_repeat("a <br> b\n\n", 40), $len, ' ');
    $tree = $p->toAst($doc);
    $node = $tree['children'][0]['children'][1];
    check("document $len", $node === html('<br>') && (refs($node) > 30) === ($len >= 1024));
}
$tag = '<span title="café">';
$tree = $p->toAst(str_repeat("Status $tag OK</span>\n\n", 100));
$node = $tree['children'][0]['children'][1];
check('reused UTF-8 tag', $node === html($tag) && refs($node) > 80);
$tree['children'][0]['children'][1]['literal'] = 'changed';
$tree['children'][1]['children'][1]['extra'] = true;
check('copy-on-write', $tree['children'][2]['children'][1] === html($tag));
$tags = ['<span title="A">', '<span title="Q">', '<span title="A">', '<br>', '<br/>',
    '<!-- c -->', '<span title="a&b">', "<span title=\"a\0b\">"];
$doc = str_repeat(implode("\n\n", array_map(fn($tag) => "x $tag y", $tags)) . "\n\n", 80);
$tree = $p->toAst($doc);
foreach ($tree['children'] as $i => $paragraph) {
    $expected = str_replace("\0", "\u{FFFD}", $tags[$i % count($tags)]);
    if ($paragraph['children'][1] !== html($expected)) {
        throw new RuntimeException("literal $i changed");
    }
}
check('collisions and NUL normalization', refs($tree['children'][7]['children'][1]) < 10);
$tree = $p->toAst(str_repeat("x <br> y\n\n`<br>`\n\n", 100));
check('HTML and code remain distinct', $tree['children'][0]['children'][1] === html('<br>')
    && $tree['children'][1]['children'][0] === ['type' => 'code', 'literal' => '<br>']
    && refs($tree['children'][0]['children'][1]) > 80);
$nested = $p->toAst(str_repeat("x **<span title=\"a\0b\">z</span>** y\n\n", 80));
$inside = $nested['children'][0]['children'][1]['children'][0];
check('nested NUL normalization', $inside === html("<span title=\"a\u{FFFD}b\">") && refs($inside) < 10);
$other = $p->toAst('x <br> y');
check('parse isolation', $other['children'][0]['children'][1] === html('<br>')
    && refs($other['children'][0]['children'][1]) < 10);
?>
--EXPECT--
OK: literal bytes 63
OK: sharing at 63 bytes
OK: literal bytes 64
OK: sharing at 64 bytes
OK: literal bytes 65
OK: sharing at 65 bytes
OK: document 1023
OK: document 1024
OK: document 1025
OK: reused UTF-8 tag
OK: copy-on-write
OK: collisions and NUL normalization
OK: HTML and code remain distinct
OK: nested NUL normalization
OK: parse isolation
