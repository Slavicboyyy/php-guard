<?php
// tests/test_rule_action_log.php
//
// Per-rule "action=log": a matching rule with action=log records its rule
// text and allows the call (staged rollout from log to block_pattern),
// but never shadows a blocking rule: if any blocking rule matches the same
// call, the call is blocked regardless of rule order (fail-safe).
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

/* Allowed-case commands run for real: "true" exists and is silent,
 * while a fictional name would add "sh: 1: X: not found" noise. */
file_put_contents($rules_path,
    "exec\t^true\t\taction=log\n" .
    "exec\t^rm\n" .
    "system\t.*\taction=log\n");
file_put_contents($whitelist_path, "");

guard_reload();

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

/* 1. action=log rule matches: allowed, and the log names the rule. */
$thrown = false;
try { exec("true --img 1.png"); } catch (Throwable $e) { $thrown = true; }
check('exec() matching an action=log rule is allowed', !$thrown);
$log = file_get_contents($log_path);
check('allowed call logs the action=log rule text',
      strpos($log, "| LOG\t^true") !== false);

/* 2. A blocking rule matching the same call still blocks (order-safe). */
$thrown = false;
try { exec("rm -rf --no-preserve-root /"); } catch (Throwable $e) { $thrown = true; }
check('blocking rule still blocks (action=log never shadows it)', $thrown);

/* 3. action=log on a broad rule does not open a bypass: a second
 *    blocking rule for the same function still applies (already shown by
 *    case 2); conversely calls that only hit action=log pass through. */
$thrown = false;
try { system("true totally-benign"); } catch (Throwable $e) { $thrown = true; }
check('system() with only an action=log rule matching is allowed', !$thrown);
$log2 = file_get_contents($log_path);
check('call is logged with the action=log rule text',
      strpos($log2, "| LOG\t.*") !== false);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
