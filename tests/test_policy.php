<?php
// tests/test_policy.php
//
// Tests guard.policy_dir / guard.policy_owner / guard.policy_group.
//
// Requires:
//   -d guard.mode=log
//
// Parent and child run in separate PHP processes because policy is loaded
// at MINIT and cannot be changed mid-request.

/**
 * Find the absolute path of the loaded guard.so via /proc/self/maps.
 * PHP 7.0+ compatible.
 */
function guard_find_loaded_ext_path() {
    $maps = @file_get_contents('/proc/self/maps');
    if ($maps === false) {
        return false;
    }
    // Match any mapping line ending with an absolute path containing guard.so
    if (preg_match_all('~\s(/[^\s]+guard\.so)\s*$~m', $maps, $matches)) {
        foreach ($matches[1] as $path) {
            if (is_file($path)) {
                return $path;
            }
        }
    }
    return false;
}

$ext_path = guard_find_loaded_ext_path();
if ($ext_path === false) {
    echo "SKIP: cannot determine guard extension path from /proc/self/maps\n";
    exit(0);
}
echo "test_policy: detected extension at $ext_path\n";

// --- Child branch -----------------------------------------------------------
if (getenv('GUARD_POLICY_TEST_CHILD') === '1') {
    $expect = getenv('GUARD_POLICY_TEST_EXPECT'); // "blocked" or "allowed"
    $pass = 0;
    $fail = 0;

    $blocked = false;
    try {
        exec('echo GUARD_POLICY_TEST_MARKER');
    } catch (Throwable $e) {
        if (strpos($e->getMessage(), 'guard:') !== false) {
            $blocked = true;
        }
    }

    if ($expect === 'blocked') {
        if ($blocked) {
            echo "PASS: exec() blocked by drop-in policy\n";
            $pass++;
        } else {
            echo "FAIL: exec() was not blocked (expected blocked)\n";
            $fail++;
        }
    } else {
        if (!$blocked) {
            echo "PASS: exec() allowed (policy rejected as expected)\n";
            $pass++;
        } else {
            echo "FAIL: exec() was blocked (expected allowed)\n";
            $fail++;
        }
    }

    echo "\n=== Child Summary ===\n";
    echo "Passed: $pass\n";
    echo "Failed: $fail\n";
    exit($fail === 0 ? 0 : 1);
}

// --- Parent branch ----------------------------------------------------------
echo "test_policy: starting\n";

if (!extension_loaded('guard')) {
    echo "SKIP: guard extension not loaded\n";
    exit(0);
}

$ext_path = guard_find_loaded_ext_path();
if (!$ext_path || !file_exists($ext_path)) {
    echo "SKIP: cannot determine guard extension path\n";
    exit(0);
}

$test_dir = dirname(realpath(__FILE__));
if (!$test_dir) {
    echo "SKIP: cannot determine test dir\n";
    exit(0);
}

$php_bin = defined('PHP_BINARY') && PHP_BINARY ? PHP_BINARY : 'php';

$total_pass = 0;
$total_fail = 0;

// Three cases: accept, reject-owner, reject-world-writable.
// "wrong" uid/gid uses nobody/nogroup (65534), which is unlikely to
// equal the test runner's uid and is safe on every distro.
$cases = array(
    array(
        'name'      => 'accept',
        'owner'     => null,   // filled in per-case from stat()
        'group'     => null,
        'chmod'     => 0640,
        'expect'    => 'blocked',
    ),
    array(
        'name'      => 'reject-owner',
        'owner'     => 65534,
        'group'     => null,   // will use real gid
        'chmod'     => 0640,
        'expect'    => 'allowed',
    ),
    array(
        'name'      => 'reject-world-writable',
        'owner'     => null,
        'group'     => null,
        'chmod'     => 0666,
        'expect'    => 'allowed',
    ),
    array(
        'name'   => 'accept-group-writable',
        'owner'  => null,
        'group'  => null,
        'chmod'  => 0660,
        'expect' => 'blocked',
    ),
    array(
        'name'   => 'reject-group-writable',
        'owner'  => null,
        'group'  => 65534,
        'chmod'  => 0660,
        'expect' => 'allowed',
    ),
);

foreach ($cases as $case) {
    $policy_dir = sys_get_temp_dir() . '/guard-policy-test-' . getmypid() . '-' . $case['name'];
    if (!@mkdir($policy_dir, 0755, true)) {
        echo "FAIL: cannot create policy dir $policy_dir\n";
        $total_fail++;
        continue;
    }

    $policy_file = $policy_dir . '/99-tests.conf';
    $content = "path = " . $test_dir . "\n" . "guard.mode = block_all\n";
    if (file_put_contents($policy_file, $content) === false) {
        echo "FAIL: cannot write policy file $policy_file\n";
        @rmdir($policy_dir);
        $total_fail++;
        continue;
    }
    @chmod($policy_file, $case['chmod']);

    // Discover the file's actual owner/group — this is the UID/GID the
    // running process used to create it, so "owner = this uid" is always
    // satisfiable by a non-root test runner.
    $st = stat($policy_file);
    $real_uid = $st['uid'];
    $real_gid = $st['gid'];

    $owner = ($case['owner'] === null) ? $real_uid : $case['owner'];
    $group = ($case['group'] === null) ? $real_gid : $case['group'];

    $cmd = sprintf(
        'GUARD_POLICY_TEST_CHILD=1 GUARD_POLICY_TEST_EXPECT=%s %s -d extension=%s -d guard.rules_file= -d guard.policy_dir=%s -d guard.mode=log -d guard.policy_owner=%s -d guard.policy_group=%s %s 2>&1',
        escapeshellarg($case['expect']),
        escapeshellarg($php_bin),
        escapeshellarg($ext_path),
        escapeshellarg($policy_dir),
        escapeshellarg((string)$owner),
        escapeshellarg((string)$group),
        escapeshellarg(__FILE__)
    );

    echo "test_policy: case '{$case['name']}' (owner=$owner group=$group mode=" .
        sprintf('%04o', $case['chmod'])."})\n";

    $output = array();
    $rc = 0;
    exec($cmd, $output, $rc);

    @unlink($policy_file);
    @rmdir($policy_dir);

    foreach ($output as $line) {
        echo "  $line\n";
        if (strpos($line, 'PASS:') === 0) {
            $total_pass++;
        }
        if (strpos($line, 'FAIL:') === 0) {
            $total_fail++;
        }
    }
}

echo "\n=== Summary ===\n";
echo "Passed: $total_pass\n";
echo "Failed: $total_fail\n";
exit($total_fail === 0 ? 0 : 1);