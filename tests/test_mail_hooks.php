<?php
// tests/test_mail_hooks.php
//
// mail() and mb_send_mail() must be hooked like the other dangerous
// functions: logged in log mode, blockable via rules in block_pattern
// mode (the 5th parameter is the sendmail argument-injection vector
// and the receiver of the putenv()/LD_PRELOAD chain).
//
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.allow_runtime_reload=1
//   -d guard.log_file=<temp>
//   -d guard.policy_owner=<uid of the test user> (same for group)
// Recommended on hosts without a real MTA (keeps the allowed calls
// silent):
//   -d sendmail_path=/bin/true

$rules_path     = ini_get('guard.rules_file');
$whitelist_path = ini_get('guard.whitelist_file');
$log_path       = ini_get('guard.log_file');

if ($rules_path === '' || $rules_path === false) {
    fwrite(STDERR, "test: guard.rules_file not set\n");
    exit(2);
}

file_put_contents($rules_path,
    "# mail 5th-parameter (sendmail flag) injection\n" .
    "mail\t.*,[[:space:]]-[A-Za-z]\n" .
    "mb_send_mail\t.*,[[:space:]]-[A-Za-z]\n");
file_put_contents($whitelist_path, "");

guard_reload();

$passed = 0; $failed = 0;
function check(string $desc, bool $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

/* 1. mail() with a sendmail flag in the 5th parameter must be blocked. */
$thrown = false;
try {
    mail('victim@example.com', 'subject', 'body', '',
         '-fa@ttacker.example');
} catch (Throwable $e) {
    $thrown = true;
}
check('mail() with -f flag in 5th parameter is blocked', $thrown);

/* 2. mail() without the 5th parameter must stay allowed. */
$thrown = false;
@ob_start();
$res = @mail('victim@example.com', 'subject', 'body');
@ob_end_clean();
check('plain mail() is allowed', !$thrown);

/* 3. mb_send_mail() must be hooked too when mbstring is loaded. */
if (function_exists('mb_send_mail')) {
    $thrown = false;
    try {
        mb_send_mail('victim@example.com', 'subject', 'body', '',
                      '-O/tmp/shell.php');
    } catch (Throwable $e) {
        $thrown = true;
    }
    check('mb_send_mail() with -O flag in 5th parameter is blocked', $thrown);
} else {
    echo "SKIP: mb_send_mail() unavailable (mbstring not loaded)\n";
}

/* 4. The log must contain the mail calls (log trail for the chain). */
$log = @file_get_contents($log_path);
check('log captures the mail() call',
      is_string($log) && strpos($log, '| mail |') !== false);
if (function_exists('mb_send_mail')) {
    check('log captures the mb_send_mail() call',
          is_string($log) && strpos($log, '| mb_send_mail |') !== false);
}

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
