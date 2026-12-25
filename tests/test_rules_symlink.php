<?php
// Verifies that a symlinked rules file is refused (O_NOFOLLOW).
//
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.rules_file=<symlink the test creates>
//   -d guard.policy_owner=*
//   -d guard.policy_group=*
//   -d guard.empty_rules_action=block

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$rules_path = ini_get('guard.rules_file');
$target     = $rules_path . '.real';

@unlink($rules_path);
@unlink($target);
file_put_contents($target, "exec\t.*\n");
if (!@symlink($target, $rules_path)) {
    echo "SKIP: symlink() unavailable\n";
    exit(0);
}

guard_reload();

$thrown = false;
try { exec("echo hi"); } catch (Throwable $e) { $thrown = true; }

// Rules were refused via ELOOP, rules_count=0, empty_rules_action=block.
echo $thrown ? "PASS: symlinked rules file refused\n"
             : "FAIL: symlinked rules file was accepted\n";
@unlink($rules_path);
@unlink($target);
exit($thrown ? 0 : 1);