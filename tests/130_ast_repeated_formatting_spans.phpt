--TEST--
AST shares repeated plain formatting spans without mixing span types or complex children
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(underline: true, insert: true,
    highlight: true, superscript: true, subscript: true, spoilers: true, latexMath: true));
function refs(array $node): int {
    ob_start();
    debug_zval_dump($node);
    preg_match('/^array\(2\) refcount\((\d+)\)/', ob_get_clean(), $matches);
    return (int) $matches[1];
}
function plain(string $type, string $text): array {
    return ['type' => $type, 'children' => [['type' => 'text', 'literal' => $text]]];
}
$forms = [
    '*READY*' => 'emph', '**READY**' => 'strong', '~~READY~~' => 'strikethrough',
    '++READY++' => 'insert', '_READY_' => 'underline', '^READY^' => 'superscript',
    '~READY~' => 'subscript', '==READY==' => 'highlight', '||READY||' => 'spoiler',
    '$READY$' => 'latex_math', '$$READY$$' => 'latex_math_display',
];
foreach ($forms as $source => $type) {
    $doc = str_repeat("$source\n\n", 160);
    $tree = $p->toAst($doc);
    $expected = plain($type, 'READY');
    if ($tree['children'][0]['children'][0] !== $expected
        || refs($tree['children'][0]['children'][0]) < 100) {
        throw new RuntimeException("$type did not share");
    }
    $tree['children'][0]['children'][0]['children'][0]['literal'] = 'changed';
    $tree['children'][1]['children'][0]['flag'] = true;
    if ($tree['children'][2]['children'][0] !== $expected
        || $p->toAst($source)['children'][0]['children'][0] !== $expected) {
        throw new RuntimeException("$type copy-on-write or parse isolation failed");
    }
}
echo "all formatting types\n";
$cases = [
    '**READYU**' => plain('strong', 'READYU'), // different length, same slot
    '**READY**' => plain('strong', 'READY'),
    '**ROADY**' => plain('strong', 'ROADY'), // same length and hash slot
    '*READY*' => plain('emph', 'READY'),
    '$$READY$$' => plain('latex_math_display', 'READY'), // same literal and slot as emph
    '**RE&#65;DY**' => plain('strong', 'READY'),
    "**REA\0DY**" => plain('strong', "REA\u{FFFD}DY"),
    '**_inner_ READY**' => ['type'=>'strong', 'children'=>[
        plain('underline', 'inner'), ['type'=>'text', 'literal'=>' READY']]],
    '**`inner`READY**' => ['type'=>'strong', 'children'=>[
        ['type'=>'code', 'literal'=>'inner'], ['type'=>'text', 'literal'=>'READY']]],
    '[READY](/a)' => ['type'=>'link', 'url'=>'/a', 'title'=>'', 'children'=>[['type'=>'text','literal'=>'READY']]],
    '[READY](/b)' => ['type'=>'link', 'url'=>'/b', 'title'=>'', 'children'=>[['type'=>'text','literal'=>'READY']]],
];
$doc = str_repeat(implode("\n\n", array_keys($cases)) . "\n\n", 30);
$tree = $p->toAst($doc);
foreach (array_values($cases) as $i => $expected) {
    if ($tree['children'][$i]['children'][0] !== $expected) {
        throw new RuntimeException('Unexpected span ' . $i . ': ' . json_encode($tree['children'][$i]));
    }
}
$tree = $p->toAst(str_repeat("**READY**\n\n**`inner`READY**\n\n", 120));
if ($tree['children'][1]['children'][0] !== $cases['**`inner`READY**']) {
    throw new RuntimeException('Nested child was discarded');
}
echo "collisions and complex children\n";
foreach ([1, 24, 25] as $length) {
    $source = '**' . str_repeat('x', $length) . '**';
    $tree = $p->toAst(str_repeat("$source\n\n", 200));
    if ((refs($tree['children'][0]['children'][0]) > 100) !== ($length <= 24)) {
        throw new RuntimeException("Length boundary $length");
    }
}
foreach ([1023, 1024, 1025] as $length) {
    $doc = str_pad(str_repeat("**READY**\n\n", 40), $length, ' ');
    $tree = $p->toAst($doc);
    if ((refs($tree['children'][0]['children'][0]) > 30) !== ($length >= 1024)) {
        throw new RuntimeException("Document boundary $length");
    }
}
$tree = $p->toAst(str_repeat("**READY**\n\n**RE&#65;DY**\n\n**READY\nline**\n\n", 80));
if (refs($tree['children'][0]['children'][0]) < 70
    || refs($tree['children'][1]['children'][0]) > 10
    || refs($tree['children'][2]['children'][0]) > 10) {
    throw new RuntimeException('Complex or multi-chunk span was shared');
}
echo "sharing boundaries\n";
?>
--EXPECT--
all formatting types
collisions and complex children
sharing boundaries
