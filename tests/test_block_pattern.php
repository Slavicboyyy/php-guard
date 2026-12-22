<?php
// Requires:
//   -d phpguard.mode=block_pattern
//   -d phpguard.rules_file=<pattern rules>
//   -d phpguard.whitelist_file=<whitelist>
$passed = 0; $failed = 0;
function check(string $desc, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

// 1) blocked by pattern rule
$thrown = false;
try { exec("echo-blocked"); }
catch (Throwable $e) { $thrown = true; }
check('exec("echo-blocked") is blocked by pattern rule', $thrown);

// 2) allowed by whitelist
$thrown = false; $out = []; $rc = -1;
try { exec("echo-allowed", $out, $rc); }
catch (Throwable $e) { $thrown = true; }
check('exec("echo-allowed") is allowed by whitelist', !$thrown && $rc === 0);

// 3) allowed — no matching rule
$thrown = false; $out = []; $rc = -1;
try { exec("echo-other", $out, $rc); }
catch (Throwable $e) { $thrown = true; }
check('exec("echo-other") is allowed (no matching rule)', !$thrown && $rc === 0);

// 4) system() blocked by ".*" rule
$thrown = false;
try { system("echo system-blocked"); }
catch (Throwable $e) { $thrown = true; }
check('system() is blocked by ".*" rule', $thrown);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);