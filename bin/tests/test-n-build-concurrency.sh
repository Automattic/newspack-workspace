#!/usr/bin/env bash
#
# test-n-build-concurrency.sh
#
# Self-proving spec for how `n build` and `n ci-build` hand
# NEWSPACK_BUILD_CONCURRENCY to the container.
#
# The container reads .env only when it is created, so `n` passes the value it
# sources from .env on every build; otherwise an edit would not reach
# bin/build-repos.sh until the container was recreated, and the build would run
# uncapped with nothing to say so. The value is passed only when it is set: an
# empty value still goes through, because that is how .env clears a cap, but a
# .env that does not mention it passes nothing, so a cap the container got from
# default.env or a compose override is left alone.
#
# Scope: host-side argument routing only. The docker stub records what it was
# handed and never runs it.
#
# Run: bash bin/tests/test-n-build-concurrency.sh

set -uo pipefail # not -e: a run of `n` that fails must still reach its check.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
REPO_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd -P)"

# Stop if mktemp fails, before the trap is set, so the cleanup only ever removes
# the directory mktemp made. Wrapping it in `cd "$(mktemp ...)"` would turn a
# failure into the current directory, because `cd ""` succeeds.
WORK=$(mktemp -d -t n-build-concurrency-XXXXXX) || exit 1
trap 'rm -rf "$WORK"' EXIT

# Stub docker, recording argv one entry per line so a word-split shows up as two.
mkdir -p "$WORK/stub"
cat > "$WORK/stub/docker" <<STUB
#!/usr/bin/env bash
printf '%s\n' "\$@" > "$WORK/argv"
exit 0
STUB
chmod +x "$WORK/stub/docker"

# A workspace root with a copy of `n` (it sources the .env beside itself) and the
# real bin/, so the developer's own .env is never read.
SANDBOX="$WORK/root"
mkdir -p "$SANDBOX"
cp "$REPO_ROOT/n" "$SANDBOX/n"
ln -s "$REPO_ROOT/bin" "$SANDBOX/bin"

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

# run_n <.env contents> <n args...>: run the sandboxed `n` with that .env and no
# NEWSPACK_BUILD_CONCURRENCY inherited from the shell running the spec.
run_n() {
	printf '%s' "$1" > "$SANDBOX/.env"
	shift
	rm -f "$WORK/argv"
	( cd "$WORK" && env -u NEWSPACK_BUILD_CONCURRENCY PATH="$WORK/stub:$PATH" "$SANDBOX/n" "$@" ) >"$WORK/out" 2>&1
}

# The entry after `-e` for the variable, read only from docker's own options
# (before the container name, where docker takes them as options rather than as
# the command): "absent" when none was passed, "docker not called" when `n`
# never reached docker, so a run that exits early can't pass as "absent".
passed_value() {
	local prev="" line
	[[ -f "$WORK/argv" ]] || { echo "docker not called"; return; }
	while IFS= read -r line; do
		[[ "$line" == newspack_dev ]] && break
		if [[ "$prev" == "-e" && "$line" == NEWSPACK_BUILD_CONCURRENCY=* ]]; then
			echo "$line"
			return
		fi
		prev="$line"
	done < "$WORK/argv"
	echo "absent"
}

for cmd in build ci-build; do
	# 1. A value in .env reaches the container.
	run_n $'NEWSPACK_BUILD_CONCURRENCY=2\n' "$cmd" all
	check "n $cmd: a value in .env is passed" "NEWSPACK_BUILD_CONCURRENCY=2" "$(passed_value)"

	# 2. A value with a space stays one argv entry, so the quoting in `n` holds.
	run_n $'NEWSPACK_BUILD_CONCURRENCY="2 3"\n' "$cmd" all
	check "n $cmd: a value with a space is passed whole" "NEWSPACK_BUILD_CONCURRENCY=2 3" "$(passed_value)"

	# 3. An empty value in .env is passed empty, which clears a cap.
	run_n $'NEWSPACK_BUILD_CONCURRENCY=\n' "$cmd" all
	check "n $cmd: an empty value in .env is passed empty" "NEWSPACK_BUILD_CONCURRENCY=" "$(passed_value)"

	# 4. A .env that does not mention it passes nothing.
	run_n $'OTHER_SETTING=1\n' "$cmd" all
	check "n $cmd: nothing is passed when .env is silent" "absent" "$(passed_value)"
done

if [[ $failures -gt 0 ]]; then
	echo "$failures failure(s)"
	exit 1
fi
echo "All cases passed."
