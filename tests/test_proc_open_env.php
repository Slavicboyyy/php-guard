<?php
// tests/test_proc_open_env.php
//
// String keys of array arguments (proc_open()/pcntl_exec() env maps) must
// render as key=value so rules can match the variable NAME:
//     proc_open($cmd, $spec, $pipes, null, ['LD_PRELOAD' => $evil])
// must be blockable by a rule matching "LD_PRELOAD=".
//
// Requires:
//   -d guard.mode=block_pattern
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

file_put_contents($rules_path,
    "# env-map keys must be visible to rules\n" .
    "*\t(^|[[:space:]\\[])(LD_PRELOAD|LD_LIBRARY_PATH|BASH_ENV)=\n");
file_put_contents($whitelist_path, "");

guard_reload();

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

/* 1. proc_open() with an env array carrying LD_PRELOAD must be blocked. */
$thrown = false;
try {
    $pipes = array();
    $spec = array(
        0 => array('pipe', 'r'),
        1 => array('pipe', 'w'),
        2 => array('pipe', 'w'),
    );
    proc_open('/bin/true', $spec, $pipes, null,
              array('LD_PRELOAD' => '/tmp/evil' . mt_rand() . '.so'));
} catch (Throwable $e) {
    $thrown = true;
}
check('proc_open() with LD_PRELOAD env entry is blocked by the pattern rule', $thrown);

/* 2. proc_open() with a benign env array must stay allowed. */
$allowed = false;
$pipes = array();
$spec = array(
    0 => array('pipe', 'r'),
    1 => array('pipe', 'w'),
    2 => array('pipe', 'w'),
);
$proc = @proc_open('/bin/true', $spec, $pipes, null,
                   array('PATH' => '/usr/bin:/bin'));
if (is_resource($proc)) {
    $allowed = true;
    proc_close($proc);
}
check('proc_open() with benign PATH env entry is allowed', $allowed);

/* 3. The log line must contain the key=value rendering. */
$log = @file_get_contents($log_path);
check('log captures the env key as LD_PRELOAD=',
      is_string($log) && strpos($log, 'LD_PRELOAD=/tmp/evil') !== false);
check('log captures the benign key as PATH=',
      is_string($log) && strpos($log, 'PATH=/usr/bin:/bin') !== false);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
