#!/usr/bin/env bash
# Dependency-free checks, not a replacement for PHPUnit or database tests.
set -euo pipefail
cd "$(dirname "$0")/.."
php -v
find src config resources examples tests tools -type f -name '*.php' -print0 | sort -z | xargs -0 -r -n1 php -l
for check in authorization core-sdk events hardening; do
    php "tools/check-${check}.php"
done
