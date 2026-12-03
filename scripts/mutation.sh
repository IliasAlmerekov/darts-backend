#!/usr/bin/env bash
# Runs Infection on the app/src lines this checkout changes against a base ref, like the
# `mutation` job of .github/workflows/ci.yml. Uncommitted and untracked files count too.
# It exits 0 without running Infection when no PHP line under app/src was added or changed.
#
# The PHP container mounts only app/, so it cannot see this repository's .git. The script
# builds a throwaway Git repository in app/build/mutation-git whose one commit holds the
# base versions of the changed files; Infection diffs app/ against it.
#
# Infection gives every mutant process TEST_TOKEN=<thread number>, so mutants use the test
# databases testphp_db_test1..N. Every checkout shares them, so the script drops and
# rebuilds them from this branch's migrations on each run, and a lock in the shared Git
# directory lets one checkout at a time run.
#
# Usage: scripts/mutation.sh [base-ref [infection options...]]   (default: <GitHub remote>/main)
#   MUTATION_THREADS=4 scripts/mutation.sh   (default: 8 threads; not --threads, which
#                                              would outrun the prepared databases)
#   scripts/mutation.sh github/main --show-mutations=max
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
remote=$(git remote -v | awk '/github\.com/ && /\(push\)/ { print $1; exit }')
base_ref=${1:-${remote:-github}/main}
shift $(($# > 0))
threads=${MUTATION_THREADS:-8}
for arg in "$@"; do
  case $arg in
    -j* | --threads*) echo "mutation: set MUTATION_THREADS instead of $arg" >&2; exit 2 ;;
  esac
done
base=$(git merge-base "$base_ref" HEAD)

mapfile -t modified < <(git diff --no-renames --name-only --diff-filter=M "$base" -- 'app/src/*.php')
mapfile -t added < <({
  git diff --no-renames --name-only --diff-filter=A "$base" -- 'app/src/*.php'
  git ls-files --others --exclude-standard -- 'app/src/*.php'
})
# A diff that adds no line, such as a pure deletion, leaves nothing to mutate.
if [ ${#added[@]} -eq 0 ] && ! git diff --no-renames --unified=0 "$base" -- 'app/src/*.php' | grep -v '^+++ ' | grep '^+' >/dev/null; then
  echo "mutation: no added or changed PHP lines in app/src since $base_ref, nothing to mutate"
  exit 0
fi

lock=$(git rev-parse --path-format=absolute --git-common-dir)/mutation.lock
exec 9>"$lock"
flock -n 9 || { echo "mutation: another checkout is running scripts/mutation.sh ($lock)" >&2; exit 1; }

gitdir=app/build/mutation-git
rm -rf "$gitdir"
mkdir -p app/build
base_git() { GIT_DIR="$gitdir" GIT_WORK_TREE=app git -c user.name=mutation -c user.email=mutation@localhost "$@"; }
base_git init -q
for file in "${modified[@]}"; do
  blob=$(git show "$base:$file" | base_git hash-object -w --stdin)
  base_git update-index --add --cacheinfo "100644,$blob,${file#app/}"
done
base_git commit -q --allow-empty -m base
for file in "${added[@]}"; do
  base_git add -N -- "${file#app/}"
done

x() { bash scripts/php.sh "$@"; }
# The initial run uses this checkout's own test database; the mutants use 1..N.
x sh -c 'php bin/console doctrine:database:create --env=test --if-not-exists -q &&
  php bin/console doctrine:migrations:migrate --env=test --no-interaction -q || exit 1
for i in $(seq 1 "$1"); do
  TEST_TOKEN=$i php bin/console doctrine:database:drop --env=test --force --if-exists -q &&
  TEST_TOKEN=$i php bin/console doctrine:database:create --env=test -q &&
  TEST_TOKEN=$i php bin/console doctrine:migrations:migrate --env=test --no-interaction -q || exit 1
done' sh "$threads"

# The dev image ships Xdebug instead of pcov; only the initial run needs coverage mode.
# This option replaces initialTestsPhpOptions from app/infection.json5, so it repeats it.
x env GIT_DIR=/var/www/html/build/mutation-git GIT_WORK_TREE=/var/www/html \
  GIT_CONFIG_COUNT=1 GIT_CONFIG_KEY_0=safe.directory GIT_CONFIG_VALUE_0='*' \
  php -d memory_limit=-1 vendor/bin/infection \
  --git-diff-lines --git-diff-base=HEAD \
  --threads="$threads" --no-progress \
  --initial-tests-php-options='-d memory_limit=-1 -d xdebug.mode=coverage' "$@"
