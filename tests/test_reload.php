<?php
// Requires:
//   -d phpguard.mode=block_pattern
//   -d phpguard.rules_file=<path that this test may mutate>
$passed = 0; $failed = 0;
function check(string $desc, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$rules_path = ini_get('phpguard.rules_file');
if (!$rules_path) {
    echo "FAIL: phpguard.rules_file not set\n";
    exit(1);
}

// Phase 1: no rules → exec() should run
file_put_contents($rules_path, "");
phpguard_reload();

$thrown = false;
try { exec("anything"); }
catch (Throwable $e) { $thrown = true; }
check("After reload with empty rules, exec() is allowed", !$thrown);

// Phase 2: install ".*" rule, reload → exec() should be blocked
file_put_contents($rules_path, "exec .*\n");
phpguard_reload();

$thrown = false;
try { exec("anything"); }
catch (Throwable $e) { $thrown = true; }
check("After reload, new \".*\" rule blocks exec()", $thrown);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);