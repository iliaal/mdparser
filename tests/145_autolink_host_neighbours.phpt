--TEST--
Bare URL hosts end before invisible characters, superscripts and keycap emoji
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser(new Options(autolink: true));

/** The link targets of a text, unescaped. */
function links(string $text): string
{
    global $parser;
    preg_match_all('/href="([^"]*)"/', $parser->toInlineHtml($text), $m);
    return rawurldecode(implode(' ', $m[1]));
}

/* The first and last character of each range that can't be in a host. */
$never = '
    80 9f ad b3 b9 bc be 34f 488 489 600 605 61c 6dd 70f 890 891 8e2 9f4 9f9 b72 b77 bf0 bf2 c78
    c7e d58 d5e d70 d78 f2a f33 115f 1160 1369 137c 17b4 17b5 17f0 180f 19da 1abe 200b 200e 20ff
    2150 215f 2189 2793 2cfd 3164 3192 3195 3220 32bf a670 a672 a830 a835 e000 f8ff fe00 fe0f feff
    ffa0 fff9 fffb 10107 10133 10175 1018b 102e1 102fb 10320 10323 10858 1085f 10879 1087f 108a7
    108af 108fb 108ff 10916 1091b 109bc 109bd 109c0 109ff 10a40 10a48 10a7d 10a7e 10a9d 10a9f
    10aeb 10aef 10b58 10b5f 10b78 10b7f 10ba9 10baf 10cfa 10cff 10e60 10e7e 10f1d 10f26 10f51
    10f54 10fc5 10fcb 11052 11065 110bd 110cd 111e1 111f4 1173a 1173b 118ea 118f2 11c5a 11c6c
    11fc0 11fd4 13430 1343f 16b5b 16b61 16e80 16e96 1bca0 1bca3 1d173 1d17a 1d2c0 1d378 1e8c7
    1e8cf 1ec71 1ed3d 1f100 1f10c 40000 10ffff
';
/* Letters, marks and digits right before or after such a range. */
$joins = '
    ba 34e 350 487 48a 6dc 710 8e1 8e3 b71 bef d57 d5f d6f f29 115e 1161 17b3 17b6 1810 19d9
    1abd 1abf 2160 2188 3163 3165 a66f f900 ff9f ffa1 10174 102e0 1031f 10860 10880 10900 10915
    109be 109bf 10a00 10a3f 10a7c 10a9c 10b60 10b80 10d00 10f1c 10f27 10f50 10fc4 11066 11739
    118e9 11c59 1342f 13440 16e7f 1d172 1d17b 1e8d0
';

/** The characters of a list of hexadecimal code points. */
function chars(string $list): array
{
    return array_map(static function (string $hex): string {
        $c = hexdec($hex);
        if ($c < 0x800) {
            return chr(0xc0 | $c >> 6) . chr(0x80 | $c & 63);
        }
        $end = chr(0x80 | $c >> 6 & 63) . chr(0x80 | $c & 63);
        return $c < 0x10000 ? chr(0xe0 | $c >> 12) . $end : chr(0xf0 | $c >> 18) . chr(0x80 | $c >> 12 & 63) . $end;
    }, preg_split('/\s+/', trim($list)));
}

/** The characters for which a check fails, by code point. */
function failing(string $list, callable $check): string
{
    $failed = array_filter(array_combine(preg_split('/\s+/', trim($list)), chars($list)), static fn ($c) => !$check($c));
    return $failed ? implode(' ', array_keys($failed)) : 'none';
}

echo "Linked with one of these after the host: ", failing($never, static fn ($c) => links("https://x.io$c") === ''
    && links("https://x.io$c/p") === '' && links("www.x.io$c") === '' && links("https://é$c") === ''), "\n";
echo "Linked with one of these in the host: ", failing($never, static fn ($c) => links("https://é$c.io") === ''
    && links("www.{$c}x.io") === ''), "\n";
echo "Next link lost after one of these: ", failing($never, static fn ($c) => links("https://x.io$c https://y.io") === 'https://y.io'), "\n";
echo "Not in the link: ", failing($joins, static fn ($c) => links("https://x.io$c") === "https://x.io$c"), "\n";

$zwnj = "\u{200c}";
$zwj = "\u{200d}";
$cases = [
    'Mongolian vowel separator' => "https://example.com\u{180e}",
    'keycap' => "https://example.com1\u{fe0f}\u{20e3}",
    'keycap after a space' => "https://example.com 1\u{fe0f}\u{20e3}",
    'Persian host' => "https://می{$zwnj}خواهم.com",
    'Sinhala host' => "https://ශ්{$zwj}රී.com",
    'joiner before the host' => "https://{$zwnj}می.com",
    'joiner after an ASCII letter' => "https://x{$zwnj}م.com",
    'joiner before an ASCII letter' => "https://م{$zwnj}x.com",
    'joiner before a dot' => "https://م{$zwj}.com",
    'joiner at the end' => "https://م$zwnj",
    'joiner before a space' => "https://م$zwnj x",
    'two joiners' => "https://م$zwnj{$zwj}م.com",
    'two joiners the other way round' => "https://م$zwj{$zwnj}م.com",
    'joiner before a CJK full stop' => "https://م{$zwj}。",
    'joiner before a wide space' => "https://م$zwj\u{3000}x",
    'joiner before an emoji' => "https://م{$zwj}🎉",
    'joiner before a cut character' => "https://م$zwj\xd9",
    'joiner before a superscript' => "https://م{$zwj}²",
    'www in a WWW address' => 'www.www.com.然后访问https://example.net',
    'WWW address before a full stop' => 'www.x.io.然后访问https://example.net',
    'WWW address with a Chinese last label' => 'www.x.中国',
    'www in a URL' => 'https://www.x.io.然后访问https://example.net',
    'URL with a Chinese last label' => 'https://www.x.中国',
    'two www in a URL' => 'https://www.www.com.然后访问https://example.net',
];
foreach ($cases as $name => $text) {
    $links = links($text);
    echo $name, ': ', $links === '' ? 'text' : ($links === $text ? 'whole' : $links), "\n";
}
?>
--EXPECT--
Linked with one of these after the host: none
Linked with one of these in the host: none
Next link lost after one of these: none
Not in the link: none
Mongolian vowel separator: text
keycap: text
keycap after a space: https://example.com
Persian host: whole
Sinhala host: whole
joiner before the host: text
joiner after an ASCII letter: text
joiner before an ASCII letter: text
joiner before a dot: text
joiner at the end: text
joiner before a space: text
two joiners: text
two joiners the other way round: text
joiner before a CJK full stop: text
joiner before a wide space: text
joiner before an emoji: text
joiner before a cut character: text
joiner before a superscript: text
www in a WWW address: http://www.www.com https://example.net
WWW address before a full stop: http://www.x.io https://example.net
WWW address with a Chinese last label: http://www.x.中国
www in a URL: https://www.x.io https://example.net
URL with a Chinese last label: whole
two www in a URL: https://www.www.com https://example.net
