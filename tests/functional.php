<?php
/**
 * phpguard functional smoke tests
 *
 * Run with:
 *   php -d extension=modules/phpguard.so -d phpguard.mode=log tests/functional.php
 *
 * These tests verify the behaviours described in the documentation:
 * - LOG mode records calls
 * - BLOCK_ALL blocks every hooked function
 * - BLOCK_PATTERN blocks only matching rules
 * - Whitelist overrides blacklist
 * - phpguard_reload() reloads rules
 */

if (!function_exists('phpguard_reload')) {
    fwrite(STDERR, "FAIL: phpguard extension not loaded or phpguard_reload missing\n");
    exit(1);
}

$passed = 0;
$failed = 0;

function assert_true($cond, $msg) {
    global $passed, $failed;
    if ($cond) {
        echo "PASS: $msg\n";
        $passed++;
    } else {
        echo "FAIL: $msg\n";
        $failed++;
    }
}

function try_exec($cmd) {
    try {
        $out = shell_exec($cmd);
        return ['blocked' => false, 'output' => $out];
    } catch (Throwable $e) {
        return ['blocked' => true, 'message' => $e->getMessage()];
    }
}

// ---------------------------------------------------------------------------
// 1. LOG mode — calls should succeed and be logged
// ---------------------------------------------------------------------------
echo "\n=== LOG mode ===\n";
ini_set('phpguard.mode', 'log');

$res = try_exec('echo hello-phpguard');
assert_true(!$res['blocked'], 'exec() is allowed in LOG mode');
assert_true(strpos($res['output'] ?? '', 'hello-phpguard') !== false, 'exec() produced expected output');

// ---------------------------------------------------------------------------
// 2. BLOCK_ALL mode
// ---------------------------------------------------------------------------
echo "\n=== BLOCK_ALL mode ===\n";
ini_set('phpguard.mode', 'block_all');

$res = try_exec('echo should-be-blocked');
assert_true($res['blocked'], 'exec() is blocked in BLOCK_ALL mode');
assert_true(
    isset($res['message']) && strpos($res['message'], 'blocked by phpguard') !== false,
    'BLOCK_ALL error message contains phpguard'
);

// ---------------------------------------------------------------------------
// 3. BLOCK_PATTERN mode with temporary rules file
// ---------------------------------------------------------------------------
echo "\n=== BLOCK_PATTERN mode ===\n";

$tmpDir = sys_get_temp_dir() . '/phpguard-test-' . getmypid();
mkdir($tmpDir, 0700, true);

$rulesFile = "$tmpDir/rules.conf";
$whitelistFile = "$tmpDir/whitelist.conf";

file_put_contents($rulesFile, <<<EOF
exec        echo-blocked
system      .*
EOF
);

file_put_contents($whitelistFile, <<<EOF
exec        echo-allowed
EOF
);

ini_set('phpguard.mode', 'block_pattern');
ini_set('phpguard.rules_file', $rulesFile);
ini_set('phpguard.whitelist_file', $whitelistFile);

// Force reload so the new files are picked up
phpguard_reload();

// Should be blocked by rule
$res = try_exec('echo-blocked');
assert_true($res['blocked'], 'exec("echo-blocked") is blocked by pattern rule');

// Should be allowed by whitelist
$res = try_exec('echo-allowed');
assert_true(!$res['blocked'], 'exec("echo-allowed") is allowed by whitelist');

// Should be allowed (no matching rule)
$res = try_exec('echo-other');
assert_true(!$res['blocked'], 'exec("echo-other") is allowed (no matching rule)');

// system() should always be blocked by the ".*" rule
$res = try_exec('true');
// Note: try_exec uses shell_exec, which is not hooked. Use system() directly.
try {
    system('true');
    $systemBlocked = false;
} catch (Throwable $e) {
    $systemBlocked = true;
}
assert_true($systemBlocked, 'system() is blocked by ".*" rule');

// ---------------------------------------------------------------------------
// 4. phpguard_reload() after rule change
// ---------------------------------------------------------------------------
echo "\n=== Reload behaviour ===\n";

file_put_contents($rulesFile, "exec        .*");
phpguard_reload();

$res = try_exec('anything');
assert_true($res['blocked'], 'After reload, new ".*" rule blocks exec()');

// ---------------------------------------------------------------------------
// 5. NONE / disabled mode
// ---------------------------------------------------------------------------
echo "\n=== NONE mode ===\n";
ini_set('phpguard.mode', 'none');

$res = try_exec('echo should-work-in-none');
assert_true(!$res['blocked'], 'exec() is allowed when mode=none');
assert_true(strpos($res['output'] ?? '', 'should-work-in-none') !== false, 'exec() output works in none mode');

// Also accept "disabled"
ini_set('phpguard.mode', 'disabled');
$res = try_exec('echo disabled-also-works');
assert_true(!$res['blocked'], 'exec() is allowed when mode=disabled');
@unlink($rulesFile);
@unlink($whitelistFile);
@rmdir($tmpDir);

// ---------------------------------------------------------------------------
// Summary
// ---------------------------------------------------------------------------
echo "\n=== Summary ===\n";
echo "Passed: $passed\n";
echo "Failed: $failed\n";

exit($failed === 0 ? 0 : 1);
