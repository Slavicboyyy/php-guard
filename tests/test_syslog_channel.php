<?php
// tests/test_syslog_channel.php
//
// guard.log_channel controls where guard lines go:
//   file   (default) - guard.log_file only (unchanged behaviour)
//   syslog           - no file writes; BLOCK events go to syslog instead
//   both             - file lines plus syslog BLOCK events
//
// The syslog delivery itself cannot be asserted portably (depends on
// journald/rsyslog); this test asserts the file-channel semantics.
//
// Requires:
//   -d guard.mode=log
//   -d guard.log_channel=syslog
//   -d guard.log_file=<temp>

$log_path = ini_get('guard.log_file');
if ($log_path === '' || $log_path === false) {
    fwrite(STDERR, "test: guard.log_file not set\n");
    exit(2);
}

$php_bin = PHP_BINARY;
$ext_path = false;
$maps = @file_get_contents('/proc/self/maps');
if ($maps !== false &&
    preg_match_all('~\s(/[^\s]+guard\.so)\s*$~m', $maps, $m)) {
    $ext_path = $m[1][0];
}
if ($ext_path === false || !file_exists($ext_path)) {
    fwrite(STDERR, "test: cannot locate loaded guard.so\n");
    exit(2);
}

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

function run_child($ext_path, $channel, $log_path)
{
    /* PHP < 7.4: proc_open() requires a string command (the argv-array
     * form is 7.4+).  Quote every argument and join — works on 7.0
     * through 8.x. */
    $cmd_argv = array(
        PHP_BINARY,
        '-d', 'extension=' . $ext_path,
        '-d', 'guard.mode=log',
        '-d', 'guard.rules_file=',
        '-d', 'guard.log_channel=' . $channel,
        '-d', 'guard.log_file=' . $log_path,
        '-r', 'exec("true channel-probe");',
    );
    $cmd_str = '';
    foreach ($cmd_argv as $a) {
        $cmd_str .= escapeshellarg($a) . ' ';
    }
    $spec = array(1 => array('file', $log_path . '.out', 'w'),
                  2 => array('file', $log_path . '.out', 'w'));
    $proc = proc_open($cmd_str, $spec, $pipes);
    if (is_resource($proc)) {
        proc_close($proc);
        return true;
    }
    return false;
}

/* 1. syslog channel: no file write. */
@unlink($log_path);
@unlink($log_path . '.out');
check('syslog channel: child ran', run_child($ext_path, 'syslog', $log_path));
check('syslog channel does not write the log file',
      !file_exists($log_path));

/* 2. file channel: written (default behaviour preserved). */
@unlink($log_path);
check('file channel: child ran', run_child($ext_path, 'file', $log_path));
$plain = @file_get_contents($log_path);
check('file channel writes the log line',
      strpos((string)$plain, '| exec |') !== false);

/* 3. both channel: file still written (syslog emit is best-effort). */
@unlink($log_path);
check('both channel: child ran', run_child($ext_path, 'both', $log_path));
$both = @file_get_contents($log_path);
check('both channel writes the log line too',
      strpos((string)$both, '| exec |') !== false);

@unlink($log_path);
@unlink($log_path . '.out');

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
