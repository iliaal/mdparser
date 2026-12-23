--TEST--
AST shares recurring workflow labels up to 24 bytes and preserves independent writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(tables: true));
$labels = ['Delivered', 'Awaiting collection', 'Awaiting collEction',
    str_repeat('x', 24), str_repeat('x', 25), 'Réception terminée'];
$labels = array_merge($labels, $labels);
$doc = "| Status |\n| --- |\n";
foreach ($labels as $label) {
    $doc .= "| $label |\n";
}
$doc .= str_repeat("| Awaiting collection |\n", 100);
$ast = $p->toAst($doc);
$rows = &$ast['children'][0]['children'];
foreach ($labels as $i => $label) {
    if ($rows[$i + 1]['children'][0]['children'][0] !== ['type'=>'text', 'literal'=>$label]) {
        throw new RuntimeException('Cell text changed');
    }
}
$rows[2]['children'][0]['children'][0]['literal'] = 'Updated';
if ($rows[8]['children'][0]['children'][0]['literal'] !== 'Awaiting collection'
    || $p->toAst($doc)['children'][0]['children'][2]['children'][0]['children'][0]['literal'] !== 'Awaiting collection') {
    throw new RuntimeException('Mutation escaped the original occurrence');
}
unset($rows, $ast);
foreach (['table', 'text'] as $mode) {
    foreach ([19, 24, 25] as $length) {
        $retained = [];
        foreach ([true, false] as $repeat) {
            $doc = $mode === 'table' ? "| Status |\n| --- |\n" : '';
            $prefix = str_pad('Status', $length - 3, 'x');
            for ($i = 0; $i < 256; $i++) {
                $label = $prefix . sprintf('%03d', $repeat ? 0 : $i);
                $doc .= $mode === 'table' ? "| $label |\n" : "**$label**\n\n";
            }
            if (strlen($doc) < 1024 || strlen($label) !== $length) {
                throw new RuntimeException('Invalid memory fixture');
            }
            $before = memory_get_usage();
            $ast = $p->toAst($doc);
            $retained[] = memory_get_usage() - $before;
            $nodes = $mode === 'table' ? $ast['children'][0]['children'] : $ast['children'];
            if (count($nodes) !== 256 + ($mode === 'table' ? 1 : 0)) {
                throw new RuntimeException('Missing memory fixture nodes');
            }
            unset($nodes, $ast);
        }
        // Table reuse must save more than sharing the text node alone.
        $ratio = $mode === 'table' ? 0.55 : 0.85;
        if ($retained[1] > 0) {
            if ($length <= 24 && $retained[0] >= $retained[1] * $ratio) {
                throw new RuntimeException("$mode $length-byte labels did not share their storage");
            }
            if ($length === 25 && $retained[0] < $retained[1] * 0.95) {
                throw new RuntimeException("$mode $length-byte labels unexpectedly shared their storage");
            }
        }
    }
}
echo "OK\n";
?>
--EXPECT--
OK
