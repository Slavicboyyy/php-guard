<?php
// Verifies the rules-file ownership check in guard_load_file().
//
// The workflow sets up the file ownership and passes guard.policy_owner /
// guard.policy_group on the command line:
//
//   GUARD_OWNER_TEST_EXPECT=allowed  file owned by policy_owner
//                                    → rules accepted → pattern rule blocks exec()
//   GUARD_OWNER_TEST_EXPECT=blocked  file NOT owned by policy_owner
//                                    → rules refused  → empty_rules_action=block
//                                                       blocks exec() via (no_rules)
//
// The test does not chown — non-root processes can't, and putting the
// chown in the workflow keeps the PHP process unprivileged so gdb
// crash detection works.

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$expect     = getenv('GUARD_OWNER_TEST_EXPECT');
$rules_path = ini_get('guard.rules_file');

if (!$rules_path || !is_readable($rules_path) || filesize($rules_path) === 0) {
    echo "FAIL: rules file empty or unreadable at " . var_export($rules_path, true) . "\n";
    exit(1);
}

$thrown = false;
$msg    = '';
try { exec("echo x"); } catch (Throwable $e) { $thrown = true; $msg = $e->getMessage(); }

// The exception message is "guard: exec() blocked by rule '<pattern>'".
// Pattern '.*' means the rules were accepted; '(no_rules)' means the
// empty-rules fallback fired because rules were refused.
$rule = '';
if ($thrown && preg_match("/blocked by rule '([^']*)'/", $msg, $m)) {
    $rule = $m[1];
}

if ($expect === 'allowed') {
    // Rules accepted → pattern rule '.*' fires.
    if ($thrown && $rule === '.*') {
        echo "PASS: matching-owner rules accepted (pattern rule fired)\n";
        exit(0);
    }
    echo "FAIL: matching-owner rules not accepted (thrown=" . ($thrown?1:0)
        . " rule=" . var_export($rule, true) . ")\n";
    exit(1);
}

if ($expect === 'blocked') {
    // Rules refused → (no_rules) fallback fires.
    if ($thrown && $rule === '(no_rules)') {
        echo "PASS: wrong-owner rules refused (fallback fired)\n";
        exit(0);
    }
    echo "FAIL: wrong-owner rules not refused (thrown=" . ($thrown?1:0)
        . " rule=" . var_export($rule, true) . ")\n";
    exit(1);
}

echo "FAIL: GUARD_OWNER_TEST_EXPECT must be 'allowed' or 'blocked'\n";
exit(1);