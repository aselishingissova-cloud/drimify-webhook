# Security design

I approached this task as an information security specialist: threat model first, then one measure per threat, each linked to the brief and to a published norm.

## Sources

The brief is my main security requirement. Where it is silent, I follow:

| Source | Type | Used for |
|---|---|---|
| The Drimify brief | Client requirement | Signing scheme, 5-minute window, retries, log |
| **UK GDPR** + Data Protection Act 2018 | Law | Art. 5(1)(c) data minimisation, art. 5(1)(f) integrity and confidentiality, art. 32 security of processing |
| ICO, *A guide to data security* | Regulator guidance | Measures "appropriate to the risk", so I started from a threat model |
| **OWASP Webhook Security Cheat Sheet** | Industry best practice | Signing, timestamps, secrets, retries, TLS, redirects, logging |
| **RFC 9110** (HTTP semantics) | Standard | Meaning of status codes, so which ones to retry |
| **RFC 6585** | Standard | 429 Too Many Requests, Retry-After |
| **RFC 2104** | Standard | HMAC |
| Standard Webhooks | Open specification | 5-minute (300 s) timestamp tolerance |

## Threat model

Assets: the signing secret, the integrity of the game result (the prize), the player's data, and the availability of both sides.

| # | Threat | Example | Measure |
|---|---|---|---|
| 1 | Spoofing | Someone sends fake "wins" in Drimify's name | HMAC-SHA256 signature |
| 2 | Tampering | The prize is changed on the way | HMAC over the whole raw body |
| 3 | Replay | A captured request is sent again later | Timestamp inside the signature (5-minute window) + stable `event_id` |
| 4 | Disclosure | Player data read on the network | HTTPS only, certificate always verified |
| 5 | Secret leak | Secret pushed to GitHub or written to logs | `.env` ignored by Git from the first commit; secret never logged or stored |
| 6 | Denial of service | A slow client blocks us; our retries flood the client | 5 s timeout, max 3 attempts, backoff with jitter, honour 429 |
| 7 | Redirect | A redirect sends signed data to another host | Redirects are not followed |
| 8 | Excess personal data | More player data than needed | Pseudonymous player ID only |

## Traceability: code → brief → threat → norm → check

| Code | What it does | Brief | Threat | Norm | How I checked |
|---|---|---|---|---|---|
| `.gitignore` | `.env` and `*.sqlite` ignored, before any secret existed | Secret is personal | 5 | OWASP: no secrets in source | `git status` clean; `.env` not on GitHub |
| `sign.php` | HMAC-SHA256 with PHP's built-in `hash_hmac` | 2. Sign | 1, 2 | RFC 2104; OWASP | Matches the example in the brief (256 bytes) |
| `sign.php` | Timestamp is part of the signed string | 2. Sign, 5-min window | 3 | OWASP; Standard Webhooks | Same example |
| `config.php` | Stops if `.env` or any value is missing (fail closed) | Not covered → my decision | 1 | Fail-closed principle; OWASP | Missing file → error |
| `config.php` | Refuses a base URL that is not `https://` | HTTPS endpoint | 4 | UK GDPR art. 32; OWASP | `http://` → error |
| `send.php` | Random `event_id`, pseudonymous player only, fake data | 1. Send, 4. No duplicates | 8 | UK GDPR art. 5(1)(c) | Drimify log |
| `send.php` | Body encoded once; the same bytes are signed and sent | 2. "raw request body" | 1, 2 | Brief | Drimify log: signature `valid` |
| `send.php` | Only known endpoints accepted (allow-list) | Test endpoints | Input validation | OWASP | Code review |
| `deliver.php` | Certificate verified, HTTPS only, no redirects | — | 4, 7 | OWASP; UK GDPR art. 32 | Code review |
| `deliver.php` | 5 s timeout | 3. Retry | 6 | OWASP | `/slow`: each attempt stopped at 5 s |
| `deliver.php` | Retry policy (below) | 3. Retry | 6 | RFC 9110, RFC 6585, OWASP | `test_policy.php`; `/flaky`, `/fail`, `/slow` |
| `deliver.php` | Same body and `event_id` on every attempt, fresh timestamp and signature | 2, 4 | 3 | OWASP: fresh timestamp per retry | Drimify log: one `event_id` on 3 attempts |
| `deliver.php` | Retry-After accepted only as a number, at most 30 s; reply cut to 500 chars | — | Untrusted input | OWASP | `test_policy.php` |
| `db.php` | Event saved as `pending` before the first attempt | 5. Log | Availability | UK GDPR art. 32(1)(b) | `php log.php` |
| `db.php` | Prepared statements only | — | SQL injection | OWASP | `event_id` containing `'); DROP TABLE` stored as text |
| `db.php` | No secret or signature stored; reply cut to 200 chars | 5. Log | 5 | OWASP: redact secrets and signatures from logs | Code review, column length |
| `db.php` | Database file mode 600, not in Git | Where data lives | 5, 8 | UK GDPR art. 32 | `stat` → 600 |

## Retry policy

OWASP says *how* to retry (exponential backoff, jitter, a maximum) but not *which* responses to retry. I derived that from RFC 9110: 4xx means the client seems to have erred, 5xx means the server has.

| Response | Decision | Why |
|---|---|---|
| 2xx | Delivered | — |
| 500, 503, other 5xx | Retry | Server-side and may be temporary; RFC 9110 calls 503 temporary |
| Timeout / network error | Retry | We don't know if it arrived; a duplicate is dropped by `event_id` |
| 429 | Retry, honour Retry-After | The client asks us to slow down (RFC 6585). If it asks for more than 30 s, give up |
| 404 | One retry, then give up | Usually permanent, but RFC 9110 says it may be temporary |
| 401 | Give up at once | The same secret gives the same wrong signature; a stream of invalid signatures looks like an attack |
| 400, other 4xx | Give up at once | Our request is wrong; repeating it cannot help |

**Three attempts** (about 1 s, then 2 s, plus up to 0.5 s of jitter): the minimum that passes `/flaky` (503, 503, 200) and the maximum that respects the limit of 3 requests a minute on `/slow`. In production I would retry for longer, as Stripe does (up to three days), with the same backoff.

## Attack tests

`negative_test.php` sends three bad requests. The Drimify log confirmed that all were refused:

| Test | Response | Outcome |
|---|---|---|
| Signed with a wrong secret | 401 | signature_mismatch |
| Signed correctly, then the prize changed | 401 | signature_mismatch |
| Correct signature, timestamp 10 minutes old | 400 | stale_timestamp (signature valid) |

The third test shows why the timestamp must be inside the signature, and why every retry needs a fresh one.

## A note on the signing scheme

OWASP recommends signing the event ID, the timestamp and the body together. Drimify signs `timestamp.body`. The `event_id` is inside the body, so it is still covered by the signature.

## HMAC vs asymmetric signatures

HMAC fits this brief: only two parties share the secret. Its limit is that the client can also create valid signatures, and a leak on the client side lets an attacker forge events. With many clients, I would consider asymmetric signatures such as Ed25519.

## Out of scope (what I'd do next)

- **SSRF protection**: when clients set their own URLs, allow only `https://` and block private and cloud-metadata addresses.
- **Secret rotation**: one secret per client, and two active secrets during rotation.
- **Asymmetric signatures** (Ed25519) for many clients.
- **Log retention and encryption** of the database at rest.
- **Alerts** on repeated 401s (wrong key or an attack).
