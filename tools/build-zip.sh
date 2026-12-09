#!/bin/sh
# Builds dist/Routable-<version>.zip, the plugin as Zen Cart's Plugin Manager installs it: unzip it into the store's
# zc_plugins/ folder, which gives zc_plugins/Routable/<version>/ (manifest.php, Installer/, admin/, catalog/).
#
#   tools/build-zip.sh
#
# The version is manifest.php's pluginVersion. Run composer install first: it puts the prefixed PHP SDK in
# vendor-prefixed/, the only copy the plugin loads. The zip carries the SDK's src/ and licence, not Composer's
# loader (the plugin has its own). Needs zip.
set -eu

cd "$(dirname "$0")/.."
version="$(sed -n "s/.*'pluginVersion' => '\(v[0-9][0-9.]*\)'.*/\1/p" plugin/manifest.php)"
[ -n "$version" ] || { echo "build-zip: no pluginVersion in plugin/manifest.php" >&2; exit 2; }
sdk="plugin/catalog/includes/modules/payment/routable/vendor-prefixed"
[ -f "$sdk/routable/routable-php/src/RoutableClient.php" ] || { echo "build-zip: run composer install first (no prefixed SDK)" >&2; exit 2; }

work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT
target="$work/Routable/$version"
mkdir -p "$target"
cp -R plugin/. "$target/"
cp README.md CHANGELOG.md LICENSE "$target/"
rm -rf "$target/catalog/includes/modules/payment/routable/vendor-prefixed/composer" \
	"$target/catalog/includes/modules/payment/routable/vendor-prefixed/autoload.php"
find "$work" -name .DS_Store -delete

mkdir -p dist
zip_file="$(pwd)/dist/Routable-$version.zip"
rm -f "$zip_file"
(cd "$work" && zip -qrX "$zip_file" Routable)
echo "dist/Routable-$version.zip"
