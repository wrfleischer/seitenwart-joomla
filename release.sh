#!/bin/bash
# Baut das Paket, legt es in releases/ und trägt Version, Download und Prüfsumme in updates.xml ein
set -e
cd "$(dirname "$0")"
./build.sh > /dev/null
VERSION=$(grep -oP '(?<=<version>)[^<]+' pkg/pkg_rf_seitenwart.xml)
ZIP=pkg_rf_seitenwart_${VERSION}.zip
mkdir -p releases
cp "dist/$ZIP" releases/
cat > updates.xml <<XML
<?xml version="1.0" encoding="utf-8"?>
<updates>
	<update>
		<name>RF Seitenwart</name>
		<description>RF Seitenwart: Status, Update-Prüfung, Updates und Backups per Auftrag für Joomla.</description>
		<element>pkg_rf_seitenwart</element>
		<type>package</type>
		<client>site</client>
		<version>${VERSION}</version>
		<infourl title="RF Seitenwart – Änderungen">https://github.com/wrfleischer/rf-seitenwart-joomla/blob/main/CHANGELOG.md</infourl>
		<downloads>
			<downloadurl type="full" format="zip">https://raw.githubusercontent.com/wrfleischer/rf-seitenwart-joomla/main/releases/${ZIP}</downloadurl>
		</downloads>
		<sha256>$(sha256sum "releases/$ZIP" | cut -d' ' -f1)</sha256>
		<tags>
			<tag>stable</tag>
		</tags>
		<maintainer>Ralf Fleischer</maintainer>
		<maintainerurl>https://github.com/wrfleischer/rf-seitenwart-joomla</maintainerurl>
		<targetplatform name="joomla" version="(5\.([2-9]|[1-9][0-9])|6)\..*"/>
		<php_minimum>8.2</php_minimum>
	</update>
</updates>
XML
echo "Version $VERSION liegt bereit. Jetzt committen und pushen."
