--TEST--
AST empty table cells preserve position, alignment and independent PHP writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$parser = new MdParser\Parser(new MdParser\Options(tables: true));
$source = "| H | | R |\n| :--- | :---: | ---: |\n| | **x** | |\n| first |\n";
$table = $parser->toAst($source)['children'][0];

$empty = ['type' => 'table_cell'];
$cell = static fn (array $child) => ['type' => 'table_cell', 'children' => [$child]];
$text = static fn (string $literal) => ['type' => 'text', 'literal' => $literal];
$row = static fn (bool $header, array $cells) => [
    'type' => $header ? 'table_header' : 'table_row',
    'is_header' => $header,
    'children' => $cells,
];
$expected = [
    'type' => 'table',
    'alignments' => ['left', 'center', 'right'],
    'children' => [
        $row(true, [$cell($text('H')), $empty, $cell($text('R'))]),
        $row(false, [$empty, $cell(['type' => 'strong', 'children' => [$text('x')]]), $empty]),
        $row(false, [$cell($text('first')), $empty, $empty]),
    ],
];
if ($table !== $expected) {
    throw new RuntimeException('Unexpected table structure');
}

// Writing to one empty header must not change empty body cells or later parses.
$table['children'][0]['children'][1]['children'] = [$text('added')];
$expected['children'][0]['children'][1]['children'] = [$text('added')];
if ($table !== $expected || $parser->toAst($source)['children'][0]['children'][0]['children'][1] !== $empty) {
    throw new RuntimeException('An empty cell changed outside the write');
}
echo "OK\n";
?>
--EXPECT--
OK
