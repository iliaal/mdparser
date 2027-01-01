--TEST--
AST attribute decoding and storage stop immediately on a queued OOM
--EXTENSIONS--
mdparser
--SKIPIF--
<?php
if (!is_readable('/proc/self/maps')) die('skip requires Linux procfs');
if (!function_exists('proc_open')) die('skip proc_open unavailable');
$module = null;
foreach (file('/proc/self/maps', FILE_IGNORE_NEW_LINES) as $mapping) {
    if (preg_match('~\s(/\S+/mdparser\.so)$~', $mapping, $match)) {
        $module = $match[1];
        break;
    }
}
if ($module === null) die('skip mdparser is not loaded as a shared module');
?>
--FILE--
<?php
$module = null;
foreach (file('/proc/self/maps', FILE_IGNORE_NEW_LINES) as $mapping) {
    if (preg_match('~\s(/\S+/mdparser\.so)$~', $mapping, $match)) {
        $module = $match[1];
        break;
    }
}
$env = getenv();
$env['USE_ZEND_ALLOC'] = '0';
$env['USE_TRACKED_ALLOC'] = '1';

$process = proc_open([PHP_BINARY, '-n', '-d', 'memory_hard_limit_percent=110', '-r',
    '$limit = ini_get("memory_hard_limit_percent");'
    . ' echo $limit === false ? "unsupported"'
    . ' : ($limit === "110" && memory_get_usage(true) > 0 ? "supported" : "broken");'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
$out = stream_get_contents($pipes[1]);
$err = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
$rc = proc_close($process);
if ($rc !== 0 || !in_array($out, ['supported', 'unsupported'], true)) {
    die("FAIL: allocator capability probe (rc=$rc)\n$out$err\n");
}
$supported = $out === 'supported';

/* The tracked allocator measures actual allocations rather than 2 MiB
 * heap chunks. The decoded NUL expansion queues an OOM before the AST
 * copies the decoded bytes. The plain title skips decoding and queues
 * an OOM during storage, before the preceding text is materialized. */
$child = <<<'PHP'
[$_, $kind, $limited] = $argv;
$n = 65536;
$piece = $kind === 'plain title' ? "x" : "\0";
$s = str_repeat($piece, $n);
$src = match ($kind) {
    'link destination' => "x [a](<" . $s . ">)",
    'link title' => "x [a](/u \"" . $s . "\")",
    'image destination' => "x ![a](<" . $s . ">)",
    'image title' => "x ![a](/u \"" . $s . "\")",
    'fence info' => "\n```" . $s . "\ncode\n```\n",
    'plain title' => str_repeat("p", 262144) . " [a](/u \"" . $s . "\")",
};
unset($s);
$p = new MdParser\Parser;
if ($limited === '1') {
    register_shutdown_function(static function () use ($p) {
        ini_set('memory_limit', '-1');
        $tree = $p->toAst('ok [a](/u "t")');
        $link = $tree['children'][0]['children'][1];
        echo "\nshutdown ", $link['url'] === '/u' && $link['title'] === 't' ? "ok\n" : "bad\n";
    });
    $margin = $kind === 'plain title' ? 32768 : 98304;
    $limit = memory_get_usage(true) + $margin;
    if (ini_set('memory_limit', (string) $limit) === false) exit(42);
}
echo "render-ready\n";
$tree = $p->toAst($src);
$node = $kind === 'fence info' ? $tree['children'][0] : $tree['children'][0]['children'][1];
$field = match ($kind) {
    'fence info' => 'info',
    'link title', 'image title', 'plain title' => 'title',
    default => 'url',
};
$expected = $kind === 'plain title' ? "x" : "\xef\xbf\xbd";
echo $node[$field] === str_repeat($expected, $n) ? "matched\n" : "mismatch\n";
PHP;

function runChild(string $module, array $env, string $child, string $kind, bool $limited): array {
    $process = proc_open([
        PHP_BINARY, '-n', '-d', "extension={$module}", '-d', 'memory_limit=-1',
        '-d', 'memory_hard_limit_percent=110', '-r', $child, '--',
        $kind, $limited ? '1' : '0',
    ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return [proc_close($process), $stdout, $stderr];
}

$kinds = ['link destination', 'link title', 'image destination', 'image title',
          'fence info', 'plain title'];
foreach ($kinds as $kind) {
    [$rc, $out, $err] = runChild($module, $env, $child, $kind, false);
    echo $rc === 0 && $out === "render-ready\nmatched\n"
        ? "OK: $kind control\n"
        : "FAIL: $kind control (rc=$rc)\n$out$err\n";
}

/* On older engines the deferred path cannot run, but the unrestricted
 * controls above still exercise the actual attribute layouts. */
if (!$supported) {
    echo "Not applicable: engine predates deferred memory-limit errors\n";
    return;
}
foreach ($kinds as $kind) {
    [$rc, $out, $err] = runChild($module, $env, $child, $kind, true);
    $ok = $rc === 255 && str_contains($out, "render-ready\n")
        && str_contains($out . $err, 'Allowed memory size')
        && str_contains($out, "shutdown ok\n") && !str_contains($out, "matched\n");
    echo $ok ? "OK: $kind OOM\n" : "FAIL: $kind OOM (rc=$rc)\n$out$err\n";
}
?>
--EXPECTREGEX--
OK: link destination control
OK: link title control
OK: image destination control
OK: image title control
OK: fence info control
OK: plain title control
(?:OK: link destination OOM
OK: link title OOM
OK: image destination OOM
OK: image title OOM
OK: fence info OOM
OK: plain title OOM|Not applicable: engine predates deferred memory-limit errors)
