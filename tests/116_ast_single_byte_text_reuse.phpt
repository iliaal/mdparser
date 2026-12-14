--TEST--
AST preserves repeated single-byte text across contexts and independent writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$parser = new MdParser\Parser(new MdParser\Options(tables: true));
$head = "# A\n\nA *B* **1** A\n\n";
$tab = "| A | B | 1 | x | z |\n| :- | -: | :-: | -- | -- |\n";
$line = "| A | B | 1 | &amp; | é |\n";
$doc = $head . $tab . str_repeat($line, 80) . "\nA\n";
$docWithoutRepeat = $head . $tab . $line . "\nA\n";
if (strlen($docWithoutRepeat) >= 1024 || strlen($doc) < 1024) {
    throw new RuntimeException('Both input sizes must be exercised');
}
$text = static fn (string $s): array => ['type' => 'text', 'literal' => $s];
$literal = static fn (array $cell): array => $cell['children'][0];
$expectedRow = array_map($text, ['A', 'B', '1', '&', 'é']);
foreach ([$docWithoutRepeat, $doc] as $source) {
    $ast = $parser->toAst($source);
    [$heading, $paragraph, $table, $last] = $ast['children'];
    if ($heading['children'] !== [$text('A')] || $last['children'] !== [$text('A')]
        || $paragraph['children'] !== [
            $text('A '), ['type' => 'emph', 'children' => [$text('B')]], $text(' '),
            ['type' => 'strong', 'children' => [$text('1')]], $text(' A')
        ]) {
        throw new RuntimeException('Unexpected heading or paragraph text');
    }
    foreach (array_slice($table['children'], 1) as $row) {
        if (array_map($literal, $row['children']) !== $expectedRow) {
            throw new RuntimeException('Unexpected cell text');
        }
    }
    $ast['children'][2]['children'][1]['children'][0]['children'][0]['literal'] = 'edited';
    if ($ast['children'][0]['children'][0] !== $text('A')
        || $ast['children'][2]['children'][0]['children'][0]['children'][0] !== $text('A')
        || $ast['children'][3]['children'][0] !== $text('A')
        || $parser->toAst($source)['children'][2]['children'][1]['children'][0]['children'][0] !== $text('A')) {
        throw new RuntimeException('An independent text node changed');
    }
}
// Identical structural work and input length, but only the repeated letters
// can share one text node. The long preamble enables the cache.
$preamble = str_repeat('payload ', 140) . "end\n\n";
$distinct = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789');
$shared = array_fill(0, count($distinct), 'A');
$sizes = [];
foreach ([$shared, $distinct] as $letters) {
    $input = $preamble . implode("\n\n", $letters) . "\n";
    $before = memory_get_usage();
    $tree = $parser->toAst($input);
    $sizes[] = memory_get_usage() - $before;
    if (count($tree['children']) !== count($letters) + 1) {
        throw new RuntimeException('Unexpected memory fixture shape');
    }
    unset($tree);
}
if ($sizes[0] + 1000 >= $sizes[1]) {
    throw new RuntimeException('Repeated text did not share its AST node');
}
echo "OK\n";
?>
--EXPECT--
OK
