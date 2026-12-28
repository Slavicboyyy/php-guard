<?php
// tests/test_backtrace_log.php
//
// 1. guard.backtrace_log=1 appends the backtrace frame list to LOG lines
//    (the default deployment mode), not only to BLOCK lines.
// 2. Log timestamps are ISO-8601 UTC with millisecond precision.
// 3. Default guard.backtrace_log=0 keeps LOG lines frame-free.
//
// Requires:
//   -d guard.mode=log
//   -d guard.backtrace_log=1
//   -d guard.log_file=<temp>

$log_path = ini_get('guard.log_file');
if ($log_path === '' || $log_path === false) {
    fwrite(STDERR, "test: guard.log_file not set\n");
    exit(2);
}

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

exec("true backtrace-probe");   /* real binary: allowed call runs silently */

$log = @file_get_contents($log_path);
check('LOG line was written', is_string($log) && strlen($log) > 0);
check('LOG line carries a frame list (" >> ", escaped as \\x3e\\x3e)',
      is_string($log) && strpos($log, ' \x3e\x3e ') !== false);
check('timestamp is ISO-8601 UTC with milliseconds',
      is_string($log) &&
      preg_match('/^\\[\\d{4}-\\d{2}-\\d{2}T\\d{2}:\\d{2}:\\d{2}\\.\\d{3}Z\\]/',
                 $log) === 1);

/* Default off: a fresh process without backtrace_log must not log
 * frames on LOG lines.  Spawn it like the other tests do. */
$php_bin = PHP_BINARY;
$ext_path = false;
$maps = @file_get_contents('/proc/self/maps');
if ($maps !== false &&
    preg_match_all('~\\s(/[^\\s]+guard\\.so)\\s*$~m', $maps, $m)) {
    $ext_path = $m[1][0];
}
if ($ext_path !== false && file_exists($ext_path)) {
    $child_log = $log_path . '.child';
    @unlink($child_log);
    /* PHP < 7.4: proc_open() requires a string command (the argv-array
     * form is 7.4+).  Quote every argument and join — works on 7.0
     * through 8.x. */
    $cmd_argv = array(
        $php_bin,
        '-d', 'extension=' . $ext_path,
        '-d', 'guard.mode=log',
        '-d', 'guard.rules_file=',
        '-d', 'guard.log_file=' . $child_log,
        '-r', 'exec("true backtrace-probe-child");',
    );
    $cmd_str = '';
    foreach ($cmd_argv as $a) {
        $cmd_str .= escapeshellarg($a) . ' ';
    }
    $spec = array(1 => array('file', $child_log . '.out', 'w'),
                  2 => array('file', $child_log . '.out', 'w'));
    $proc = proc_open($cmd_str, $spec, $pipes);
    if (is_resource($proc)) {
        proc_close($proc);
        $child = @file_get_contents($child_log);
        check('default backtrace_log=0 logs no frames on LOG lines',
              is_string($child) &&
              strpos($child, '| exec |') !== false &&
              strpos($child, ' >> ') === false);
        @unlink($child_log);
        @unlink($child_log . '.out');
    } else {
        echo "SKIP: cannot spawn child process\n";
    }
} else {
    echo "SKIP: cannot locate loaded guard.so\n";
}

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
