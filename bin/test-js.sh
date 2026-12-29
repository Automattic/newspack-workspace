#!/bin/bash

# Sourced relative to this script rather than by absolute container path, so
# bin/tests/ can run it on the host. In the container bin/ is mounted at
# /var/scripts, so this resolves to the same files.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/repos.sh"
source "$SCRIPT_DIR/resolve-project-path.sh"

MONOREPO_ROOT="${MONOREPO_ROOT:-/newspack-monorepo}"

# pnpm is provided by Node's bundled corepack. Enable on first use; the
# pnpm version is pinned via the `packageManager` field in package.json.
if ! command -v pnpm >/dev/null 2>&1; then
    corepack enable pnpm >/dev/null
fi

find_project() {
    local path=$(resolve_project_path "$1")
    if [ -z "$path" ]; then path=$(resolve_project_path "newspack-$1"); fi
    if [ -z "$path" ]; then echo "Project $1 not found" >&2; exit 1; fi
    echo "$path"
}

# Local runs share one Docker VM with every other env, and Jest's default of one
# worker per CPU can take most of its memory. Unless the caller chose a worker
# count, the tests may use only five CPUs, and Jest starts one worker fewer than
# that. CPU affinity rather than --maxWorkers, because it holds for any version of
# newspack-scripts a repos/ checkout pins, and a test script that is not Jest
# would choke on the option.
MAX_CPUS=5
LIMIT_CPUS=()
limit_cpus() {
    local arg cpus
    for arg in "$@"; do
        case "$arg" in
            --maxWorkers*|--max-workers*|-w*|--runInBand|--run-in-band|-i) return ;;
        esac
    done
    [ "$(nproc 2>/dev/null || echo 0)" -gt "$MAX_CPUS" ] || return
    # Picked at random, so that concurrent runs don't all land on the same CPUs.
    cpus=$(shuf -i "0-$(($(nproc) - 1))" -n "$MAX_CPUS" | paste -sd, -)
    if taskset -c "$cpus" true 2>/dev/null; then
        LIMIT_CPUS=(taskset -c "$cpus")
    fi
}

# Run a standalone repos/ checkout's own JS test script. These live outside the
# pnpm workspace, so `pnpm --filter` can't see them; install + run their declared
# `test` script in-place with their own package manager. A missing package.json
# or test script is a no-op (matching pnpm --filter's silent skip for a package
# with no test script).
test_standalone_repo() {
    local dir="$1"
    shift
    if [ ! -f "$dir/package.json" ]; then
        echo "No package.json in $dir; nothing to test" >&2
        return 0
    fi
    # Read scripts.test through node rather than grepping the file: a *dependency*
    # named "test" matches the same `"test":` shape and would send us on to
    # `run test`, which then fails with "Missing script". Failing to read the file
    # at all is kept distinct from finding no script — an unreadable package.json
    # reported as "nothing to test" would skip a repo's whole suite and still exit 0.
    local has_test
    if ! has_test=$(node -p "require('$dir/package.json').scripts?.test ?? ''" 2>/dev/null); then
        echo "Could not read $(basename "$dir")/package.json" >&2
        return 1
    fi
    if [ -z "$has_test" ]; then
        echo "No \"test\" script in $(basename "$dir")/package.json; nothing to test" >&2
        return 0
    fi
    # Detect package manager from lockfile; default npm for a lockfile-less repo
    # (matches `n build` so the two never pick a different PM for one checkout).
    local pm="npm"
    if [ -f "$dir/pnpm-lock.yaml" ]; then
        pm="pnpm"
    elif [ -f "$dir/yarn.lock" ]; then
        pm="yarn"
    fi
    ( cd "$dir" && "$pm" install ) || return 1
    # npm takes options for itself unless they follow `--`. pnpm would pass that
    # `--` on to the script.
    if [ "$pm" = "npm" ] && [ $# -gt 0 ]; then
        set -- -- "$@"
    fi
    ( cd "$dir" && "${LIMIT_CPUS[@]}" "$pm" run test "$@" )
}

if [ $# -eq 0 ]; then
	echo "No arguments provided"
	echo "Possible arguments: theme, block-theme, or any plugin slug, then any Jest arguments"
	exit 1
fi

# `exit 1` inside find_project ends only the command-substitution subshell, so
# the status has to be propagated here — otherwise an unknown name leaves
# PROJECT_DIR empty and the workspace branch below installs and tests every
# package instead of reporting the typo.
PROJECT_DIR=$(find_project "$1") || exit 1
shift
limit_cpus "$@"

if [[ "$PROJECT_DIR" == "$REPOS_PATH"/* ]]; then
    # Standalone repo: outside the pnpm workspace -- run its own test toolchain.
    test_standalone_repo "$PROJECT_DIR" "$@"
else
    # Derive the pnpm package name from package.json — it can differ from the
    # directory name (e.g. plugins/newspack-plugin is the package "newspack"),
    # and pnpm --filter matches by package name, not directory.
    PKG=$(node -p "require('$PROJECT_DIR/package.json').name" 2>/dev/null)
    [ -z "$PKG" ] && PKG=$(basename "$PROJECT_DIR")
    # Guarded for the same reason find_project's status is propagated above: an
    # unreachable root would otherwise leave the shell wherever it started and run
    # `pnpm --filter` against that directory instead of the workspace.
    cd "$MONOREPO_ROOT" || exit 1
    # These print information instead of running tests, so there is nothing to
    # summarize.
    for arg in "$@"; do
        case "$arg" in
            --listTests|--showConfig|--help|-h|--version|-v) NEWSPACK_TEST_OUTPUT=full ;;
        esac
    done
    if [ "$NEWSPACK_TEST_OUTPUT" != "compact" ]; then
        pnpm install
        "${LIMIT_CPUS[@]}" pnpm --filter "$PKG" run test "$@"
        exit $?
    fi

    # Compact mode for coding agents (set by `n`; see bin/test-php.sh). The
    # install and test output go to logs/test-js/ and only the summary prints.
    LOG_DIR="$MONOREPO_ROOT/logs/test-js"
    mkdir -p "$LOG_DIR"
    # One directory per run, created atomically: every env mounts the same logs/,
    # and process IDs repeat across containers. Named after the project directory,
    # since a scoped package name (@scope/name) carries a slash.
    RUN_DIR=$(mktemp -d "$LOG_DIR/$(basename "$PROJECT_DIR")-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX") || exit 1
    # mktemp makes it 0700; the host user has to be able to read what a root
    # container wrote.
    chmod 755 "$RUN_DIR"
    LOG="$RUN_DIR/output.log"
    # Full mode carries on after a failed install and tests whatever node_modules
    # already holds, so compact mode does too, and reports the failure instead.
    pnpm install > "$LOG" 2>&1
    INSTALL_STATUS=$?
    echo "=== pnpm run test ===" >> "$LOG"
    "${LIMIT_CPUS[@]}" pnpm --filter "$PKG" run test "$@" >> "$LOG" 2>&1
    STATUS=$?
    bash "$SCRIPT_DIR/test-js-summary.sh" "$LOG" "$PROJECT_DIR" "$PKG" "$STATUS" "$MONOREPO_ROOT" "$INSTALL_STATUS" || STATUS=1
    exit $STATUS
fi
