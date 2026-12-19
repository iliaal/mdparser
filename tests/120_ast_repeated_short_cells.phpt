--TEST--
AST reuses repeated short table cells without changing their shape or independent writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(tables: true));
$prefix = "| READY | é | |\n| :--- | :---: | ---: |\n";
$rows = "| READY | é | READY |\n| ROADY | ê | **READY** |\n| RE&#65;DY | é | 123456789 |\n";
$doc = $prefix . $rows . str_repeat("| READY | é | READY |\n", 140);
$ast = $p->toAst($doc);
$table = &$ast['children'][0];
$cell = static fn ($s) => ['type'=>'table_cell', 'children'=>[['type'=>'text', 'literal'=>$s]]];
$kids = array_column($table['children'], 'children');
if ($table['alignments'] !== ['left', 'center', 'right']
    || $kids[0] !== [$cell('READY'), $cell('é'), ['type'=>'table_cell']]
    || $kids[1] !== [$cell('READY'), $cell('é'), $cell('READY')]
    || $kids[2] !== [$cell('ROADY'), $cell('ê'), ['type'=>'table_cell','children'=>[
        ['type'=>'strong','children'=>[['type'=>'text','literal'=>'READY']]]
    ]]]
    || $kids[3] !== [$cell('READY'), $cell('é'), $cell('123456789')]) {
    throw new RuntimeException('Unexpected cells');
}
$table['children'][1]['children'][0]['flag'] = true;
$table['children'][1]['children'][2]['children'][0]['literal'] = 'updated';
if ($table['children'][0]['children'][0] !== $cell('READY')
    || $table['children'][4]['children'][2] !== $cell('READY')
    || $p->toAst($doc)['children'][0]['children'][1]['children'][2] !== $cell('READY')) {
    throw new RuntimeException('Cell mutation escaped its occurrence');
}
unset($kids, $table, $ast);

$retained = [];
foreach ([true, false] as $repeat) {
    $md = "| Status |\n| --- |\n";
    for ($i = 0; $i < 256; $i++) {
        $md .= '| ' . ($repeat ? 'LOAD0000' : sprintf('LOAD%04d', $i)) . " |\n";
    }
    $before = memory_get_usage();
    $ast = $p->toAst($md);
    $retained[] = memory_get_usage() - $before;
    if (count($ast['children'][0]['children']) !== 257) {
        throw new RuntimeException('Missing rows');
    }
    unset($ast);
}
if ($retained[1] > 0 && $retained[0] * 5 >= $retained[1] * 3) {
    throw new RuntimeException('Repeated cells did not share their storage');
}
echo "OK\n";
?>
--EXPECT--
OK
