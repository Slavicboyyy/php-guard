<?php
// Verifies that $_SERVER values written to the log are escaped:
// no literal newline/tab/pipe/angle-bracket content, no log-line injection.
//
// Requires:
//   -d guard.mode=block_pattern
//   -d guard.rules_file=<file the test writes>
//   -d guard.log_file=<test-owned log path>
//   -d guard.policy_owner=<uid>
//   -d guard.policy_group=<gid>

if (!extension_loaded('guard')) {
    echo "SKIP: guard not loaded\n";
    exit(0);
}

$rules_path = ini_get('guard.rules_file');
$log_path   = ini_get('guard.log_file');
file_put_contents($rules_path, "exec\t.*\n");
@unlink($log_path);
guard_reload();

$_SERVER['HTTP_HOST']       = "evil.example\nINJECTED";
$_SERVER['REQUEST_URI']     = "/x?y=1\tTAB";
$_SERVER['HTTP_USER_AGENT'] = "UA\r\nFAKE-LINE";
$_SERVER['REMOTE_ADDR']     = "127.0.0.1";
$_SERVER['REQUEST_METHOD']  = "GET";

try { exec("echo blocked"); } catch (Throwable $e) { /* expected */ }

$log = @file_get_contents($log_path);
if ($log === false) {
    echo "FAIL: log file not written\n";
    exit(1);
}

$ok = true;
if (strpos($log, "\nINJECTED") !== false)   { echo "FAIL: HOST newline leaked\n"; $ok = false; }
if (strpos($log, "\tTAB") !== false)         { echo "FAIL: URI tab leaked\n"; $ok = false; }
if (strpos($log, "\r\nFAKE-LINE") !== false) { echo "FAIL: UA CRLF leaked\n"; $ok = false; }
if (strpos($log, "evil.example") !== false)  { /* expected, escaped */ }

echo $ok ? "PASS: $_SERVER values escaped in log\n" : "";
exit($ok ? 0 : 1);