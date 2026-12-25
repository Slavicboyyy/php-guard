#!/usr/bin/env bash
set -euo pipefail

PHP_VER="$1"
EXT_NAME="guard"
SO_FILE="modules/${EXT_NAME}.so"
INI_FILE="packaging/${EXT_NAME}.ini"   # adjust if you kept debian/guard.ini
RULES_FILE="packaging/rules.conf"

# Always run from checkout root (parent of tools/)
SCRIPT_PATH="$(readlink -f -- "${BASH_SOURCE[0]}")"
SCRIPT_DIR="$(CDPATH='' cd -- "$(dirname -- "$SCRIPT_PATH")" && pwd -P)"
REPO_ROOT="$(CDPATH='' cd -- "${SCRIPT_DIR}/.." && pwd -P)"
cd -- "$REPO_ROOT"

# ---------------------------------------------------------------------------
# Version
# ---------------------------------------------------------------------------
# Upstream version: prefer explicit VERSION (from release tag), else git describe
if [ -z "${VERSION:-}" ]; then
  VERSION="$(git describe --tags --always --dirty 2>/dev/null || echo 0.0.0)"
fi
# Strip leading "v" from tags like v1.2.3, and any "-N-g<sha>" suffix
UPSTREAM="${VERSION#v}"
UPSTREAM="${UPSTREAM%%-*}"
if ! [[ "$UPSTREAM" =~ ^[0-9] ]]; then
  UPSTREAM="0.0.0"
fi

# Debian packaging revision — bump manually when only packaging changes
DEB_REV="${DEB_REV:-1}"

# Target Ubuntu release — derives from the runner
if [ -z "${UBUNTU_RELEASE:-}" ]; then
  if command -v lsb_release >/dev/null 2>&1; then
    UBUNTU_RELEASE="$(lsb_release -rs)"
  elif [ -r /etc/os-release ]; then
    . /etc/os-release
    UBUNTU_RELEASE="${VERSION_ID:-unknown}"
  else
    UBUNTU_RELEASE="unknown"
  fi
fi

DEB_VERSION="${UPSTREAM}-${DEB_REV}+ubuntu${UBUNTU_RELEASE}"

# Architecture — take it from dpkg, not hard-coded
ARCH="$(dpkg --print-architecture)"

# ---------------------------------------------------------------------------
# Build
# ---------------------------------------------------------------------------
PHP_CONFIG="$(type -P php-config)"
[[ "$PHP_CONFIG" == /* ]] || PHP_CONFIG="$PWD/$PHP_CONFIG"
PHPIZE="$(type -P phpize)"
[[ "$PHPIZE" == /* ]] || PHPIZE="$PWD/$PHPIZE"

EXT_DIR="$("$PHP_CONFIG" --extension-dir)"
EXT_DIR_NAME="$(basename "$EXT_DIR")"

mkdir -p build
BUILD_DIR="$(mktemp -d "build/${EXT_NAME}.XXXXXX")"
trap 'rm -rf -- "$BUILD_DIR"' EXIT

cp guard.c config.m4 "$BUILD_DIR/"
(
  cd "$BUILD_DIR"
  "$PHPIZE"
  ./configure --with-php-config="$PHP_CONFIG" --enable-guard
  make -j"$(nproc)"
)

# ---------------------------------------------------------------------------
# Package tree
# ---------------------------------------------------------------------------
PKG_NAME="php${PHP_VER}-${EXT_NAME}"
PKG_DIR="pkg/${PKG_NAME}_${DEB_VERSION}_${ARCH}"

rm -rf "$PKG_DIR"
mkdir -p "$PKG_DIR/usr/lib/php/${EXT_DIR_NAME}"
mkdir -p "$PKG_DIR/etc/php/${PHP_VER}/mods-available"
mkdir -p "$PKG_DIR/etc/php-guard/${PHP_VER}"
mkdir -p "$PKG_DIR/etc/php-guard/${PHP_VER}/policy.d"
mkdir -p "$PKG_DIR/DEBIAN"

cp "${BUILD_DIR}/${SO_FILE}"  "$PKG_DIR/usr/lib/php/${EXT_DIR_NAME}/${EXT_NAME}.so"
cp "$INI_FILE" "$PKG_DIR/etc/php/${PHP_VER}/mods-available/${EXT_NAME}.ini"
cp "$RULES_FILE" "$PKG_DIR/etc/php-guard/${PHP_VER}/rules.conf"

# ---------------------------------------------------------------------------
# DEBIAN/control
# ---------------------------------------------------------------------------
cat > "$PKG_DIR/DEBIAN/control" <<EOF
Package: ${PKG_NAME}
Version: ${DEB_VERSION}
Architecture: ${ARCH}
Maintainer: Wieslaw Golec <wieslawgolec@crazysales.com.au>
Section: php
Priority: optional
Homepage: https://github.com/wieslawgolec/php-guard
Depends: php${PHP_VER}-common
Provides: php-guard
Multi-Arch: same
Description: PHP security guard extension for PHP ${PHP_VER}
 php-guard hooks dangerous functions (exec, system, shell_exec, passthru,
 proc_open, popen, pcntl_exec, putenv, dl, assert) and eval(), logs every
 call, and can optionally block them according to configurable POSIX
 Extended Regular Expression rules.
EOF

# ---------------------------------------------------------------------------
# Maintainer scripts
# ---------------------------------------------------------------------------
cat > "$PKG_DIR/DEBIAN/postinst" <<EOF
#!/bin/sh
set -e
if [ "\$1" = "configure" ]; then
    SAPIS=\$(phpquery -S -v ${PHP_VER} 2>/dev/null || ls /etc/php/${PHP_VER}/ 2>/dev/null | grep -v mods-available)
    for sapi in \$SAPIS; do
        phpenmod -v ${PHP_VER} -s "\$sapi" ${EXT_NAME}
    done
fi
EOF

cat > "$PKG_DIR/DEBIAN/prerm" <<EOF
#!/bin/sh
set -e
if [ "\$1" = "remove" ] || [ "\$1" = "upgrade" ]; then
    SAPIS=\$(phpquery -S -v ${PHP_VER} 2>/dev/null || ls /etc/php/${PHP_VER}/ 2>/dev/null | grep -v mods-available)
    for sapi in \$SAPIS; do
        phpdismod -v ${PHP_VER} -s "\$sapi" ${EXT_NAME}
    done
fi
EOF

chmod 0755 "$PKG_DIR/DEBIAN/postinst" "$PKG_DIR/DEBIAN/prerm"

# ---------------------------------------------------------------------------
# Build .deb with the correct file name
# ---------------------------------------------------------------------------
DEB_FILE="pkg/${PKG_NAME}_${DEB_VERSION}_${ARCH}.deb"
dpkg-deb --build --root-owner-group "$PKG_DIR" "$DEB_FILE"
echo "Built: $DEB_FILE"