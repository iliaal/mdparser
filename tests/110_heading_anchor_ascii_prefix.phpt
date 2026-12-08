--TEST--
Heading anchors preserve byte output across ASCII and UTF-8 slug runs
--EXTENSIONS--
mdparser
--FILE--
<?php
$m = "# --- API_v2: Read/Write + Fetch [01]! -\n"
    . "# - Prefix -- Café WORLD -- End -\n"
    . "# 日本語 -- API_v2, Again!\n"
    . "# A - café\n# A-café\n"
    . "# !!!\n# Fresh Start\n";
$p = new MdParser\Parser(new MdParser\Options(headingAnchors: true));
echo $p->toHtml($m);
--EXPECT--
<h1 id="user-content-api_v2-readwrite-fetch-01">--- API_v2: Read/Write + Fetch [01]! -</h1>
<h1 id="user-content-prefix-café-world-end">- Prefix -- Café WORLD -- End -</h1>
<h1 id="user-content-日本語-api_v2-again">日本語 -- API_v2, Again!</h1>
<h1 id="user-content-a-café">A - café</h1>
<h1 id="user-content-a-café-1">A-café</h1>
<h1>!!!</h1>
<h1 id="user-content-fresh-start">Fresh Start</h1>
