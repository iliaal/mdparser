--TEST--
Bare URLs and email addresses stay text between a raw <a href> and its </a>
--EXTENSIONS--
mdparser
--FILE--
<?php

use MdParser\Options;
use MdParser\Parser;

$unsafe = new Parser(new Options(unsafe: true));
$failed = 0;

function check(string $name, string $got, string $want): void
{
    global $failed;
    if ($got !== $want) {
        $failed++;
        echo "FAIL $name\n got:  ", json_encode($got), "\n want: ", json_encode($want), "\n";
    }
}

$url = '<a href="https://x.io/a">https://x.io/a</a>';
$mail = '<a href="mailto:ab@x.io">ab@x.io</a>';

/* No bare link inside the anchor: the HTML is the source. */
$same = [
    'email' => '<a href="mailto:ab@x.io">Email ab@x.io</a>',
    'email in the address and the text' => '<a href="mailto:ab@x.io">ab@x.io, ab@x.io</a>',
    'URL after a space' => '<a href="/u">see https://x.io/a</a>',
    'WWW' => '<a href="/u">see www.x.io</a>',
    'inner tag' => '<a href="/u"><b>Email ab@x.io</b></a>',
    'upper case' => '<A HREF="/u">see https://x.io/a</A >',
    'unquoted value' => '<a href=/u>see https://x.io/a</a>',
    'single quotes' => "<a class='x' href = '/u'>see https://x.io/a</a>",
    'href without a value' => '<a href>see https://x.io/a</a>',
    'href after other attributes' => '<a download title=">" href="/u">see https://x.io/a</a>',
    'href on the next line' => "<a class=\"x\"\nhref=\"/u\">see https://x.io/a\nor ab@x.io</a>",
    'line break after the name' => "<a\nhref=\"/u\">see https://x.io/a</a>",
    'other tag that starts with a' => '<a href="/u"><abbr>x</abbr> ab@x.io</a>',
    'comment' => '<a href="/u"><!-- </a> --> ab@x.io</a>',
];
foreach ($same as $name => $source) {
    check($name, $unsafe->toInlineHtml($source), $source);
    check("$name, block", $unsafe->toHtml("x $source"), "<p>x $source</p>\n");
}

/* [source, inline HTML] */
$cases = [
    'emphasis' => ['<a href="/u">**ab@x.io**</a>', '<a href="/u"><strong>ab@x.io</strong></a>'],
    'quotes' => ['<a href="/u">"https://x.io/a"</a>', '<a href="/u">&quot;https://x.io/a&quot;</a>'],
    'before, between and after' => ['ab@x.io <a href="/u">x ab@x.io</a> ab@x.io <a href="/v">y https://x.io/a</a> https://x.io/a',
        "$mail <a href=\"/u\">x ab@x.io</a> $mail <a href=\"/v\">y https://x.io/a</a> $url"],
    /* These anchors are not links, or have no end. */
    'no href' => ['<a id="t">see https://x.io/a</a>', "<a id=\"t\">see $url</a>"],
    'other attribute that ends in href' => ['<a data-href="/u">see https://x.io/a</a>', "<a data-href=\"/u\">see $url</a>"],
    'other attribute that starts with href' => ['<a hreflang="en">see https://x.io/a</a>', "<a hreflang=\"en\">see $url</a>"],
    'href in a value after spaces' => ['<a title = "x href=y">see https://x.io/a</a>', "<a title = \"x href=y\">see $url</a>"],
    'href in a value' => ['<a title="x href=y">see https://x.io/a</a>', "<a title=\"x href=y\">see $url</a>"],
    'href as a value' => ['<a title=href>see https://x.io/a</a>', "<a title=href>see $url</a>"],
    'other tag' => ['<abbr href="/u">see https://x.io/a</abbr></a>', "<abbr href=\"/u\">see $url</abbr></a>"],
    'no end tag' => ['<a href="/u">see https://x.io/a', "<a href=\"/u\">see $url"],
    'other end tag' => ['<a href="/u">see https://x.io/a</abbr>', "<a href=\"/u\">see $url</abbr>"],
    'end tag only' => ['see https://x.io/a </a>', "see $url </a>"],
    'second anchor without href' => ['<a href="/u"><a id="t">see https://x.io/a</a>', "<a href=\"/u\"><a id=\"t\">see $url</a>"],
    'second anchor, self-closed' => ['<a href="/u"><a/>see https://x.io/a</a>', "<a href=\"/u\"><a/>see $url</a>"],
    'second end tag' => ['<a href="/u">x</a> https://x.io/a </a>', "<a href=\"/u\">x</a> $url </a>"],
    'tag in code' => ['`<a href="/u">` ab@x.io </a>', "<code>&lt;a href=&quot;/u&quot;&gt;</code> $mail </a>"],
    'tag in an image description' => ['![<a href="/u">](/i) ab@x.io</a>', '<' . "img src=\"/i\" alt=\"&lt;a href=&quot;/u&quot;&gt;\" /> $mail</a>"],
    'end tag in an image description' => ['<a href="/u">![</a>](/i) ab@x.io</a>', '<a href="/u"><' . 'img src="/i" alt="&lt;/a&gt;" /> ab@x.io</a>'],
    'Markdown link inside' => ['<a href="/u">[x](/v) ab@x.io</a>', '<a href="/u"><a href="/v">x</a> ab@x.io</a>'],
    'autolink inside' => ['<a href="/u"><ab@x.io> ab@x.io</a>', "<a href=\"/u\">$mail ab@x.io</a>"],
];
foreach ($cases as $name => [$source, $html]) {
    check($name, $unsafe->toInlineHtml($source), $html);
}

/* A tag that spans lines of a block quote, and table cells. */
check('block quote', $unsafe->toHtml("> x <a class=\"x\"\n> href=\"/u\">see https://x.io/a</a>\n"),
    "<blockquote>\n<p>x <a class=\"x\"\nhref=\"/u\">see https://x.io/a</a></p>\n</blockquote>\n");
check('quoted value on continuation line', $unsafe->toHtml("> x <a title=\n> \"x href=y\">see https://x.io/a</a>"),
    "<blockquote>\n<p>x <a title=\n\"x href=y\">see $url</a></p>\n</blockquote>\n");
check('table cells', $unsafe->toHtml("|a|b|\n|-|-|\n|<a href=\"/u\">x ab@x.io</a>|ab@x.io|\n"),
    "<table>\n<thead>\n<tr>\n<th>a</th>\n<th>b</th>\n</tr>\n</thead>\n<tbody>\n<tr>\n<td><a href=\"/u\">x ab@x.io</a></td>\n<td>$mail</td>\n</tr>\n</tbody>\n</table>\n");

/* Without unsafe the tags are text, so nothing nests. */
$source = '<a href="/u">Email ab@x.io</a>';
$safe = new Parser(new Options());
check('safe', $safe->toInlineHtml($source), "&lt;a href=&quot;/u&quot;&gt;Email $mail&lt;/a&gt;");
foreach (['unsafe' => [$unsafe, 0], 'safe' => [$safe, 1]] as $name => [$parser, $links]) {
    check("AST, $name", (string) substr_count(json_encode($parser->toAst($source)), '"type":"link"'), (string) $links);
    check("XML, $name", (string) substr_count($parser->toXml($source), '<link '), (string) $links);
}

/* An email address does not start right after an at sign. */
foreach (['ssh://u:p@ss@x.io/r', 'ssh://u:p@s@s@x.io/r', 'a@ab@x.io'] as $source) {
    check($source, $unsafe->toInlineHtml($source), $source);
}
check('email after another', $unsafe->toInlineHtml('a@b, ab@x.io'), "a@b, $mail");

echo $failed === 0 ? "OK\n" : "$failed failed\n";
?>
--EXPECT--
OK
