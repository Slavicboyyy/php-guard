<?php
// tests/test_include_hook.php
//
// Log-only visibility hooks:
//  - guard.include_hook=1: include/require of attacker-controlled paths
//    (stream wrappers php://filter, /tmp staging, ...) is recorded in the
//    guard log.  Never blocks; runs on top of mode=log.
//  - guard.error_log_hook=1: error_log() calls are recorded.  Never blocks.
//
// Requires:
//   -d guard.mode=log
//   -d guard.include_hook=1
//   -d guard.error_log_hook=1
//   -d guard.allow_runtime_reload=1
//   -d guard.log_file=<temp>
//   -d guard.policy_owner=<uid of the test user> (same for group)

$rules_path     = ini_get('guard.rules_file');
$whitelist_path = ini_get('guard.whitelist_file');
$log_path       = ini_get('guard.log_file');

if ($rules_path === '' || $rules_path === false) {
    fwrite(STDERR, "test: guard.rules_file not set\n");
    exit(2);
}

/* Work dir OUTSIDE the system temp dir: every path under /tmp/ trips
 * the built-in indicator, and the rule-only cases must not. */
$work = __DIR__ . '/guard-include-work-' . getmypid();
$staged = sys_get_temp_dir() . '/guard-include-staged-' . getmypid() . '.php';
@mkdir($work . '/guarded', 0755, true);
file_put_contents($work . '/guarded/inside.php',
                  "<?php echo 'guarded-ok';\n");
file_put_contents($work . '/plain.php', "<?php echo 'plain-ok';\n");
file_put_contents($staged, "<?php echo 'staged-ok';\n");

/* One include rule ("guarded/") plus the built-in indicators. */
file_put_contents($rules_path,
    "include\t(^|/)guarded/\n");
file_put_contents($whitelist_path, "");

guard_reload();

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

/* 1. include of a path matching an "include" rule is logged with the
 *    rule text (no indicator needed). */
ob_start();
require $work . '/guarded/inside.php';
ob_end_clean();
$log = file_get_contents($log_path);
check('include matching an include rule is logged with the rule text',
      strpos($log, '| include | ' . $work . '/guarded/inside.php |') !== false);

/* 2. include of a /tmp-staged file is logged via the built-in indicator,
 *    even though no rule matches. */
ob_start();
require $staged;
ob_end_clean();
$log = file_get_contents($log_path);
check('include from /tmp staging path is logged with the indicator',
      strpos($log, '| include | ' . $staged . ' |') !== false &&
      strpos($log, '(include_indicator:/tmp/)') !== false);

/* 3. plain include (no indicator, no rule match) is NOT logged.
 *    Only assertable when the test directory itself does not trip a
 *    built-in indicator (a checkout under /tmp/ would). */
$work_hits_indicator = strpos($work, '/tmp/') !== false ||
                       strpos($work, '://') !== false ||
                       strpos($work, '/dev/shm') !== false ||
                       strpos($work, '/proc/') !== false;
if ($work_hits_indicator) {
    echo "SKIP: benign include not logged (test dir trips an indicator)\n";
} else {
    ob_start();
    require $work . '/plain.php';
    ob_end_clean();
    $log2 = file_get_contents($log_path);
    check('benign include is not logged',
          strpos($log2, '| include | ' . $work . '/plain.php |') === false);
}

/* 4. includes never block, even in blocking modes is out of scope here
 *    (log-only by construction); sanity: the require above worked. */

/* 5. error_log() is recorded when guard.error_log_hook=1. */
@error_log('include-hook-test', 3, $work . '/err.txt');
$log3 = file_get_contents($log_path);
check('error_log() call is logged',
      strpos($log3, '| error_log | include-hook-test, 3, ') !== false);

@unlink($work . '/guarded/inside.php');
@unlink($work . '/plain.php');
@unlink($staged);
@unlink($work . '/err.txt');
@rmdir($work . '/guarded');
@rmdir($work);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
