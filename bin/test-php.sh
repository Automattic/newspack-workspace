#!/bin/bash

# Sourced relative to this script rather than by absolute container path, so
# bin/tests/ can run it on the host. In the container bin/ is mounted at
# /var/scripts, so this resolves to the same files.
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
source "$SCRIPT_DIR/_common.sh"
# _common.sh derives NABSPATH from its own location, which in here is /var — not
# a workspace root. repos.sh's host-only helpers key off NABSPATH being unset in
# the container to fail visibly rather than probe /var/repos/..., so hand that
# invariant back: keep the value only if it points at a real workspace.
[ -f "${NABSPATH:-}/n" ] || unset NABSPATH
source "$SCRIPT_DIR/repos.sh"
source "$SCRIPT_DIR/resolve-project-path.sh"

find_project() {
    local path=$(resolve_project_path "$1")
    if [ -z "$path" ]; then path=$(resolve_project_path "newspack-$1"); fi
    if [ -z "$path" ]; then echo "Project $1 not found" >&2; exit 1; fi
    echo "$path"
}

if [ $# -eq 0 ]; then
	echo "No arguments provided"
	echo "Possible arguments: theme, block-theme, or any plugin slug"
	exit 1
fi

PROJECT_DIR=$(find_project "$1")

# Every container - the main site and each isolated env - shares one MariaDB
# server ($MYSQL_HOST is `db:3306` everywhere), and the WordPress test bootstrap
# drops and recreates all tables on each run. A fixed database name therefore
# lets concurrent `n test-php` runs truncate each other mid-run. Deriving it from
# the env's own site database ($MYSQL_DATABASE, set per env in
# docker-compose.env-<name>.yml) gives each env its own; the main checkout
# (MYSQL_DATABASE=wordpress) keeps plain `wp_tests`.
TEST_DB_NAME="wp_tests"
case "$MYSQL_DATABASE" in
	wordpress_*) TEST_DB_NAME="wp_tests_${MYSQL_DATABASE#wordpress_}" ;;
esac

PROJECT_NAME=$(basename "$PROJECT_DIR")

# Left to itself the WordPress test bootstrap fails on the missing Yoast
# polyfills and advises setting WP_RUN_CORE_TESTS and running
# `composer update -W` — correct guidance for someone testing WordPress core,
# and a dead end for someone whose env simply has not been built yet. Name the
# command that actually provisions dev dependencies instead.
if [ -f "$PROJECT_DIR/composer.json" ] && ! project_has_dev_deps "$PROJECT_DIR"; then
	echo "$PROJECT_NAME has no dev dependencies installed, so the WordPress test" >&2
	echo "bootstrap cannot load the PHPUnit polyfills it requires." >&2
	echo >&2
	echo "Install them with either command, then re-run this one:" >&2
	echo "  cd $PROJECT_DIR && n composer install" >&2
	echo "      the composer dependencies on their own" >&2
	echo "  n build $PROJECT_NAME" >&2
	echo "      the same, plus the JS build" >&2
	exit 1
fi

echo "Running tests for $PROJECT_NAME (test database: $TEST_DB_NAME)"
cd "$PROJECT_DIR"
bin/install-wp-tests.sh "$TEST_DB_NAME" root $MYSQL_ROOT_PASSWORD $MYSQL_HOST latest 2> /dev/null

# `n` sets NEWSPACK_TEST_OUTPUT=compact when it runs under a coding agent. The
# agent then gets a short summary built from the JUnit log instead of PHPUnit's
# full output, which goes to logs/test-php/ under the workspace root. The
# summary always names what ran (see bin/test-php-summary.php): a bare PASS
# would hide a run against the wrong checkout or a filter that matched nothing.
# PHPUnit's listing and help modes run no tests and write no JUnit log, so their
# output is the answer and passes through whole. A caller's own --log-junit
# replaces the report the summary reads, so that run passes through too.
for arg in "${@:2}"; do
	case "$arg" in
		--list-*|--help|-h|--version|--log-junit|--log-junit=*) NEWSPACK_TEST_OUTPUT=full ;;
	esac
done

if [ "$NEWSPACK_TEST_OUTPUT" != "compact" ]; then
	echo "Running: phpunit ${*:2}"
	XDEBUG_MODE=coverage phpunit "${@:2}"
	exit $?
fi

LOG_DIR="${MONOREPO_ROOT:-/newspack-monorepo}/logs/test-php"
mkdir -p "$LOG_DIR"
# One directory per run, created atomically: every env mounts the same logs/, and
# process IDs repeat across containers, so a name built from them can collide.
RUN_DIR=$(mktemp -d "$LOG_DIR/$PROJECT_NAME-$(date -u +%Y%m%dT%H%M%SZ)-XXXXXX") || exit 1
# mktemp makes it 0700; the host user has to be able to read what a root
# container wrote.
chmod 755 "$RUN_DIR"
LOG_BASE="$RUN_DIR/phpunit"
XDEBUG_MODE=coverage phpunit --log-junit "$LOG_BASE.xml" "${@:2}" > "$LOG_BASE.log" 2>&1
STATUS=$?
php "$SCRIPT_DIR/test-php-summary.php" "$LOG_BASE.xml" "$LOG_BASE.log" "$PROJECT_DIR" "$TEST_DB_NAME" "$STATUS" "${@:2}"
# The summary exits 3 when no tests ran. PHPUnit exits 0 then, so a mistyped
# filter would pass a chained `n test-php ... && git commit`; compact mode fails
# it instead. Full output keeps PHPUnit's own exit code.
if [ $? -eq 3 ] && [ "$STATUS" -eq 0 ]; then
	STATUS=1
fi
exit $STATUS
