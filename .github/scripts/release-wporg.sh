#!/usr/bin/env bash
#
# Deploy a freshly built plugin to the WordPress.org SVN repository.
#
# Monorepo-aware replacement for the legacy newspack-scripts release-wporg.sh:
#   - The version comes from WP_ORG_PLUGIN_VERSION (the plugin's package.json
#     version, set by the workflow) rather than a `vX.Y.Z` git tag. The legacy
#     script parsed `git tag --list 'v*'`, which never matches the monorepo's
#     `<pkgName>@<version>` tags.
#   - Runs from the plugin directory, where `release:archive` produced the
#     deployable `release/<plugin>/` folder.
#
# The listing images (banner, icon, screenshots) live in the plugin's
# `.wordpress-org/` folder and are committed to the SVN `assets/` directory
# together with the release. The folder is a full mirror: an image missing from
# it is removed from WordPress.org. A plugin with no images there keeps whatever
# `assets/` already holds.
#
# Required environment:
#   WP_ORG_PLUGIN_NAME      Name of the release/ subdir produced by release:archive.
#   WP_ORG_PLUGIN_VERSION   Version to deploy (e.g. 3.33.5). Not needed when
#                           WP_ORG_IMAGES_ONLY is set.
#   WP_ORG_USERNAME         WordPress.org SVN username. Not needed for a dry run.
#   WP_ORG_PASSWORD         WordPress.org SVN password. Not needed for a dry run.
# Optional:
#   WP_ORG_PLUGIN_SLUG      WordPress.org slug, when it differs from the subdir
#                           name. Defaults to the name.
#   WP_ORG_IMAGES_ONLY      "true" uploads the listing images and nothing else.
#                           Needs no build, and ignores whether the version is
#                           already published.
#   WP_ORG_DRY_RUN          "true" prints the pending SVN changes and commits
#                           nothing.

set -euo pipefail

: "${WP_ORG_PLUGIN_NAME:?WP_ORG_PLUGIN_NAME is required}"
IMAGES_ONLY="${WP_ORG_IMAGES_ONLY:-false}"
DRY_RUN="${WP_ORG_DRY_RUN:-false}"
if [ "$IMAGES_ONLY" != "true" ]; then
  : "${WP_ORG_PLUGIN_VERSION:?WP_ORG_PLUGIN_VERSION is required}"
fi
if [ "$DRY_RUN" != "true" ]; then
  : "${WP_ORG_USERNAME:?WP_ORG_USERNAME is required}"
  : "${WP_ORG_PASSWORD:?WP_ORG_PASSWORD is required}"
fi

WP_ORG_PLUGIN_SLUG="${WP_ORG_PLUGIN_SLUG:-$WP_ORG_PLUGIN_NAME}"

SVN_PLUGINS_URL="https://plugins.svn.wordpress.org"
SVN_REPO_LOCAL_PATH="release/svn"
SVN_REPO_URL="$SVN_PLUGINS_URL/$WP_ORG_PLUGIN_SLUG"
SVN_TAG="${WP_ORG_PLUGIN_VERSION:-}"
IMAGES_DIR="$PWD/.wordpress-org"

# Mirroring a folder that holds no images would empty the listing, so the
# folder only counts once there is at least one image in it.
has_images=false
if [ -d "$IMAGES_DIR" ]; then
  if [ -n "$( find "$IMAGES_DIR" -maxdepth 1 -type f \( -name '*.png' -o -name '*.jpg' -o -name '*.jpeg' -o -name '*.gif' -o -name '*.svg' \) )" ]; then
    has_images=true
  else
    echo "::warning::$IMAGES_DIR holds no images. Leaving the ones on WordPress.org as they are."
  fi
fi

# Mirror the listing images into the checkout's assets/ directory.
sync_images() {
  mkdir -p assets
  rsync -rc --delete --exclude='.DS_Store' "$IMAGES_DIR/" assets/
}

# Stage adds and deletes. The greps are guarded with `|| true` because a clean
# state (e.g. a first deploy with no deletions) makes grep exit non-zero, which
# under `set -o pipefail` would abort the script before `svn ci`. The path
# starts at column 9 of `svn stat`.
stage_changes() {
  svn stat | { grep '^?' || true; } | cut -c9- | xargs -r -I x svn add x@
  svn stat | { grep '^!' || true; } | cut -c9- | xargs -r -I x svn rm --force x@
}

# Without an image MIME type, WordPress.org serves the file as a download
# instead of showing it in the browser.
set_image_mime_type() {
  local extension="$1" mime_type="$2" image
  for image in assets/*."$extension"; do
    [ -e "$image" ] || continue
    svn propset -q svn:mime-type "$mime_type" "$image@"
  done
}
set_image_mime_types() {
  set_image_mime_type png image/png
  set_image_mime_type jpg image/jpeg
  set_image_mime_type jpeg image/jpeg
  set_image_mime_type gif image/gif
  set_image_mime_type svg image/svg+xml
}

commit_changes() {
  local message="$1" changes
  changes=$( svn stat )
  if [ -z "$changes" ]; then
    echo "::notice::WordPress.org already matches. Nothing to commit."
    return
  fi
  if [ "$DRY_RUN" = "true" ]; then
    echo "Pending changes ($message):"
    printf '%s\n' "$changes"
    echo "::notice::Dry run. Nothing was committed to WordPress.org."
    return
  fi
  svn ci --no-auth-cache --username "$WP_ORG_USERNAME" --password "$WP_ORG_PASSWORD" -m "$message"
}

if [ "$IMAGES_ONLY" = "true" ]; then
  if [ "$has_images" != "true" ]; then
    echo "::error::No listing images found in $IMAGES_DIR. Nothing to upload."
    exit 1
  fi
  # Only assets/ is checked out, so this run has no trunk or tags to change.
  rm -rf "$SVN_REPO_LOCAL_PATH"
  mkdir -p "$SVN_REPO_LOCAL_PATH" && cd "$SVN_REPO_LOCAL_PATH"
  svn checkout -q --depth empty "$SVN_REPO_URL" .
  svn update -q --set-depth infinity assets
  sync_images
  stage_changes
  set_image_mime_types
  commit_changes "Update listing images"
  exit 0
fi

if [ ! -d "release/$WP_ORG_PLUGIN_NAME" ]; then
  echo "::error::release/$WP_ORG_PLUGIN_NAME not found. The build must run release:archive first."
  exit 1
fi

# The version WordPress.org serves comes from the main plugin file's `Version:`
# header: these plugins ship `Stable tag: trunk`, so readme.txt carries no
# version at all and the header is the only marker an update check reads.
# WP_ORG_PLUGIN_VERSION comes from package.json instead, and the two are
# written by different halves of the release (semantic-release stamps the
# header, finalize-package-versions.cjs commits package.json). Assert they
# agree on the built artifact, so the value that decides what publishes is
# checked rather than assumed.
main_file=$( { grep -ilE '^[[:space:]]*\*?[[:space:]]*Plugin Name:' "release/$WP_ORG_PLUGIN_NAME"/*.php || true; } | head -n 1 )
if [ -z "$main_file" ]; then
  echo "::error::No plugin header found in release/$WP_ORG_PLUGIN_NAME. Cannot confirm the version WordPress.org would serve."
  exit 1
fi
header_line=$( grep -m1 -iE '^[[:space:]]*\*?[[:space:]]*Version:' "$main_file" || true )
header_version=$( printf '%s' "$header_line" | sed -E 's/.*[Vv]ersion:[[:space:]]*//; s/[[:space:]].*$//' )
if [ "$header_version" != "$WP_ORG_PLUGIN_VERSION" ]; then
  echo "::error::$main_file declares version '${header_version:-none}' but this deploy is publishing $WP_ORG_PLUGIN_VERSION. WordPress.org reads the header, so the artifact would go out mislabelled."
  exit 1
fi

# WordPress.org serves the tag that trunk's readme.txt names as stable. A
# readme pinned to an older version would publish this release into SVN while
# sites keep receiving the pinned one, so refuse anything but trunk or the
# version going out.
stable_tag=$( grep -m1 -iE '^[[:space:]]*Stable tag:' "release/$WP_ORG_PLUGIN_NAME/readme.txt" 2>/dev/null | sed -E 's/^[^:]*:[[:space:]]*//; s/[[:space:]]*$//' || true )
if [ -n "$stable_tag" ] && [ "$stable_tag" != "trunk" ] && [ "$stable_tag" != "$WP_ORG_PLUGIN_VERSION" ]; then
  echo "::error::release/$WP_ORG_PLUGIN_NAME/readme.txt has 'Stable tag: $stable_tag'. WordPress.org would keep serving $stable_tag instead of $WP_ORG_PLUGIN_VERSION. Set it to 'trunk'."
  exit 1
fi

mkdir -p "$SVN_REPO_LOCAL_PATH" && cd "$SVN_REPO_LOCAL_PATH"

# Nothing is published when this version is already tagged on WordPress.org.
# That is expected when re-running a deploy, and it is also the last guard
# behind the workflow's version gate -- so it annotates the run rather than
# passing quietly, because on any other run it means the build carried the
# wrong version and the release never reached wordpress.org.
if svn ls "$SVN_REPO_URL/tags/$SVN_TAG" > /dev/null 2>&1; then
  echo "::warning::Tag $SVN_TAG already exists on WordPress.org; nothing deployed. Expected on a re-run -- otherwise check that $SVN_TAG is the version this run released."
  exit 0
fi

# Brief pause to avoid a 429 from the WP.org SVN server.
sleep 3

svn checkout -q "$SVN_REPO_URL" .

rm -rf trunk
cp -r "../$WP_ORG_PLUGIN_NAME" ./trunk
# .distignore already keeps the images out of the build. This covers a plugin
# that adds the folder without that line.
rm -rf ./trunk/.wordpress-org
cp -r ./trunk "./tags/$SVN_TAG"

if [ "$has_images" = "true" ]; then
  sync_images
fi
stage_changes
if [ "$has_images" = "true" ]; then
  set_image_mime_types
fi
commit_changes "Deploy version $SVN_TAG"
