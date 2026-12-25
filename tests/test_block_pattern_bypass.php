<?php
// Documents block_pattern's real limits with concrete payloads.
//
// The rule set used here is:
//   *    cat                  (word "cat" anywhere in the arg)
//   *    [;&|`$()<>]          (shell metacharacters)
//
// Tests assert on the guard's exception message so the failure mode is
// visible: 'blocked by rule cat' vs 'blocked by rule ...' vs no throw.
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

file_put_contents($rules_path,
    "*\tcat\n" .
    "*\t[;&|`\$()<>]\n"
);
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

// ---- Bypass: ANSI-C quoting — shell decodes AFTER the hook ----
// Guard sees the literal $'c\x61t' /dev/null.  Normalizer only handles
// quote stripping and backslash/octal/hex escapes; it does not treat
// $'...' as ANSI-C quoting.  Bash later decodes $'c\x61t' -> cat.

list($t, $r) = try_exec("\$'c\\x61t' /dev/null",
    function() { exec("\$'c\\x61t' /dev/null"); });
check('ANSI-C quoting $\\\'c\\\\x61t\\\' /dev/null BYPASSES * cat rule',
    !$t);

// ---- Bypass: rule weakness — metachar rule does not cover plain cmd ----
// exec("cat /dev/null") contains no metacharacter; only the * cat rule
// is supposed to catch it.  If the operator removes * cat (or adds a
// whitelist entry for the metachar rule) this runs.

file_put_contents($rules_path, "*\t[;&|`\$()<>]\n");
guard_reload();

list($t, $r) = try_exec("cat /dev/null (metachar rule only)",
    function() { exec("cat /dev/null"); });
check('without * cat rule, plain cat /dev/null is NOT caught',
    !$t);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);