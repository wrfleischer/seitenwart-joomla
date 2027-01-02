#!/bin/bash
# Baut das installierbare Joomla-Paket nach dist/pkg_rf_seitenwart_<version>.zip
set -e
cd "$(dirname "$0")"
VERSION=$(grep -oP '(?<=<version>)[^<]+' pkg/pkg_rf_seitenwart.xml)
rm -rf pkg/packages dist && mkdir -p pkg/packages dist
for d in src/*/; do n=$(basename "$d"); (cd "$d" && zip -qr "../../pkg/packages/$n.zip" . -x '*.DS_Store'); done
(cd pkg && zip -qr "../dist/pkg_rf_seitenwart_${VERSION}.zip" pkg_rf_seitenwart.xml script.php packages)
rm -rf pkg/packages
ls -la dist
