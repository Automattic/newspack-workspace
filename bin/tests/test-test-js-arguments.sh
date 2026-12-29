#!/usr/bin/env bash
#
# test-test-js-arguments.sh
#
# Self-proving spec for how `n test-js` arguments travel from bin/test-js.sh to
# Jest, and for the worker cap applied when the caller asks for no worker count.
#
# 1. Each package manager gets the arguments in the form it passes on: npm keeps
#    options for itself unless they follow `--`, while pnpm would hand that `--`
#    to the script.
# 2. The cap works by CPU affinity: Jest starts one worker fewer than the CPUs it
#    may use. That reaches any Jest, however the project's test script calls it,
#    and leaves CI alone, which does not go through test-js.sh.
# 3. `newspack-scripts test` puts the arguments after wp-scripts' script name.
#    wp-scripts gives anything before it to Node instead of Jest.
#
# Run: bash bin/tests/test-test-js-arguments.sh

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"

WORK=$(mktemp -d -t test-js-arguments-XXXXXX)
trap 'rm -rf "$WORK"' EXIT

mkdir -p "$WORK/plugins/newspack-demo" "$WORK/stub"
echo '{ "name": "demo-pkg", "scripts": { "test": "true" } }' > "$WORK/plugins/newspack-demo/package.json"
for pm in npm:package-lock.json yarn:yarn.lock pnpm:pnpm-lock.yaml; do
	dir="$WORK/repos/plugins/${pm%%:*}-repo"
	mkdir -p "$dir"
	echo '{ "name": "standalone", "scripts": { "test": "true" } }' > "$dir/package.json"
	: > "$dir/${pm#*:}"
done

# Package managers record their arguments, bracketed so a split one shows.
for pm in pnpm npm yarn; do
	cat > "$WORK/stub/$pm" <<STUB
#!/usr/bin/env bash
{ printf '%s%s' "\${PINNED:-}" "$pm"; printf ' [%s]' "\$@"; echo; } >> "$WORK/calls.log"
STUB
done
# A machine with STUB_CPUS CPUs, whose taskset marks what it runs with the number
# of CPUs it was given.
cat > "$WORK/stub/nproc" <<'STUB'
#!/usr/bin/env bash
echo "$STUB_CPUS"
STUB
cat > "$WORK/stub/shuf" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' 3 9 1 7 5
STUB
cat > "$WORK/stub/taskset" <<'STUB'
#!/usr/bin/env bash
[[ -z "${STUB_TASKSET_FAILS:-}" ]] || exit 1
PINNED="(cpus $2) " exec "${@:3}"
STUB
chmod +x "$WORK/stub"/*
export PATH="$WORK/stub:$PATH" STUB_CPUS=18
export PLUGINS_PATH="$WORK/plugins" THEMES_PATH="$WORK/themes" REPOS_PATH="$WORK/repos"
export MONOREPO_ROOT="$WORK" NEWSPACK_TEST_OUTPUT=full

failures=0
check() {
	local desc="$1" want="$2" got="$3"
	if [[ "$want" == "$got" ]]; then
		echo "ok   - $desc"
	else
		echo "FAIL - $desc: wanted [$want], got [$got]"
		failures=$((failures + 1))
	fi
}
# The package-manager call that runs the tests, as opposed to the install.
test_call() {
	: > "$WORK/calls.log"
	bash "$REPO_ROOT/bin/test-js.sh" "$@" > "$WORK/out" 2>&1
	grep -F '[test]' "$WORK/calls.log"
}

# 1. Forwarding.
args=( --maxWorkers=2 -t 'two words' src/foo )
forwarded='[--maxWorkers=2] [-t] [two words] [src/foo]'
check "monorepo project: pnpm" "pnpm [--filter] [demo-pkg] [run] [test] $forwarded" "$(test_call newspack-demo "${args[@]}")"
check "monorepo project: compact output forwards them too" "pnpm [--filter] [demo-pkg] [run] [test] $forwarded" \
	"$(NEWSPACK_TEST_OUTPUT=compact test_call newspack-demo "${args[@]}")"
check "repos/ checkout: npm" "npm [run] [test] [--] $forwarded" "$(test_call npm-repo "${args[@]}")"
check "repos/ checkout: yarn" "yarn [run] [test] $forwarded" "$(test_call yarn-repo "${args[@]}")"
check "repos/ checkout: pnpm" "pnpm [run] [test] $forwarded" "$(test_call pnpm-repo "${args[@]}")"

# 2. The worker cap: five CPUs, so four workers.
check "no worker option: the test run is capped" "(cpus 3,9,1,7,5) pnpm [--filter] [demo-pkg] [run] [test] [src/foo]" \
	"$(test_call newspack-demo src/foo)"
check "the install is not" "pnpm [install]" "$(grep -F '[install]' "$WORK/calls.log")"
check "a repos/ checkout is capped too" "(cpus 3,9,1,7,5) npm [run] [test]" "$(test_call npm-repo)"
for option in --maxWorkers=8 --max-workers=8 -w=8 --runInBand -i; do
	check "$option from the caller wins" "pnpm [--filter] [demo-pkg] [run] [test] [$option]" "$(test_call newspack-demo "$option")"
done
check "a machine with few CPUs needs no cap" "pnpm [--filter] [demo-pkg] [run] [test]" "$(STUB_CPUS=4 test_call newspack-demo)"
check "tests still run where affinity cannot be set" "pnpm [--filter] [demo-pkg] [run] [test]" \
	"$(STUB_TASKSET_FAILS=1 test_call newspack-demo)"

# 3. newspack-scripts, copied next to stand-ins for its two dependencies so this
#    needs no installed node_modules.
SCRIPTS="$WORK/newspack-scripts"
mkdir -p "$SCRIPTS/node_modules/cross-spawn" "$SCRIPTS/node_modules/@wordpress/scripts/bin"
cp -R "$REPO_ROOT/packages/scripts/scripts" "$SCRIPTS/scripts"
echo '{ "name": "newspack-scripts" }' > "$SCRIPTS/package.json"
echo "exports.sync = require( 'child_process' ).spawnSync;" > "$SCRIPTS/node_modules/cross-spawn/index.js"
cat > "$SCRIPTS/node_modules/@wordpress/scripts/bin/wp-scripts.js" <<'STUB'
#!/usr/bin/env node
console.log( process.argv.slice( 2 ).map( arg => ( arg.startsWith( '{' ) ? '{config}' : arg ) ).join( '|' ) );
STUB
chmod +x "$SCRIPTS/node_modules/@wordpress/scripts/bin/wp-scripts.js"
check "newspack-scripts test puts its arguments after the script name" \
	"test-unit-js|--config|{config}|--maxWorkers=2|src/foo" \
	"$(cd "$SCRIPTS" && node scripts/test.js --maxWorkers=2 src/foo 2>&1 | tail -1)"

if [[ $failures -gt 0 ]]; then
	echo "$failures failure(s)"
	exit 1
fi
echo "All cases passed."
