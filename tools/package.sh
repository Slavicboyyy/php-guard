#!/usr/bin/env bash
set -euo pipefail

PHP_VER="$1"
EXT_NAME="guard"
SO_FILE="modules/${EXT_NAME}.so"
INI_FILE="packaging/${EXT_NAME}.ini"   # adjust if you kept debian/guard.ini
RULES_FILE="packaging/rules.conf"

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
EXT_DIR="$(php-config --extension-dir)"
EXT_DIR_NAME="$(basename "$EXT_DIR")"

phpize
./configure --with-php-config="$(command -v php-config)"
make -j"$(nproc)"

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

cp "$SO_FILE"  "$PKG_DIR/usr/lib/php/${EXT_DIR_NAME}/${EXT_NAME}.so"
cp "$INI_FILE" "$PKG_DIR/etc/php/${PHP_VER}/mods-available/${EXT_NAME}.ini"
cp "$RULES_FILE" "$PKG_DIR/etc/php-guard/${PHP_VER}/rules.conf"

# ---------------------------------------------------------------------------
# DEBIAN/control
# ---------------------------------------------------------------------------
awk -v php_ver="$PHP_VER" -v deb_version="$DEB_VERSION" -v arch="$ARCH" '{
    gsub(/@PHP_VER@/, php_ver)
    gsub(/@DEB_VERSION@/, deb_version)
    gsub(/@ARCH@/, arch)
    print
}' packaging/control.in > "$PKG_DIR/DEBIAN/control"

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