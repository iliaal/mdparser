--TEST--
Heading slug expansion and duplicate suffix allocation stop on queued OOM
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

/* Invalid bytes expand to percent escapes in a slug when UTF-8 validation
 * is disabled. The larger repeated heading reaches the heap-backed suffix
 * candidate after slugification. */
$child = <<<'PHP'
[$_, $kind, $limited] = $argv;
$n = $kind === 'single' ? 65536 : 262144;
$word = str_repeat("\xff", $n);
$src = match ($kind) {
    'single' => "# $word\n",
    'duplicate' => "# $word\n\n# $word\n",
    'collision' => "# $word-1\n\n# $word\n\n# $word\n",
};
unset($word);
$p = new MdParser\Parser(new MdParser\Options(headingAnchors: true, validateUtf8: false));
register_shutdown_function(static function () use ($p) {
    ini_set('memory_limit', '-1');
    echo "\nshutdown:", $p->toHtml("# ok\n") === "<h1 id=\"user-content-ok\">ok</h1>\n"
        ? 'ok' : 'bad', "\n";
});
if ($limited === '1') {
    $margin = match ($kind) {
        'single' => 409600,
        'duplicate' => 3440640,
        'collision' => 2228224,
    };
    if (ini_set('memory_limit', (string)(memory_get_usage(true) + $margin)) === false) exit(42);
}
echo "ready\n";
$html = $p->toHtml($src);
$word = str_repeat("\xff", $n);
$slug = str_repeat('%ff', $n);
$heading = static fn($suffix, $body) => '<h1 id="user-content-' . $slug . $suffix . '">'
    . $word . $body . "</h1>\n";
$expected = match ($kind) {
    'single' => $heading('', ''),
    'duplicate' => $heading('', '') . $heading('-1', ''),
    'collision' => $heading('-1', '-1') . $heading('', '') . $heading('-2', ''),
};
echo $html === $expected ? "matched\n" : "mismatch\n";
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

$kinds = ['single', 'duplicate', 'collision'];
foreach ($kinds as $kind) {
    [$rc, $out, $err] = runChild($module, $env, $child, $kind, false);
    echo $rc === 0 && $out === "ready\nmatched\n\nshutdown:ok\n"
        ? "OK: $kind control\n"
        : "FAIL: $kind control (rc=$rc)\n$out$err\n";
}
if (!$supported) {
    echo "Not applicable: engine predates deferred memory-limit errors\n";
    return;
}
foreach ($kinds as $kind) {
    [$rc, $out, $err] = runChild($module, $env, $child, $kind, true);
    $ok = $rc === 255 && str_contains($out, "ready\n")
        && str_contains($out . $err, 'Allowed memory size')
        && str_contains($out, "shutdown:ok\n") && !str_contains($out, "matched\n");
    echo $ok ? "OK: $kind OOM\n" : "FAIL: $kind OOM (rc=$rc)\n$out$err\n";
}
?>
--EXPECTREGEX--
OK: single control
OK: duplicate control
OK: collision control
(?:OK: single OOM
OK: duplicate OOM
OK: collision OOM|Not applicable: engine predates deferred memory-limit errors)
