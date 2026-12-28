--TEST--
Bare URLs and email addresses link next to punctuation and CJK text, and never inside a link
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$parser = new Parser(new Options(unsafe: true));
$failed = 0;

function check(string $name, string $got, string $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

function a(string $href, ?string $text = null): string
{
    return '<a href="' . $href . '">' . ($text ?? $href) . '</a>';
}

$url = a('https://x.io/a');
$mail = a('mailto:ab@x.io', 'ab@x.io');

/* [source, inline HTML] */
$cases = [
    /* A character before the URL. */
    'URL in double quotes' => ['see "https://x.io/a"', "see &quot;$url&quot;"],
    'URL in single quotes' => ["see 'https://x.io/a'", "see '$url'"],
    'URL after a colon' => ['ref:https://x.io/a', "ref:$url"],
    'URL after a comma' => ['a,https://x.io/a', "a,$url"],
    'URL after a digit' => ['1https://x.io/a', "1$url"],
    'URL after Chinese' => ['见https://x.io/a 。', "见$url 。"],
    'URL after a fullwidth colon' => ['链接：http://x.io', '链接：' . a('http://x.io')],
    'URL after an entity' => ['&quot;ftp://x.io/a', '&quot;' . a('ftp://x.io/a')],
    'URL after an ASCII letter' => ['ahttps://x.io/a', 'ahttps://x.io/a'],
    'URL after a raw tag' => ['<a href="/u">https://x.io/a</a>', '<a href="/u">https://x.io/a</a>'],
    'WWW after a colon' => ['ref:www.x.io', 'ref:www.x.io'],

    /* A character before the address. */
    'email in quotes' => ['"ab@x.io"', "&quot;$mail&quot;"],
    'email after Chinese' => ['邮箱：ab@x.io', "邮箱：$mail"],
    'email list' => ['ab@x.io,ab@x.io;ab@x.io', "$mail,$mail;$mail"],
    'email after a slash' => ['x/ab@x.io', "x/$mail"],
    'email in emphasis' => ['_ab@x.io_ *ab@x.io*', "<em>$mail</em> <em>$mail</em>"],
    'email after a raw tag' => ['<a href="/u">ab@x.io</a>', '<a href="/u">ab@x.io</a>'],
    'email after two dots' => ['a..b@x.io', 'a..b@x.io'],
    'email after a delimiter' => ['._ab@x.io', '._ab@x.io'],
    'mailto after a letter' => ['amailto:ab@x.io', 'amailto:ab@x.io'],
    'URL with a user' => ['https://ab@x.io/', 'https://ab@x.io/'],
    'URL with a user and more' => ['https://ab' . ':cd@x.io/', a('https://ab') . ':cd@x.io/'],
    'other scheme with a user' => ['ssh://ab@x.io/r', 'ssh://ab@x.io/r'],
    'shortest scheme' => ['://ab@x.io', '://ab@x.io'],
    'email after a URL with a user' => ['ssh://ab@x.io,ab@x.io', "ssh://ab@x.io,$mail"],
    'email in quotes after a URL' => ['ssh://x.io "ab@x.io"', "ssh://x.io &quot;$mail&quot;"],
    'part of the scheme mark' => ['//ab@x.io :/ab@x.io', "//$mail :/$mail"],

    /* A character after the address. */
    'email before a colon' => ['ab@x.io: hi', "$mail: hi"],
    'email before Korean' => ['ab@x.io에 대해', "{$mail}에 대해"],
    'email before a fullwidth stop' => ['ab@x.io。', "{$mail}。"],
    'email before a slash' => ['ab@x.io/a', "$mail/a"],
    'email before a tag' => ['ab@x.io<br>', "$mail<br>"],
    'email before a hyphen' => ['ab@x.io-', 'ab@x.io-'],
    'email before an underscore' => ['ab@x.io_', 'ab@x.io_'],
    'email before an at sign' => ['ab@x.io@', 'ab@x.io@'],
    'xmpp resource' => ['xmpp:ab@x.io/r', 'xmpp:ab@x.io/r'],
    'user name with x before a slash' => ['xy@x.io/r', a('mailto:xy@x.io', 'xy@x.io') . '/r'],
    'mailto before a slash' => ['mailto:ab@x.io/r', a('mailto:ab@x.io') . '/r'],
    'xmpp' => ['xmpp:ab@x.io:', a('xmpp:ab@x.io') . ':'],

    /* The last character of the host. */
    'package version' => ['pkg@1.2.3', 'pkg@1.2.3'],
    'host ends in a digit' => ['ab@x.io2 ab@x.io2a', 'ab@x.io2 ' . a('mailto:ab@x.io2a', 'ab@x.io2a')],

    /* Link text and image descriptions. */
    'URL in link text' => ['[a https://x.io/a b](/u)', a('/u', 'a https://x.io/a b')],
    'only a URL in link text' => ['[https://x.io/a](/u)', a('/u', 'https://x.io/a')],
    'URL in emphasis in link text' => ['[**https://x.io/a**](/u)', a('/u', '<strong>https://x.io/a</strong>')],
    'WWW in link text' => ['[a www.x.io](/u)', a('/u', 'a www.x.io')],
    'email in link text' => ['[a ab@x.io b](/u) ab@x.io', a('/u', 'a ab@x.io b') . " $mail"],
    'image in link text' => ['[!' . '[a https://x.io/a](/i) ab@x.io](/u)', a('/u', '<' . 'img src="/i" alt="a https://x.io/a" /> ab@x.io')],
    'not a link' => ['[a https://x.io/a b]', "[a $url b]"],
];

foreach ($cases as $name => [$source, $html]) {
    check($name, $parser->toHtml($source), "<p>$html</p>\n");
    check("$name, inline", $parser->toInlineHtml($source), $html);
}

check('reference link', $parser->toHtml("[a https://x.io/a][r]\n\n[r]: /u\n"), '<p>' . a('/u', 'a https://x.io/a') . "</p>\n");
check('table cell', $parser->toHtml("|a|\n|-|\n|\"ab@x.io\"|\n"),
    "<table>\n<thead>\n<tr>\n<th>a</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td>&quot;$mail&quot;</td>\n</tr>\n</tbody>\n</table>\n");

$wiki = new Parser(new Options(wikiLinks: true));
check('wiki link', $wiki->toHtml('[[t|a https://x.io/a]]'), "<p><a class=\"wikilink\" href=\"t\">a https://x.io/a</a></p>\n");
check('autolink off', (new Parser(Options::strict()))->toHtml('"ab@x.io"'), "<p>&quot;ab@x.io&quot;</p>\n");

/* No link node inside a link or an image. */
foreach (['link' => '', 'image' => '!'] as $type => $mark) {
    $source = $mark . '[a https://x.io/a b](/u)';
    $node = $parser->toAst($source)['children'][0]['children'][0];
    check("AST $type", $node['type'] . ':' . implode(',', array_column($node['children'], 'type')), "$type:text");
    check("XML $type", (string) preg_match_all('/<(?:link|image) /', $parser->toXml($source)), '1');
}

echo $failed === 0 ? "OK\n" : "$failed failed\n";
--EXPECT--
OK
