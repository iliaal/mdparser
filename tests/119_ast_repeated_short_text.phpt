--TEST--
AST shares repeated short text without changing bytes or independent writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(tables: true));
$labels = ['READY', 'READY', 'ROADY', 'READY', 'é', 'ê', 'AB', '12345678', '123456789'];
$input = '| Status |' . "\n| --- |\n";
foreach ($labels as $v) {
    $input .= "| $v |\n";
}
foreach ([$input, $input . str_repeat('| READY |' . "\n", 140)] as $doc) {
    $ast = $p->toAst($doc);
    $rows = $ast['children'][0]['children'];
    $actual = [];
    foreach (array_slice($rows, 1, count($labels)) as $row) {
        $actual[] = $row['children'][0]['children'][0];
    }
    $expected = array_map(static fn($v) => ['type' => 'text', 'literal' => $v], $labels);
    if ($actual !== $expected) {
        throw new RuntimeException('Short or colliding text node changed');
    }
    // READY and ROADY have the same length and the same sampled bytes.
    $ast['children'][0]['children'][1]['children'][0]['children'][0]['literal'] = 'updated';
    if ($ast['children'][0]['children'][2]['children'][0]['children'][0]['literal'] !== 'READY'
        || $p->toAst($doc)['children'][0]['children'][1]['children'][0]['children'][0]['literal'] !== 'READY') {
        throw new RuntimeException('Copy-on-write or parse isolation changed');
    }
}

$retained = [];
foreach ([true, false] as $repeated) {
    $doc = "| Status |\n| --- |\n";
    for ($i = 0; $i < 256; $i++) {
        $v = $repeated ? 'LOAD0000' : sprintf('LOAD%04d', $i);
        $doc .= "| $v |\n";
    }
    $before = memory_get_usage();
    $ast = $p->toAst($doc);
    $retained[] = memory_get_usage() - $before;
    if (count($ast['children'][0]['children']) !== 257) {
        throw new RuntimeException('Rows missing from memory fixture');
    }
    unset($ast);
}
if ($retained[1] > 0 && $retained[0] + 30000 >= $retained[1]) {
    throw new RuntimeException('Repeated labels did not reuse their AST text node');
}
echo "OK\n";
?>
--EXPECT--
OK
