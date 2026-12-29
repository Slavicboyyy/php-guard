#!/usr/bin/env bash
# Usage: bash tests/sapi-smoke.sh [X.Y] [fpm|apache|both]
# Builds from source in disposable official PHP images. Docker may pull images.
# FPM checks the module list and configuration. Apache serves a loopback request.
set -euo pipefail

PHP_VER="${1:-8.3}"
TARGET="${2:-both}"
[[ $# -le 2 && "$PHP_VER" =~ ^[0-9]+\.[0-9]+$ ]] || { echo "Usage: $0 [X.Y] [fpm|apache|both]" >&2; exit 2; }
REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"

case "$TARGET" in
  fpm) SAPIS=(fpm) ;;
  apache) SAPIS=(apache) ;;
  both) SAPIS=(fpm apache) ;;
  *) echo "Usage: $0 [php-version] [fpm|apache|both]" >&2; exit 2 ;;
esac

run_smoke() {
  local sapi="$1"
  echo "Testing php:${PHP_VER}-${sapi}..."
  docker run -i --rm --network none -v "${REPO_DIR}/build.sh:/src/build.sh:ro" \
    -v "${REPO_DIR}/guard.c:/src/guard.c:ro" \
    -v "${REPO_DIR}/config.m4:/src/config.m4:ro" \
    -e "SAPI=${sapi}" -e "PHP_VER=${PHP_VER}" \
    "php:${PHP_VER}-${sapi}" bash -s <<'EOF'
set -euo pipefail
work="$(mktemp -d)"
ap_pid=""
cleanup() {
  if [[ -n "$ap_pid" ]]; then
    kill "$ap_pid" 2>/dev/null || true
    wait "$ap_pid" 2>/dev/null || true
  fi
  rm -rf "$work"
}
trap cleanup EXIT
cp /src/build.sh /src/guard.c /src/config.m4 "$work/"
cd "$work"
if ! bash build.sh >"$work/build.log" 2>&1; then
  cat "$work/build.log" >&2
  exit 1
fi
so="$work/build/php${PHP_VER}/modules/guard.so"
test -f "$so"
if [[ "$SAPI" == "fpm" ]]; then
  php-fpm -n -d "extension=${so}" -m | grep -x 'guard'
  php-fpm -n -d "extension=${so}" -t
else
  printf 'extension=%s\n' "$so" >"${PHP_INI_DIR}/conf.d/99-guard-smoke.ini"
  printf '<?php echo PHP_SAPI . ":" . (extension_loaded("guard") ? "1" : "0");\n' >/var/www/html/sapi-smoke.php
  apache2-foreground >"$work/apache.log" 2>&1 &
  ap_pid=$!
  out=""
  for _ in $(seq 1 20); do
    if out="$(curl --max-time 2 -fsS http://127.0.0.1/sapi-smoke.php 2>/dev/null)"; then break; fi
    out=""
    sleep 0.25
  done
  if [[ "$out" != "apache2handler:1" ]]; then
    echo "Unexpected Apache response: '${out}'" >&2
    cat "$work/apache.log" >&2
    exit 1
  fi
fi
echo "PASS ${SAPI}"
EOF
}

for s in "${SAPIS[@]}"; do
  run_smoke "$s"
done
