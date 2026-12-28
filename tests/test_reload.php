<?php
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.empty_rules_action=allow
//   -d guard.rules_file=<path that this test may mutate>
//   -d guard.allow_runtime_reload=1
//   -d guard.policy_owner=<uid of the test user>
//   -d guard.policy_group=<gid of the test user>

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$rules_path = ini_get('guard.rules_file');
if (!$rules_path) {
    echo "FAIL: guard.rules_file not set\n";
    exit(1);
}

// Phase 1: empty rules file, reload → exec() runs because the test
// explicitly enables the legacy "allow empty" behavior.
file_put_contents($rules_path, "");
if (!guard_reload()) {
    echo "FAIL: guard_reload() returned false in phase 1\n";
    exit(1);
}

/* "true"/"echo" really execute when allowed — fictional names would
 * add "sh: 1: X: not found" noise to the CI log. */
$thrown = false;
try { exec("true"); }
catch (Throwable $e) { $thrown = true; }
check("After reload with empty rules (empty_rules_action=allow), exec() is allowed",
      !$thrown);

// Phase 2: install ".*" rule, reload → exec() must be blocked.
file_put_contents($rules_path, "exec\t.*\n");
guard_reload();

$thrown = false;
try { exec("anything-at-all"); }
catch (Throwable $e) { $thrown = true; }
check("After reload, new \".*\" rule blocks exec()", $thrown);

// Phase 3: revert to empty, reload with default block semantics not
// available in this process, so just verify removing rules unblocks.
file_put_contents($rules_path, "exec\t^never-matches$\n");
guard_reload();

$thrown = false;
try { exec("echo still-ok"); }
catch (Throwable $e) { $thrown = true; }
check("After reload with non-matching rule, exec() is allowed", !$thrown);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);