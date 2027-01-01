#!/usr/bin/env bash
#
# test-post-release-escalation.sh
#
# Self-proving spec for the conflict-escalation path in
# .github/scripts/post-release.sh, exercised against a throwaway origin with gh
# and curl stubbed, so nothing reaches GitHub or Slack.
#
# The path only runs on a push to `release`, so a PR can never exercise it: the
# first time a change here is observed for real is during a release, on the
# already-failed branch, where a mistake either strands `main` or destroys work.
# That is what these cases stand in for.
#
# Some guard defects this code has actually had. Two are easy to reintroduce:
#
#   - Superseding must key on the head commit's *committer*, not its author.
#     `git commit --amend --no-edit` — the last step of the recipe the
#     escalation PR itself prints — rewrites the committer but carries the
#     original author forward, so an author check reads a PR someone just
#     finished as untouched and closes it.
#   - The escalation commit must also restore `workspace:*`. Every other merge
#     in the script pairs the two, and a back-merge that skips it carries the
#     release's concretized internal versions into the target, where
#     `pnpm install --frozen-lockfile` rejects them. It has to be that same
#     commit: the amend recipe only reaches the tip.
#
# Run: bash bin/tests/test-post-release-escalation.sh

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
SUT="$SCRIPT_DIR/../../.github/scripts/post-release.sh"
BOT_EMAIL="newspack-release-bot@users.noreply.github.com"

[ -f "$SUT" ] || { echo "FAIL: $SUT not found"; exit 1; }
command -v node > /dev/null || { echo "FAIL: node is required (post-release.sh uses it)"; exit 1; }
# The gh stub applies the caller's --jq with real jq rather than reimplementing
# the filter. That is the difference between testing the script's jq and testing
# the stub's idea of it -- a hand-rolled filter silently stopped matching when a
# second escalation kind arrived with a different branch stem.
command -v jq > /dev/null || { echo "FAIL: jq is required (the gh stub applies --jq with it)"; exit 1; }

WORK=$(mktemp -d -t post-release-XXXXXX)
trap 'rm -rf "$WORK"' EXIT

# Isolate from whatever git environment this happens to run in. A global
# commit.gpgsign or tag.gpgSign is enough to fail every commit here for reasons
# that have nothing to do with the code under test, and husky's core.hooksPath
# would run the workspace's hooks against these scratch repos.
#
# Scrubbing the whole GIT_* namespace, not just pointing the two config files at
# scratch: GIT_CONFIG_GLOBAL and GIT_CONFIG_SYSTEM neutralise config *files*,
# and several variables override those per process. Measured against this spec
# before the scrub — GIT_CONFIG_COUNT/KEY/VALUE injected a user.email straight
# past GIT_CONFIG_GLOBAL, GIT_TEMPLATE_DIR seeded a failing hook into every
# scratch repo, and GIT_COMMITTER_EMAIL broke the one case that distinguishes a
# committer from an author. GIT_DIR and GIT_WORK_TREE are the sharp end of the
# same class: they aim git at a repo this spec never created.
for _git_var in $(compgen -v | grep '^GIT_'); do unset "$_git_var"; done
unset _git_var
export GIT_CONFIG_GLOBAL="$WORK/gitconfig"
export GIT_CONFIG_SYSTEM=/dev/null
export HUSKY=0
: > "$GIT_CONFIG_GLOBAL"

failures=0
pass() { echo "  ok   $1"; }
fail() { echo "  FAIL $1"; failures=$((failures + 1)); }
check() { # check <label> <expected> <actual>
  if [ "$2" = "$3" ]; then pass "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}

# ---------------------------------------------------------------------------
# Fixture: a bare origin with main/alpha/release, where a hotfix on `release`
# and unrelated work on both targets touch the same line of the same file --
# the shape of the 2026-08-20 sync failure. `release` also carries a
# concretized workspace dep, the way semantic-release leaves one.
# ---------------------------------------------------------------------------
setup_fixture() { # setup_fixture <case-name> [modify-delete|delete-modify|binary|many|many-structural|glob]; echoes the case root
  local root="$WORK/$1" shape="${2:-}"
  mkdir -p "$root/bin" "$root/state"

  cat > "$root/bin/gh" <<'GH'
#!/usr/bin/env bash
set -uo pipefail
[ "${GH_STUB_FAIL:-0}" = "1" ] && { echo "stubbed gh failure" >&2; exit 4; }

# Apply whatever --jq the caller passed, with real jq, so the script's own
# filters are what get exercised rather than a reimplementation of them.
jq_expr=""; prev=""
for a in "$@"; do [ "$prev" = "--jq" ] && jq_expr="$a"; prev="$a"; done
emit() {
  if [ -n "$jq_expr" ]; then printf '%s' "$1" | jq -r "$jq_expr"; else printf '%s\n' "$1"; fi
}

case "${1:-} ${2:-}" in
  "pr create")
    # Real gh writes advisory lines to stderr on a *successful* create; the
    # script must not fold them into the URL it captures.
    echo "Warning: 1 uncommitted change" >&2
    n=$(( $(cat "$CASE_ROOT/state/counter" 2>/dev/null || echo 0) + 1 ))
    echo "$n" > "$CASE_ROOT/state/counter"
    head=""; base=""
    while [ $# -gt 0 ]; do
      case "$1" in
        --head)  head="$2" ;;
        --base)  base="$2" ;;
        --draft) echo "$n" >> "$CASE_ROOT/state/drafts" ;;
        --body)  printf '%s' "$2" > "$CASE_ROOT/state/body-$n.md" ;;
      esac
      shift
    done
    printf '%s\t%s\t%s\n' "$n" "$head" "$base" >> "$CASE_ROOT/state/open-prs"
    echo "https://github.com/acme/repo/pull/$n"
    ;;
  "pr list")
    base=""; prev=""
    for a in "$@"; do [ "$prev" = "--base" ] && base="$a"; prev="$a"; done
    json="["; sep=""
    while IFS=$'\t' read -r n head b; do
      [ "$b" = "$base" ] || continue
      grep -qx "$n" "$CASE_ROOT/state/closed" 2>/dev/null && continue
      cross=false
      grep -qx "$n" "$CASE_ROOT/state/cross-repo" 2>/dev/null && cross=true
      json="$json$sep{\"number\":$n,\"headRefName\":\"$head\",\"isCrossRepository\":$cross}"
      sep=","
    done < "$CASE_ROOT/state/open-prs" 2>/dev/null || true
    emit "$json]"
    ;;
  "pr view")
    # Resolved live, so a force-push by a "human" is visible here the way it
    # would be to real gh.
    head=$(grep "^$3	" "$CASE_ROOT/state/open-prs" 2>/dev/null | tail -1 | cut -f2)
    emit "{\"headRefOid\":\"$(git -C "$CASE_ROOT/work" rev-parse "refs/remotes/origin/$head" 2>/dev/null)\"}"
    ;;
  "api"*)
    sha="${2##*/}"
    emit "{\"commit\":{\"author\":{\"email\":\"$(git -C "$CASE_ROOT/work" log -1 --format=%ae "$sha" 2>/dev/null)\"},\"committer\":{\"email\":\"$(git -C "$CASE_ROOT/work" log -1 --format=%ce "$sha" 2>/dev/null)\"}}}"
    ;;
  "pr comment") echo "$3" >> "$CASE_ROOT/state/commented" ;;
  "pr close")   echo "$3" >> "$CASE_ROOT/state/closed" ;;
esac
GH

  cat > "$root/bin/curl" <<'CURL'
#!/usr/bin/env bash
prev=""
for a in "$@"; do [ "$prev" = "--data" ] && printf '%s\n' "$a" >> "$CASE_ROOT/state/slack.json"; prev="$a"; done
CURL
  chmod +x "$root/bin/gh" "$root/bin/curl"

  git init -q --bare "$root/origin.git"
  git -C "$root/origin.git" symbolic-ref HEAD refs/heads/main

  git init -q -b main "$root/seed"
  # Identity is addressed to the fixture with -C, never with a bare `git config`
  # after a cd. A bare one writes to whatever repo the cwd happens to be in, so a
  # cd that is missing or wrong lands it in the real checkout, which then quietly
  # authors real commits under it until someone reads a git log.
  git -C "$root/seed" config user.email seed@example.com
  git -C "$root/seed" config user.name seed
  (
    cd "$root/seed"
    mkdir -p packages/components/src/wizard plugins/newspack-plugin
    printf 'export const wizard = 1;\n' > packages/components/src/wizard/index.js
    printf '{"name":"p","dependencies":{"newspack-components":"workspace:*"}}\n' > plugins/newspack-plugin/package.json
    printf 'export const list = 1;\n' > packages/components/src/legacy.js
    [ "$shape" = binary ] && printf 'm\0base' > plugins/newspack-plugin/strings.mo
    if [ "$shape" = many ]; then
      for i in $(seq 1 55); do printf 'export const n = 1;\n' > "packages/components/src/m$i.js"; done
    fi
    [ "$shape" = glob ] && printf 'export const g = 1;\n' > 'packages/components/src/g[1].js'
    if [ "$shape" = many-structural ]; then
      mkdir -p packages/components/src/retired/a-module-long-since-folded-into-the-shared-library
      for i in $(seq 1 220); do printf 'export const n = 1;\n' > "packages/components/src/retired/a-module-long-since-folded-into-the-shared-library/f$i.js"; done
    fi
    git add -A && git commit -qm base
    git branch alpha && git branch release

    git checkout -q release
    printf 'export const wizard = 2; // hotfix\n' > packages/components/src/wizard/index.js
    printf '{"name":"p","dependencies":{"newspack-components":"3.4.5"}}\n' > plugins/newspack-plugin/package.json
    # The modify/delete shape: release fixes a file main has since removed.
    [ "$shape" = modify-delete ] && printf 'export const list = 2; // hotfix\n' > packages/components/src/legacy.js
    # The reverse: release removes a file main has since changed.
    [ "$shape" = delete-modify ] && git rm -q packages/components/src/legacy.js
    [ "$shape" = binary ] && printf 'm\0release' > plugins/newspack-plugin/strings.mo
    if [ "$shape" = many ]; then
      for i in $(seq 1 55); do printf 'export const n = 2; // release\n' > "packages/components/src/m$i.js"; done
    fi
    [ "$shape" = glob ] && printf 'export const g = 2; // release\n' > 'packages/components/src/g[1].js'
    if [ "$shape" = many-structural ]; then
      for i in $(seq 1 220); do printf 'export const n = 2; // release\n' > "packages/components/src/retired/a-module-long-since-folded-into-the-shared-library/f$i.js"; done
    fi
    git commit -qam "fix(wizard): refetch after the installer adds plugins (#893)"
    git tag newspack-plugin@1.2.3
    git commit -q --allow-empty -m "chore(release): 1.2.3 [skip ci]"

    for b in main alpha; do
      git checkout -q "$b"
      printf 'export const wizard = 3; // %s\n' "$b" > packages/components/src/wizard/index.js
      [ "$shape" = modify-delete ] && git rm -q packages/components/src/legacy.js
      [ "$shape" = delete-modify ] && printf 'export const list = 3; // %s\n' "$b" > packages/components/src/legacy.js
      [ "$shape" = binary ] && printf 'm\0%s' "$b" > plugins/newspack-plugin/strings.mo
      if [ "$shape" = many ]; then
        for i in $(seq 1 55); do printf 'export const n = 3; // %s\n' "$b" > "packages/components/src/m$i.js"; done
      fi
      [ "$shape" = glob ] && printf 'export const g = 3; // %s\n' "$b" > 'packages/components/src/g[1].js'
      [ "$shape" = many-structural ] && git rm -rq packages/components/src/retired/a-module-long-since-folded-into-the-shared-library
      git commit -qam "feat(components): shared EmptyState component (#854)"
    done
    git checkout -q main
    git remote add origin "$root/origin.git"
    git push -q origin main alpha release --tags
  )

  git clone -q "$root/origin.git" "$root/work"
  git -C "$root/work" config user.name newspack-release-bot
  git -C "$root/work" config user.email "$BOT_EMAIL"
  git -C "$root/work" config pull.ff only
  git -C "$root/work" checkout -q alpha
  git -C "$root/work" checkout -q main
  git -C "$root/work" checkout -q release
  # Kept outside the work tree: an untracked file there is exactly what the
  # scoped staging protects, so the runner must not depend on one surviving.
  cp "$SUT" "$root/post-release.sh"
  chmod +x "$root/post-release.sh"
  echo "$root"
}

# Refuse pushes to one branch on the origin, which is what a ruleset or the
# PAT workflow-scope restriction does. A pre-receive hook is the only faithful
# way to get a rejected push out of a local remote: the merge still succeeds,
# and only publishing it fails.
refuse_pushes_to() { # refuse_pushes_to <case-root> <branch>
  cat > "$1/origin.git/hooks/pre-receive" <<HOOK
#!/usr/bin/env bash
while read -r _ _ ref; do
  if [ "\$ref" = "refs/heads/$2" ]; then
    echo "remote: refusing to allow a Personal Access Token to create or update workflow .github/workflows/release.yml without workflow scope" >&2
    exit 1
  fi
done
exit 0
HOOK
  chmod +x "$1/origin.git/hooks/pre-receive"
}

# Refuse every push, as a scope refusal that follows the token and the commits
# would: the sync branch carrying the same commits is refused as well.
refuse_all_pushes() { # refuse_all_pushes <case-root>
  cat > "$1/origin.git/hooks/pre-receive" <<'HOOK'
#!/usr/bin/env bash
echo "remote: refusing to allow a Personal Access Token to create or update workflow .github/workflows/release.yml without workflow scope" >&2
exit 1
HOOK
  chmod +x "$1/origin.git/hooks/pre-receive"
}

make_merge_clean() { # make_merge_clean <case-root>
  (
    cd "$1/work"
    for b in alpha main; do
      git checkout -q "$b"
      git checkout -q release -- packages/components/src/wizard/index.js
      git commit -qam "align $b"
      git push -q origin "$b"
    done
    git checkout -q release
  )
}

run_sut() { # run_sut <case-root> [env assignments...]; echoes the exit code
  local root="$1"; shift
  local rc=0
  (
    cd "$root/work"
    export CASE_ROOT="$root"
    export PATH="$root/bin:$PATH"
    export SLACK_CHANNEL_ID=C123 SLACK_AUTH_TOKEN=tok
    export GITHUB_SERVER_URL=https://github.com GITHUB_REPOSITORY=acme/repo GITHUB_RUN_ID=999
    for kv in "$@"; do export "${kv?}"; done
    "$root/post-release.sh"
  ) > "$root/state/run.log" 2>&1 || rc=$?
  echo "$rc"
}

esc_branch() { git -C "$1/work" branch -r | grep -o "post-release/conflicts/$2-[0-9a-f-]*" | tail -1; }

# ---------------------------------------------------------------------------
echo "case: a conflict escalates instead of being discarded"
# ---------------------------------------------------------------------------
R=$(setup_fixture escalates)
check "job fails" 1 "$(run_sut "$R")"
B=$(esc_branch "$R" main)
check "an escalation branch for main was pushed" 1 "$([ -n "$B" ] && echo 1 || echo 0)"
check "one for alpha too" 1 "$([ -n "$(esc_branch "$R" alpha)" ] && echo 1 || echo 0)"
check "two draft PRs opened" 2 "$(wc -l < "$R/state/open-prs" | tr -d ' ')"
check "gh stderr did not swallow the URL" 0 "$(grep -c 'no PR was opened' "$R/state/run.log")"
check "the tip is a merge commit" 2 "$(git -C "$R/work" log -1 --format=%p "origin/$B" | wc -w | tr -d ' ')"
check "the branch name carries the commit, not just the clock" 1 \
  "$(echo "$B" | grep -cE 'main-[0-9]{8}-[0-9]{6}-[0-9a-f]{7,}$')"
check "exactly one commit above the target (the amend recipe needs this)" \
  1 "$(git -C "$R/work" rev-list --count --first-parent "main..origin/$B")"
check "subject matches every other back-merge" \
  "chore(release): merge in release newspack-plugin@1.2.3" \
  "$(git -C "$R/work" log -1 --format=%s "origin/$B")"
check "conflict markers are on the branch" 1 \
  "$(git -C "$R/work" show "origin/$B:packages/components/src/wizard/index.js" | grep -c '^<<<<<<< ')"
check "workspace:* restored in that same commit" \
  'workspace:*' \
  "$(git -C "$R/work" show "origin/$B:plugins/newspack-plugin/package.json" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>process.stdout.write(JSON.parse(s).dependencies["newspack-components"]))')"
for b in alpha main; do
  check "$b was restored to its pre-merge commit" \
    "$(git -C "$R/work" rev-parse "origin/$b")" "$(git -C "$R/work" rev-parse "$b")"
done
check "working tree left clean" "" "$(git -C "$R/work" status --porcelain)"
check "both targets alerted Slack" 2 "$(wc -l < "$R/state/slack.json" | tr -d ' ')"
check "the alert links the escalation PR" 2 "$(grep -c 'Open the resolution PR' "$R/state/slack.json")"

# ---------------------------------------------------------------------------
echo "case: superseding spares a PR someone has resolved"
# ---------------------------------------------------------------------------
R=$(setup_fixture supersede)
run_sut "$R" > /dev/null                       # PRs 1 (alpha) and 2 (main)
AB=$(esc_branch "$R" alpha)
(
  cd "$R/work"
  # Exactly the recipe the escalation PR body prints.
  git checkout -q -B resolve "origin/$AB"
  printf 'export const wizard = 4; // resolved\n' > packages/components/src/wizard/index.js
  git add -u
  git -c user.name=Human -c user.email=human@example.com commit -q --amend --no-edit
  git push -q --force origin "HEAD:$AB"
  git checkout -q main
)
check "the resolver's amend left the author as the bot" "$BOT_EMAIL" \
  "$(git -C "$R/work" log -1 --format=%ae "origin/$AB")"
check "...and moved the committer to the person" "human@example.com" \
  "$(git -C "$R/work" log -1 --format=%ce "origin/$AB")"
(
  cd "$R/work"
  git checkout -q release
  git commit -q --allow-empty -m "chore(release): next [skip ci]"
  git push -q origin release
)
run_sut "$R" > /dev/null                       # PRs 3 (alpha) and 4 (main)
check "the untouched escalation is superseded" 1 "$(grep -cx 2 "$R/state/closed")"
check "the resolved one survives" 0 "$(grep -cx 1 "$R/state/closed" || true)"
check "a superseded PR is told why before it closes" 1 "$(grep -cx 2 "$R/state/commented")"
check "the new escalations stay open" 0 "$(grep -cxE '3|4' "$R/state/closed" || true)"

# ---------------------------------------------------------------------------
echo "case: a clean merge is untouched by any of this"
# ---------------------------------------------------------------------------
R=$(setup_fixture clean)
(
  cd "$R/work"
  for b in alpha main; do
    git checkout -q "$b"
    git checkout -q release -- packages/components/src/wizard/index.js
    git commit -qam "align $b"
    git push -q origin "$b"
  done
  git checkout -q release
)
check "job passes" 0 "$(run_sut "$R")"
check "no escalation branch" 0 "$(git -C "$R/work" branch -r | grep -c post-release/conflicts)"
check "no Slack alert" 0 "$([ -f "$R/state/slack.json" ] && wc -l < "$R/state/slack.json" | tr -d ' ' || echo 0)"
for b in alpha main; do
  check "$b was pushed" "$(git -C "$R/work" rev-parse "$b")" "$(git -C "$R/work" rev-parse "origin/$b")"
  check "workspace:* restored on $b" 'workspace:*' \
    "$(git -C "$R/work" show "$b:plugins/newspack-plugin/package.json" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>process.stdout.write(JSON.parse(s).dependencies["newspack-components"]))')"
done

# ---------------------------------------------------------------------------
echo "case: an escalation that cannot complete still alerts and still cleans up"
# ---------------------------------------------------------------------------
R=$(setup_fixture degraded)
check "job still fails" 1 "$(run_sut "$R" GH_STUB_FAIL=1)"
check "no PR was opened" 2 "$(grep -c 'no PR was opened' "$R/state/run.log")"
check "Slack was still told about both targets" 2 "$(wc -l < "$R/state/slack.json" | tr -d ' ')"
check "the alert carries no dead PR link" 0 "$(grep -c 'Open the resolution PR' "$R/state/slack.json" || true)"
for b in alpha main; do
  check "$b was still restored" "$(git -C "$R/work" rev-parse "origin/$b")" "$(git -C "$R/work" rev-parse "$b")"
done
check "working tree still clean" "" "$(git -C "$R/work" status --porcelain)"

# ---------------------------------------------------------------------------
echo "case: a rejected push escalates to a mergeable sync PR"
# ---------------------------------------------------------------------------
R=$(setup_fixture push_rejected)
make_merge_clean "$R"
refuse_pushes_to "$R" main
check "job fails" 1 "$(run_sut "$R")"
check "the merge itself succeeded" 0 "$(grep -c 'merge to main failed' "$R/state/run.log")"
check "the rejection is named for what it is" 1 \
  "$(grep -c 'Push to main was rejected' "$R/state/run.log")"
SB=$(git -C "$R/work" branch -r | grep -o "sync/release-to-main-[0-9a-f-]*" | tail -1)
check "a sync branch was pushed instead" 1 "$([ -n "$SB" ] && echo 1 || echo 0)"
check "its name carries the commit, not just the clock" 1 \
  "$(echo "$SB" | grep -cE 'main-[0-9]{8}-[0-9]{6}-[0-9a-f]{7,}$')"
check "it carries the finished merge, not markers" 0 \
  "$(git -C "$R/work" show "origin/$SB:packages/components/src/wizard/index.js" | grep -c '^<<<<<<< ')"
check "it genuinely contains release" 0 \
  "$(git -C "$R/work" merge-base --is-ancestor origin/release "origin/$SB" && echo 0 || echo 1)"
check "workspace:* is restored on it" 'workspace:*' \
  "$(git -C "$R/work" show "origin/$SB:plugins/newspack-plugin/package.json" | node -e 'let s="";process.stdin.on("data",d=>s+=d).on("end",()=>process.stdout.write(JSON.parse(s).dependencies["newspack-components"]))')"
check "the PR is ready, not draft" 0 "$([ -f "$R/state/drafts" ] && wc -l < "$R/state/drafts" | tr -d ' ' || echo 0)"
check "main was restored locally" \
  "$(git -C "$R/work" rev-parse origin/main)" "$(git -C "$R/work" rev-parse main)"
check "working tree left clean" "" "$(git -C "$R/work" status --porcelain)"
check "alpha, which was not refused, still went out" \
  "$(git -C "$R/work" rev-parse alpha)" "$(git -C "$R/work" rev-parse origin/alpha)"
check "Slack was told, once, about the push" 1 "$(grep -c 'push to .main. was rejected' "$R/state/slack.json")"
check "...and never that the merge failed" 0 "$(grep -c 'merge to .main. failed' "$R/state/slack.json")"
check "the alert links the sync PR" 1 "$(grep -c 'Open the sync PR' "$R/state/slack.json")"
check "the body quotes what the push said" 1 "$(grep -c 'without workflow scope' "$R/state/body-1.md")"
check "and does not present it as a conflict" 0 "$(grep -c 'conflict markers' "$R/state/body-1.md")"

# ---------------------------------------------------------------------------
echo "case: a fork PR is never superseded, however it names its branch"
# ---------------------------------------------------------------------------
# A fork picks its own head branch name and writes its own commit identity, so
# neither the branch stem nor the committer authenticates anything. Only the
# cross-repository flag does.
R=$(setup_fixture cross_repo)
run_sut "$R" > /dev/null                       # PRs 1 (alpha) and 2 (main)
# PR 2 satisfies every other test: the right base, an escalation branch stem,
# and a head commit committed by the bot. Only the flag separates it, so the
# case fails the moment the cross-repository filter is removed.
echo 2 > "$R/state/cross-repo"
(
  cd "$R/work"
  git checkout -q release
  git commit -q --allow-empty -m "chore(release): next [skip ci]"
  git push -q origin release
)
run_sut "$R" > /dev/null
check "the impostor is left alone" 0 "$(grep -cx 2 "$R/state/closed" 2>/dev/null || true)"
check "and is not commented on" 0 "$(grep -cx 2 "$R/state/commented" 2>/dev/null || true)"

# ---------------------------------------------------------------------------
echo "case: a later rejected push supersedes the earlier sync PR"
# ---------------------------------------------------------------------------
R=$(setup_fixture push_supersede)
make_merge_clean "$R"
refuse_pushes_to "$R" main
run_sut "$R" > /dev/null                       # PR 1
(
  cd "$R/work"
  git checkout -q release
  git commit -q --allow-empty -m "chore(release): next [skip ci]"
  git push -q origin release
)
run_sut "$R" > /dev/null                       # PR 2
check "the earlier sync PR is superseded" 1 "$(grep -cx 1 "$R/state/closed")"
check "the new one stays open" 0 "$(grep -cx 2 "$R/state/closed" || true)"
check "it is told why before it closes" 1 "$(grep -cx 1 "$R/state/commented")"

# ---------------------------------------------------------------------------
echo "case: a modify/delete conflict is named in the PR, not restored silently"
# ---------------------------------------------------------------------------
# main deleted a file release then changed. Staging keeps release's copy and
# leaves no markers, so only the body can tell the resolver it came back.
R=$(setup_fixture modify_delete modify-delete)
check "job fails" 1 "$(run_sut "$R")"
MB=$(esc_branch "$R" main)
check "the escalation commit carries release's copy back" 1 \
  "$(git -C "$R/work" cat-file -e "origin/$MB:packages/components/src/legacy.js" 2>/dev/null && echo 1 || echo 0)"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
check "the body lists the marker file" 1 "$(grep -c 'wizard/index.js`: conflict markers' "$BODY")"
check "the body names the side that deleted it" 1 "$(grep -c 'legacy.js`: `main` deleted it and `release` changed it' "$BODY")"
check "and says how to keep the deletion" 1 "$(grep -c 'git --literal-pathspecs rm -- packages/components/src/legacy.js` keeps the deletion' "$BODY")"
check "and explains what a structural conflict is" 1 "$(grep -c 'structural conflicts' "$BODY")"
check "CI is still expected red: the wizard has markers" 1 "$(grep -c 'will be red' "$BODY")"

# ---------------------------------------------------------------------------
echo "case: a file release deleted is named as release's deletion"
# ---------------------------------------------------------------------------
# release removed a file main has since changed. Staging keeps main's copy, so
# the body has to say the deletion came from release and how to take it.
R=$(setup_fixture delete_modify delete-modify)
check "job fails" 1 "$(run_sut "$R")"
MB=$(esc_branch "$R" main)
check "the escalation commit keeps main's copy" 1 \
  "$(git -C "$R/work" show "origin/$MB:packages/components/src/legacy.js" | grep -c '// main')"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
check "the body says release deleted it" 1 "$(grep -c 'legacy.js`: `release` deleted it and `main` changed it' "$BODY")"
check "and how to take the deletion" 1 "$(grep -c 'git --literal-pathspecs rm -- packages/components/src/legacy.js` takes the deletion' "$BODY")"

# ---------------------------------------------------------------------------
echo "case: a binary conflict says which copy was kept"
# ---------------------------------------------------------------------------
R=$(setup_fixture binary binary)
check "job fails" 1 "$(run_sut "$R")"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
check "the body names the binary file and the kept copy" 1 \
  "$(grep -c 'strings.mo`: changed on both sides with no markers (likely binary); `main`.s copy is staged' "$BODY")"
# Run the printed command the way a resolver would, from a clone whose local
# `release` is behind: the copy it stages has to be the one this merge used.
CMD=$(grep -o "git --literal-pathspecs checkout 'HEAD^2' -- [^\`]*strings.mo" "$BODY" || true)
check "and prints a command to take release's" 1 "$([ -n "$CMD" ] && echo 1 || echo 0)"
(
  cd "$R/work"
  git checkout -q "origin/$(esc_branch "$R" main)"
  # A local `release` left at the base commit, whose copy differs from both sides.
  git branch -f release "$(git rev-list --max-parents=0 HEAD)"
  eval "$CMD"
) > /dev/null 2>&1
check "which stages release's bytes, not a stale branch's" "release" \
  "$(LC_ALL=C tr -d '\000' < "$R/work/plugins/newspack-plugin/strings.mo" | sed 's/^m//')"

# ---------------------------------------------------------------------------
echo "case: paths over the cap are counted, not dropped"
# ---------------------------------------------------------------------------
R=$(setup_fixture many many)
check "job fails" 1 "$(run_sut "$R")"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
check "fifty marker rows are listed" 50 "$(grep -c '`: conflict markers.' "$BODY")"
check "and the rest are counted" 1 "$(grep -c '…and 6 more with conflict markers' "$BODY")"

# ---------------------------------------------------------------------------
echo "case: paths without markers are capped by length and counted"
# ---------------------------------------------------------------------------
# 220 modify/delete rows on long paths would run past the body limit.
R=$(setup_fixture many_structural many-structural)
check "job fails" 1 "$(run_sut "$R")"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
SHOWN=$(grep -c 'keeps the deletion' "$BODY")
MORE=$(sed -n 's/^- …and \([0-9]*\) more without markers.*/\1/p' "$BODY")
check "some rows are left out" 1 "$([ "$SHOWN" -lt 220 ] && echo 1 || echo 0)"
check "and every one is listed or counted" 220 "$(( SHOWN + ${MORE:-0} ))"
check "the listed rows stay within the budget" 1 \
  "$([ "$(grep 'keeps the deletion' "$BODY" | wc -c)" -le 40000 ] && echo 1 || echo 0)"

# ---------------------------------------------------------------------------
echo "case: a conflicting path is matched literally, not as a glob"
# ---------------------------------------------------------------------------
# `g[1].js` as a pathspec also matches `g1.js`, which is unrelated work the
# scoped staging exists to leave alone.
R=$(setup_fixture glob glob)
printf 'export const unrelated = 1;\n' > "$R/work/packages/components/src/g1.js"
check "job fails" 1 "$(run_sut "$R")"
# alpha escalates first, so it is the branch that would sweep up the file.
AB=$(esc_branch "$R" alpha)
check "the conflicted g[1].js is on the branch" 1 \
  "$(git -C "$R/work" cat-file -e "origin/$AB:packages/components/src/g[1].js" 2>/dev/null && echo 1 || echo 0)"
check "the unrelated g1.js is not" 0 \
  "$(git -C "$R/work" cat-file -e "origin/$AB:packages/components/src/g1.js" 2>/dev/null && echo 1 || echo 0)"
check "and it survives the run" 1 "$([ -f "$R/work/packages/components/src/g1.js" ] && echo 1 || echo 0)"

# ---------------------------------------------------------------------------
echo "case: with no marker paths, the body does not promise red CI"
# ---------------------------------------------------------------------------
R=$(setup_fixture structural_only modify-delete)
make_merge_clean "$R"
check "job fails" 1 "$(run_sut "$R")"
BODY=$(grep -l 'into `main`' "$R"/state/body-*.md | head -1)
check "it does not say CI will be red" 0 "$(grep -c 'will be red' "$BODY" || true)"
check "it says to check every path" 1 "$(grep -c 'Check every path below before merging' "$BODY")"

# ---------------------------------------------------------------------------
echo "case: when the escalation branch is refused, the alert says no PR exists"
# ---------------------------------------------------------------------------
R=$(setup_fixture conflict_refused)
refuse_all_pushes "$R"
check "job fails" 1 "$(run_sut "$R" ALPHA_SYNC=merge)"
check "no escalation branch exists" 0 "$(git -C "$R/work" branch -r | grep -c 'post-release/conflicts/' || true)"
check "both targets alerted Slack" 2 "$(wc -l < "$R/state/slack.json" | tr -d ' ')"
check "each alert says there is no PR" 2 "$(grep -c 'escalation branch was refused too, so there is no PR' "$R/state/slack.json")"
check "and carries no dead PR link" 0 "$(grep -c 'Open the' "$R/state/slack.json" || true)"

# ---------------------------------------------------------------------------
echo "case: a refused alpha push escalates and the run carries on to main"
# ---------------------------------------------------------------------------
R=$(setup_fixture alpha_refused)
make_merge_clean "$R"
refuse_pushes_to "$R" alpha
check "job fails" 1 "$(run_sut "$R" ALPHA_SYNC=merge)"
AS=$(git -C "$R/work" branch -r | grep -o "sync/release-to-alpha-[0-9a-f-]*" | tail -1 || true)
check "a sync branch for alpha was pushed" 1 "$([ -n "$AS" ] && echo 1 || echo 0)"
check "main still went out" 0 \
  "$(git -C "$R/work" merge-base --is-ancestor origin/release origin/main && echo 0 || echo 1)"
check "Slack was told about alpha" 1 "$(grep -c 'push to .alpha. was rejected' "$R/state/slack.json")"
check "with a link to its sync PR" 1 "$(grep -c 'Open the sync PR' "$R/state/slack.json")"

# ---------------------------------------------------------------------------
echo "case: when the sync branch is refused too, the alert says no PR exists"
# ---------------------------------------------------------------------------
R=$(setup_fixture all_refused)
make_merge_clean "$R"
refuse_all_pushes "$R"
check "job fails" 1 "$(run_sut "$R" ALPHA_SYNC=merge)"
check "no sync branch exists" 0 "$(git -C "$R/work" branch -r | grep -c 'sync/release-to-' || true)"
check "no PR was opened" 0 "$([ -f "$R/state/open-prs" ] && wc -l < "$R/state/open-prs" | tr -d ' ' || echo 0)"
check "both targets alerted Slack" 2 "$(wc -l < "$R/state/slack.json" | tr -d ' ')"
check "each alert says there is no PR" 2 "$(grep -c 'there is no PR' "$R/state/slack.json")"
check "and carries no dead PR link" 0 "$(grep -c 'Open the' "$R/state/slack.json" || true)"
for b in alpha main; do
  check "$b was restored locally" "$(git -C "$R/work" rev-parse "origin/$b")" "$(git -C "$R/work" rev-parse "$b")"
done
check "working tree left clean" "" "$(git -C "$R/work" status --porcelain)"

# ---------------------------------------------------------------------------
if [ "$failures" -ne 0 ]; then
  echo "$failures check(s) failed"
  exit 1
fi
echo "all checks passed"
