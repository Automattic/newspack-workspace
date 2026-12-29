#!/usr/bin/env bash
#
# test-release-wporg.sh
#
# Self-proving spec for .github/scripts/release-wporg.sh, which publishes a
# plugin and its listing images to WordPress.org.
#
# Every deploy runs for real against a scratch SVN repository. `svn` is wrapped
# to point the WordPress.org URL at that repository, and to refuse any other
# remote, so the spec can never reach wordpress.org.
#
# Needs svn, svnadmin and rsync. Skipped where they are missing, except in CI.
#
# Run: bash bin/tests/test-release-wporg.sh

set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
DEPLOY="$ROOT/.github/scripts/release-wporg.sh"

for tool in svn svnadmin rsync; do
  if ! command -v "$tool" > /dev/null; then
    if [ -n "${CI:-}" ]; then
      echo "FAIL - $tool is not installed"
      exit 1
    fi
    echo "skip - $tool is not installed"
    exit 0
  fi
done

WORK=$(mktemp -d -t release-wporg-XXXXXX)
trap 'rm -rf "$WORK"' EXIT

failures=0
check() { # <description> <expected> <actual>
  if [ "$2" = "$3" ]; then
    echo "ok   - $1"
  else
    echo "FAIL - $1"
    echo "       expected: $2"
    echo "       actual:   $3"
    failures=$((failures + 1))
  fi
}

REAL_SVN=$(command -v svn)
export REAL_SVN SVN_ROOT="file://$WORK/svn"
mkdir "$WORK/bin" "$WORK/svn"
cat > "$WORK/bin/svn" <<'STUB'
#!/usr/bin/env bash
args=()
for arg in "$@"; do
  arg="${arg/#https:\/\/plugins.svn.wordpress.org/$SVN_ROOT}"
  case "$arg" in
    http://* | https://* | svn://* | svn+ssh://*) echo "refusing remote $arg" >&2; exit 99 ;;
  esac
  args+=("$arg")
done
exec "$REAL_SVN" "${args[@]}"
STUB
printf '#!/bin/sh\n' > "$WORK/bin/sleep"
chmod +x "$WORK/bin/svn" "$WORK/bin/sleep"
export PATH="$WORK/bin:$PATH"

REPO="$SVN_ROOT/demo"
PLUGIN="$WORK/plugin"

# Version 1.0.0 is live, with a banner, an icon and a screenshot.
reset() {
  rm -rf "$WORK/svn/demo" "$WORK/seed" "$PLUGIN"
  svnadmin create "$WORK/svn/demo"
  mkdir -p "$WORK/seed/trunk" "$WORK/seed/tags/1.0.0" "$WORK/seed/assets"
  echo old > "$WORK/seed/trunk/old.php"
  echo old > "$WORK/seed/tags/1.0.0/old.php"
  for image in banner.png icon.svg screenshot-1.png; do
    echo "live $image" > "$WORK/seed/assets/$image"
  done
  "$REAL_SVN" import -q "$WORK/seed" "$REPO" -m seed
  mkdir -p "$PLUGIN"
}

build() { # <version>
  mkdir -p "$PLUGIN/release/demo"
  printf '<?php\n/**\n * Plugin Name: Demo\n * Version: %s\n */\n' "$1" > "$PLUGIN/release/demo/demo.php"
}

# The banner changes, the icon stays, the screenshot goes, and three are new.
images() {
  mkdir -p "$PLUGIN/.wordpress-org"
  echo "new banner" > "$PLUGIN/.wordpress-org/banner.png"
  echo "live icon.svg" > "$PLUGIN/.wordpress-org/icon.svg"
  echo "new jpg" > "$PLUGIN/.wordpress-org/screenshot-2.jpg"
  echo "new retina" > "$PLUGIN/.wordpress-org/screenshot 3@2x.png"
  echo "new svg" > "$PLUGIN/.wordpress-org/extra.svg"
}

deploy() { # <version> [VAR=value ...]; sets $out and $status
  local version="$1"
  shift
  status=0
  out=$(cd "$PLUGIN" && env WP_ORG_PLUGIN_NAME=demo WP_ORG_PLUGIN_VERSION="$version" \
    WP_ORG_USERNAME=user WP_ORG_PASSWORD=hunter2 "$@" bash "$DEPLOY" 2>&1) || status=$?
}

revision() { "$REAL_SVN" info --show-item revision "$REPO" | tr -d ' '; }
list() { "$REAL_SVN" ls -R "$REPO/$1" | tr '\n' ',' ; }
# The top-level directories the last commit touched.
touched() { "$REAL_SVN" log -q -v -l 1 "$REPO" | sed -nE 's#^ +[A-Z]+ /([^/ ]+).*#\1#p' | sort -u | tr '\n' ','; }
mime() { "$REAL_SVN" propget svn:mime-type "$REPO/assets/$1@"; }
has() { case "$out" in *"$1"*) echo yes ;; *) echo no ;; esac; }

LIVE_IMAGES="banner.png,icon.svg,screenshot-1.png,"
NEW_IMAGES="banner.png,extra.svg,icon.svg,screenshot 3@2x.png,screenshot-2.jpg,"

echo "# Release without an images folder"
reset; build 1.1.0; deploy 1.1.0
check "deploys" 0 "$status"
check "publishes trunk" "demo.php," "$(list trunk)"
check "publishes the tag" "demo.php," "$(list tags/1.1.0)"
check "keeps the earlier tag" "old.php," "$(list tags/1.0.0)"
check "leaves the images alone" "$LIVE_IMAGES" "$(list assets)"
check "commits nothing under assets" "tags,trunk," "$(touched)"
check "keeps the password out of the output" no "$(has hunter2)"

echo "# Release with an images folder"
reset; build 1.1.0; images; deploy 1.1.0
check "deploys" 0 "$status"
check "adds new images and removes missing ones" "$NEW_IMAGES" "$(list assets)"
check "updates a changed image" "new banner" "$("$REAL_SVN" cat "$REPO/assets/banner.png")"
check "png MIME type" image/png "$(mime banner.png)"
check "jpg MIME type" image/jpeg "$(mime screenshot-2.jpg)"
check "svg MIME type" image/svg+xml "$(mime extra.svg)"
check "MIME type on a name with a space and an @" image/png "$(mime "screenshot 3@2x.png")"
check "MIME type on an unchanged image" image/svg+xml "$(mime icon.svg)"
check "goes out in one commit" 2 "$(revision)"

echo "# Images folder left in the build by a missing .distignore line"
reset; build 1.1.0; images; cp -R "$PLUGIN/.wordpress-org" "$PLUGIN/release/demo/"; deploy 1.1.0
check "stays out of trunk" "demo.php," "$(list trunk)"
check "stays out of the tag" "demo.php," "$(list tags/1.1.0)"

echo "# Images folder with no images"
reset; build 1.1.0; mkdir "$PLUGIN/.wordpress-org"; echo x > "$PLUGIN/.wordpress-org/notes.txt"; deploy 1.1.0
check "still deploys the code" "0 demo.php," "$status $(list tags/1.1.0)"
check "keeps the live images" "$LIVE_IMAGES" "$(list assets)"

echo "# Version already tagged"
reset; build 1.0.0; images; deploy 1.0.0
check "exits cleanly with the warning" "0 yes" "$status $(has '::warning::Tag 1.0.0 already exists')"
check "commits nothing" 1 "$(revision)"

echo "# Header and package version disagree"
reset; build 1.0.9; images; deploy 1.1.0
check "refuses" "1 yes" "$status $(has "declares version '1.0.9'")"
check "commits nothing" 1 "$(revision)"

echo "# Readme pins an older stable tag"
reset; build 1.1.0; printf 'Stable tag: 1.0.0\n' > "$PLUGIN/release/demo/readme.txt"; deploy 1.1.0
check "refuses" "1 yes" "$status $(has "has 'Stable tag: 1.0.0'")"
check "commits nothing" 1 "$(revision)"
reset; build 1.1.0; printf 'Stable tag: trunk\n' > "$PLUGIN/release/demo/readme.txt"; deploy 1.1.0
check "publishes when the readme says trunk" "0 2" "$status $(revision)"

echo "# Images only"
reset; images; deploy 1.0.0 WP_ORG_IMAGES_ONLY=true
check "uploads without a build, for a published version" 0 "$status"
check "mirrors the images" "$NEW_IMAGES" "$(list assets)"
check "commits nothing outside assets" "assets," "$(touched)"
check "sets the MIME type" image/png "$(mime banner.png)"
check "keeps the password out of the output" no "$(has hunter2)"
deploy 1.0.0 WP_ORG_IMAGES_ONLY=true
check "a second run has nothing to commit" "0 yes 2" "$status $(has 'Nothing to commit') $(revision)"

reset; build 1.1.0; images; deploy 1.1.0 WP_ORG_IMAGES_ONLY=true
check "ignores a build and an unpublished version" "assets, old.php, 1.0.0/,1.0.0/old.php," "$(touched) $(list trunk) $(list tags)"

reset; deploy 1.0.0 WP_ORG_IMAGES_ONLY=true
check "refuses without an images folder" "1 1" "$status $(revision)"

reset; images; "$REAL_SVN" rm -q "$REPO/assets" -m "no assets"; deploy 1.0.0 WP_ORG_IMAGES_ONLY=true
check "creates a missing assets directory" "0 $NEW_IMAGES" "$status $(list assets)"

echo "# Dry run"
reset; build 1.1.0; images; deploy 1.1.0 WP_ORG_DRY_RUN=true WP_ORG_USERNAME= WP_ORG_PASSWORD=
check "a release needs no credentials and commits nothing" "0 1" "$status $(revision)"
check "shows the pending tag" yes "$(has 'tags/1.1.0')"
check "shows the pending images" yes "$(has 'assets/screenshot-2.jpg')"
reset; images; deploy 1.0.0 WP_ORG_IMAGES_ONLY=true WP_ORG_DRY_RUN=true WP_ORG_USERNAME= WP_ORG_PASSWORD=
check "an images-only run commits nothing" "0 1 yes" "$status $(revision) $(has 'assets/screenshot-2.jpg')"
deploy 1.0.0 WP_ORG_IMAGES_ONLY=true WP_ORG_PASSWORD=
check "a real run refuses without credentials" "1 1" "$status $(revision)"

echo "# Plugin zips"
for plugin in newspack-newsletters super-cool-ad-inserter republication-tracker-tool botcreds-agent-access; do
  rm -rf "$WORK/zip"
  mkdir -p "$WORK/zip/in/.wordpress-org"
  echo x > "$WORK/zip/in/.wordpress-org/banner.png"
  echo x > "$WORK/zip/in/plugin.php"
  (cd "$WORK/zip/in" && rsync -r . ../out --exclude-from="$ROOT/plugins/$plugin/.distignore")
  check "$plugin leaves the images out" "plugin.php" "$(ls -A "$WORK/zip/out")"
done

if [ "$failures" -gt 0 ]; then
  echo "$failures check(s) failed."
  exit 1
fi
echo "All checks passed."
