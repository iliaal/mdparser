--TEST--
Single-line link definitions do not keep a paragraph open
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(unsafe: true, tasklist: false));
foreach ([
    "[x]: /url\n2. item\n",
    "[x]: /url\n    code\n",
    "[x]: /url\n<i>\n*raw*\n",
    "[x]: /url\n[y]: /other\n2) [x] [y]\n",
    "> [x]: /url\n2. outside\n",
    "> [x]: /url\n    code\n",
    "> [x]: /url\n<i>\n*raw*\n",
    "- [x]: /url\n<i>\n*raw*\n",
    "[x]: /url \"title\"\n    \"code\"\n",
    "[x]: /url \"\"\n    \"code\"\n",
    "[x]: /url \"title\"\n    'code'\n",
    "[x]: /url \"title\"\n    (code)\n",
    "[x]: /url\n    \"title\"\n\n[x]\n",
    "[x]: /url\n\"multiline\ntitle\"\n\n[x]\n",
    "[x]: /url \"same line\"\n2. [x]\n",
    "[x]: /url trailing\n2. text\n",
    "- [x]: /url\n[y]: /other\n\"title\"\n2. item\n",
    "> [x]: /url\n[x\n]: /url\n2. item\n",
] as $source) {
    echo $p->toHtml($source), "---\n";
}
$source = "[x]: /url\n2. item\n";
echo $p->toAst($source)['children'][0]['type'], "\n";
echo str_contains($p->toXml($source), '<list type="ordered" start="2"') ? "XML list\n" : "wrong XML\n";
foreach ([
    "[x]: /url|foo\n---|---\n\n[x]\n" => true,
    "[x]: /url\ntext\n---|---\n" => false,
    "[x]: /url\na | b\n---|---|---\n" => false,
] as $source => $table) {
    var_dump(str_contains($p->toHtml($source), '<table>') === $table);
}
var_dump(str_ends_with($p->toHtml("[x]: /url|foo\n---|---\n\n[x]\n"), "<p>[x]</p>\n"));
?>
--EXPECT--
<ol start="2">
<li>item</li>
</ol>
---
<pre><code>code
</code></pre>
---
<i>
*raw*
---
<ol start="2">
<li><a href="/url">x</a> <a href="/other">y</a></li>
</ol>
---
<blockquote>
</blockquote>
<ol start="2">
<li>outside</li>
</ol>
---
<blockquote>
</blockquote>
<pre><code>code
</code></pre>
---
<blockquote>
</blockquote>
<i>
*raw*
---
<ul>
<li></li>
</ul>
<i>
*raw*
---
<pre><code>&quot;code&quot;
</code></pre>
---
<pre><code>&quot;code&quot;
</code></pre>
---
<pre><code>'code'
</code></pre>
---
<pre><code>(code)
</code></pre>
---
<p><a href="/url" title="title">x</a></p>
---
<p><a href="/url" title="multiline
title">x</a></p>
---
<ol start="2">
<li><a href="/url" title="same line">x</a></li>
</ol>
---
<p>[x]: /url trailing
2. text</p>
---
<ul>
<li></li>
</ul>
<ol start="2">
<li>item</li>
</ol>
---
<blockquote>
</blockquote>
<ol start="2">
<li>item</li>
</ol>
---
list
XML list
bool(true)
bool(true)
bool(true)
bool(true)
