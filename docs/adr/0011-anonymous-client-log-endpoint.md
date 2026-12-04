---
status: accepted
---

# Anonymous clients may send log entries to the backend

The frontend logs its warnings and errors to the browser console only, so a crash on the admin tablet or on a player's phone stays invisible (#346, IliasAlmerekov/darts#515). The frontend sends each warn or error entry with `navigator.sendBeacon` to `POST /api/client-logs`, and the backend writes it to the `client` log channel, which prod writes to stderr like the `security` channel.

The route has its own `PUBLIC_ACCESS` rule ahead of the `^/api` catch-all. Errors happen before login, on the login page and on player phones whose session has expired; an endpoint that needs a session would lose exactly those. It is the first public route that writes something an anonymous client chooses. What it writes is a log line, never the database, and nothing reads it back over the API.

## Considered Options

- Require `ROLE_PLAYER` or `ROLE_ADMIN`. Rejected: errors before login and after an expired session would be lost.
- A separate token in the frontend build. Rejected: both repositories are public, so the token would be too.
- An external error-tracking service. Rejected: one more service with its own credentials and data processing, for a handful of devices.
- Storing entries in the database for search. Rejected for now: the container logs already reach the operator, and a table needs retention rules.

## Consequences

- `CrossOriginRequestSubscriber` (ADR 0007) answers 403 `CROSS_ORIGIN_REQUEST` to a foreign-origin request, as for every other `/api` write. The endpoint also drops a request with neither `Sec-Fetch-Site` nor `Origin`, which the subscriber lets through, so a plain `curl` call writes nothing. A non-browser client can still forge `Origin`; the headers keep other websites out, they do not authenticate.
- Anyone can still write log lines. Each client IP gets 30 requests per minute (sliding window), counted before the body is read; a body over 16 KB is dropped; long fields are truncated and `context` is cut below five levels and after 50 entries per level. Prod writes the entries as JSON, so a newline in a field cannot fake a second log line.
- The server redacts the same `context` keys as the frontend (`authorization`, `cookie`, `csrf`, `invitationlink`, `password`, `secret`, `session`, `token`, as substrings, case-insensitive), so a client that skips redaction cannot write a secret to the log.
- Every request that reaches the controller answers 204, also when the entry is dropped. A client cannot probe the limits, and the beacon never reads the answer anyway.
- The controller reads the raw body instead of binding it with `#[MapRequestPayload]`, an exception to the convention in `AGENTS.md`. `sendBeacon` posts the JSON as `text/plain`, which `#[MapRequestPayload]` answers with 415, and it answers an invalid body with 422 where this endpoint answers 204. The controller decodes the JSON, builds the DTO with the denormalizer and validates it with `ValidatorInterface`.
- The rate limit and the `Origin`/`Sec-Fetch-Site` check also live in the controller, not in a `kernel.request` subscriber like the registration limit. A subscriber could answer 204 as well, but then the drop rules of one endpoint would be split across two classes, in an order that depends on subscriber priorities. In the controller they read top to bottom: limit, headers, size, parsing.
- The limit is per client IP. On venue Wi-Fi the tablet and the players' phones share one public IP, so one device stuck in an error loop can use up the budget, and the other devices' entries are dropped for the rest of that minute. This is accepted: log entries may be lost, the game is not affected, and the device in the loop has already reported the error.
- The `client` channel bypasses `fingers_crossed`, which would drop a warning unless the same request logs an error. The `main` handler excludes the channel, so an error entry is written once.
