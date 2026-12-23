#!/usr/bin/env bash
#
# Build a Debian package for php-guard compiled against a specific PHP version.
#
# Usage:
#   tools/package.sh <php-version>
#
# Example:
#   tools/package.sh 8.2
#
# Expected inputs (prepared by the workflow or caller):
#   - modules/guard.so              (built via: phpize && ./configure && make)
#   - packaging/rules.conf          (default ruleset shipped with the package)
#
# Output:
#   - pkg/php<ver>-guard_<upstream>-<rev>_<arch>.deb
#
set -euo pipefail

PHP_VER="${1:-}"
if [ -z "$PHP_VER" ]; then
    echo "Usage: $0 <php-version>" >&2
    echo "Example: $0 8.2" >&2
    exit 1
fi

# ---------------------------------------------------------------------------
# Version metadata
# ---------------------------------------------------------------------------

VERSION="${VERSION:-$(git describe --tags --always --dirty 2>/dev/null || echo 0.0.0)}"
UPSTREAM="${VERSION#v}"
UPSTREAM="${UPSTREAM%%-*}"
DEB_REV="${DEB_REV:-1}"
DEB_VERSION="${UPSTREAM}-${DEB_REV}"

# ---------------------------------------------------------------------------
# Locate build artefacts
# ---------------------------------------------------------------------------

EXT_SO="modules/guard.so"
if [ ! -f "$EXT_SO" ]; then
    echo "error: $EXT_SO not found; build the extension first" >&2
    echo "       (phpize && ./configure --with-php-config=php-config${PHP_VER} && make)" >&2
    exit 1
fi

if [ ! -f "packaging/rules.conf" ]; then
    echo "error: packaging/rules.conf not found" >&2
    exit 1
fi

# PHP ABI extension directory, e.g. /usr/lib/php/20220829 on Debian/Ubuntu.
EXT_DIR="$(php-config${PHP_VER} --extension-dir 2>/dev/null || true)"
if [ -z "$EXT_DIR" ]; then
    echo "error: could not determine extension dir for PHP ${PHP_VER}" >&2
    echo "       ensure php${PHP_VER}-dev is installed in the build environment" >&2
    exit 1
fi

# ---------------------------------------------------------------------------
# Package metadata
# ---------------------------------------------------------------------------

ARCH="$(dpkg --print-architecture)"
PKG_NAME="php${PHP_VER}-guard"
PKG_DIR="pkg/${PKG_NAME}_${DEB_VERSION}_${ARCH}"

RULES_DIR="/etc/php-guard/${PHP_VER}"
RULES_FILE="${RULES_DIR}/rules.conf"

MODS_DIR="/etc/php/${PHP_VER}/mods-available"
MOD_INI="${MODS_DIR}/guard.ini"

# ---------------------------------------------------------------------------
# Stage package tree
# ---------------------------------------------------------------------------

rm -rf "$PKG_DIR"
mkdir -p "$PKG_DIR/DEBIAN"
mkdir -p "$PKG_DIR${EXT_DIR}"
mkdir -p "$PKG_DIR${MODS_DIR}"
mkdir -p "$PKG_DIR${RULES_DIR}"

# Extension shared object
install -m 0644 "$EXT_SO" "$PKG_DIR${EXT_DIR}/guard.so"

# Extension ini — lives in mods-available; symlinks into conf.d are created
# by phpenmod in postinst. Priority is encoded in the symlink name, not here.
cat > "$PKG_DIR${MOD_INI}" <<EOF
; configuration for php-guard
; enabled per-SAPI via phpenmod (postinst) / disabled via phpdismod (prerm)
extension=guard.so
EOF

# Default rules file — editable by the administrator, preserved on upgrade.
install -m 0644 packaging/rules.conf "$PKG_DIR${RULES_FILE}"

# ---------------------------------------------------------------------------
# control
# ---------------------------------------------------------------------------

INSTALLED_SIZE="$(du -sk "$PKG_DIR" | cut -f1)"

cat > "$PKG_DIR/DEBIAN/control" <<EOF
Package: ${PKG_NAME}
Version: ${DEB_VERSION}
Section: php
Priority: optional
Architecture: ${ARCH}
Installed-Size: ${INSTALLED_SIZE}
Depends: php${PHP_VER}-common
Maintainer: Wiesław Golec <wieslawgolec@crazysales.com.au>
Homepage: https://github.com/wieslawgolec/php-guard
Description: PHP extension that hooks dangerous functions and eval()
 php-guard is a PHP extension that intercepts calls to dangerous
 functions and eval(). It logs or blocks based on the configured
 mode and rule set.
 .
 This package contains the extension built for PHP ${PHP_VER}.
EOF

cat > "$PKG_DIR/DEBIAN/conffiles" <<EOF
${MOD_INI}
${RULES_FILE}
EOF

# ---------------------------------------------------------------------------
# Maintainer scripts
# ---------------------------------------------------------------------------

cat > "$PKG_DIR/DEBIAN/postinst" <<EOF
#!/bin/sh
set -e
PHP_VER="${PHP_VER}"
if command -v phpenmod >/dev/null 2>&1; then
    phpenmod -v "\$PHP_VER" guard || true
fi
exit 0
EOF
chmod 0755 "$PKG_DIR/DEBIAN/postinst"

cat > "$PKG_DIR/DEBIAN/prerm" <<EOF
#!/bin/sh
set -e
PHP_VER="${PHP_VER}"
if command -v phpdismod >/dev/null 2>&1; then
    phpdismod -v "\$PHP_VER" guard || true
fi
exit 0
EOF
chmod 0755 "$PKG_DIR/DEBIAN/prerm"

# ---------------------------------------------------------------------------
# Build .deb
# ---------------------------------------------------------------------------

DEB_FILE="pkg/${PKG_NAME}_${DEB_VERSION}_${ARCH}.deb"
dpkg-deb --build --root-owner-group "$PKG_DIR" "$DEB_FILE"

echo "Built: $DEB_FILE"