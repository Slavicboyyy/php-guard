<?php
// tests/test_log_rotation.php
//
// The cached log fd must pick up logrotate-style rotation: when the log
// path is replaced by a new file (create-style rotation), writes resume
// into the NEW file after the (<= 1 s) revalidation window, and the
// pre-rotation line stays in the old file.
//
// Requires:
//   -d guard.mode=log
//   -d guard.log_file=<temp>

$log_path = ini_get('guard.log_file');
if ($log_path === '' || $log_path === false) {
    fwrite(STDERR, "test: guard.log_file not set\n");
    exit(2);
}

$rotated = $log_path . '.rotated';

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

/* 1. First write goes to the log file. */
exec("true rotation-before");   /* real binary: silent */
$first = @file_get_contents($log_path);
check('first write lands in the log file',
      strpos((string)$first, 'rotation-before') !== false);

/* 2. Rotate: rename the live file away and create a fresh one. */
rename($log_path, $rotated);
touch($log_path);

/* The revalidation is at most once per second; give it a window. */
sleep(2);

/* 3. Next write must go to the NEW file (in-place fd would keep writing
 *    into the renamed one). */
exec("true rotation-after");    /* real binary: silent */

$old = @file_get_contents($rotated);
$new = @file_get_contents($log_path);
check('post-rotation write lands in the NEW file',
      strpos((string)$new, 'rotation-after') !== false);
check('pre-rotation line stays in the rotated file',
      strpos((string)$old, 'rotation-before') !== false);
check('post-rotation write does NOT land in the rotated file',
      strpos((string)$old, 'rotation-after') === false);

@unlink($rotated);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
