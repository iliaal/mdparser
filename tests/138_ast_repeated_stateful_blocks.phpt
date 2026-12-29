--TEST--
AST shares short plain headings by level and task items by checked state
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(tasklist: true));
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    if (!preg_match('/^array\(\d+\) refcount\((\d+)\)/', ob_get_clean(), $m)) {
        throw new RuntimeException('Missing reference count');
    }
    return (int)$m[1];
}
function heading(int $level, string $text): array {
    return ['type' => 'heading', 'level' => $level,
        'children' => [['type' => 'text', 'literal' => $text]]];
}
function task(bool $checked, string $text): array {
    return ['type' => 'tasklist', 'checked' => $checked,
        'children' => [['type' => 'text', 'literal' => $text]]];
}
$section = '';
for ($n = 1; $n <= 6; $n++) $section .= str_repeat('#', $n) . " READY\n\n";
$section .= "READY\n===\n\nREADY\n---\n\n- [x] READY\n- [ ] READY\n- [X] READY\n- READY\n\n";
$tree = $p->toAst(str_repeat($section, 100));
$nodes = $tree['children'];
foreach ($nodes as $i => $node) {
    $k = $i % 9;
    if ($k < 8) {
        $level = $k < 6 ? $k + 1 : $k - 5;
        if ($node !== heading($level, 'READY') || refs($node) < 90) {
            throw new RuntimeException("Heading level $level failed at $i");
        }
    } else {
        $items = $node['children'];
        if ($items[0] !== task(true, 'READY') || $items[1] !== task(false, 'READY')
            || $items[2] !== $items[0] || refs($items[0]) < 150 || refs($items[1]) < 90
            || $items[3] !== ['type' => 'item', 'children' => [['type' => 'text', 'literal' => 'READY']]]) {
            throw new RuntimeException("Task state failed at $i");
        }
    }
}
$nodes[0]['level'] = 6;
$nodes[1]['children'][0]['literal'] = 'CHANGED';
$nodes[8]['children'][0]['checked'] = false;
$nodes[8]['children'][1]['children'][0]['literal'] = 'CHANGED';
if ($nodes[9] !== heading(1, 'READY') || $nodes[10] !== heading(2, 'READY')
    || $nodes[17]['children'][0] !== task(true, 'READY')
    || $nodes[17]['children'][1] !== task(false, 'READY')) {
    throw new RuntimeException('Cross-node mutation');
}
echo "levels, states and copy-on-write OK\n";

foreach ([1, 24, 25] as $n) {
    $text = str_repeat('q', $n);
    foreach (['heading', 'task'] as $kind) {
        $source = $kind === 'heading' ? "## $text\n\n" : "- [x] $text\n";
        $nodes = $p->toAst(str_repeat($source, 400))['children'];
        $node = $kind === 'heading' ? $nodes[0] : $nodes[0]['children'][0];
        if ($node !== ($kind === 'heading' ? heading(2, $text) : task(true, $text))
            || (refs($node) > 100) !== ($n <= 24)) {
            throw new RuntimeException("Length gate $kind $n");
        }
    }
}
foreach ([1023, 1024, 1025] as $n) {
    foreach (['heading', 'task'] as $kind) {
        $source = $kind === 'heading' ? "## READY\n\n" : "- [ ] READY\n";
        $doc = str_pad(str_repeat($source, 40), $n, ' ');
        $nodes = $p->toAst($doc)['children'];
        $node = $kind === 'heading' ? $nodes[0] : $nodes[0]['children'][0];
        if ((refs($node) > 30) !== ($n >= 1024)) {
            throw new RuntimeException("Document gate $kind $n");
        }
    }
}
echo "length and document gates OK\n";

// Equal literal text delivered in several chunks, complex children, and
// byte-distinct labels must not accidentally borrow a different template.
$doc = str_repeat("## READY\n\n## RE&#65;DY\n\n## **READY**\n\n## RODDY\n\n## READYU\n\n- [x] READY\n- [x] RE&#65;DY\n- [x] **READY**\n- [x] READY\n  more\n\n", 40);
$nodes = $p->toAst($doc)['children'];
if ($nodes[0] !== heading(2, 'READY') || $nodes[1] !== $nodes[0]
    || refs($nodes[1]) > 10 || refs($nodes[2]) > 10
    || $nodes[3] !== heading(2, 'RODDY') || $nodes[4] !== heading(2, 'READYU')) {
    throw new RuntimeException('Heading fallback');
}
$items = $nodes[5]['children'];
if ($items[0] !== task(true, 'READY') || $items[1] !== $items[0] || refs($items[1]) > 10
    || refs($items[2]) > 10 || refs($items[3]) > 10 || count($items[3]['children']) !== 3) {
    throw new RuntimeException('Task fallback');
}
$other = $p->toAst(str_repeat("## OTHER\n\n- [ ] OTHER\n\n", 100));
if ($other['children'][0] !== heading(2, 'OTHER') || $nodes[0] !== heading(2, 'READY')) {
    throw new RuntimeException('Cache crossed parse boundary');
}
echo "complex and parse isolation OK\n";
?>
--EXPECT--
levels, states and copy-on-write OK
length and document gates OK
complex and parse isolation OK
