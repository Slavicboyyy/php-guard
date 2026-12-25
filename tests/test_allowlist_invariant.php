<?php
// Verifies the allowlist invariant under block_all + anchored whitelist.
//
// When guard.mode=block_all and the whitelist contains ^echo hi$, the
// effective argument to exec() must match that regex exactly.  PHP-level
// obfuscation (concatenation, base64_decode, chr) is resolved by PHP
// BEFORE the hook runs, so those calls produce the whitelisted string
// and are ALLOWED.  Shell-level tricks (${IFS}, backslash escapes,
// embedded newlines) survive into the hook argument, do not match the
// anchored whitelist, and are BLOCKED.
//
// Preconditions:
//   -d guard.mode=block_all
//   -d guard.whitelist_file=<file this test writes>
//   -d guard.allow_runtime_reload=1
//   -d guard.policy_owner=<uid>
//   -d guard.policy_group=<gid>
//
// Requires the guard_check_block() fix that honours whitelist in
// BLOCK_ALL mode.  Without that fix every case is blocked by (block_all)
// and the "allowed" assertions fail.

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$wl_path = ini_get('guard.whitelist_file');
if (!$wl_path) {
    echo "FAIL: guard.whitelist_file not set\n";
    exit(1);
}

file_put_contents($wl_path, "exec\t^echo hi$\n");
guard_reload();

$passed = 0;
$failed = 0;
function check(string $desc, bool $ok): void {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

function is_blocked(callable $fn): bool {
    ob_start();
    $blocked = false;
    try { $fn(); }
    catch (Throwable $e) { $blocked = true; }
    ob_end_clean();
    return $blocked;
}

// ---- Allowed: arg evaluates to "echo hi" before the hook ----

check('exec("echo hi") is allowed',
    !is_blocked(function() { exec("echo hi"); }));

check('exec("echo"."hi") is allowed (concatenation resolves before hook)',
    !is_blocked(function() { exec("echo" . "hi"); }));

check('exec(base64_decode("ZWNobyBoaQ==")) is allowed (decode before hook)',
    !is_blocked(function() { exec(base64_decode("ZWNobyBoaQ==")); }));

check('exec("echo".chr(32)."hi") is allowed (chr before hook)',
    !is_blocked(function() { exec("echo" . chr(32) . "hi"); }));

// ---- Blocked: arg does not match ^echo hi$ ----

check('exec(\'echo${IFS}hi\') is blocked (literal ${IFS} in arg)',
    is_blocked(function() { exec('echo${IFS}hi'); }));

check('exec(\'echo\\u0020hi\') is blocked (literal backslash-u in arg)',
    is_blocked(function() { exec('echo\u0020hi'); }));

check('exec("echo".PHP_EOL."hi") is blocked (embedded newline)',
    is_blocked(function() { exec("echo" . PHP_EOL . "hi"); }));

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);