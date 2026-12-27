#!/usr/bin/env bash
# Run from the repository root after installing the development tools.
set -eu
quality=.github/quality
phpstan analyse --no-progress --memory-limit=512M -c "$quality/phpstan.neon"
"$quality/node_modules/.bin/eslint" -c "$quality/eslint.config.mjs" \
  --suppressions-location "$quality/eslint-suppressions.json" httpdocs tests
