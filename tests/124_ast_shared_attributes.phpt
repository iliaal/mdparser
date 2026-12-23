--TEST--
AST reuses medium decoded attributes within a parse and preserves cache boundaries and independent writes
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(wikiLinks: true, admonitions: true));

// Compare the relative counts rather than assuming a particular PHP build's
// argument/temporary reference count in debug_zval_dump().
function refs(string $value): int {
    ob_start();
    debug_zval_dump($value);
    $dump = ob_get_clean();
    if (!preg_match('/refcount\((\d+)\)/', $dump, $m)) {
        throw new RuntimeException('Expected a non-interned attribute string');
    }
    return (int) $m[1];
}
function check(bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function linkPair(MdParser\Parser $p, int $length, int $docLength, bool $repeat): array {
    $a = str_repeat('x', $length);
    $b = $repeat ? $a : substr_replace($a, 'y', 3, 1);
    $md = "[Doc]($a \"Doc title\")\n\n[Doc]($b \"Doc title\")\n\n";
    $md .= str_repeat('p', $docLength - strlen($md));
    $nodes = $p->toAst($md)['children'];
    check($nodes[0]['children'][0]['url'] === $a && $nodes[1]['children'][0]['url'] === $b,
        'Link destinations changed');
    return [$nodes[0]['children'][0], $nodes[1]['children'][0]];
}
foreach ([31, 32, 33, 255, 256, 257] as $length) {
    $pair = linkPair($p, $length, 2048, true);
    $unique = linkPair($p, $length, 2048, false);
    $shared = refs($pair[0]['url']) > refs($unique[0]['url']);
    check($shared === ($length >= 32 && $length <= 256), "Wrong cache length boundary: $length");
}
foreach ([1023, 1024, 1025] as $docLength) {
    $pair = linkPair($p, 64, $docLength, true);
    $unique = linkPair($p, 64, $docLength, false);
    check((refs($pair[0]['url']) > refs($unique[0]['url'])) === ($docLength >= 1024),
        "Wrong document length boundary: $docLength");
}

// Same sampled bytes and slot, but different bytes or length.
$a = str_repeat('x', 64);
$b = substr_replace($a, 'y', 3, 1);
$c = str_repeat('x', 32);
$doc = '';
foreach ([$a, $b, $a, $c, $a, $c] as $url) {
    $doc .= "[Doc]($url \"Doc title\")\n\n";
}
$nodes = $p->toAst($doc . str_repeat('p', 1024))['children'];
foreach ([$a, $b, $a, $c, $a, $c] as $i => $url) {
    check($nodes[$i]['children'][0]['url'] === $url, 'Slot collision returned wrong bytes');
}

$url = 'https://docs.example.test/warehouse/dispatch?region=east&version=current';
$title = 'Regional warehouse dispatch instructions & policy';
$target = 'Warehouse dispatch reference for regional staff';
$info = 'php regional dispatch instructions & policy';
$escaped = static fn ($s) => str_replace('&', '&amp;', $s);
$doc = "[Track]($url \"$title\")\n\n![Photo](" . $escaped($url) . ' "' . $escaped($title) . "\")\n\n"
    . "[[$target|Guide]]\n\n[[$target|Guide]]\n\n"
    . "```$info\ncode\n```\n\n```" . $escaped($info) . "\ncode\n```\n\n"
    . "> [!NOTE]\n> Read\n\n" . str_repeat('p', 1024);
$nodes = $p->toAst($doc)['children'];
$unshared = refs($unique[0]['url']);
foreach ([0, 1] as $i) {
    $link = $nodes[$i]['children'][0];
    check($link['type'] === ($i ? 'image' : 'link') && $link['url'] === $url && $link['title'] === $title,
        'Decoded link/image attributes changed');
}
check(refs($nodes[0]['children'][0]['url']) > $unshared
    && refs($nodes[0]['children'][0]['title']) > $unshared, 'Decoded link/image attributes not shared');
foreach ([2, 3] as $i) {
    check($nodes[$i]['children'][0]['type'] === 'wikilink'
        && $nodes[$i]['children'][0]['url'] === $target, 'Wiki target changed');
}
check(refs($nodes[2]['children'][0]['url']) > $unshared, 'Wiki target not shared');
foreach ([4, 5] as $i) {
    check($nodes[$i]['type'] === 'code_block' && $nodes[$i]['info'] === $info, 'Fence info changed');
}
check(refs($nodes[4]['info']) > $unshared, 'Fence info not shared');
check($nodes[6]['admonition_type'] === 'note', 'Admonition changed');

// Mutating a string must separate it from other occurrences and parses.
$nodes[0]['children'][0]['url'][0] = 'X';
$nodes[0]['children'][0]['title'][0] = 'X';
$nodes[2]['children'][0]['url'][0] = 'X';
$nodes[4]['info'][0] = 'X';
check($nodes[1]['children'][0]['url'] === $url && $nodes[1]['children'][0]['title'] === $title
    && $nodes[3]['children'][0]['url'] === $target && $nodes[5]['info'] === $info,
    'Attribute mutation escaped its occurrence');
check($p->toAst($doc)['children'][0]['children'][0]['url'] === $url, 'Attribute cache escaped the parse');
echo "OK\n";
?>
--EXPECT--
OK
