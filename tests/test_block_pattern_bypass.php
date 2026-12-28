<?php
// Documents block_pattern's real limits with concrete payloads.
//
// Only the * cat rule is installed.  ANSI-C quoting ($'...') is decoded
// by the normalizer, so those payloads are now caught.  A metachar
// rule like [;&|`$()<>] would catch most payloads via their '$', which
// is precisely what this test must NOT have in place for the plain
// cat case to demonstrate that the * cat rule is load-bearing.
//
// Preconditions:
//   -d guard.mode=block_pattern
//   -d guard.rules_file=<file this test writes>
//   -d guard.allow_runtime_reload=1
//   -d guard.policy_owner=<uid>
//   -d guard.policy_group=<gid>

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$rules_path = ini_get('guard.rules_file');
if (!$rules_path) {
    echo "FAIL: guard.rules_file not set\n";
    exit(1);
}

file_put_contents($rules_path, "*\tcat\n");
guard_reload();

$passed = 0;
$failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

function try_exec(string $label, callable $fn) {
    ob_start();
    $thrown = false;
    $rule   = '';
    try { $fn(); }
    catch (Throwable $e) {
        $thrown = true;
        if (preg_match("/blocked by rule '([^']*)'/", $e->getMessage(), $m)) {
            $rule = $m[1];
        }
    }
    ob_end_clean();
    echo "  [$label] thrown=" . ($thrown ? '1' : '0')
        . " rule=" . var_export($rule, true) . "\n";
    return array($thrown, $rule);
}

// ---- Caught: quote-obfuscated command, normalizer strips quotes ----

list($t, $r) = try_exec("c''at /dev/null",
    function() { exec("c''at /dev/null"); });
check('normalizer catches c\'\'at /dev/null via * cat rule',
    $t && $r === 'cat');

// ---- Caught: direct match ----

list($t, $r) = try_exec("cat /dev/null",
    function() { exec("cat /dev/null"); });
check('direct cat /dev/null caught by * cat rule',
    $t && $r === 'cat');

// ---- Caught: base64_decode resolves BEFORE the hook ----
// Contrary to a common assumption, base64_decode does NOT bypass the rule:
// PHP evaluates the argument first, so the guard sees "cat /dev/null".

list($t, $r) = try_exec('base64_decode("Y2F0IC9kZXYvbnVsbA==")',
    function() { exec(base64_decode("Y2F0IC9kZXYvbnVsbA==")); });
check('base64_decode to "cat /dev/null" still caught by * cat rule',
    $t && $r === 'cat');

// ---- Caught: ANSI-C quoting — normalizer decodes $'...'  ----
// The normalizer now decodes ANSI-C quoting the way bash/ksh do before the
// command is executed: $'c\x61t' and $'c\141t' are normalized to "cat",
// so the * cat rule fires.  Previously this was a documented bypass.

list($t, $r) = try_exec("\$'c\\x61t' /dev/null",
    function() { exec("\$'c\\x61t' /dev/null"); });
check('ANSI-C hex $\\\'c\\\\x61t\\\' /dev/null is CAUGHT by * cat rule',
    $t && $r === 'cat');

list($t, $r) = try_exec("\$'c\\141t' /dev/null",
    function() { exec("\$'c\\141t' /dev/null"); });
check('ANSI-C octal $\\\'c\\\\141t\\\' /dev/null is CAUGHT by * cat rule',
    $t && $r === 'cat');

// ---- Bypass: rule weakness — metachar rule does not cover plain cmd ----
// Demonstrate that a metachar-only rule cannot catch cat /dev/null on its
// own, so the * cat rule is load-bearing.

file_put_contents($rules_path, "*\t[;&|`\$()<>]\n");
guard_reload();

list($t, $r) = try_exec("cat /dev/null (metachar rule only)",
    function() { exec("cat /dev/null"); });
check('without * cat rule, plain cat /dev/null is NOT caught',
    !$t);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);