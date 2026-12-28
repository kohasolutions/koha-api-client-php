#!/usr/bin/env bash
# Publishes a release: refuses unless the live test of exactly this source passed and CI is green. The tag is
# the release: Packagist reads the tag from GitHub, so a published version should never be moved.
#   bash tools/release.sh 1.0.0 --check    only say whether it could be published
#   bash tools/release.sh 1.0.0            check everything, then publish
set -euo pipefail
cd "$(dirname "$0")/.."
V=${1:?usage: tools/release.sh <version> [--check]}
TAG="v$V"
stop() { echo "Not released: $*"; exit 1; }
[ -z "$(git status --porcelain)" ] || stop "commit everything first."
grep -q "const VERSION = '$V'" tests/live/run.php || stop "tests/live/run.php says a different version."
grep -q "^## \[$V\]" CHANGELOG.md || stop "CHANGELOG.md has no '## [$V]' entry."
[ -f test-run.txt ] || stop "no test-run.txt: run ./run live."
[[ $(tail -n 1 test-run.txt) == *" 0 failed" ]] || stop "test-run.txt does not show a passing run."
sha=$(find src -name '*.php' | LC_ALL=C sort | xargs cat | sha256sum | cut -c1-64)
grep -q "source sha256 $sha\$" test-run.txt || stop "the source changed after the live test: run it again."
git fetch -q origin main
[ "$(git rev-parse HEAD)" = "$(git rev-parse origin/main)" ] || stop "push main first."
[ "$(gh run list -c "$(git rev-parse HEAD)" -w ci.yml -L 1 --json conclusion --jq '.[0].conclusion')" = success ] || stop "CI has not passed on this commit."
[ "${2:-}" != --check ] || { echo "Ready to release $TAG"; exit 0; }
asset=$(mktemp -d)/test-run-$TAG.txt
cp test-run.txt "$asset"
notes=$(awk -v v="## [$V]" 'index($0, v) == 1 { on = 1; next } /^## / && on { exit } on' CHANGELOG.md)
git tag -a "$TAG" -m "koha-api-client $V"
git push origin "$TAG"
gh release create "$TAG" "$asset" --title "koha-api-client $V" --notes "$notes"
echo "Tagged $TAG. Packagist follows within minutes."
