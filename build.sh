#!/usr/bin/env bash
# build.sh — builds phpguard for all detected PHP versions or a selected one
set -euo pipefail

SRC_DIR="$(cd "$(dirname "$0")" && pwd)"
BUILD_ROOT="${SRC_DIR}/build"

detect_versions() {
    ls /usr/bin/phpize[0-9]* 2>/dev/null | sed 's|.*/phpize||' | sort -V || true
}

build_for() {
    local ver="$1"
    local phpize="phpize${ver}"
    local phpconfig="php-config${ver}"

    if ! command -v "$phpize" >/dev/null 2>&1; then
        echo "SKIP: $phpize not found" >&2
        return 1
    fi
    if ! command -v "$phpconfig" >/dev/null 2>&1; then
        echo "SKIP: $phpconfig not found" >&2
        return 1
    fi

    local bdir="${BUILD_ROOT}/php${ver}"
    echo "=== Building for PHP ${ver} ==="
    rm -rf "$bdir"
    mkdir -p "$bdir"
    cp "${SRC_DIR}/guard.c" "${SRC_DIR}/config.m4" "$bdir/"

    (
        cd "$bdir"
        "$phpize"
        ./configure --with-php-config="$phpconfig" --enable-guard
        make -j"$(nproc)"
    )

    local so="${bdir}/modules/guard.so"
    if [[ ! -f "$so" ]]; then
        echo "ERROR: expected ${so} was not built" >&2
        return 1
    fi

    echo "OK: ${so}"
}

main() {
    local v
    for v in "$@"; do
        if [[ ! "$v" =~ ^[0-9]+\.[0-9]+$ ]]; then
            echo "ERROR: invalid PHP version '${v}' (expected major.minor, e.g. 8.3)" >&2
            return 2
        fi
    done

    mkdir -p "$BUILD_ROOT"
    if [[ $# -gt 0 ]]; then
        for v in "$@"; do build_for "$v"; done
    else
        local versions
        versions="$(detect_versions)"
        if [[ -z "$versions" ]]; then
            echo "No phpize found in /usr/bin/ — install php-dev packages" >&2
            exit 1
        fi
        for v in $versions; do build_for "$v"; done
    fi
}

main "$@"
