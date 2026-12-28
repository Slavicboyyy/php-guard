<?php
// tests/test_policy_mode_reset.php
//
// Regression test: a directory policy must not leak its guard.mode /
// guard.allow_log_file override into requests for OTHER paths served by
// the same PHP process.
//
// Two sequential requests are served by one built-in-server process
// (php -S): the first hits a path with a block_all policy, the second
// hits a path with no policy.  The second request must run under the
// php.ini base mode (log), not under the leaked block_all.
//
// The parent must be run with the guard extension loaded, e.g.:
//   php -d extension=guard.so -d guard.mode=log \
//       tests/test_policy_mode_reset.php

$php_bin = PHP_BINARY;
$ext_path = false;

// Find the loaded guard.so via /proc/self/maps (PHP 7.0+ compatible).
$maps = @file_get_contents('/proc/self/maps');
if ($maps !== false &&
    preg_match_all('~\s(/[^\s]+guard\.so)\s*$~m', $maps, $m)) {
    $ext_path = $m[1][0];
}
if ($ext_path === false || !file_exists($ext_path)) {
    fwrite(STDERR, "test: cannot locate loaded guard.so\n");
    exit(2);
}

$uid = getmyuid();
$gid = getmygid();

$root = sys_get_temp_dir() . '/guard-mode-reset-' . getmypid() . '-' . mt_rand(1000, 9999);
$docroot = $root . '/docroot';
$policy  = $root . '/policy.d';
@mkdir($docroot . '/a', 0755, true);
@mkdir($docroot . '/b', 0755, true);
@mkdir($policy, 0755, true);

file_put_contents($docroot . '/a/block.php',
    "<?php try { shell_exec('echo x'); echo 'A-ALLOWED'; }\n" .
    "catch (Throwable \$e) { echo 'A-BLOCKED'; }\n");
file_put_contents($docroot . '/b/ok.php',
    "<?php try { shell_exec('echo x'); echo 'B-ALLOWED'; }\n" .
    "catch (Throwable \$e) { echo 'B-BLOCKED'; }\n");

// Policy: block_all for docroot/a only.  The base mode of the server is
// guard.mode=log, so docroot/b has no policy and must stay log.
file_put_contents($policy . '/99-test.conf',
    "path = " . $docroot . "/a\n" .
    "guard.mode = block_all\n");

// Pick a free TCP port via a transient listener.
$srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($srv === false) {
    fwrite(STDERR, "test: cannot open transient socket: $errstr\n");
    exit(2);
}
$name = stream_socket_get_name($srv, false);
$port = (int)substr($name, strrpos($name, ':') + 1);
fclose($srv);

$log_file = $root . '/guard.log';

/* PHP < 7.4: proc_open() requires a string command (the argv-array form
 * is 7.4+).  Quote every argument and join — works on 7.0 through 8.x. */
$cmd_argv = array(
    $php_bin,
    '-d', 'extension=' . $ext_path,
    '-d', 'guard.mode=log',
    '-d', 'guard.rules_file=',
    '-d', 'guard.whitelist_file=',
    '-d', 'guard.policy_dir=' . $policy,
    '-d', 'guard.policy_owner=' . $uid,
    '-d', 'guard.policy_group=' . $gid,
    '-d', 'guard.log_file=' . $log_file,
    '-S', '127.0.0.1:' . $port,
    '-t', $docroot,
);
$cmd_str = '';
foreach ($cmd_argv as $a) {
    $cmd_str .= escapeshellarg($a) . ' ';
}
$spec = array(1 => array('file', $root . '/server.out', 'w'),
              2 => array('file', $root . '/server.err', 'w'));
$proc = proc_open($cmd_str, $spec, $pipes);
if (!is_resource($proc)) {
    fwrite(STDERR, "test: cannot spawn built-in server\n");
    exit(2);
}

// Wait for the server to accept connections (up to ~5 s).
$up = false;
for ($i = 0; $i < 50; $i++) {
    usleep(100000);
    $c = @stream_socket_client('tcp://127.0.0.1:' . $port, $e, $s, 0.5);
    if (is_resource($c)) { fclose($c); $up = true; break; }
}

$passed = 0; $failed = 0;
function check($desc, $ok) {
    global $passed, $failed;
    if ($ok) { echo "PASS: $desc\n"; $passed++; }
    else     { echo "FAIL: $desc\n"; $failed++; }
}

$body_a = $up ? @file_get_contents('http://127.0.0.1:' . $port . '/a/block.php') : false;
$body_b = $up ? @file_get_contents('http://127.0.0.1:' . $port . '/b/ok.php') : false;

check('server came up', $up);
check('request to policy path /a is blocked (block_all)', $body_a === 'A-BLOCKED');
check('request to /b is NOT blocked (base mode log restored, not leaked block_all)',
      $body_b === 'B-ALLOWED');

if (is_resource($proc)) {
    proc_terminate($proc);
    proc_close($proc);
}

@unlink($policy . '/99-test.conf');
@unlink($docroot . '/a/block.php');
@unlink($docroot . '/b/ok.php');
@rmdir($docroot . '/a');
@rmdir($docroot . '/b');
@rmdir($docroot);
@rmdir($policy);
@rmdir($root);

echo "\n=== Summary ===\nPassed: $passed\nFailed: $failed\n";
exit($failed > 0 ? 1 : 0);
