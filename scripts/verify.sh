#!/usr/bin/env bash
# Runs the checks of .github/workflows/ci.yml locally and stops at the first failure.
# Works from the main checkout and from a linked worktree: scripts/php.sh picks the PHP
# container that serves this checkout. Needs the `darts` Compose stack.
#
# Usage: scripts/verify.sh
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
step() { printf '\n== %s\n' "$*"; }

step host checks
sh scripts/check-test-db-env.sh
sh scripts/check-image-eol.sh
sh scripts/check-gitlab-dockerfiles.sh
sh scripts/test-ci-checks.sh
bash scripts/check-secrets.sh
bash scripts/test-worktree.sh
bash scripts/test-workflow.sh

x() { bash scripts/php.sh "$@"; }

step composer
x composer install --no-interaction --no-progress
x composer audit

step php-cs-fixer
x php vendor/bin/php-cs-fixer check --diff --using-cache=no

# CI starts cold. A warm result cache keeps cross-file findings such as dead code
# stale, so the local run passes where CI fails.
step phpstan
x php bin/console cache:warmup --env=dev
x php vendor/bin/phpstan clear-result-cache --quiet
x php -d memory_limit=-1 vendor/bin/phpstan analyse --no-progress

step rector
x composer rector

step dead code
x composer dead-code

step phpmd
x composer phpmd

step sloppy
x composer sloppy

step architecture
x php vendor/bin/deptrac analyse --no-progress
x php vendor/bin/phparkitect check

step symfony and doctrine
x php bin/console lint:yaml -v --ansi --env=test config
x php -d memory_limit=-1 bin/console lint:container --env=test
x php -d memory_limit=-1 bin/console cache:clear --env=test
x php -d memory_limit=-1 bin/console doctrine:database:create --env=test --if-not-exists
x php -d memory_limit=-1 bin/console doctrine:migrations:migrate --env=test --no-interaction
x php -d memory_limit=-1 bin/console doctrine:schema:validate --env=test

step phpunit
x php -d memory_limit=-1 vendor/bin/phpunit

step runtime image
tag=darts-backend:verify-$(basename "$PWD")
docker build --pull -f app/Dockerfile --target runtime -t "$tag" .
status=0
sh scripts/check-runtime-image.sh "$tag" || status=$?
docker image rm "$tag" >/dev/null
[ "$status" -eq 0 ] || exit "$status"

step all checks passed
