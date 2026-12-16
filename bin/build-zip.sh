#!/usr/bin/env bash
# Builds a release zip with only what the plugin needs at run time.
# Regenerates the two generated folders first: vendor-prefixed/ (PHP libraries under the
# PPMD\Vendor namespace, made by Strauss) and build/ (the editor script). Needs PHP, Composer
# and npm.
set -euo pipefail
cd "$(dirname "$0")/.."

composer install --no-interaction --quiet
rm -rf vendor-prefixed
vendor/bin/strauss --info=false >/dev/null 2>&1 || vendor/bin/strauss
[ -d node_modules ] || npm ci --no-audit --no-fund
npm run build --silent >/dev/null
slug=purpleplatypus-markdown-importer
version=$(sed -n 's/^ \* Version: *//p' purpleplatypus-markdown-importer.php)
out="dist/${slug}-${version}.zip"
mkdir -p dist
rm -f "$out"
tmp=$(mktemp -d)
mkdir "$tmp/$slug"
# src-js/, package.json and composer.json are the source of build/ and vendor-prefixed/; the
# plugin directory requires the source of compiled code to be included.
cp -R purpleplatypus-markdown-importer.php uninstall.php readme.txt LICENSE assets build data languages src vendor-prefixed src-js package.json webpack.config.js composer.json "$tmp/$slug/"
# Strauss leaves composer metadata and tests of the bundled libraries behind.
find "$tmp/$slug" -name '.DS_Store' -delete
( cd "$tmp" && zip -qr "$OLDPWD/$out" "$slug" )
rm -rf "$tmp"
echo "$out"
