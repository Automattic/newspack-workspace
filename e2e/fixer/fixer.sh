#!/usr/bin/env bash
# Fix the end-to-end specs that a failed nightly left behind. See README.md.
#
# Usage: fixer.sh check   Can this machine do it? Changes nothing outside $FIXER_WORK.
#        fixer.sh run     Rebuild the site, find what fails, have Claude fix it, prove it,
#                         and open a draft pull request with --open-pr.
set -euo pipefail

here=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
repo=$(cd "$here/../.." && pwd)
work="${FIXER_WORK:-/tmp/e2e-fixer}"
out="$work/out"           # What the build keeps. Only this script writes here.
trusted="$work/trusted"   # The committed suite. Provisioning runs from here, with the SSH credentials.
agent="$work/agent"       # The model's copy. Everything run from it runs as $agent_user.
fixed="$work/fixed"       # The model's specs once checked. Only this script writes here.
agent_user=e2e-agent
rounds="${FIXER_ROUNDS:-3}"

say() { printf '%s\n' "$*" | tee -a "$out/summary.md"; }
die() { say "Stopped: $*"; status "$*"; exit 1; }
# TeamCity shows this line as the build's result.
status() {
  [ -n "${TEAMCITY_VERSION:-}" ] || return 0
  printf "##teamcity[buildStatus text='%s']\n" >&3 "$(printf '%s' "$1" | tr '\n' ' ' | cut -c1-300 | sed "s/|/||/g; s/'/|'/g; s/\[/|[/g; s/\]/|]/g")"
}

# Run a command as the unprivileged user with only the variables named here. The SSH, Stripe
# and GitHub credentials are never among them.
as_agent() {
  local names=() vars=() name
  while [ "$1" != -- ]; do names+=("$1"); shift; done
  shift
  for name in ${names[@]+"${names[@]}"}; do [ -z "${!name:-}" ] || vars+=("$name=${!name}"); done
  runuser -u "$agent_user" -- env -i HOME="$work/home" PATH="$work/bin:$PATH" LANG=C.UTF-8 SHELL=/bin/bash \
    PLAYWRIGHT_BROWSERS_PATH="$work/browsers" FIXER_AGENT_DIR="$agent" ${vars[@]+"${vars[@]}"} "$@" 3>&-
}
site_vars=(SITE_URL ADMIN_USER ADMIN_PASSWORD E2E_EMAIL_SENDBOX_SECRET)
claude_vars=(ANTHROPIC_API_KEY ANTHROPIC_BASE_URL ANTHROPIC_CUSTOM_HEADERS)

# Take every credential out of what the build keeps. TeamCity hides them in its own log only.
redact() {
  # shellcheck disable=SC2016
  OUT="$out" node -e '
    const { readdirSync, readFileSync, writeFileSync } = require( "fs" );
    const names = [ "ADMIN_PASSWORD", "E2E_EMAIL_SENDBOX_SECRET", "E2E_SSH_USER_PASS", "E2E_SSH_KEY", "STRIPE_PUB_KEY", "STRIPE_SECRET_KEY", "ANTHROPIC_API_KEY", "ANTHROPIC_CUSTOM_HEADERS", "GITHUB_APP_PRIVATE_KEY" ];
    for ( const file of readdirSync( process.env.OUT ) ) {
      const path = `${ process.env.OUT }/${ file }`;
      const text = readFileSync( path, "utf8" );
      const clean = names.filter( name => process.env[ name ] ).flatMap( name => ( name === "ANTHROPIC_CUSTOM_HEADERS" ? process.env[ name ].split( "\n" ).map( header => header.replace( /^[^:]*:\s*/, "" ) ) : [ process.env[ name ] ] ).filter( Boolean ).map( value => [ name, value ] ) )
        .reduce( ( t, [ name, value ] ) => t.replaceAll( value, `[${ name }]` ), text );
      if ( clean !== text ) writeFileSync( path, clean );
    }'
}

prepare() {
  [ "$(id -u)" = 0 ] || { echo "fixer.sh needs root, to run the model as another user" >&2; exit 1; }
  find "$work" -mindepth 1 -maxdepth 1 ! -name out -exec rm -rf {} + 2>/dev/null || true; rm -rf "${out:?}"/*; mkdir -p "$out" "$work/home" "$work/bin"; chmod 755 "$work" "$work/bin"; chmod 700 "$out"
  install -m 755 "$here/run-spec" "$work/bin/run-spec"
  trap redact EXIT
  local tool missing=()
  for tool in jq sshpass; do command -v "$tool" >/dev/null || missing+=("$tool"); done
  [ ${#missing[@]} = 0 ] || { apt-get update -qq && apt-get install -y -qq --no-install-recommends "${missing[@]}"; } >"$out/apt.log" 2>&1
  # An ID far from the ones images and packages give their own users: stop_agent kills by user.
  id "$agent_user" >/dev/null 2>&1 || useradd --uid 64998 --no-create-home --home-dir /nonexistent --shell /bin/bash "$agent_user"
  chown "$agent_user" "$work/home"
}
# Nothing of the model's may still run while credentials are in use or its files are checked.
stop_agent() {
  local try
  for try in 1 2 3 4 5; do
    pkill -KILL -u "$agent_user" 2>/dev/null || return 0
    sleep "0.$try"
  done
  die "a process of $agent_user would not stop"
}

install_claude() {
  npm install --prefix "$work/tools" --no-audit --no-fund "@anthropic-ai/claude-code@${CLAUDE_CLI_VERSION:-2}" >"$out/claude-install.log" 2>&1
  export PATH="$work/tools/node_modules/.bin:$PATH"
}

claude_run() { # PROMPT-FILE TURNS TIMEOUT TOOLS
  DISABLE_AUTOUPDATER=1 CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1 \
    as_agent "${claude_vars[@]}" "${site_vars[@]}" FIXER_PHASE DISABLE_AUTOUPDATER CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC -- \
    bash -c 'cd "$FIXER_AGENT_DIR" && exec timeout -k 30 "$1" claude -p --model "$2" --max-turns "$3" --allowedTools "$4" --disallowedTools "NotebookEdit,WebFetch,WebSearch,Task,Agent"' \
    _ "$3" "${FIXER_MODEL:-claude-opus-5-5}" "$2" "$4" < "$1"
}

check() {
  local failed=0 url code
  row() { say "| $1 | $2 |"; [[ "$2" != NO* ]] || failed=1; }
  prepare; mkdir -p "$agent"
  say "| Check | Result |"; say "| --- | --- |"
  # shellcheck disable=SC1091
  row "System" "$(. /etc/os-release; echo "$PRETTY_NAME"), node $(node --version), $(nproc) CPUs, $(awk '/MemTotal/ {printf "%.1f GB", $2/1048576}' /proc/meminfo)"
  for url in "${ANTHROPIC_BASE_URL:-https://api.anthropic.com}" https://api.github.com https://registry.npmjs.org "${SITE_URL:-https://site-url-not-set.invalid}"; do
    code=$(curl -sS -m 15 -o /dev/null -w '%{http_code}' "$url" 2>/dev/null) || true
    row "Reaches ${url%%\?*}" "$([ "${code:-000}" != 000 ] && echo "yes ($code)" || echo NO)"
  done
  row "Restricted user runs" "$(as_agent -- id -un 2>/dev/null || echo NO)"
  if as_agent -- head -c1 "/proc/$$/environ" >/dev/null 2>&1; then row "Credentials hidden from it" "NO: it can read this script's environment"
  else row "Credentials hidden from it" yes; fi
  if [ -n "${E2E_SSH_HOST:-}" ]; then
    row "SSH to the site" "$(SSHPASS="${E2E_SSH_USER_PASS:-}" timeout 40 sshpass -e ssh -o StrictHostKeyChecking=no -o ConnectTimeout=15 "$E2E_SSH_USER@$E2E_SSH_HOST" "cd '${E2E_REMOTE_WP_PATH:-htdocs}' && wp core version" </dev/null 2>"$out/ssh.err" || echo "NO: $(tail -1 "$out/ssh.err")")"
  else row "SSH to the site" "NO: E2E_SSH_HOST is not set"; fi
  if [ -n "${ANTHROPIC_API_KEY:-}" ] && install_claude; then
    echo 'Reply with the single word READY.' > "$work/ping"
    if claude_run "$work/ping" 1 90 "" > "$out/ping.log" 2>&1 && grep -q READY "$out/ping.log"; then row "Claude answers" yes
    else row "Claude answers" "NO: $(tail -1 "$out/ping.log" | cut -c1-160)"; fi
  else row "Claude answers" "NO: ANTHROPIC_API_KEY is not set, or the CLI did not install"; fi
  stop_agent
  [ "$failed" = 0 ] || die "this machine cannot run the fixer yet"
  status "Ready to run the fixer"
}

# Two copies of the suite. The model's also has the product's source on the branch the site
# runs, since main is ahead of it.
copies() {
  mkdir -p "$trusted" "$agent/e2e"
  git -C "$repo" -c safe.directory='*' archive HEAD e2e | tar -x -C "$trusted"
  ( cd "$trusted/e2e" && npm ci --no-audit --no-fund && PLAYWRIGHT_BROWSERS_PATH="$work/browsers" npx playwright install --with-deps chromium ) >"$out/npm.log" 2>&1 \
    || { tail -20 "$out/npm.log"; die "the suite did not install"; }
  cp -a "$trusted/e2e/." "$agent/e2e/"
  git clone -q --depth 1 --branch "${FIXER_PRODUCT_BRANCH:-release}" https://github.com/Automattic/newspack-workspace.git "$agent/release" 2>"$out/clone.log" \
    || die "the product source did not clone"
  rm -rf "$agent/release/.git"
  mkdir -p "$agent/e2e/test-results"
  chown -R "$agent_user" "$agent/e2e/test-results"
}

# Leave the user nothing it wrote earlier: a run must not load a cache the model planted.
fresh_user() {
  stop_agent
  rm -rf "${work:?}/home" "${agent:?}/e2e/test-results"
  mkdir -p "$work/home" "$agent/e2e/test-results"
  chown "$agent_user" "$work/home" "$agent/e2e/test-results"
  find /tmp /var/tmp /dev/shm -xdev -path "$work" -prune -o -user "$agent_user" -exec rm -rf {} + 2>/dev/null || true
  [ -z "$(find /tmp /var/tmp /dev/shm -xdev -path "$work" -prune -o -user "$agent_user" -print 2>/dev/null)" ] || die "files of $agent_user could not be removed"
}

provision() { # vanilla|with-woo
  stop_agent
  ( cd "$trusted/e2e" && USE_SETUP=true npx playwright test --project="setup-$1" --no-deps --reporter=line ) >"$out/provision-$1.log" 2>&1 \
    || { tail -30 "$out/provision-$1.log"; die "provisioning ($1) failed, so this is not a spec to fix"; }
}

# The suite in the nightly's order, with each phase's site rebuilt first. Stops after the
# first phase that has a failure and leaves the site in it. Returns 1 then, with the
# failures in $out/failures.json and the phase in FIXER_PHASE.
suite() { # LABEL
  local phase setup report
  for phase in Vanilla "With Woo"; do
    setup=vanilla; [ "$phase" = Vanilla ] || setup=with-woo
    provision "$setup"
    fresh_user
    report="$out/$1-$setup.json"
    CI=1 as_agent CI "${site_vars[@]}" -- bash -c 'cd "$FIXER_AGENT_DIR/e2e" && npx playwright test --no-deps --project="$1 in Desktop Chrome" --project="$1 in Mobile Chrome" --reporter=json --output test-results/run' _ "$phase" >"$report" 2>"$out/$1-$setup.err" || true
    stop_agent
    jq -e '.stats.expected + .stats.unexpected + .stats.flaky > 0' "$report" >/dev/null 2>&1 \
      || { tail -20 "$report" "$out/$1-$setup.err"; die "no spec ran ($phase)"; }
    jq '[.. | objects | select(has("specs")) | .specs[] | select(.ok | not) | {title, file, line, project: .tests[0].projectName, error: ([.tests[].results[].error.message // empty][0] // "no message" | gsub("\u001b\\[[0-9;]*m"; "") | .[0:3000])}]' "$report" >"$out/failures.json"
    say "- $1, $phase: $(jq -r '"\(.stats.expected) passed, \(.stats.unexpected) failed, \(.stats.flaky) flaky"' "$report")"
    if [ "$(jq length "$out/failures.json")" != 0 ]; then
      export FIXER_PHASE="$phase"
      jq -r '.[] | "  - \(.project): \(.file):\(.line) \(.title)"' "$out/failures.json" | tee -a "$out/summary.md"
      return 1
    fi
  done
}

# How many assertions a file makes, leaving out lines that are comments.
assertions() { sed -E '/^[[:space:]]*(\/\/|\/?\*)/d' "$1" | grep -c 'expect(' || true; }

# Whether any of these files holds a credential the model was given.
leaks() {
  local name value
  for name in ADMIN_PASSWORD E2E_EMAIL_SENDBOX_SECRET ANTHROPIC_API_KEY ANTHROPIC_BASE_URL ANTHROPIC_CUSTOM_HEADERS; do
    while IFS= read -r value; do
      [ "$name" != ANTHROPIC_CUSTOM_HEADERS ] || value=$(sed -E 's/^[^:]*:[[:space:]]*//' <<<"$value")
      if [ -n "$value" ] && grep -qaF -- "$value" "$@"; then echo "$name"; return 0; fi
    done <<<"${!name:-}"
  done
  return 1
}

# What the model may have changed: existing specs and helpers, with no check taken away.
# Everything is read from $fixed, a copy only root can write. The suite then runs that copy and
# the pull request is made from it, so what was checked is what ships.
guard() {
  local bad added file leaked files=()
  stop_agent
  [ -z "$(find "$agent/e2e/tests" ! -type f ! -type d)" ] || die "the fix left something other than files in e2e/tests"
  [ -z "$(find "$agent/e2e/tests" -type f -links +1)" ] || die "the fix left a hard link in e2e/tests"
  rm -rf "$fixed"; mkdir -p "$fixed"; cp -RP "$agent/e2e/tests" "$fixed/tests"
  chown -R root:root "$fixed"; chmod -R u=rwX,go=rX "$fixed"
  rm -rf "$agent/e2e/tests"; cp -R "$fixed/tests" "$agent/e2e/tests"

  ( cd "$work" && diff -rq trusted/e2e/tests fixed/tests || true ) \
    | sed -nE 's#^Files trusted/e2e/tests/(.*) and .* differ$#\1#p; t; s#^#ONLY #p' >"$out/changed.txt"
  # Any other line diff prints, such as a name on one side only, is kept and refused below.
  [ -s "$out/changed.txt" ] || die "the model changed nothing"
  bad=$(grep -vE '^[A-Za-z0-9_-]+(\.spec)?\.ts$' "$out/changed.txt" || true)
  if [ -n "$bad" ] || grep -qx 'site-setup.ts' "$out/changed.txt"; then die "the fix touches files it may not: $(tr '\n' ' ' <"$out/changed.txt")"; fi
  while IFS= read -r file; do files+=("$fixed/tests/$file"); done <"$out/changed.txt"
  # A control character would make diff and grep treat the file as binary and show nothing.
  if LC_ALL=C grep -qaP '[\x00-\x08\x0b-\x1f\x7f]' "${files[@]}"; then die "the fix puts control characters in a file"; fi
  ( cd "$work" && diff -ru --text trusted/e2e/tests fixed/tests ) >"$out/fix.patch" || true
  added=$(grep -aE '^\+' "$out/fix.patch" || true)
  if grep -qaE '\.(skip|only|fixme|fail|slow)\(|[Tt]imeout' <<<"$added"; then die "the fix skips a test or changes a timeout; see fix.patch"; fi
  while IFS= read -r file; do
    [ "$(assertions "$fixed/tests/$file")" -ge "$(assertions "$trusted/e2e/tests/$file")" ] || die "the fix removes an assertion from $file; see fix.patch"
  done <"$out/changed.txt"
  # The files and the answer go in a public pull request.
  jq -r '.. | strings' "$out/result.json" >"$work/answer.txt"
  if leaked=$(leaks "${files[@]}" "$work/answer.txt"); then die "the fix contains the value of $leaked"; fi
}

fix() { # ROUND
  local answer="$out/claude-$1.log" verdict
  { cat "$here/prompt.md"; printf '\n<failures phase="%s">\n' "$FIXER_PHASE"; cat "$out/failures.json"; printf '</failures>\n'; } >"$work/prompt"
  chown -R "$agent_user" "$agent/e2e/tests"
  claude_run "$work/prompt" 80 "${FIXER_CLAUDE_TIMEOUT:-1500}" \
    "Read,Glob,Grep,Edit(e2e/tests/**),Edit(tests/**),Bash(run-spec:*)" >"$answer" 2>&1 || say "- Claude exited with $?"
  stop_agent
  sed -n '/^RESULT_JSON_BEGIN$/,/^RESULT_JSON_END$/p' "$answer" | sed '1d;$d' >"$out/result.json"
  verdict=$(jq -r '.verdict' "$out/result.json" 2>/dev/null) || verdict=""
  say "- Claude, round $1: ${verdict:-no verdict}. $(jq -r '.cause // ""' "$out/result.json" 2>/dev/null)"
  [ "$verdict" = spec ] || die "${verdict:-no verdict}: $(jq -r '.cause // "see the log"' "$out/result.json" 2>/dev/null)"
}

open_pr() {
  env -i PATH="$PATH" GITHUB_APP_ID="${GITHUB_APP_ID:-}" GITHUB_APP_PRIVATE_KEY="${GITHUB_APP_PRIVATE_KEY:-}" BUILD_URL="${BUILD_URL:-}" \
    HTTPS_PROXY="${HTTPS_PROXY:-}" BASE_SHA="$(git -C "$repo" -c safe.directory='*' rev-parse HEAD)" node "$here/open-pr.mjs" "$@"
}

run() {
  local round
  for name in SITE_URL ADMIN_USER ADMIN_PASSWORD E2E_EMAIL_SENDBOX_SECRET E2E_SSH_HOST E2E_SSH_USER ANTHROPIC_API_KEY; do
    [ -n "${!name:-}" ] || { echo "$name is not set" >&2; exit 2; }
  done
  prepare
  say "### End-to-end fixer"
  if [ "${1:-}" = --open-pr ]; then
    open_pr --check >"$out/open-pr.log" 2>&1 || {
      [ $? = 3 ] || { tail -5 "$out/open-pr.log"; die "GitHub cannot be reached as the app"; }
      say "$(cat "$out/open-pr.log")"; status "Waiting for the open fixer pull request"; return 0
    }
  fi
  copies; install_claude
  if suite before; then say "Nothing fails on a rebuilt site, so the nightly's failure was a flake or has been fixed."; status "No failure to fix"; return 0; fi
  for round in $(seq "$rounds"); do
    fix "$round"
    guard
    if suite "round-$round"; then
      say "The whole suite passes with the fix."
      if [ "${1:-}" = --open-pr ]; then open_pr "$fixed/tests" "$out/changed.txt" "$out/result.json" | tee -a "$out/summary.md"; fi
      status "Fixed: $(tr '\n' ' ' <"$out/changed.txt")"
      return 0
    fi
  done
  die "specs still fail after $rounds rounds"
}

main() {
  case "${1:-}" in
    check) check ;;
    run)   run "${2:-}" ;;
    *)     sed -n '4,7p' "$0"; exit 2 ;;
  esac
}
# TeamCity obeys commands it finds in a build's output, and some of that output comes from the
# model and the site. Only status() may send one, through descriptor 3.
exec 3>&1
main "$@" 2>&1 | sed -u 's/##teamcity\[/##teamcity (/g'
