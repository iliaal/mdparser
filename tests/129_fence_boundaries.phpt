--TEST--
Text after an unclosed code fence in a list or quote, and tabs around the info string
--EXTENSIONS--
mdparser
--FILE--
<?php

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

/* The container ends, so its code block ends too, and the next line is parsed
 * from its first character. [opening fence, next lines, their HTML] */
$after = [
    'fence with a language' => ['```', "``` js\nz\n```\n", "<pre><code class=\"language-js\">z\n</code></pre>\n"],
    'tilde fence with a language' => ['~~~', "~~~js\nz\n~~~\n", "<pre><code class=\"language-js\">z\n</code></pre>\n"],
    'longer fence with a language' => ['```', "```` js\nz\n````\n", "<pre><code class=\"language-js\">z\n</code></pre>\n"],
    'shorter fence' => ['````', "```\nz\n```\n", "<pre><code>z\n</code></pre>\n"],
    'lone backtick' => ['```', "`\nz\n", "<p>`\nz</p>\n"],
    'backtick at the end' => ['```', '`', "<p>`</p>\n"],
    'two backticks' => ['```', "``\n", "<p>``</p>\n"],
    'backtick, CRLF' => ['```', "`\r\nz\r\n", "<p>`\nz</p>\n"],
    'backtick before a list mark' => ['```', "`- a`\n", "<p><code>- a</code></p>\n"],
    'backticks before a heading mark' => ['```', "``# h``\n", "<p><code># h</code></p>\n"],
    'tildes before a quote mark' => ['~~~', "~~> a~~\n", "<p><del>&gt; a</del></p>\n"],
    'code span' => ['```', "`x` y\n", "<p><code>x</code> y</p>\n"],
    'other fence character' => ['```', "~~~ js\nz\n~~~\n", "<pre><code class=\"language-js\">z\n</code></pre>\n"],
    'indented fence' => ['```', "    ``` js\n", "<pre><code>``` js\n</code></pre>\n"],
    /* md4c takes a bare fence there as the closing one; cmark opens a new block. */
    'bare fence' => ['```', "```\nz\n", "<p>z</p>\n"],
];
$code = "<pre><code>c\n</code></pre>\n";
foreach ($after as $name => [$fence, $source, $html]) {
    check("$name after quote", $parser->toHtml("> $fence\n> c\n$source"), "<blockquote>\n$code</blockquote>\n$html");
    if ($name !== 'indented fence') {
        check("$name after list", $parser->toHtml("- $fence\n  c\n$source"), "<ul>\n<li>\n$code</li>\n</ul>\n$html");
        check("$name after nested list", $parser->toHtml("> 1. $fence\n>    c\n$source"), "<blockquote>\n<ol>\n<li>\n$code</li>\n</ol>\n</blockquote>\n$html");
    }
}

/* Inside the same container such lines stay code. */
foreach (['', '> ', '- '] as $mark) {
    $rest = $mark === '- ' ? '  ' : $mark;
    $got = $parser->toHtml("$mark```\n$rest`\n$rest`` # h\n$rest``` js\n$rest```\n");
    check("inside \"$mark\"", (string) (int) str_contains($got, "<pre><code>`\n`` # h\n``` js\n</code></pre>\n"), '1');
}

/* The info string loses spaces and tabs at both ends. [html class, info] */
$infos = [
    "\tphp" => ['php', 'php'],
    " \t php" => ['php', 'php'],
    "php\t" => ['php', 'php'],
    "\tphp \t " => ['php', 'php'],
    "\tphp\tx=1\t" => ['php', "php\tx=1"],
    ' php ' => ['php', 'php'],
    "\t" => [null, null],
    " \t " => [null, null],
];
foreach ($infos as $info => [$class, $want]) {
    foreach (['```', '~~~'] as $fence) {
        $source = "$fence$info\nz\n$fence\n";
        $name = json_encode("$fence$info");
        check($name, $parser->toHtml($source), '<pre><code' . ($class === null ? '' : " class=\"language-$class\"") . ">z\n</code></pre>\n");
        check("$name AST", json_encode($parser->toAst($source)['children'][0]['info']), json_encode($want ?? ''));
        $xml = preg_match('~ info="([^"]*)"~', $parser->toXml($source), $m) ? html_entity_decode($m[1]) : null;
        check("$name XML", json_encode($xml), json_encode($want));
    }
}
check('no newline', $parser->toHtml("```\tphp"), "<pre><code class=\"language-php\"></code></pre>\n");

echo $failed === 0 ? "OK\n" : "$failed failed\n";

?>
--EXPECT--
OK
