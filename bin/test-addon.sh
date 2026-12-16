#!/usr/bin/env bash
#
# Runs an add-on's PHPUnit suites against this checkout of Albert Free.
#
# Usage: bin/test-addon.sh <add-on folder> [unit|integration|all]
#
# The add-on's bootstraps load Free from ALBERT_FREE_PATH, which this sets to
# this checkout, so a Free branch is tested the way the add-on will meet it.
# The integration suite needs the WordPress test suite (bin/install-wp-tests.sh)
# and reads WP_TESTS_DIR and WP_CORE_DIR, as Free's own suite does.

set -euo pipefail

if [ $# -lt 1 ]; then
	echo "usage: $0 <add-on folder> [unit|integration|all]" >&2
	exit 1
fi

ADDON_DIR=$(cd "$1" && pwd)
SUITE=${2-all}
export ALBERT_FREE_PATH=$(cd "$(dirname "$0")/.." && pwd)

if [ ! -f "$ALBERT_FREE_PATH/vendor/autoload.php" ] || [ ! -f "$ADDON_DIR/vendor/autoload.php" ]; then
	echo "Run composer install in Free and in the add-on first." >&2
	exit 1
fi

cd "$ADDON_DIR"
status=0

if [ "$SUITE" = 'unit' ] || [ "$SUITE" = 'all' ]; then
	vendor/bin/phpunit --configuration phpunit-unit.xml.dist --no-coverage || status=1
fi

if [ "$SUITE" = 'integration' ] || [ "$SUITE" = 'all' ]; then
	vendor/bin/phpunit --configuration phpunit.xml.dist --no-coverage || status=1
fi

exit $status
