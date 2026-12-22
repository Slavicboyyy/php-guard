<?php

$passed = 0;
$failed = 0;
function check(string $desc, bool $ok): void
{
    global $passed, $failed;
    if ($ok) {
        echo "PASS: $desc\n";
        $passed++;
    } else {
        echo "FAIL: $desc\n";
        $failed++;
    }
}

$out = [];
$rc = 0;
exec("echo hello-phpguard", $out, $rc);
check("exec() is allowed in LOG mode", $rc === 0);
check("exec() produced expected output", trim(implode("\n", $out)) === "hello-phpguard");

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);