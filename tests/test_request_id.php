<?php
// tests/test_request_id.php
//
// request_id format: <boot16>-<rnd16>-<pid>-<ns>-<counter> where <boot16>
// is the first 16 hex chars of /proc/sys/kernel/random/boot_id (unique per
// host-boot: two hosts or two boots can never produce the same id even
// on the degraded randomness fallback), <rnd16> is 64 fresh random bits,
// and both requests of the same process share the id.
//
// Requires:
//   -d guard.mode=log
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

exec("true rid-a");   /* real binary: silent */
exec("true rid-b");   /* real binary: silent */

$log = @file_get_contents($log_path);
$rids = array();
$boot = '';
foreach (explode("\n", (string)$log) as $l) {
    if (strpos($l, '| exec |') !== false) {
        $parts = explode(' | ', $l);
        if (count($parts) >= 3) {
            $rids[] = $parts[2];
        }
    }
}

check('two exec log lines found', count($rids) === 2);
if (count($rids) === 2) {
    check('both lines of one request share the request_id',
          $rids[0] === $rids[1]);
    check('request_id has the boot-random-pid-ns-counter shape',
          preg_match('/^[0-9a-f]{16}-[0-9a-f]{16}-[0-9]+-[0-9]+-[0-9]+$/',
                     $rids[0]) === 1);
    $boot = @file_get_contents('/proc/sys/kernel/random/boot_id');
    $boot = str_replace('-', '', (string)$boot);
    check('boot segment matches /proc/sys/kernel/random/boot_id',
          strlen($boot) >= 16 && strpos($rids[0], substr($boot, 0, 16)) === 0);
}

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
