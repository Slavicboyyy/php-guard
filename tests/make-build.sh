#!/usr/bin/env bash
set -euo pipefail
unset STUB_EXIT MAKEFLAGS MFLAGS MAKEFILES GNUMAKEFLAGS

script_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)
makefile_src="${script_dir}/../Makefile"
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
tmp_real=$(realpath -e -- "$tmp") && tmp=$tmp_real || exit 1

cp -- "$makefile_src" "$tmp/Makefile"
cat > "$tmp/build.sh" <<'EOF'
#!/usr/bin/env bash
printf '%s\n' "$1" >> "${LOG_FILE}"
exit "${STUB_EXIT:-0}"
EOF
chmod +x "$tmp/build.sh"

run_case() {
  local name=$1 expected=$2; shift 2
  : > "$tmp/log"
  if ! LOG_FILE="$tmp/log" make -C "$tmp" "$@" >/dev/null 2>"$tmp/err"; then
    echo "FAIL [$name]: make exited non-zero: $(cat "$tmp/err")" >&2; exit 1
  fi
  local got
  got=$(sort "$tmp/log" | tr '\n' ' ')
  [[ "${got% }" == "$expected" ]] || { echo "FAIL [$name]: expected '$expected', got '${got% }'" >&2; exit 1; }
  echo "PASS [$name]"
}

run_expect_fail() {
  local name=$1; shift
  : > "$tmp/log"
  if LOG_FILE="$tmp/log" make -C "$tmp" "$@" >/dev/null 2>"$tmp/err"; then
    echo "FAIL [$name]: expected make failure" >&2; exit 1
  fi
  echo "PASS [$name]"
}

run_case "all -j2" "8.2 8.3" -j2 all "PHP_VERSIONS=8.2 8.3"

touch "$tmp/build-8.3"
run_case "file collision explicit" "8.3" build-8.3 "PHP_VERSIONS=8.2 8.3"
run_case "file collision all" "8.2 8.3" -j2 all "PHP_VERSIONS=8.2 8.3"
rm -f -- "$tmp/build-8.3"

mkdir "$tmp/build-8.3"
run_case "dir collision explicit" "8.3" build-8.3 "PHP_VERSIONS=8.2 8.3"
run_case "dir collision all" "8.2 8.3" -j2 all "PHP_VERSIONS=8.2 8.3"
rmdir -- "$tmp/build-8.3"

run_expect_fail "empty PHP_VERSIONS" all "PHP_VERSIONS="
[[ ! -s "$tmp/log" ]] || { echo "FAIL [empty PHP_VERSIONS]: build.sh was invoked" >&2; exit 1; }

export STUB_EXIT=7
run_expect_fail "stub failure propagation" build-8.3 "PHP_VERSIONS=8.3"
[[ $(cat "$tmp/log") == 8.3 ]] || { echo "FAIL [stub failure]: missing build attempt" >&2; exit 1; }

unset STUB_EXIT
(
  mkdir -p -- "$tmp/bin"
  cat > "$tmp/bin/php-config8.3" <<'EOF'
#!/usr/bin/env bash
printf '%s/fake-php\n' "${0%/*}"
EOF
  cat > "$tmp/bin/fake-php" <<'EOF'
#!/usr/bin/env bash
if [[ ${!#} == tests/test_empty.php ]]; then : > fixture-ran; fi
exit "${FAKE_PHP_EXIT:-0}"
EOF
  chmod +x -- "$tmp/bin/php-config8.3" "$tmp/bin/fake-php"

  run_expect_fail_diag() {
    local name=$1 expected=$2; shift 2
    run_expect_fail "$name" "$@"
    grep -Fq -- "$expected" "$tmp/err" || { echo "FAIL [$name]: expected '$expected' in: $(cat "$tmp/err")" >&2; exit 1; }
  }

  export PATH="$tmp/bin:$PATH" FAKE_PHP_EXIT=0
  mod="$tmp/build/php8.3/modules/guard.so"
  run_expect_fail_diag "test missing module" "Missing module: $mod" test "PHP_VERSIONS=8.3"

  mkdir -p -- "$tmp/build/php8.3/modules"
  : > "$mod"

  FAKE_PHP_EXIT=1 run_expect_fail_diag "test failed extension load" "Failed to load extension guard from $mod" test "PHP_VERSIONS=8.3"

  run_expect_fail_diag "test no test files" "No test files found matching tests/test_*.php" test "PHP_VERSIONS=8.3"

  mkdir -p -- "$tmp/tests"
  : > "$tmp/tests/test_empty.php"
  run_case "test empty fixture" "8.3" test "PHP_VERSIONS=8.3"
  [[ -f "$tmp/fixture-ran" ]] || { echo "FAIL: test fixture was skipped" >&2; exit 1; }
)

echo "All Makefile build target checks passed."
