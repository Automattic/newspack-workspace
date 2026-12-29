#!/bin/bash
#
# Condenses a Jest run's output into a short summary for agents.
#
# Usage: test-js-summary.sh <log> <project-dir> <package> <exit-code> <monorepo-root> <install-exit-code>
#
# <project-dir> is accepted for symmetry with the PHP summary but not printed:
# the directory pnpm reports running in is the one that matters.
#
# Reads Jest's own summary lines rather than a JSON report, because a package's
# `test` script need not be Jest, and would not know the option for one. Like the
# PHP summary, it always names what ran, and treats a run with no test summary as its own verdict: a package
# whose `test` script is an `echo` exits 0 having tested nothing.

LOG="$1"
PKG="$3"
STATUS="$4"
ROOT="$5"
INSTALL_STATUS="${6:-0}"
# Shown as a host path when `n` supplies the main checkout's location; a path
# relative to the monorepo root would resolve against a worktree's root.
if [ -n "${NEWSPACK_HOST_ROOT:-}" ]; then
    LOG_SHOWN="${NEWSPACK_HOST_ROOT%/}/${LOG#"$ROOT"/}"
else
    LOG_SHOWN="${LOG#"$ROOT"/}"
fi

# Only the test half of the log; test-js.sh writes the install output above this marker.
TEST_OUT=$(sed -n '/^=== pnpm run test ===$/,$p' "$LOG" | tail -n +2)

# pnpm echoes "> <package>@<version> test <dir>" for the directory it ran in,
# which is what shows whether a worktree or the root checkout was tested.
RAN_IN=$(grep -m1 -oE '^> [^ ]+ test (/.*)$' <<< "$TEST_OUT" | sed -E 's/^> [^ ]+ test //')

TESTS_LINE=$(grep -E '^Tests:' <<< "$TEST_OUT" | tail -1)
SUITES_LINE=$(grep -E '^Test Suites:' <<< "$TEST_OUT" | tail -1)

# The checkout and the directory pnpm ran in print on every verdict: they are
# what shows a run tested the wrong copy. The rest of the header is for
# anything but a clean pass.
print_code() {
    echo "code:    ${NEWSPACK_TEST_CODE:-unknown}"
    echo "ran in:  ${RAN_IN:-unknown (pnpm matched no package, or never started)}"
    if [ "$INSTALL_STATUS" != "0" ]; then
        INSTALL_ERR=$(sed -n '/^=== pnpm run test ===$/q;p' "$LOG" | grep -m1 -E 'ERR_|ERROR' | sed 's/^ *//')
        echo "install: FAILED (exit $INSTALL_STATUS) - tests ran against the existing node_modules"
        echo "  ${INSTALL_ERR:-see the full log}"
    fi
}

# Jest exits 0 when a -t filter matches nothing: every test is skipped. That is
# no pass, so this exits 1 for test-js.sh to fail the run with.
if [ -n "$TESTS_LINE" ] && [ "$STATUS" = "0" ] && ! grep -qE 'passed|failed' <<< "$TESTS_LINE"; then
    echo "project: $PKG"
    print_code
    echo "result:  NO TESTS RAN - $(tr -s ' ' <<< "${TESTS_LINE#Tests:}" | sed 's/^ //'); check the filter"
    echo "full log: $LOG_SHOWN"
    exit 1
fi

if [ -n "$TESTS_LINE" ] && [ "$STATUS" = "0" ] && ! grep -q 'failed' <<< "$TESTS_LINE"; then
    echo "result:  PASS - $(tr -s ' ' <<< "${TESTS_LINE#Tests:}" | sed 's/^ //')"
    print_code
    exit 0
fi

echo "project: $PKG"
print_code

if [ -z "$TESTS_LINE" ]; then
    if [ "$STATUS" = "0" ]; then
        echo "result:  NO TESTS RAN (exit 0) - the package's test script ran no Jest suite"
    else
        echo "result:  NO REPORT (exit $STATUS) - last lines of output:"
    fi
    tail -n 15 <<< "$TEST_OUT" | sed 's/^/  /'
    echo "full log: $LOG_SHOWN"
    exit 0
fi

# A clean pass exited above, so whatever reaches here failed.
echo "result:  FAIL (exit $STATUS)"
echo "  $SUITES_LINE"
echo "  $TESTS_LINE"

# Jest heads each failure with "  ● Suite › test" (its console.log blocks use
# the same bullet, ending in "Console", and are skipped). Keep the assertion
# lines and the first stack frame in a test file; drop the source excerpt.
awk '
    /^  ● / && !/Console$/ {
        if (++shown > 10) { print "  ... more in the full log"; exit }
        sub(/^  ● /, "- failed: "); print; body = 1; kept = 0; next
    }
    /^  ● / { body = 0; next }
    body && /^ *at .*test\.[jt]sx?:[0-9]/ { sub(/^ */, "    "); print; body = 0; next }
    body && /^ *>? *[0-9]* *\|/ { next }
    body && NF && kept < 5 { sub(/^ */, "    "); print; kept++ }
' <<< "$TEST_OUT"

echo "full log: $LOG_SHOWN"
