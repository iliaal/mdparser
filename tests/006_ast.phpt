--TEST--
MdParser\Parser::toAst: nested-array AST output
--EXTENSIONS--
mdparser
--FILE--
<?php

$p = new MdParser\Parser();

// Heading with text child
$ast = $p->toAst("# Hello");
var_dump($ast['type']);
var_dump($ast['children'][0]['type']);
var_dump($ast['children'][0]['level']);
var_dump($ast['children'][0]['children'][0]['type']);
var_dump($ast['children'][0]['children'][0]['literal']);

// Paragraph with link
$ast = $p->toAst("visit [example](https://example.com \"the site\")");
$link = $ast['children'][0]['children'][1];
var_dump($link['type']);
var_dump($link['url']);
var_dump($link['title']);
var_dump($link['children'][0]['literal']);

// Code block with fence info
$ast = $p->toAst("```php\necho 1;\n```\n");
$code = $ast['children'][0];
var_dump($code['type']);
var_dump($code['info']);
var_dump($code['literal']);

// Ordered list
$ast = $p->toAst("1. one\n2. two\n");
$list = $ast['children'][0];
var_dump($list['type']);
var_dump($list['list_type']);
var_dump($list['list_start']);
var_dump($list['list_tight']);
var_dump($list['list_delim']);

// GFM table with alignments
$ast = $p->toAst("| a | b |\n|:--|--:|\n| 1 | 2 |\n");
$table = $ast['children'][0];
var_dump($table['type']);
var_dump($table['alignments']);
var_dump($table['children'][0]['type']); // table_header
var_dump($table['children'][1]['type']); // table_row
var_dump($table['children'][1]['is_header']);

// Tasklist items
$ast = $p->toAst("- [ ] todo\n- [x] done\n");
$items = $ast['children'][0]['children'];
var_dump($items[0]['type']);
var_dump($items[0]['checked']);
var_dump($items[1]['checked']);

// Source positions are not emitted: the md4c backend exposes no line/column
// info, so the sourcepos option is accepted but inert and AST nodes never
// carry start_line/start_column/end_line/end_column.
$sp = new MdParser\Parser(new MdParser\Options(sourcepos: true));
$ast = $sp->toAst("# hi\n");
var_dump(array_key_exists('start_line', $ast['children'][0]));
$ast = $p->toAst("# hi\n");
var_dump(array_key_exists('start_line', $ast['children'][0]));

// Thematic break: no fields, no children
$ast = $p->toAst("---\n");
$hr = $ast['children'][0];
var_dump($hr['type']);
var_dump(array_key_exists('children', $hr));

// Strikethrough
$ast = $p->toAst("before ~~strike~~ after");
$para = $ast['children'][0];
var_dump($para['children'][1]['type']);
var_dump($para['children'][1]['children'][0]['literal']);

// block_quote wraps its paragraph child
$ast = $p->toAst("> quoted\n");
$bq = $ast['children'][0];
var_dump($bq['type']);
var_dump($bq['children'][0]['type']);
var_dump($bq['children'][0]['children'][0]['literal']);

// html_block: raw HTML at block level, literal carries the full block
$ast = $p->toAst("<div>raw</div>\n");
$hb = $ast['children'][0];
var_dump($hb['type']);
var_dump($hb['literal']);

// html_inline: inline HTML fragments interleaved with text
$ast = $p->toAst("x <b>y</b> z");
$inlines = $ast['children'][0]['children'];
var_dump($inlines[1]['type']);
var_dump($inlines[1]['literal']);
var_dump($inlines[3]['type']);
var_dump($inlines[3]['literal']);

// softbreak: plain newline between inline text (no trailing spaces)
$ast = $p->toAst("line one\nline two");
var_dump($ast['children'][0]['children'][1]['type']);

// linebreak: two trailing spaces force a hard line break
$ast = $p->toAst("line one  \nline two");
var_dump($ast['children'][0]['children'][1]['type']);

// table_cell: child of a table_row inside a table
$ast = $p->toAst("| a | b |\n|---|---|\n| 1 | 2 |\n");
$cell = $ast['children'][0]['children'][0]['children'][0];
var_dump($cell['type']);
var_dump($cell['children'][0]['literal']);

// footnote_reference + footnote_definition (requires footnotes: true).
// The AST builder names these directly from md4c's callbacks, so
// consumers see stable type strings.
$fp = new MdParser\Parser(new MdParser\Options(footnotes: true));
$ast = $fp->toAst("here[^1]\n\n[^1]: the note\n");
$para = $ast['children'][0];
$ref = $para['children'][1];
var_dump($ref['type']);
var_dump($ref['literal']);
$def = $ast['children'][1];
var_dump($def['type']);
var_dump($def['literal']);
// md4c does not wrap a single-line footnote definition in a paragraph,
// so the note text is a direct child of footnote_definition.
var_dump($def['children'][0]['literal']);
// Tight list items hold their text directly; loose list items keep the
// paragraph wrapper. A block quote inside a tight item keeps its paragraph.
$ast = $p->toAst("- one\n- two\n");
var_dump($ast['children'][0]['children'][0]['children'][0]['type']);
$ast = $p->toAst("- [ ] todo\n");
var_dump($ast['children'][0]['children'][0]['children'][0]['type']);
$ast = $p->toAst("- one\n\n- two\n");
var_dump($ast['children'][0]['children'][0]['children'][0]['type']);
$ast = $p->toAst("- > q\n- r\n");
var_dump($ast['children'][0]['children'][0]['children'][0]['children'][0]['type']);
$ap = new MdParser\Parser(new MdParser\Options(admonitions: true));
$ast = $ap->toAst("- > [!NOTE]\n  > body\n- r\n");
var_dump($ast['children'][0]['children'][0]['children'][0]['children'][0]['type']);
?>
--EXPECT--
string(8) "document"
string(7) "heading"
int(1)
string(4) "text"
string(5) "Hello"
string(4) "link"
string(19) "https://example.com"
string(8) "the site"
string(7) "example"
string(10) "code_block"
string(3) "php"
string(8) "echo 1;
"
string(4) "list"
string(7) "ordered"
int(1)
bool(true)
string(6) "period"
string(5) "table"
array(2) {
  [0]=>
  string(4) "left"
  [1]=>
  string(5) "right"
}
string(12) "table_header"
string(9) "table_row"
bool(false)
string(8) "tasklist"
bool(false)
bool(true)
bool(false)
bool(false)
string(14) "thematic_break"
bool(false)
string(13) "strikethrough"
string(6) "strike"
string(11) "block_quote"
string(9) "paragraph"
string(6) "quoted"
string(10) "html_block"
string(15) "<div>raw</div>
"
string(11) "html_inline"
string(3) "<b>"
string(11) "html_inline"
string(4) "</b>"
string(9) "softbreak"
string(9) "linebreak"
string(10) "table_cell"
string(1) "a"
string(18) "footnote_reference"
string(1) "1"
string(19) "footnote_definition"
string(1) "1"
string(8) "the note"
string(4) "text"
string(4) "text"
string(9) "paragraph"
string(9) "paragraph"
string(9) "paragraph"
