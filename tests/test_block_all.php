<?php
$passed = 0; $failed = 0;
function check(string $desc, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$thrown = false; $msg = "";
try {
    $out = []; $rc = 0;
    exec("echo blocked-test", $out, $rc);
} catch (Throwable $e) {
    $thrown = true;
    $msg    = $e->getMessage();
}

check("exec() is blocked in BLOCK_ALL mode",       $thrown);
check("BLOCK_ALL error message contains phpguard", $thrown && stripos($msg, "phpguard") !== false);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);