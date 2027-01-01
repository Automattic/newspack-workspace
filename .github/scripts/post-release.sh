#!/usr/bin/env bash
#
# Post-release branch maintenance for the monorepo, run after the `release` job.
#
# After a release on the `release` branch:
#   - reset the single-serving `alpha` branch onto `release` (when the release
#     came from an alpha merge), or merge `release` into `alpha` otherwise.
#     ALPHA_SYNC=merge, which the workflow sets on a dispatched run, always
#     merges;
#   - restore `workspace:*` for any internal workspace dep that the release
#     concretized (see restore_workspace_deps below);
#   - merge `release` back into the repository's default branch so they stay in
#     sync (then restore workspace:* there too).
#
# A merge that conflicts is not discarded: the conflicted tree is committed to a
# `post-release/conflicts/<target>-<timestamp>` branch and opened as a draft PR,
# and the Slack alert links to it. Conflicts here are fresh each release rather
# than one recurring conflict, so escalations are timestamped and older
# untouched ones are closed as superseded. The job still exits non-zero.
#
# This lives in the monorepo (not packages/scripts, which mirrors the legacy
# newspack-scripts repo and is overwritten by the daily sync) and targets the
# repo's actual default branch rather than the hard-coded `trunk` the legacy
# script used. Uses node only for the small workspace-deps rewrite (preinstalled
# on ubuntu-latest runners); otherwise pure git.

set -euo pipefail

# The default branch the legacy script called "trunk"; resolved dynamically so
# this works whether the repo's default is `main` or `trunk`.
DEFAULT_BRANCH=$(git remote show origin | sed -n 's/.*HEAD branch: //p')
DEFAULT_BRANCH=${DEFAULT_BRANCH:-main}

# The last commit here is the automated release commit; the one before it
# carries the merge info used to decide whether the release came from alpha.
SECOND_TO_LAST_COMMIT_MSG=$(git log -n 1 --skip 1 --pretty=format:"%s")

# Branch prefix for escalation PRs (see escalate_conflict). Supersede keys on
# this prefix rather than on the commit subject: the subject is deliberately the
# same conventional `chore(release): merge in release <tag>` form every other
# back-merge uses, and a reviewer's `commit --amend --no-edit` carries it
# forward unchanged — so it cannot distinguish a bot escalation from a finished
# one. A branch name survives amends.
ESCALATION_BRANCH_PREFIX="post-release/conflicts"
# Branch stem for the other escalation: a merge that succeeded and could not be
# published. Separate from the conflicts prefix because the two carry different
# trees and ask the reviewer for different work — resolve markers there, approve
# and merge here.
SYNC_BRANCH_PREFIX="sync/release-to"

# Restore workspace:* for any internal monorepo dep
# (newspack-{scripts,components,colors,icons,motion}) in every plugin/theme
# package.json, then commit if anything changed.
#
# Why: @semantic-release/npm's prepare step rewrites "workspace:*" to a concrete
# version in package.json before publishing to npm (npm can't consume
# workspace:*), and @semantic-release/git then commits that change to the
# `release` branch as part of the release commit. Resetting alpha onto release
# (and merging release into the default branch) carries those concrete versions
# forward, but pnpm-lock.yaml at the workspace root is keyed to workspace:* —
# the next `pnpm install --frozen-lockfile` then fails with
# ERR_PNPM_OUTDATED_LOCKFILE. Restoring workspace:* here keeps both branches
# consistent with the lockfile and lets the next trunk→alpha promotion merge
# cleanly without any manual restoration dance.
#
# The commit (when needed) carries [skip ci] so it doesn't re-trigger
# release.yml — the alpha branch tip is then a chore[skip ci], same as today,
# and the team's normal promotion merge commit later (without [skip ci]) is
# what fires release.yml.
#
# Split in two: stage_workspace_deps_restore does the rewrite and staging,
# restore_workspace_deps_and_commit wraps it in a commit. The escalation path
# needs the staging without the commit, because its branch has to carry exactly
# one commit for the `git commit --amend --no-edit` in the PR body to work.
stage_workspace_deps_restore() {
  node -e '
    const fs = require("fs"), path = require("path");
    const WS_PACKAGES = ["newspack-scripts", "newspack-components", "newspack-colors", "newspack-icons", "newspack-motion"];
    // "packages" belongs here too: msr pins the shared packages the same way
    // it pins plugins and themes, and pnpm-lock.yaml is keyed to workspace:*
    // for all three roots. Leaving packages out is what made every release
    // since need a hand-written restore PR.
    const roots = ["packages", "plugins", "themes"];
    const changed = [];
    for (const r of roots) {
      if (!fs.existsSync(r)) continue;
      for (const name of fs.readdirSync(r)) {
        const pj = path.join(r, name, "package.json");
        if (!fs.existsSync(pj)) continue;
        const src = fs.readFileSync(pj, "utf8");
        const indentMatch = src.match(/\n(\t+|[ ]+)"/);
        const indent = indentMatch ? indentMatch[1] : "  ";
        const trail = src.endsWith("\n") ? "\n" : "";
        const j = JSON.parse(src);
        let dirty = false;
        for (const section of ["dependencies", "devDependencies", "peerDependencies"]) {
          if (!j[section]) continue;
          for (const pkg of WS_PACKAGES) {
            if (j[section][pkg] && j[section][pkg] !== "workspace:*") {
              j[section][pkg] = "workspace:*";
              dirty = true;
            }
          }
        }
        if (!dirty) continue;
        fs.writeFileSync(pj, JSON.stringify(j, null, indent) + trail);
        changed.push(pj);
      }
    }
    for (const f of changed) process.stdout.write(f + "\0");
  ' | while IFS= read -r -d "" f; do
    git add -- "$f"
  done
}

restore_workspace_deps_and_commit() {
  local branch="$1"
  stage_workspace_deps_restore
  if [ -n "$(git status --porcelain)" ]; then
    git commit -m "chore(release): restore workspace:* deps after release [skip ci]"
    echo "[post-release] Restored workspace:* deps on $branch."
  fi
}

# Attribute each conflicting file to the incoming release-side commit that last
# touched it, so the alert can name who to route to. Emits one
# "<file><TAB><PR><TAB><author>" row per input path ($1 = newline-separated
# paths). This identifies the *incoming* change being merged forward, not sole
# blame — the merge is mutual (the target branch changed the file too). PR and
# author are left empty when unresolvable (commit has no "(#NNN)", etc.).
attribute_conflicts() {
  local files="$1"
  [ -z "$files" ] && return 0
  local mb f meta subj author pr
  mb=$(git merge-base HEAD release 2>/dev/null || true)
  while IFS= read -r f; do
    [ -z "$f" ] && continue
    subj=""; author=""; pr=""
    if [ -n "$mb" ]; then
      # --no-merges so attribution lands on the squash commit carrying "(#NNN)",
      # not a promotion-merge commit (which has no PR ref in its subject).
      meta=$(git log "$mb"..release -1 --no-merges --format='%s%x09%an' -- "$f" 2>/dev/null || true)
      if [ -n "$meta" ]; then
        # Split from the right: the format is "<subject><TAB><author>" and an
        # author name has no tab, so a literal tab inside the subject can't
        # corrupt the author field.
        subj=${meta%$'\t'*}
        author=${meta##*$'\t'}
        # Prefer the trailing "(#NNN)" squash-merge PR ref; fall back to the last
        # bare "#NNN" so an issue ref earlier in the subject isn't mistaken for it.
        pr=$(printf '%s' "$subj" | grep -oE '\(#[0-9]+\)' | tail -1 | tr -cd '0-9' || true)
        if [ -n "$pr" ]; then
          pr="#$pr"
        else
          pr=$(printf '%s' "$subj" | grep -oE '#[0-9]+' | tail -1 || true)
        fi
      fi
    fi
    printf '%s\t%s\t%s\n' "$f" "$pr" "$author"
  done <<< "$files"
}

# Close open bot-opened PRs whose head branch starts with $1 and whose base is
# $2, pointing them at the new one ($3 = its URL). $4 is this run's own bot
# identity, used to tell an untouched PR from one someone is working on. $5 is
# the sentence explaining why the old one is obsolete, which differs by kind.
#
# Shared by both escalation paths. Each release produces a *different* conflict
# set rather than re-presenting one unresolved conflict, and each rejected push
# carries a different commit range, so in both cases a stale PR describes work
# that no longer exists. Once a human has pushed to it the PR is theirs, and
# closing it would discard their work.
#
# The test is the head commit's **committer**, not its author. The resolution
# recipe in the PR body ends in `git commit --amend --no-edit`, and amending
# rewrites the committer while carrying the original author forward — so an
# author check would still read as the bot and close the very PR a person had
# just finished. Anything unresolvable (a missing head, an API error) skips the
# PR: leaving a stale escalation open costs noise, closing a live one costs work.
#
# Cross-repository heads are excluded first, because neither of the other two
# tests authenticates anything. This repo is public and takes PRs from forks; a
# fork names its own head branch and writes its own commit identity, so a fork
# PR can present both the escalation branch prefix and the bot's committer email
# and have this job comment on and close it. Escalation branches are always
# pushed to this repo, so nothing real is lost by ignoring the rest.
supersede_bot_prs() {
  local stem="$1" target="$2" new_url="$3" bot_identity="$4" reason="$5"
  local new_number="${3##*/}"
  local prs n head_sha committer
  # --limit 100 is not pagination-shy: every run closes every escalation PR it
  # matches, so the steady state is one open per target. Passing 100 means the
  # closing has failed on that many consecutive conflicted syncs, and the
  # truncation is then the least of the problems — reaching this ceiling is a
  # signal worth noticing, not a case worth paginating for.
  prs=$(STEM="$stem" \
    gh pr list --base "$target" --state open --limit 100 \
      --json number,headRefName,isCrossRepository \
      --jq '.[]
            | select(.isCrossRepository | not)
            | select(.headRefName | startswith(env.STEM))
            | .number' 2>/dev/null) || prs=""
  for n in $prs; do
    [ "$n" = "$new_number" ] && continue
    head_sha=$(gh pr view "$n" --json headRefOid --jq '.headRefOid' 2>/dev/null) || head_sha=""
    [ -z "$head_sha" ] && continue
    # {owner}/{repo} is resolved by gh from the checkout's remote, so this needs
    # no GITHUB_REPOSITORY.
    committer=$(gh api "repos/{owner}/{repo}/commits/$head_sha" --jq '.commit.committer.email' 2>/dev/null) || committer=""
    if [ -z "$committer" ] || [ "$committer" != "$bot_identity" ]; then
      continue
    fi
    gh pr comment "$n" --body "Superseded by $new_url. $reason" > /dev/null 2>&1 || true
    if gh pr close "$n" > /dev/null 2>&1; then
      echo "[post-release] Superseded PR #$n."
    else
      echo "[post-release] Could not close superseded PR #$n."
    fi
  done
}

# Push a conflicted merge to a branch and open a draft PR, instead of throwing
# the conflicted tree away.
#
# Why: aborting the merge leaves the resolution nowhere to happen on GitHub, so
# it lands as a direct push to alpha/main with no PR and a bare "Merge branch
# 'release'" subject — unreviewed, and not greppable alongside the bot's
# back-merges. Committing the conflict here gives the resolution a reviewable
# home, and the conventional subject means `commit --amend --no-edit` leaves it
# matching every other back-merge.
#
# $1 = target branch. $2 = the commit to restore the local branch to when done,
# captured before the merge. $3 = the newline-separated conflicting paths the
# caller captured. Prints the PR URL on stdout, empty if escalation could not
# complete; everything else goes to stderr so it cannot contaminate that value.
#
# Always leaves the tree clean on $2: this runs on the already-failed path, and
# an escalation hiccup must not preempt the Slack alert or strand the second
# sync target. Returns 2 when the escalation branch itself is refused, so the
# alert can say no PR exists, and 0 otherwise.
escalate_conflict() {
  local target="$1" saved="$2" conflicts="$3"
  local url="" body="" branch="" bot_identity="" err_file="" f q stages
  local path_list="" marker_rows="" structural_rows="" structural_note="" ci_note="" marker_count=0 structural_count=0 structural_shown=0 row="" extra_note=""

  # Every conflicting path is listed, and the ones without markers are named
  # for the side that changed what. Staging keeps whichever copy is in the tree,
  # so a deletion or a binary change on one side is lost quietly unless the body
  # says which copy was kept and how to take the other. Classified before
  # staging, while the index still records which side touched each path (stage
  # 2 is the target, stage 3 is `release`). Both lists are capped so the body
  # stays within GitHub's 65,536-character limit, and anything over a cap is
  # counted rather than dropped silently. Rows without markers are capped by
  # length, not count, because each carries its path twice and a long path can
  # triple a row; they get the larger share since a resolver cannot find them
  # by grepping. The printed commands take `release`'s copy from HEAD^2, the
  # release commit this merge recorded, rather than a local `release` branch
  # the resolver may not have current. HEAD^2 is quoted because zsh with
  # extendedglob reads an unquoted `^` as a glob.
  while IFS= read -r f; do
    [ -z "$f" ] && continue
    q=$(printf '%q' "$f")
    if [ -f "$f" ] && grep -qE '^<<<<<<< |^>>>>>>> ' -- "$f" 2>/dev/null; then
      marker_count=$((marker_count + 1))
      [ "$marker_count" -le 50 ] && marker_rows+="- \`$f\`: conflict markers."$'\n'
      continue
    fi
    structural_count=$((structural_count + 1))
    stages=$(git --literal-pathspecs ls-files -u -- "$f" | awk '{print $3}' | tr -d '\n')
    case "$stages" in
      *2*3*) row="- \`$f\`: changed on both sides with no markers (likely binary); \`$target\`'s copy is staged. \`git --literal-pathspecs checkout 'HEAD^2' -- $q\` takes \`release\`'s." ;;
      *2*) row="- \`$f\`: \`release\` deleted it and \`$target\` changed it; \`$target\`'s copy is staged. \`git --literal-pathspecs rm -- $q\` takes the deletion." ;;
      *3*) row="- \`$f\`: \`$target\` deleted it and \`release\` changed it; \`release\`'s copy is staged. \`git --literal-pathspecs rm -- $q\` keeps the deletion." ;;
      *) row="- \`$f\`: no markers; staged as the merge left it." ;;
    esac
    [ $(( ${#structural_rows} + ${#row} )) -gt 40000 ] && continue
    structural_rows+="$row"$'\n'
    structural_shown=$((structural_shown + 1))
  done <<< "$conflicts"
  if [ "$structural_count" -gt "$structural_shown" ]; then
    extra_note+="- …and $((structural_count - structural_shown)) more without markers. The build log's CONFLICT lines name every one."$'\n'
  fi
  if [ "$marker_count" -gt 50 ]; then
    extra_note+="- …and $((marker_count - 50)) more with conflict markers. \`git grep -l -e '^<<<<<<< '\` on this branch lists them, along with any file that quotes a marker."$'\n'
  fi
  path_list="${structural_rows}${marker_rows}${extra_note}"
  [ -z "$path_list" ] && path_list="(none recorded; check the build log)"
  if [ -n "$structural_rows" ]; then
    structural_note="Paths without markers are structural conflicts. Staging kept one side without asking, so check each against what \`$target\` intended."
  fi
  if [ "$marker_count" -gt 0 ]; then
    ci_note="**CI on this branch will be red, and that is expected** — the tree still carries conflict markers. It goes green once they are resolved."
  else
    ci_note="**Check every path below before merging.** None carries conflict markers, so CI can pass while a structural choice is still undecided."
  fi

  # Staging is what resolves the unmerged index entries, since git refuses to
  # commit while any path is still unmerged, and it puts the markers in the tree
  # verbatim, which is the point. Scoped to the conflicting paths rather than
  # `-u` or `-A`: either of those would also sweep up unrelated work sitting in
  # the workspace, and the `git reset --hard` below then destroys it locally
  # after publishing it on the escalation branch. `-A` within the pathspec so a
  # modify/delete conflict resolved as a deletion still stages.
  if ! printf '%s\n' "$conflicts" | git --literal-pathspecs add -A --pathspec-from-file=- >&2; then
    echo "[post-release] Could not stage the conflicted paths; skipping escalation." >&2
    git merge --abort > /dev/null 2>&1 || true
    git reset --hard "$saved" >&2 || true
    return 0
  fi

  # Fold the workspace:* restore into this same commit. Every other merge in
  # this script pairs one with the other, and a back-merge that skips it carries
  # the release's concretized internal versions into the target, where
  # `pnpm install --frozen-lockfile` rejects them. It has to be *this* commit,
  # not a second one, because the PR body's `git commit --amend --no-edit`
  # only reaches the tip. Guarded: a package.json that is itself conflicted
  # won't parse, and that must not preempt the alert.
  if ! stage_workspace_deps_restore >&2; then
    echo "[post-release] Could not restore workspace:* on the escalation branch; the resolver has to run it." >&2
  fi

  if ! git commit -q -m "chore(release): merge in release $LATEST_VERSION_TAG" >&2; then
    echo "[post-release] Could not commit the conflicted tree; skipping escalation." >&2
    git merge --abort > /dev/null 2>&1 || true
    git reset --hard "$saved" >&2 || true
    return 0
  fi
  # Taken from the commit this run just made rather than hardcoded, so the
  # supersede check can never drift out of step with the identity `Configure
  # git` sets in release.yml.
  bot_identity=$(git log -1 --format='%ce') || bot_identity=""
  # Named after the commit as well as the clock. The timestamp alone resolves to
  # one second, and two escalations for the same target inside that second
  # produce the same branch name — the second push is then rejected as a
  # non-fast-forward and that escalation is lost, having already reported the
  # conflict. The commit SHA makes the name unique whatever the clock says.
  branch="$ESCALATION_BRANCH_PREFIX/${target}-$(date -u +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"

  if ! git push origin "HEAD:refs/heads/$branch" >&2; then
    echo "[post-release] Could not push $branch; skipping escalation." >&2
    git reset --hard "$saved" >&2 || true
    return 2
  fi

  body=$(cat <<EOF
The post-release sync could not merge \`release\` into \`$target\`, so the conflicted merge is pushed here for a person to finish.

- Release: \`$LATEST_VERSION_TAG\`
- Build: ${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-}

${ci_note}

To resolve:

\`\`\`
gh pr checkout $branch
# resolve the conflict markers, and decide each path listed without them
git add -u
git commit --amend --no-edit
git push --force-with-lease
\`\`\`

Then mark this PR ready for review and **merge it — do not squash**. \`$target\` has to genuinely contain \`release\`, or the next release reproduces this conflict.

Conflicting paths:

${path_list}
${structural_note}
EOF
)

  # stderr goes to a file, never into $url. gh writes advisory lines there on a
  # *successful* create (an untracked file left in the tree draws "uncommitted
  # changes"), and folding them in would leave the URL behind a warning, fail
  # the prefix match below, and report a PR that exists as missing.
  err_file=$(mktemp 2>/dev/null) || err_file=""
  url=$(gh pr create --draft --base "$target" --head "$branch" \
    --title "Post-release sync conflict: release into $target" \
    --body "$body" 2>"${err_file:-/dev/null}") || url=""
  url=$(printf '%s\n' "$url" | grep -m1 '^https://' || true)
  if [ -z "$url" ] && [ -n "$err_file" ]; then
    echo "[post-release] gh pr create failed: $(tr '\n' ' ' < "$err_file")" >&2
  fi
  [ -n "$err_file" ] && rm -f "$err_file"

  if [ -n "$url" ]; then
    echo "[post-release] Opened escalation PR $url for $target." >&2
    supersede_bot_prs "$ESCALATION_BRANCH_PREFIX/$target-" "$target" "$url" "$bot_identity" \
      "Each release conflicts on a different set of files, so this one describes a merge that no longer exists." >&2
  else
    echo "[post-release] Conflict pushed to $branch, but no PR was opened." >&2
  fi

  git reset --hard "$saved" >&2 || true
  printf '%s' "$url"
}

# Turn a rejected push into a mergeable PR instead of ending the run.
#
# Why: when the push fails the merge has already succeeded, so the work exists —
# but only in the runner's workspace, and it dies with it. A bare push under
# `set -euo pipefail` ends the script before notify_slack, so the failure
# reaches nobody and shows only as a red job on a workflow whose reds are
# routine, while the target falls further behind with each release.
#
# Unlike the conflict path, the tree here is finished: no markers, nothing to
# resolve. The PR is mergeable as-is and its CI is real signal rather than red
# by construction, so it is opened ready rather than draft.
#
# $1 = target branch. $2 = the commit to restore the local branch to. $3 = the
# rejected push output, for the PR body. Prints the PR URL on stdout, empty if
# escalation could not complete; everything else goes to stderr.
#
# Always leaves the tree clean on $2, for the same reason the conflict path
# does: this is the already-failed path, and a hiccup here must not preempt the
# Slack alert or strand the rest of the run. Returns 2 when the sync branch
# itself is refused, 0 otherwise. A refusal that follows the token and the
# commits, such as the workflow-scope one, refuses a new branch carrying the
# same commits as well, so then there is no PR and someone with the missing
# rights has to push the merge. The caller says so in the alert.
escalate_push_rejection() {
  local target="$1" saved="$2" push_output="$3"
  local url="" body="" branch="" bot_identity="" err_file="" range="" count=""

  bot_identity=$(git log -1 --format='%ce') || bot_identity=""
  branch="$SYNC_BRANCH_PREFIX-${target}-$(date -u +%Y%m%d-%H%M%S)-$(git rev-parse --short HEAD)"
  count=$(git rev-list --count "$saved..HEAD" 2>/dev/null) || count="?"
  range="$(git rev-parse --short "$saved")..$(git rev-parse --short HEAD)"

  # Never quote a remote URL's credentials back into a public PR body. Nothing
  # in a scope rejection carries one today, but this text is machine-generated
  # from a stream that can contain a remote URL, and the PR body is the point
  # where it would become public.
  push_output=$(printf '%s' "$push_output" | sed -E 's#(https?://)[^/[:space:]@]+@#\1***@#g')

  if ! git push origin "HEAD:refs/heads/$branch" >&2; then
    echo "[post-release] Could not push $branch either; skipping escalation." >&2
    git reset --hard "$saved" >&2 || true
    return 2
  fi

  body=$(cat <<EOF
The post-release sync merged \`release\` into \`$target\` cleanly, but could not push it. The finished merge is here instead.

- Release: \`$LATEST_VERSION_TAG\`
- Commits: $count ($range)
- Build: ${GITHUB_SERVER_URL:-https://github.com}/${GITHUB_REPOSITORY:-}/actions/runs/${GITHUB_RUN_ID:-}

Nothing needs resolving — this is the same tree the sync built. Review and **merge it, and do not squash**. \`$target\` has to genuinely contain \`release\`, or the next release reproduces this.

What the push said:

\`\`\`
$push_output
\`\`\`
EOF
)

  err_file=$(mktemp 2>/dev/null) || err_file=""
  url=$(gh pr create --base "$target" --head "$branch" \
    --title "Post-release sync: release into $target" \
    --body "$body" 2>"${err_file:-/dev/null}") || url=""
  url=$(printf '%s\n' "$url" | grep -m1 '^https://' || true)
  if [ -z "$url" ] && [ -n "$err_file" ]; then
    echo "[post-release] gh pr create failed: $(tr '\n' ' ' < "$err_file")" >&2
  fi
  [ -n "$err_file" ] && rm -f "$err_file"

  if [ -n "$url" ]; then
    echo "[post-release] Opened sync PR $url for $target." >&2
    supersede_bot_prs "$SYNC_BRANCH_PREFIX-$target-" "$target" "$url" "$bot_identity" \
      "Each rejected push carries a different commit range, so this one describes a merge that no longer exists." >&2
  else
    echo "[post-release] Merge pushed to $branch, but no PR was opened." >&2
  fi

  git reset --hard "$saved" >&2 || true
  printf '%s' "$url"
}

# Notify Slack about a failed post-release merge into $1, if Slack is configured.
# $2 (optional) is a newline-separated list of "<file><TAB><PR><TAB><author>"
# rows (see attribute_conflicts); when present the files are named in the message
# — with the incoming PR/author — so readers can tell what needs reconciling and
# who to ping without opening the build log.
# $3 (optional) is the escalation PR URL; when present it is linked last, so the
# alert routes straight to where the fix goes.
# $4 (optional) is the kind of failure — "merge" (the default), "push",
# "merge-stranded" or "push-stranded". They need different words: a rejected
# push means the merge succeeded and only publishing it failed, and telling a
# reader the merge failed would send them looking for a conflict that does not
# exist. The "-stranded" kinds are failures whose escalation branch was refused
# too, so no PR exists and the reader has to be told who can finish it.
notify_slack() {
  local target="$1"
  local conflicts="${2:-}"
  local pr_url="${3:-}"
  local kind="${4:-merge}"
  if [ -z "${SLACK_CHANNEL_ID:-}" ] || [ -z "${SLACK_AUTH_TOKEN:-}" ]; then
    echo "[post-release] Missing Slack channel ID and/or token. Cannot notify."
    return
  fi
  echo "[post-release] Notifying the team on Slack."
  # Build the JSON payload with node (already used in this script) rather than
  # hand-rolling it: the conflict list is variable-length and newline-separated,
  # and raw newlines aren't valid inside a JSON string literal. node's
  # JSON.stringify escapes the message text correctly.
  # A merge with many conflicts could otherwise blow past Slack's 3000-char
  # section-text limit, which makes chat.postMessage reject the payload and drop
  # the whole alert — exactly the large-messy-merge case this naming exists for.
  # So cap the named list and hard-trim the text (the build link is appended last
  # and never trimmed, so it always survives).
  local payload
  # Pass SLACK_CHANNEL_ID inline: the node child reads it from process.env, which
  # only sees *exported* vars; forwarding it explicitly (like TARGET/CONFLICTS)
  # decouples delivery from how the workflow happens to set it. The GITHUB_* vars
  # node reads are always exported by the Actions runtime, so they stay ambient.
  payload=$(TARGET="$target" CONFLICTS="$conflicts" PR_URL="$pr_url" KIND="$kind" SLACK_CHANNEL_ID="$SLACK_CHANNEL_ID" node -e '
    const MAX_FILES = 10;
    const MAX_TEXT = 2900;
    const items = (process.env.CONFLICTS || "")
      .split("\n")
      .map((s) => s.trim())
      .filter(Boolean)
      .map((line) => {
        const [file, pr, author] = line.split("\t");
        return { file, pr: pr || "", author: author || "" };
      });
    const pushed = process.env.KIND === "push" || process.env.KIND === "push-stranded";
    const what = pushed
      ? `push to \`${process.env.TARGET}\` was rejected`
      : `merge to \`${process.env.TARGET}\` failed`;
    const stranded = {
      "push-stranded": "\nThe push to a sync branch was refused too, so there is no PR. Someone whose credentials have the rights this push likely lacked (for a workflow file, the workflow scope) has to push the merge.",
      "merge-stranded": "\nThe push to an escalation branch was refused too, so there is no PR. Someone whose credentials have the rights this push likely lacked (for a workflow file, the workflow scope) has to redo the merge and resolve it.",
    }[process.env.KIND] || "";
    const header = `⚠️ Post-release ${what} for: \`${process.env.GITHUB_REPOSITORY}\`.${stranded}`;
    const runUrl = `${process.env.GITHUB_SERVER_URL}/${process.env.GITHUB_REPOSITORY}/actions/runs/${process.env.GITHUB_RUN_ID}`;
    // The PR link rides in the footer, not the body: the trim below only ever
    // slices body, so the two links a reader needs can never be cut.
    const prLink = process.env.PR_URL
      ? `\n<${process.env.PR_URL}|${pushed ? "Open the sync PR" : "Open the resolution PR"}>`
      : "";
    const footer = `\nCheck <${runUrl}|the build> for details.${prLink}`;
    let body = "";
    if (items.length) {
      const shown = items.slice(0, MAX_FILES);
      const repoUrl = `${process.env.GITHUB_SERVER_URL}/${process.env.GITHUB_REPOSITORY}`;
      let list = shown.map((it) => {
        // Render the PR ref as a Slack hyperlink (<url|label>) — a bare "#297" is
        // plain text in Slack (no repo context to auto-link). GitHub redirects
        // /pull/N to the issue if N is actually an issue, so /pull/ is safe.
        const prLink = it.pr ? `<${repoUrl}/pull/${it.pr.replace(/^#/, "")}|${it.pr}>` : "";
        const who = prLink && it.author ? `${prLink} (${it.author})` : prLink || it.author;
        return who ? `• \`${it.file}\` — incoming: ${who}` : `• \`${it.file}\``;
      }).join("\n");
      if (items.length > MAX_FILES) {
        list += `\n• …and ${items.length - MAX_FILES} more`;
      }
      body = "\nConflicting files:\n" + list;
    }
    let text = header + body + footer;
    if (text.length > MAX_TEXT) {
      // Backstop for pathologically long paths: trim on a line boundary so we
      // never sever a `path` backtick pair (an unclosed backtick makes Slack
      // swallow the rest as inline code, including the build link). The MAX_FILES
      // cap above keeps this from firing in practice.
      const room = Math.max(0, MAX_TEXT - header.length - footer.length - 2);
      const trimmed = body.slice(0, room).split("\n").slice(0, -1).join("\n");
      text = header + trimmed + "\n…" + footer;
    }
    process.stdout.write(JSON.stringify({
      channel: process.env.SLACK_CHANNEL_ID,
      blocks: [{ type: "section", text: { type: "mrkdwn", text } }],
    }));
  ') || {
    # node missing/erroring must not abort the script (set -e) on this
    # already-failed path. Don't go silent either: fall back to a minimal
    # hand-rolled alert (fixed text, no variable conflict list → no JSON-escaping
    # hazard) so the team is still notified the merge failed.
    echo "[post-release] Slack payload build failed; sending minimal fallback alert."
    local fallback_pr="" fallback_what="merge to \`$target\` failed" fallback_stranded=""
    [ -n "$pr_url" ] && fallback_pr=" Resolution PR: $pr_url"
    case "$kind" in
      push|push-stranded)
        fallback_what="push to \`$target\` was rejected"
        [ -n "$pr_url" ] && fallback_pr=" Sync PR: $pr_url"
        ;;
    esac
    case "$kind" in
      merge-stranded) fallback_stranded=" The push to an escalation branch was refused too, so there is no PR." ;;
      push-stranded) fallback_stranded=" The push to a sync branch was refused too, so there is no PR." ;;
    esac
    payload="{\"channel\":\"$SLACK_CHANNEL_ID\",\"blocks\":[{\"type\":\"section\",\"text\":{\"type\":\"mrkdwn\",\"text\":\"⚠️ Post-release $fallback_what for: \`$GITHUB_REPOSITORY\`.$fallback_stranded Check <$GITHUB_SERVER_URL/$GITHUB_REPOSITORY/actions/runs/$GITHUB_RUN_ID|the build> for details.$fallback_pr\"}}]}"
  }
  if [ -z "$payload" ]; then
    echo "[post-release] Empty Slack payload; skipping notification."
    return
  fi
  curl \
    --data "$payload" \
    -H "Content-type: application/json" \
    -H "Authorization: Bearer $SLACK_AUTH_TOKEN" \
    -X POST https://slack.com/api/chat.postMessage \
    -s > /dev/null
}

# Tracks whether any release -> branch sync hit a conflict. We attempt every
# sync (so each gets its own Slack ping) but exit non-zero at the end if any
# failed, so the job goes red instead of silently passing on an aborted merge.
sync_failed=0

# A rejected push to $1 after a successful merge: escalate it to a sync PR,
# alert, and carry on to the next target. $2 = the commit to restore $1 to,
# $3 = what the push said. Shared by alpha and the default branch, because a
# bare push under `set -e` ends the run at the first refusal, before the other
# target is synced and before anyone is told.
handle_rejected_push() {
  local target="$1" saved="$2" push_output="$3" rc=0 kind=push
  echo "[post-release] Push to $target was rejected."
  printf '%s\n' "$push_output" >&2
  pr_url=$(escalate_push_rejection "$target" "$saved" "$push_output") || rc=$?
  [ "$rc" -eq 2 ] && kind=push-stranded
  notify_slack "$target" "" "$pr_url" "$kind"
  sync_failed=1
}

# A failed merge into $1: escalate the conflicted tree to a draft PR, alert, and
# carry on. $2 = the commit to restore $1 to, $3 = the conflicting paths,
# $4 = their attribution rows for the alert.
handle_conflict() {
  local target="$1" saved="$2" conflicts="$3" attributed="$4" rc=0 kind=merge
  pr_url=$(escalate_conflict "$target" "$saved" "$conflicts") || rc=$?
  [ "$rc" -eq 2 ] && kind=merge-stranded
  notify_slack "$target" "$attributed" "$pr_url" "$kind"
  sync_failed=1
}

git pull origin release

# Names the release in the merge subjects. The checkout is the commit that
# triggered the run, which predates the tags this release created, so
# `git describe` from there returns a tag from an earlier release. RELEASED_TAGS
# is the release job's list of tags this run created. One release can cut
# several; from that list, the foundation plugin's `newspack@` tag is preferred.
# A run_post_release dispatch that releases nothing passes none, so fall back to
# the nearest tag, read only after the pull above has reached the release tip.
LATEST_VERSION_TAG=$(printf '%s\n' "${RELEASED_TAGS:-}" | grep -m 1 '^newspack@' || true)
if [ -z "$LATEST_VERSION_TAG" ]; then
  LATEST_VERSION_TAG=$(printf '%s\n' "${RELEASED_TAGS:-}" | grep -m 1 . || true)
fi
if [ -z "$LATEST_VERSION_TAG" ]; then
  LATEST_VERSION_TAG=$(git describe --tags --abbrev=0 2>/dev/null || echo "release")
fi

git checkout alpha
# Captured before each merge so escalate_conflict can put the branch back
# exactly where it was after committing the conflicted tree away to its own
# branch. The two targets are independent and both can fail in one run.
saved=$(git rev-parse HEAD)

# ALPHA_SYNC=merge rules out the reset. A dispatched run can start some time
# after the release it follows: the commit read above is then not the one the
# release came from, and alpha may hold work that release does not.
if [ "${ALPHA_SYNC:-auto}" != merge ] && echo "$SECOND_TO_LAST_COMMIT_MSG" | grep -q '^Merge .*alpha'; then
  echo "[post-release] Release came from the alpha branch. Resetting alpha onto release."
  # The alpha branch is single-serving; discard its history after a release.
  git reset --hard release --
  restore_workspace_deps_and_commit alpha
  # No sync PR for this one: the reset discards alpha's history, so a branch
  # carrying it could not merge into alpha. An alert is what a refusal gets.
  if ! push_output=$(git push --force origin alpha 2>&1); then
    echo "[post-release] Force push to alpha was rejected."
    printf '%s\n' "$push_output" >&2
    notify_slack alpha "" "" push
    sync_failed=1
  fi
else
  echo "[post-release] Release came from a non-alpha branch (e.g. a hotfix), or this run was dispatched. Merging release into alpha."
  if git merge --no-ff release -m "chore(release): merge in release $LATEST_VERSION_TAG"; then
    restore_workspace_deps_and_commit alpha
    if ! push_output=$(git push origin alpha 2>&1); then
      handle_rejected_push alpha "$saved" "$push_output"
    fi
  else
    # Capture the conflicting paths while the index still has unmerged entries;
    # the escalation commit below stages them and clears that state.
    # core.quotePath=false keeps non-ASCII paths literal (not octal-escaped &
    # double-quoted), so attribution lookups match and the alert shows real names.
    conflicts=$(git -c core.quotePath=false diff --name-only --diff-filter=U)
    # Attribute before escalating: attribute_conflicts resolves `git merge-base
    # HEAD release`, and the escalation commit moves HEAD, which would silently
    # change the merge base and blame the wrong commits.
    attributed=$(attribute_conflicts "$conflicts")
    echo "[post-release] Post-release merge to alpha failed."
    handle_conflict alpha "$saved" "$conflicts" "$attributed"
  fi
fi

echo "[post-release] Merging release into $DEFAULT_BRANCH."
git checkout "$DEFAULT_BRANCH"
saved=$(git rev-parse HEAD)
if git merge --no-ff release -m "chore(release): merge in release $LATEST_VERSION_TAG"; then
  restore_workspace_deps_and_commit "$DEFAULT_BRANCH"
  # Captured rather than left to `set -e`, which would end the run here with the
  # finished merge existing only in this workspace and nothing said to anyone.
  if ! push_output=$(git push origin "$DEFAULT_BRANCH" 2>&1); then
    handle_rejected_push "$DEFAULT_BRANCH" "$saved" "$push_output"
  fi
else
  # Capture the conflicting paths while the index still has unmerged entries;
  # the escalation commit below stages them and clears that state.
  # core.quotePath=false keeps non-ASCII paths literal (not octal-escaped &
  # double-quoted), so attribution lookups match and the alert shows real names.
  conflicts=$(git -c core.quotePath=false diff --name-only --diff-filter=U)
  # See the alpha branch above: attribution must precede the escalation commit.
  attributed=$(attribute_conflicts "$conflicts")
  echo "[post-release] Post-release merge to $DEFAULT_BRANCH failed."
  handle_conflict "$DEFAULT_BRANCH" "$saved" "$conflicts" "$attributed"
fi

if [ "$sync_failed" -ne 0 ]; then
  echo "[post-release] One or more post-release syncs failed (see above); failing the job."
  exit 1
fi
