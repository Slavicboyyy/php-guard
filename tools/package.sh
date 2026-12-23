#!/usr/bin/env bash
set -euo pipefail

PHP_VER="$1"
EXT_NAME="guard"
SO_FILE="modules/${EXT_NAME}.so"
INI_FILE="debian/${EXT_NAME}.ini"
PKG_DIR="pkg/${EXT_NAME}-php${PHP_VER}"

# 1. Determine the extension directory for this PHP version
EXT_DIR="$(php-config --extension-dir)"
EXT_DIR_NAME="$(basename "$EXT_DIR")"

# 2. Build the extension
phpize
./configure --with-php-config="$(command -v php-config)"
make -j"$(nproc)"

# 3. Assemble the package tree
rm -rf "$PKG_DIR"
mkdir -p "$PKG_DIR/usr/lib/php/${EXT_DIR_NAME}"
mkdir -p "$PKG_DIR/etc/php/${PHP_VER}/mods-available"
mkdir -p "$PKG_DIR/DEBIAN"

cp "$SO_FILE" "$PKG_DIR/usr/lib/php/${EXT_DIR_NAME}/${EXT_NAME}.so"
cp "$INI_FILE" "$PKG_DIR/etc/php/${PHP_VER}/mods-available/${EXT_NAME}.ini"

# 4. Generate a complete control file
cat > "$PKG_DIR/DEBIAN/control" <<EOF
Package: php${PHP_VER}-${EXT_NAME}
Version: ${VERSION:-0.0.0}
Architecture: amd64
Maintainer: Wieslaw Golec <wieslawgolec@crazysales.com.au>
Depends: php${PHP_VER}-common
Description: PHP security guard extension for PHP ${PHP_VER}
 php-guard hooks dangerous functions and eval(), logs every call,
 and can optionally block them according to configurable rules.
EOF

# 5. Generate maintainer scripts with the correct PHP version substituted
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

chmod +x "$PKG_DIR/DEBIAN/postinst" "$PKG_DIR/DEBIAN/prerm"

# 6. Build the .deb
dpkg-deb --build --root-owner-group "$PKG_DIR"