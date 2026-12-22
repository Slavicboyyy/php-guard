<?php
$passed = 0; $failed = 0;
function check(string $desc, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$out = []; $rc = 0;
exec("echo none-mode", $out, $rc);
check("exec() is allowed when mode=none",  $rc === 0);
check("exec() output works in none mode",  trim(implode("\n", $out)) === "none-mode");

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);