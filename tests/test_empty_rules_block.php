<?php
// Verifies the new fail-closed default: block_pattern with an empty rules
// file and no explicit empty_rules_action override must block everything.
//
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.rules_file=<file the test writes>
//   -d guard.policy_owner=<uid of the test user>
//   -d guard.policy_group=<gid of the test user>
//   and DO NOT set guard.empty_rules_action

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$rules_path = ini_get('guard.rules_file');
file_put_contents($rules_path, "");
guard_reload();

$thrown = false;
try { exec("echo hi"); } catch (Throwable $e) { $thrown = true; }

echo $thrown ? "PASS: empty rules block by default\n"
             : "FAIL: empty rules allowed by default\n";
exit($thrown ? 0 : 1);