<?php
// Verifies that guard_load_file() refuses rules/whitelist files whose
// owner/group do not match guard.policy_owner/guard.policy_group.
//
// Runs its own child because guard.policy_owner is PHP_INI_SYSTEM.
//
// Requires the parent to be executed as a user with a different UID
// (typically root), so it can chown a file away from its own UID.
//
//   -d guard.mode=block_pattern
//   -d guard.rules_file=/tmp/<file this test controls>
//   -d guard.policy_owner=0
//   -d guard.policy_group=0

if (!function_exists('posix_geteuid')) {
    echo "SKIP: posix extension required\n";
    exit(0);
}
if (posix_geteuid() !== 0) {
    echo "SKIP: requires root to chown files away from the test user\n";
    exit(0);
}
if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$rules_path = ini_get('guard.rules_file');
$expect     = getenv('GUARD_OWNER_TEST_EXPECT'); // "blocked" or "allowed"

if ($expect === 'blocked') {
    // File is owned by uid 65534, guard expects uid 0.
    @chown($rules_path, 65534);
    @chgrp($rules_path, 65534);
    @chmod($rules_path, 0644);
} else {
    // File owned by root, matches guard.policy_owner=0.
    @chown($rules_path, 0);
    @chgrp($rules_path, 0);
    @chmod($rules_path, 0644);
}
file_put_contents($rules_path, "exec\t.*\n");

$thrown = false;
try { exec("echo x"); } catch (Throwable $e) { $thrown = true; }

if ($expect === 'blocked') {
    // Rules refused, empty_rules_action=block → exec must be blocked.
    echo $thrown ? "PASS: wrong-owner rules refused\n"
                 : "FAIL: wrong-owner rules were accepted\n";
    exit($thrown ? 0 : 1);
} else {
    // Rules accepted, rule matches → exec blocked by rule.
    echo $thrown ? "PASS: matching-owner rules accepted\n"
                 : "FAIL: matching-owner rules were rejected\n";
    exit($thrown ? 0 : 1);
}