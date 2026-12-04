# Darts App (backend)

Symfony 8 / PHP 8.4 API for the darts game: game lifecycle, throws, statistics,
invitations, registration, security. The application root is `app/`
(`src/`, `tests/`, `config/`, `migrations/`). The frontend lives in a separate
repository and consumes this API.

## Domain

Before changing game, lobby, or login behaviour, read `GLOSSARY.md` and the ADRs in
`docs/adr/` that touch the area. They record rules the code enforces, such as one open
lobby and one started game.

Before adding a class or moving code between controller, service, repository, and entity,
read `docs/architecture.md`. It says which layer owns what and where new code goes.
`app/deptrac.yaml` and `app/phparkitect.php` enforce its layer and class rules and are the
source of truth where they apply; run both with `scripts/php.sh composer architecture`.
Their configs and `app/deptrac.baseline.yaml` change only on purpose, and the baseline only
shrinks.

## Scope

Trace affected callers, contracts, fixtures, and tests before editing. Reuse existing code
where it fits; add only what the task needs. Preserve validation, error handling,
security, and accessibility when moving or simplifying code. Fix shared causes and
cover changed behaviour at the relevant interface.

## Workflow

Read the issue and Agent Brief first. Resolve open design decisions before implementation;
use clarification or design skills when those decisions need the user's judgment.
Implement settled work directly, with targeted regression tests for behaviour fixes.
Docs, formatting, and config-only changes need checks appropriate to their effects.
Report executed checks, gaps, and remaining risks concisely; distinguish remote CI state.

## Conventions

Match the neighbouring code. PHP-CS-Fixer enforces style and `declare(strict_types=1);`;
PHPStan enforces types. After editing PHP, run `scripts/php.sh composer fix`, then
`scripts/php.sh composer qa`. These are the conventions no tool checks:

- PHP files carry no license or file header comment.
- Controller input binds through `#[MapRequestPayload]` / `#[MapQueryParameter]` into DTOs
  in `app/src/Dto/`, validated with Symfony Validator attributes. Entities stay out of
  request binding.
- A response DTO that the serializer writes out has `@serialized` in its class docblock.
  PHPStan's dead-code check then counts its public properties as read.
- An error the client should see is an exception that extends
  `App\Exception\ApiHttpException` (or implements `ApiExceptionInterface` and Symfony's
  `HttpExceptionInterface`) with a code from `ErrorCode`. `App\Controller\ErrorController`
  renders its code, message, and status, and hides other exceptions behind a generic body.
- Optional `UserInterface` methods are guarded with `method_exists(...)` unless the code
  already depends on `App\Entity\User`.
- `FormErrorIterator` is iterable directly, without `getIterator()`.
- Frontend URLs and redirects come from configuration such as `FRONTEND_URL`.

## API contract

Response shape is a contract with the frontend. Before cross-repository work, resolve
its path through `docs/agents/workspace.md`; nested worktrees have no fixed sibling path.
Before changing a route or response, search that frontend's `src/` for consumers and list
them in the PR. Update serializer groups and Nelmio API docs in the same commit, and open
a frontend issue to refresh `docs/backend-api-contract.json`.

The frontend vendors `docs/contract/throw-scoring-cases.json`. A change to `OutRule` or
`ThrowScoring` updates that file in the same PR and gets a frontend issue to refresh its copy.

## Doctrine

Every schema change ships with a migration in `app/migrations`. Generate it against this
checkout's test database, which holds exactly the branch's migrations; the dev database is
shared with other sessions. Then run `scripts/php.sh composer fix` and review the SQL:

```bash
scripts/php.sh php bin/console doctrine:migrations:migrate --env=test --no-interaction
scripts/php.sh php bin/console doctrine:migrations:diff --env=test
```

Bind query parameters. Watch for N+1 queries and lazy loading in loops.

## Tests

Every behaviour change gets a test, however small; only changes that leave behaviour
untouched (a rename, docs, formatting) go without one. Unit tests cover pure logic,
integration tests cover services and repositories, and functional tests cover HTTP
endpoints (`app/tests/Controller/`). DAMA Doctrine Test
Bundle wraps the whole run in one transaction that rolls back. Helpers in
`app/tests/Support/`:

- `TestUserFactory::create()` persists a throwaway user for functional tests.
- `ScratchDatabase` gives a test its own MySQL database outside the DAMA transaction, for
  DDL or a second connection that must commit.

While you work, run only the tests you touch, from the repo root. `scripts/php.sh` runs a
command in the PHP container that serves this checkout; in a worktree that container uses
the worktree's own test database, which `scripts/worktree.sh new` creates and migrates:

```bash
scripts/php.sh php vendor/bin/phpunit --filter <TestClass>
```

Run the full verification below once, before the commit.

## Verification

Before the commit, run `scripts/verify.sh` from the repository root. It runs the checks of
`.github/workflows/ci.yml`, the gate on every PR, and stops at the first failure; its header
says how it picks the container. Host-local `php`, `composer`, or `vendor/bin/*` runs only
when the user accepts the deviation.

A PR that changes PHP in `app/src` also runs the CI job `mutation`: Infection mutates
the changed lines and fails below `minCoveredMsi` in `app/infection.json5`. Run the same
check with `scripts/mutation.sh` before the push; it is slow, so `verify.sh` skips it. An
escaped mutant means no test notices that change: add the assertion or test that kills it.
Lower the threshold, or add a mutator ignore, only with the reason in the commit.

Rector (`app/rector.php`) runs its dead-code, type-declaration, code-quality, PHP 8.4 and
PHPUnit, Doctrine and Symfony sets. `composer fix` applies them before PHP-CS-Fixer;
`composer rector` is the dry run that fails `composer qa` and CI. Read what `composer fix`
changed before you commit: an autofix can weaken a test or a type, so a wrong rewrite is fixed
by hand. Rector's dead-code rules check only the top-level statements of a method, so review an
unused variable inside `if`, `foreach` or a closure by hand.

`composer dead-code` runs class-leak, which reports classes nothing references. Delete the
dead class. class-leak sees neither config files, `app/phparkitect.php`, nor interfaces
injected into controller actions. A class used only that way gets a `--skip-path` in the
`dead-code` script of `app/composer.json`. That list and the `withSkip` entries in
`app/rector.php` only shrink: a new entry needs the user's OK and its reason in the commit.

`composer phpmd` runs PHPMD (`app/phpmd.xml`) over `app/src` for complexity and mess-detection
rules (`codesize`, `design`, `cleancode`, `naming`, `controversial`, excluding rules already
owned by PHPStan, Deptrac, PHPArkitect, or Symfony/PHP 8.4 idioms). Both the `<exclude>` list
in `app/phpmd.xml` and the pre-existing violations in `app/phpmd.baseline.xml` only shrink:
a new exclusion or baseline entry needs the user's OK and its reason in the commit. PHPMD keys
baseline entries by rule, file, and optional method (not line or threshold), so a baselined
method does not catch further metric growth.

`composer sloppy` runs Sloppy (`app/sloppy.php`) over `app/src` for AI-debt, duplication,
swallowed exceptions, nested ternaries, and unexplained suppressions, failing on any new finding
at `low` or above. On pull requests, CI also runs `vendor/bin/sloppy diff` against the PR base
to enforce the diff-only rules (`SL502` PHPStan baseline growth and `SL503` weakened tests).
Rules already owned by PHPMD, PHPStan/shipmonk, Rector, or PHPArkitect are disabled in
`app/sloppy.php`, and the 6 fingerprinted pre-existing findings live in `app/sloppy-baseline.json`.
Both disabled rules and baseline entries only shrink: a new exclusion or baseline entry needs
the user's OK and its reason in the commit.

For local Compose startup or test-database environment failures, read
`docs/agents/runtime.md`.

A green result comes from fixing the code. The PHPStan, PHP-CS-Fixer, and PHPUnit configs and
`app/phpstan-baseline.neon` change only on purpose: the baseline only shrinks, an
`ignoreErrors` entry in `app/phpstan.dist.neon` names its reason, and a deliberate
config change, such as excluding the slow `benchmark` group from the default
PHPUnit run, ships with its reason in the commit and a test that pins it.

## Branches

`main` tracks the `github` remote; `origin` is the GitLab mirror, so pull and push through
`github`. `main` changes only through a pull request.

Each issue gets its own branch in its own worktree: several sessions share the main checkout,
so its branch stays where it is. Start with `scripts/worktree.sh new <type>/<issue>-<topic>`.
It cuts the branch from the latest `main` into `../worktrees/<repo>-<issue>`, copies the local
`.env` files, installs Composer packages, migrates the worktree's test database, and prints
the path. Work, test, and commit there.

Once the PR is open, delete the scratch files the work created (PR and comment body files,
temp scripts, logs) and stop the processes it started. Once it is merged, and at the start of
every new task, run `scripts/worktree.sh prune`. It removes each worktree, its test database, and
each local branch whose PR is merged, and lists what it kept.

## Commits and pull requests

Commit messages follow [Conventional Commits 1.0.0](https://www.conventionalcommits.org/en/v1.0.0/):
`<type>(<scope>): <description>`, e.g. `fix(game): add new seats to the game's player collection`.
A breaking API change marks the type with `!` and adds a `BREAKING CHANGE:` footer.

Every PR body is the filled `.github/pull_request_template.md`; its comments say what each
part holds. Pass it with `gh pr create --body-file <file>`. Session notes, verification detail,
follow-ups, and benchmarks go in a comment on the issue. Close the issue once its acceptance
criteria are met and that comment carries the verification.

Every PR adds its change to `CHANGELOG.md` under `## [Unreleased]`, in German, in the group
it fits (Hinzugefügt, Geändert, Entfernt, Behoben, Sicherheit, Tests), as
`- **Bereich**: Änderung (#N)`.

## Review

Before you review a diff, and after `gh pr create` or a push to an open PR, read
`docs/agents/review.md`. It holds severity and review checks. For publishing and bot follow-up, also read
`docs/agents/publishing.md`.

## Guardrails

Ask the user first before you run a migration against a non-test database, change
dependencies, or touch auth, roles, tokens, or credentials. Keep secrets,
tokens, and passwords out of logs, prompts, and commits.

## Agent skills

### Issue tracker

Issues live in GitHub Issues at `IliasAlmerekov/darts-backend`. See `docs/agents/issue-tracker.md`.

### Triage labels

Default vocabulary: `needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single-context: `GLOSSARY.md` and `docs/adr/` at the repo root. See `docs/agents/domain.md`.
