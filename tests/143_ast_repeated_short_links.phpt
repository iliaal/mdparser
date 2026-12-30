--TEST--
AST shares simple repeated link, image and wikilink nodes without mixing attributes or children
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(wikiLinks: true));
function check(bool $ok, string $what): void {
    if (!$ok) throw new RuntimeException($what);
}
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    preg_match('/^array\(\d+\) refcount\((\d+)\)/', ob_get_clean(), $m);
    return (int) $m[1];
}
function nodeRefs(MdParser\Parser $p, string $source): int {
    $tree = $p->toAst(str_repeat("$source\n\n", 200));
    return refs($tree['children'][0]['children'][0]);
}
foreach (['[Track](/ship "Guide")', '![Track](/ship "Guide")', '[[/ship|Track]]'] as $source) {
    $tree = $p->toAst(str_repeat("$source\n\n", 160));
    $want = $p->toAst($source)['children'][0]['children'][0];
    check($tree['children'][0]['children'][0] === $want, "value $source");
    check(refs($tree['children'][0]['children'][0]) > 100, "sharing $source");
    $tree['children'][0]['children'][0]['url'] = '/other';
    $tree['children'][1]['children'][0]['children'][0]['literal'] = 'Changed';
    check($tree['children'][2]['children'][0] === $want, "COW $source");
    check($p->toAst($source)['children'][0]['children'][0] === $want, "isolation $source");
}
echo "all three kinds\n";

// Vary one field at a time. Compare each to its short-input parse, which
// is too small to enable the cache.
$cases = [
    '[Track](/ship "Guide")', '![Track](/ship "Guide")', '[[/ship|Track]]',
    '[Track](/stop "Guide")', '[Track](/ship "Other")',
    '[Track](/SHIP "Guide")', '[Track](/ship "Guide")', // ASCII case has same low hash bits
    '[Track](/ship "guide")', '[Track](/ship "Guide")',
    '[track](/ship "Guide")', '[Track](/ship "Guide")',
    '[Trace](/ship "Guide")', '[Track](/ship)', '[Track](/sh&amp;ip "G&amp;uide")',
    '[Track](/sh&ip "G&uide")',
    '[Tr**ack**](/ship "Guide")', '[Tr&#97;ck](/ship "Guide")',
    '[Track](/ship "Guide")', '[*inner*Track](/ship "Guide")', '[Track *inner*](/ship "Guide")',
    "[Tr\0ack](/ship \"Guide\")", "[Track\nline](/ship \"Guide\")",
    '[](/ship "Guide")',
];
$doc = str_repeat(implode("\n\n", $cases) . "\n\n", 30);
$tree = $p->toAst($doc);
foreach ($tree['children'] as $i => $block) {
    $want = $p->toAst($cases[$i % count($cases)])['children'][0];
    check($block === $want, "collision or complex child $i");
}
echo "values, kinds, collisions and complex children\n";

check(nodeRefs($p, '[](/ship "Guide")') < 10, 'empty label shared');
foreach ([1, 24, 25] as $len) {
    $source = '[' . str_repeat('a', $len) . '](/ship "Guide")';
    check((nodeRefs($p, $source) > 100) === ($len <= 24), "label length $len");
}
foreach ([31, 32, 33, 256, 257] as $len) {
    $url = str_repeat('u', $len);
    $title = str_repeat('t', $len);
    check((nodeRefs($p, "[Track]($url \"Guide\")") > 100) === ($len < 32), "url length $len");
    check((nodeRefs($p, "[Track](/ship \"$title\")") > 100) === ($len < 32), "title length $len");
    check((nodeRefs($p, "[[{$url}|Track]]") > 100) === ($len < 32), "wiki length $len");
}
foreach ([1023, 1024, 1025] as $len) {
    $doc = str_pad(str_repeat("[Track](/ship)\n\n", 40), $len, ' ');
    $tree = $p->toAst($doc);
    check((refs($tree['children'][0]['children'][0]) > 30) === ($len >= 1024), "document length $len");
}
foreach ([false, true] as $oneHit) {
    $doc = '';
    for ($i = 0; $i < 64; $i++) {
        $url = $oneHit && $i === 63 ? 62 : $i;
        $doc .= "[Track](/shipment/$url)\n\n";
    }
    // Reuse a node that was already cached during the sample. A mutant
    // which stops recording new misses but still permits hits fails here.
    $doc .= str_repeat("[Track](/shipment/62)\n\n", 160);
    $tree = $p->toAst($doc);
    check(refs($tree['children'][64]['children'][0]) < 10
        && refs($tree['children'][64]['children'][0]) === refs($tree['children'][65]['children'][0]),
        'low-hit sample did not disable sharing');
    check($tree['children'][64] === $p->toAst('[Track](/shipment/62)')['children'][0], 'sample changed values');
}
echo "cache boundaries\n";
?>
--EXPECT--
all three kinds
values, kinds, collisions and complex children
cache boundaries
