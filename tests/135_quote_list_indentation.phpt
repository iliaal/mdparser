--TEST--
Only one optional space after a quote marker belongs to the quote prefix
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser;
echo $p->toHtml(">   -\n>       code\n");
echo $p->toHtml(">   - item\n>\n>       code\n");
var_dump($p->toHtml(">\t-\n>\t    code\n") === "<blockquote>\n<ul>\n<li>code</li>\n</ul>\n</blockquote>\n");
var_dump($p->toHtml(">   -\n>         code\n") === "<blockquote>\n<ul>\n<li>\n<pre><code>code\n</code></pre>\n</li>\n</ul>\n</blockquote>\n");
var_dump($p->toHtml(">   ```\n>   x\n>   ```\n") === "<blockquote>\n<pre><code>x\n</code></pre>\n</blockquote>\n");
for ($spaces = 1; $spaces <= 4; $spaces++) {
    $head = '>' . str_repeat(' ', $spaces) . "- item\n>\n>";
    $text = $head . str_repeat(' ', $spaces + 4) . "text\n";
    $code = $head . str_repeat(' ', $spaces + 6) . "text\n";
    var_dump($p->toHtml($text) === "<blockquote>\n<ul>\n<li>\n<p>item</p>\n<p>text</p>\n</li>\n</ul>\n</blockquote>\n");
    var_dump($p->toHtml($code) === "<blockquote>\n<ul>\n<li>\n<p>item</p>\n<pre><code>text\n</code></pre>\n</li>\n</ul>\n</blockquote>\n");
    var_dump($p->toAst($text)['children'][0]['children'][0]['children'][0]['children'][1]['type'] === 'paragraph');
    var_dump(!str_contains($p->toXml($text), '<code_block'));
}
?>
--EXPECT--
<blockquote>
<ul>
<li>code</li>
</ul>
</blockquote>
<blockquote>
<ul>
<li>
<p>item</p>
<p>code</p>
</li>
</ul>
</blockquote>
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
bool(true)
