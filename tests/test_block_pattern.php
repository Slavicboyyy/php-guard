<?php
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.rules_file=<path the test may write; must be owned by policy_owner>
//   -d guard.whitelist_file=<same>
//   -d guard.policy_owner=<uid of the test user>
//   -d guard.policy_group=<gid of the test user>
//   -d guard.empty_rules_action=block

$rules_path     = ini_get('guard.rules_file');
$whitelist_path = ini_get('guard.whitelist_file');

if ($rules_path === '' || $rules_path === false) {
    fwrite(STDERR, "test: guard.rules_file not set\n");
    exit(2);
}

/* Allowed-case commands are real, silent POSIX utilities ("true",
 * "false"): when the hook lets a call through it really executes, and a
 * fictional name would make the shell print "sh: 1: X: not found" into
 * the CI log.  Blocked-case names never reach the shell. */
file_put_contents($rules_path, "exec\techo-blocked\nsystem\t.*\n");
file_put_contents($whitelist_path, "exec\t^true$\n");

guard_reload();
$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$thrown = false;
try { exec("echo-blocked"); } catch (Throwable $e) { $thrown = true; }
check('exec("echo-blocked") is blocked by pattern rule', $thrown);

$thrown = false;
try { exec("true"); } catch (Throwable $e) { $thrown = true; }
check('exec("true") is allowed by whitelist', !$thrown);

$thrown = false;
try { exec("false"); } catch (Throwable $e) { $thrown = true; }
check('exec("false") is allowed (no matching rule)', !$thrown);

$thrown = false;
try { system("echo system-blocked"); } catch (Throwable $e) { $thrown = true; }
check('system() is blocked by ".*" rule', $thrown);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);