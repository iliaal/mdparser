--TEST--
Bare URLs with non-ASCII or "--" hosts link, and end before CJK punctuation, quotes and dashes
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser();
$failed = 0;

function check(string $name, string $got, string $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

function a(string $text, string $prefix = ''): string
{
    $href = preg_replace_callback('/[\x80-\xff]/', static fn ($m) => sprintf('%%%02X', ord($m[0])), $text);
    return "<a href=\"$prefix$href\">$text</a>";
}

/* [source, inline HTML] */
$cases = [
    /* Non-ASCII hosts. */
    'German' => ['https://münchen.de', a('https://münchen.de')],
    'path and port' => ['http://bücher.de:80/ü?q', a('http://bücher.de:80/ü?q')],
    'Russian before a full stop' => ['ftp://пример.рф.', a('ftp://пример.рф') . '.'],
    'Japanese' => ['https://例え.jp/a', a('https://例え.jp/a')],
    'one label' => ['https://é', a('https://é')],
    'four-byte letter' => ['https://𠮷.jp', a('https://𠮷.jp')],
    'combining mark' => ["https://a\u{301}.de", a("https://a\u{301}.de")],
    'last label' => ['https://a.é.', a('https://a.é') . '.'],
    'letter after a hyphen' => ['https://a-é.de', a('https://a-é.de')],
    'two dots after a letter' => ['https://é..de', a('https://é') . '..de'],
    'label after www' => ['https://www.österreich.at', a('https://www.österreich.at')],
    'query before a full stop' => ['https://x.io?q。', a('https://x.io?q。')],
    'WWW' => ['www.münchen.de', a('www.münchen.de', 'http://')],
    'WWW with one label' => ['www.é', 'www.é'],
    'emphasis' => ['**https://é.de**', '<strong>' . a('https://é.de') . '</strong>'],
    'Chinese text runs on' => ['https://x.io见 b', a('https://x.io见') . ' b'],
    'two URLs around Chinese' => ['https://x.io和https://y.io', 'https://x.io和' . a('https://y.io')],
    'two URLs around hyphens' => ['https://x.io--https://y.io', 'https://x.io--' . a('https://y.io')],
    'email and URL around hyphens' => ['ab@x.io--ftp://é', 'ab@x.io--' . a('ftp://é')],
    'two HTTP URLs' => ['http://é-http://y.io', 'http://é-' . a('http://y.io')],
    'scheme as a host' => ['https://https://y.io', a('https://https') . '://y.io'],
    'scheme glued to a host' => ['https://x.iohttps://y.io', a('https://x.iohttps') . '://y.io'],
    'cut scheme mark' => ['https://é-http:/', a('https://é-http') . ':/'],
    'Unicode space' => ["https://é\u{3000}b", a('https://é') . "\u{3000}b"],

    /* Symbols and other punctuation stay out of a host. */
    'emoji' => ['https://x.io🎉', 'https://x.io🎉'],
    'emoji host' => ['https://i❤.ws', 'https://i❤.ws'],
    'middle dot' => ['https://paral·lel.cat', 'https://paral·lel.cat'],
    'katakana middle dot' => ['https://ア・ア.jp', 'https://ア・ア.jp'],

    /* Two or more hyphens. */
    'punycode' => ['https://xn--mnchen-3ya.de', a('https://xn--mnchen-3ya.de')],
    'preview host' => ['https://pr-1--x.io/a', a('https://pr-1--x.io/a')],
    'three hyphens' => ['https://a---b.io', a('https://a---b.io')],
    'WWW punycode' => ['www.xn--mnchen-3ya.de', a('www.xn--mnchen-3ya.de', 'http://')],
    'email host' => ['ab@xn--mnchen-3ya.de', a('ab@xn--mnchen-3ya.de', 'mailto:')],
    'email user' => ['a--b@x.io a---b@x.io', 'a--b@x.io a---b@x.io'],
    'email user starts with a hyphen' => ['x -ab@x.io', 'x ' . a('-ab@x.io', 'mailto:')],
    'ends in a hyphen' => ['https://x.io-', 'https://x.io-'],
    'ends in hyphens' => ['https://x.io--- b', 'https://x.io--- b'],
    'email ends in hyphens' => ['ab@x.io--', 'ab@x.io--'],
    'hyphens before a dot' => ['https://a--.io', 'https://a--.io'],
    'hyphen after an underscore' => ['https://a_-b.io', a('https://a') . '_-b.io'],
];

/* A URL ends before these, with and without a port. */
$ends = [0xAB, 0xBB, 0x60C, 0x61B, 0x61F, ...range(0x2010, 0x2015), ...range(0x2018, 0x201F), 0x2026,
    0x2039, 0x203A, 0x3001, 0x3002, ...range(0x3008, 0x3011),
    0xFF01, 0xFF08, 0xFF09, 0xFF0C, 0xFF1A, 0xFF1B, 0xFF1F];
/* Characters next to them, which don't end it. */
$others = [0xAC, 0xB7, 0x60D, 0x61E, 0x2016, 0x2017, 0x2020, 0x2025, 0x2027, 0x2038, 0x203B, 0x3003,
    0x3012, 0xFF02, 0xFF07, 0xFF0A, 0xFF0B, 0xFF0D, 0xFF1C, 0xFF20, 0xFFFD];

function utf8(int $cp): string
{
    return html_entity_decode("&#$cp;", ENT_QUOTES, 'UTF-8');
}

foreach ($ends as $cp) {
    $c = utf8($cp);
    $cases[sprintf('ends before U+%04X', $cp)] = ["{$c}https://x.io{$c}b", $c . a('https://x.io') . "{$c}b"];
    $cases[sprintf('port before U+%04X', $cp)] = ["http://é:80$c", a('http://é:80') . $c];
    $cases[sprintf('WWW before U+%04X', $cp)] = ["www.x.io$c", a('www.x.io', 'http://') . $c];
}
foreach ($others as $cp) {
    $c = utf8($cp);
    $cases[sprintf('no link before U+%04X', $cp)] = ["https://x.io{$c}b", "https://x.io{$c}b"];
}

foreach (['ssh', 'ftps', 'sftp', 'httpx', 'httpsx'] as $scheme) {
    $cases["$scheme after a host"] = ["https://x.io--$scheme://y", a("https://x.io--$scheme") . '://y'];
}

foreach ($cases as $name => [$source, $html]) {
    check($name, $parser->toHtml($source), "<p>$html</p>\n");
    check("$name, inline", $parser->toInlineHtml($source), $html);
}

$node = $parser->toAst('见 https://é.de。')['children'][0]['children'][1];
check('AST', $node['type'] . ' ' . $node['url'], 'link https://é.de');
check('XML', (string) preg_match('/destination="https:..é\.de"/', $parser->toXml('https://é.de。')), '1');

/* Bytes that are not UTF-8 are not letters. */
$raw = new Parser(new Options(validateUtf8: false));
check('Latin-1 host', $raw->toHtml("https://m\xFCnchen.de"), "<p>https://m\xFCnchen.de</p>\n");
check('cut character', $raw->toHtml("https://x.io\xE3\x80"), "<p>https://x.io\xE3\x80</p>\n");

echo $failed === 0 ? "OK\n" : "$failed failed\n";
--EXPECT--
OK
