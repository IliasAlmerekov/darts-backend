# Security

## Reporting a vulnerability

Report a vulnerability privately through a GitHub security advisory:
https://github.com/IliasAlmerekov/darts-backend/security/advisories/new.
Keep a vulnerability in code already on `main` out of public issues, pull requests, and
comments. Only `main` gets security fixes.

A defect that a pull request introduces is not on `main` yet. A reviewer reports it in that
pull request's review like any other finding. If the same defect is also on `main`, report
the `main` part through an advisory.

## Security review guidelines

Review every diff as an attacker would. Three attackers matter:

- an anonymous client on the internet, who reaches only the public routes, including
  `POST /api/client-logs`, which writes log lines but never the database (ADR 0011);
- a logged-in player (`ROLE_PLAYER`), who must see only their own profile and current game
  and must never reach a game, room, or statistics endpoint (ADR 0001). The one exception
  is another registered player's Public profile, read-only through
  `GET /api/player/{id}/profile` and `GET /api/player/{id}/avatar` (ADR 0010);
- a hostile website open in the browser of the admin tablet or of a player, which sends
  requests that carry their cookies.

A security finding names the attacker, the request they send, and what they gain. Each
rule below gives the severity of a break. P0 is Critical, P1 is High, and P2 is Medium.

### Not reportable

- Actions the operator takes on the admin tablet (`ROLE_ADMIN`). The operator is trusted
  (ADR 0001). A request that another site forges and that reuses the admin's cookies is not
  such an action and stays reportable.
- Values in `app/.env.local` and other `*.local` env files. Git ignores them, and they
  never ship.
- Local development defaults in `app/.env`, such as the empty `APP_SECRET` and the MySQL
  `DATABASE_URL` with the placeholder credentials `app_user:CHANGE_ME`.
- The two `GET` routes that write, listed under `### CSRF and CORS`, unless a diff widens
  what they write.
- Swagger UI and `/api/doc.json` in the dev environment.

### Access control

`access_control` in `app/config/packages/security.yaml` applies the first matching rule,
and the last one, `^/api` for `ROLE_ADMIN`, closes every route nobody listed. A new or
widened rule above it that opens a path to `PUBLIC_ACCESS` or `ROLE_PLAYER` is a P0 unless
all of these hold:

- its regex is anchored with `$` and matches only the intended route;
- the PR names the reason, and an ADR when the rule changes who may do what;
- a functional test covers the rule. For a `ROLE_PLAYER` rule, an anonymous request gets
  401. For a `PUBLIC_ACCESS` rule, an anonymous request succeeds, and a path next to it that
  the regex must not match, such as one with an extra segment, still gets 401.

A renamed or moved route that lands under a public prefix is the same P0.

A player endpoint takes the user from the security token (`$this->getUser()`). An endpoint
that reads a user, game, or seat id from the path, query, or body and returns or changes
another player's data is a P0. The exception is the Public profile (ADR 0010): the two
read-only routes `GET /api/player/{id}/profile` and `GET /api/player/{id}/avatar` return a
registered player's name, Profile statistics and avatar to every player, and answer a
guest, the admin account and an unknown id with the same `404`. Adding a field to them
beyond the Public profile, or any other id-based access to another player's data, stays a
P0.

### CSRF and CORS

The API issues no CSRF tokens. Most write endpoints take no body or bind it with
`#[MapRequestPayload]` without `acceptFormat`, which also accepts form bodies, so CORS
preflight does not stop a cross-site write. The defences are:

- `CrossOriginRequestSubscriber` answers 403 `CROSS_ORIGIN_REQUEST` to every `POST`, `PUT`,
  `PATCH`, or `DELETE` under `/api` whose `Sec-Fetch-Site` is present and not `same-origin`,
  or, without that header, whose `Origin` differs from the request's own scheme and host
  (ADR 0007). A request with neither header passes: browsers send at least one on every
  unsafe request. `form_login` checks the same origin through `SameOriginCsrfTokenManager`
  (`enable_csrf: true`, the fixed field `_csrf_token=csrf-token`). Unlike `SameSite`, this
  also stops a page on a sibling subdomain and a cross-site login;
- the session and remember-me cookies are `SameSite=Lax` in prod, so a cross-site `POST`,
  `PUT`, `PATCH`, or `DELETE` arrives without them. This does not cover login, below;
- `GET` and `HEAD` never change state, because `Lax` still sends cookies on a top-level
  cross-site `GET`;
- CORS lets only origins matching `CORS_ALLOW_ORIGIN` read responses with credentials.

A change that weakens one of them is a P0: removing or narrowing the origin check (the
subscriber, `form_login.enable_csrf`, or `authenticate` in `stateless_token_ids`),
`samesite: none` or no `samesite` on either cookie, a new `GET` route that writes to the
database or the session, or a broader CORS origin. Two `GET` routes write today:

- `/api/invite/join/{uuid}` stores the invitation in the session;
- `/api/login/success` joins the player to that invitation's game.

`CORS_ALLOW_ORIGIN` is a regex; a committed value without `^` and `$` anchors, or one that
matches any host, is a P0.

A request that sends neither `Sec-Fetch-Site` nor `Origin` passes the origin check on every
route except login, which fails without them. Browsers always send one of the two on an
unsafe request, so only a non-browser client can omit both, and it holds no victim's cookies.

### Authentication and sessions

Remembered login follows ADR 0002: only `ROLE_PLAYER` gets the remember-me cookie. A path
that grants it to the admin is a P0. Removing or loosening login throttling (5 attempts per
minute) or the `registration` rate limiter is a P1. Password hashing stays `auto`; a weaker
hasher outside `when@test` is a P0.

The invitation UUID is a bearer secret. It is a random `UuidV4`, and joining a game uses
the game id the join link stored in the session. A join that trusts a game id from the
client is a P0. `InvitationController::joinInvitation()` logs no UUID, and
`App\Logging\RequestProcessor` replaces the raw and URL-decoded UUID from the
`/api/invite/join/{uuid}` path with `[redacted]` in the message, context, and extra of every
log record of that request. A new log line with the UUID is a P1, and so is weakening or
removing that redaction.

### Input and queries

Request data binds into DTOs under `app/src/Dto/` with Validator constraints, and entities
stay out of request binding. A request field without bounds (length, range, choice) that
reaches the database or a loop is a P1. SQL and DQL bind every value as a parameter; a
value concatenated into a query string is a P0.

### Information disclosure

`App\Controller\ErrorController` answers every exception that does not implement
`ApiExceptionInterface` with a generic body. The message of an `ApiHttpException` reaches
the client, so it carries no SQL, file path, stack trace, or another user's email. A
leak of that kind is a P1. Profiler, Swagger UI, or any debug route reachable outside the
dev environment is a P0.

### Secrets and logs

A secret committed in any file is a P0. `app/.env` holds only local development defaults;
real values come from the environment or `APP_SECRET_FILE`. A password, session id,
remember-me cookie, CSRF token, or invitation UUID written to a log is a P1. The redaction of the
invitation UUID is described under `### Authentication and sessions`.

### Dependencies

A new or upgraded Composer package needs the user's approval (`AGENTS.md`, `## Guardrails`)
and a passing `composer audit`. A package that is abandoned, or that the change could do
without, is a P2.
