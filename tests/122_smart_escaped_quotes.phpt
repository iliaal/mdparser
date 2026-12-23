--TEST--
Smart punctuation keeps backslash-escaped quotes straight
--EXTENSIONS--
mdparser
--FILE--
<?php
$p = new MdParser\Parser(new MdParser\Options(smart: true));

foreach ([
    '\"not smart\" but "smart"',
    "5\\'10\\\"",
    'don\\\'t, don\'t',
    'an escaped backslash \\\\"',
    'then an escaped quote \\\\\\"',
    '**\"bold\"** and `code`"',
    '5\""nested"',
    "\"invalid UTF-8 \xFF\"",
    '[\"text\"](/u)',
    "first\n\\\"second",
] as $source) {
    $html = $p->toHtml($source);
    echo $html;
    if ($html !== '<p>' . $p->toInlineHtml($source) . "</p>\n") {
        echo "toInlineHtml() differs\n";
    }
}

echo (new MdParser\Parser)->toHtml('smart off: \"a\" "b"');
?>
--EXPECT--
<p>&quot;not smart&quot; but “smart”</p>
<p>5'10&quot;</p>
<p>don't, don’t</p>
<p>an escaped backslash \”</p>
<p>then an escaped quote \&quot;</p>
<p><strong>&quot;bold&quot;</strong> and <code>code</code>”</p>
<p>5&quot;“nested”</p>
<p>“invalid UTF-8 �”</p>
<p><a href="/u">&quot;text&quot;</a></p>
<p>first
&quot;second</p>
<p>smart off: &quot;a&quot; &quot;b&quot;</p>
