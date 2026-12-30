--TEST--
AST shares bounded identical code and HTML blocks without changing literals or independent edits
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser();
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    preg_match('/^array\(\d+\) refcount\((\d+)\)/', ob_get_clean(), $m);
    return (int)$m[1];
}
function code(string $info, string $literal): array {
    return ['type' => 'code_block', 'info' => $info, 'literal' => $literal];
}
function html(string $literal): array {
    return ['type' => 'html_block', 'literal' => $literal];
}
function fence(string $info, string $literal): string {
    return "```$info\n$literal```\n\n";
}
function verify(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
}
foreach ([127, 128, 129] as $len) {
    $code = str_repeat('x', $len - 1) . "\n";
    $html = '<!--' . str_repeat('x', $len - 8) . "-->\n";
    foreach ([[fence('sh', $code), code('sh', $code)], [$html . "\n", html($html)]] as [$src, $expected]) {
        $nodes = $p->toAst(str_repeat($src, 100))['children'];
        verify($nodes[0] === $expected && (refs($nodes[0]) > 80) === ($len <= 128), "literal $len");
    }
}
foreach ([0, 1, 31, 32, 33, 256, 257] as $len) {
    $info = str_repeat('k', $len);
    $nodes = $p->toAst(str_repeat(fence($info, "READY\n"), 100))['children'];
    verify($nodes[0] === code($info, "READY\n") && (refs($nodes[0]) > 80) === ($len < 32), "info $len");
}
foreach ([1023, 1024, 1025] as $len) {
    foreach ([[fence('sh', "x\n"), code('sh', "x\n")], ["<!--x-->\n\n", html("<!--x-->\n")]] as [$src, $expected]) {
        $nodes = $p->toAst(str_pad(str_repeat($src, 40), $len, ' '))['children'];
        verify($nodes[0] === $expected && (refs($nodes[0]) > 30) === ($len >= 1024), "document $len");
    }
}
echo "size, info and document gates OK\n";

// These strings collide in the 16-slot hash: READY/READI, sh/sX;
// empty info has hash low bits zero, so the same HTML literal also collides.
$blocks = [
    [fence('sh', "READY\n"), code('sh', "READY\n")],
    [fence('sh', "READI\n"), code('sh', "READI\n")],
    [fence('sX', "READI\n"), code('sX', "READI\n")],
    [fence('sh', "READY\nnnnnn\n"), code('sh', "READY\nnnnnn\n")],
    [fence('sh', "READY\n"), code('sh', "READY\n")],
    [fence('', "<!--x-->\n"), code('', "<!--x-->\n")],
    ["<!--x-->\n\n", html("<!--x-->\n")],
    [fence('', "<!--x-->\n"), code('', "<!--x-->\n")],
    [fence('sh', "a\nb\n"), code('sh', "a\nb\n")],
    [fence('sh', "a\0b\n"), code('sh', "a\u{FFFD}b\n")],
    [fence('sh', ""), code('sh', "")],
    [fence('a&amp;b', "x\n"), code('a&b', "x\n")],
    ["    READY\n\n", code('', "READY\n")],
    ["<!-- café\nsecond -->\n\n", html("<!-- café\nsecond -->\n")],
];
$doc = implode('', array_column($blocks, 0));
$nodes = $p->toAst(str_repeat($doc, 100))['children'];
verify(count($nodes) === 100 * count($blocks), 'block count');
foreach ($nodes as $i => $node) {
    verify($node === $blocks[$i % count($blocks)][1], "collision $i");
}
echo "literal, type, decoded info and collision parity OK\n";
$nodes = $p->toAst(str_repeat(fence('sh', "READY\n"), 100))['children'];
verify(refs($nodes[0]) > 80, 'reused code node');
$nodes[0]['info'] = 'other';
$nodes[1]['literal'][0] = 'X';
verify($nodes[2] === code('sh', "READY\n"), 'code copy-on-write');
$nodes = $p->toAst(str_repeat("<!--x-->\n\n", 200))['children'];
verify(refs($nodes[0]) > 180, 'reused HTML node');
$nodes[0]['literal'][0] = 'X';
$nodes[1]['extra'] = true;
verify($nodes[2] === html("<!--x-->\n"), 'HTML copy-on-write');
$other = $p->toAst("<!--x-->\n");
verify($other['children'][0] === html("<!--x-->\n") && refs($other['children'][0]) < 10, 'parse isolation');
echo "copy-on-write and parse isolation OK\n";
?>
--EXPECT--
size, info and document gates OK
literal, type, decoded info and collision parity OK
copy-on-write and parse isolation OK
