--TEST--
Multiline link definitions do not keep a paragraph open after their title
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(unsafe: true, tasklist: false));
foreach ([
    "[x]: /url\n\"multi\nline\"\n    code\n\n[x]\n",
    "[x]: /url \"multi\n    middle\n    line\"\n    code\n\n[x]\n",
    "[x]: /url\n    'multi\n    middle\n    line'\n2. [x]\n",
    "[x]: /url\n    (multi\n    middle\n    line)\n<i>\n*raw*\n\n[x]\n",
    "> [x]: /url\n> \"multi\n> line\"\n>     code\n\n[x]\n",
    "- [x]: /url\n  \"multi\n  line\"\n      code\n\n[x]\n",
    "[x]:\n    /url\n    \"title\"\n    code\n\n[x]\n",
    "[x\n    y]: /url\n    code\n\n[x y]\n",
    "[x]: /url\n[y]: /other\n    \"multi\n    line\"\n    code\n\n[x] [y]\n",
    "[x]: /url \"multi\n    \\\"middle\n    line\"\n    code\n\n[x]\n",
] as $source) {
    echo $p->toHtml($source), "---\n";
}
?>
--EXPECT--
<pre><code>code
</code></pre>
<p><a href="/url" title="multi
line">x</a></p>
---
<pre><code>code
</code></pre>
<p><a href="/url" title="multi
middle
line">x</a></p>
---
<ol start="2">
<li><a href="/url" title="multi
middle
line">x</a></li>
</ol>
---
<i>
*raw*
<p><a href="/url" title="multi
middle
line">x</a></p>
---
<blockquote>
<pre><code>code
</code></pre>
</blockquote>
<p><a href="/url" title="multi
line">x</a></p>
---
<ul>
<li>
<pre><code>code
</code></pre>
</li>
</ul>
<p><a href="/url" title="multi
line">x</a></p>
---
<pre><code>code
</code></pre>
<p><a href="/url" title="title">x</a></p>
---
<pre><code>code
</code></pre>
<p><a href="/url">x y</a></p>
---
<pre><code>code
</code></pre>
<p><a href="/url">x</a> <a href="/other" title="multi
line">y</a></p>
---
<pre><code>code
</code></pre>
<p><a href="/url" title="multi
&quot;middle
line">x</a></p>
---
