--TEST--
AST shares repeated short plain paragraphs and ordinary list items without losing task state or children
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(tasklist: true));
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    preg_match('/^array\(\d+\) refcount\((\d+)\)/', ob_get_clean(), $m);
    return (int) $m[1];
}
function plain(string $type, string $literal): array {
    return ['type' => $type, 'children' => [['type' => 'text', 'literal' => $literal]]];
}
foreach (['paragraph' => ["READY\n\n", false], 'item' => ["- READY\n", true]] as $type => [$source, $list]) {
    $tree = $p->toAst(str_repeat($source, 200));
    $nodes = $list ? $tree['children'][0]['children'] : $tree['children'];
    $expected = plain($type, 'READY');
    if ($nodes[0] !== $expected || $nodes[199] !== $expected || refs($nodes[0]) < 150) {
        throw new RuntimeException("$type did not share");
    }
    $nodes[0]['children'][0]['literal'] = 'changed';
    $nodes[1]['extra'] = true;
    if ($nodes[2] !== $expected || $nodes[199] !== $expected) {
        throw new RuntimeException("$type copy-on-write failed");
    }
}
echo "plain blocks shared\n";

$doc = str_repeat("- READY\n- [x] READY\n- [ ] READY\n- ROADY\n- READYU\n- RE&#65;DY\n- **READY**\n- READY\n  more\n", 40);
$t = $p->toAst($doc)['children'][0]['children'];
$expect = [
    plain('item', 'READY'),
    ['type' => 'tasklist', 'checked' => true, 'children' => [['type' => 'text', 'literal' => 'READY']]],
    ['type' => 'tasklist', 'checked' => false, 'children' => [['type' => 'text', 'literal' => 'READY']]],
    plain('item', 'ROADY'), plain('item', 'READYU'), plain('item', 'READY'),
    ['type' => 'item', 'children' => [plain('strong', 'READY')]],
    ['type' => 'item', 'children' => [['type' => 'text', 'literal' => 'READY'],
        ['type' => 'softbreak'], ['type' => 'text', 'literal' => 'more']]],
];
foreach ($t as $i => $actual) {
    if ($actual !== $expect[$i % count($expect)]) {
        throw new RuntimeException("wrong item $i: " . json_encode($actual));
    }
}
if (refs($t[1]) < 30 || refs($t[2]) < 30 || refs($t[5]) > 10 || refs($t[7]) > 10) {
    throw new RuntimeException('Task states did not share or a complex node was shared');
}
$t[1]['checked'] = false;
$t[2]['children'][0]['literal'] = 'CHANGED';
if ($t[9] !== $expect[1] || $t[10] !== $expect[2]) {
    throw new RuntimeException('Task copy-on-write failed');
}
echo "tasks and complex children preserved\n";

foreach ([1, 24, 25] as $n) {
    foreach ([false, true] as $list) {
        $source = ($list ? '- ' : '') . str_repeat('z', $n) . ($list ? "\n" : "\n\n");
        $tree = $p->toAst(str_repeat($source, 400));
        $node = $list ? $tree['children'][0]['children'][0] : $tree['children'][0];
        if ((refs($node) > 100) !== ($n <= 24)) {
            throw new RuntimeException("length $n");
        }
    }
}
foreach ([1023, 1024, 1025] as $n) {
    $doc = str_pad(str_repeat("READY\n\n", 40), $n, ' ');
    $tree = $p->toAst($doc);
    $node = $tree['children'][0];
    if ((refs($node) > 30) !== ($n >= 1024)) {
        throw new RuntimeException("document $n");
    }
}
echo "length and document limits\n";

$doc = str_repeat("READY\n\n- READY\n\n> READY\n\n- READY\n  - nested\n\n", 40);
$tree = $p->toAst($doc);
$expected = plain('paragraph', 'READY');
if ($tree['children'][0] !== $expected || $tree['children'][2]['children'][0] !== $expected
    || $tree['children'][1]['children'][0]['type'] !== 'item') {
    throw new RuntimeException('block type collision');
}
$other = $p->toAst(str_repeat("OTHER\n\n", 150));
if ($other['children'][0] !== plain('paragraph', 'OTHER')
    || $tree['children'][0] !== $expected) {
    throw new RuntimeException('cross-parse cache leak');
}
echo "block and parse isolation\n";
?>
--EXPECT--
plain blocks shared
tasks and complex children preserved
length and document limits
block and parse isolation
