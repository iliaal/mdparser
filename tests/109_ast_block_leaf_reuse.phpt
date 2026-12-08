--TEST--
AST blank and thematic-break leaves use less memory without sharing writes
--EXTENSIONS--
mdparser
--FILE--
<?php
function measure(MdParser\Parser $parser, string $markdown): int
{
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $node = $parser->toAst($markdown);
    return memory_get_peak_usage() - $before;
}

$plain = new MdParser\Parser();
$preserve = new MdParser\Parser(new MdParser\Options(preserveBlankLines: true));
$n = 2048;
$text = str_repeat("Paragraph.\n\n", $n);
$rules = str_repeat("* * *\n", $n);

// Allow the extra child slots and parser bookkeeping, not one hash table per leaf.
$budget = $n * 16 * PHP_INT_SIZE;
var_dump(measure($preserve, $text) - measure($plain, $text) < $budget);
var_dump(measure($plain, $rules) < $budget);

$ast = $preserve->toAst("One\n\n* * *\n\nTwo\n\n* * *\n\n");
var_dump(array_column($ast['children'], 'type') === [
    'paragraph', 'blank', 'thematic_break', 'blank',
    'paragraph', 'blank', 'thematic_break', 'blank',
]);
$ast['children'][1]['type'] = 'changed';
$ast['children'][2]['type'] = 'changed';
var_dump($ast['children'][3] === ['type' => 'blank']);
var_dump($ast['children'][6] === ['type' => 'thematic_break']);
?>
--EXPECT--
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
