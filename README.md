# Drimify webhook sender

Sends a `game.completed` event to a client's system as a signed webhook, retries when the client is down, and keeps a delivery log. Plain PHP, no framework, no dependencies.

Security choices and the norms behind them are in **[SECURITY.md](SECURITY.md)**. How I used AI is in **[AI_NOTES.md](AI_NOTES.md)**.

## Set up

Requirements: PHP 8.1 or newer with the `curl`, `json` and `pdo_sqlite` extensions (built in on most installs).

```bash
git clone https://github.com/aselishingissova-cloud/drimify-webhook.git
cd drimify-webhook
cp .env.example .env
```

Fill in `.env` with your test endpoint credentials:

```
DRIMIFY_BASE_URL=https://digitaservice.com/crm
DRIMIFY_ID=your-id
DRIMIFY_SECRET=your-secret
```

`.env` is ignored by Git. If it is missing, or a value is empty, or the URL is not `https://`, the program stops and sends nothing (fail closed).

## Run

```bash
php send.php          # normal endpoint: delivered on the first attempt
php send.php flaky    # 503, 503, then 200: delivered on the third attempt
php send.php fail     # always 503: failed after 3 attempts
php send.php slow     # answers after 10 s: each attempt times out at 5 s
php log.php           # the delivery log: events, attempts, status, why it failed
```

Example log:

```
evt_00be22b28d113d66  failed  attempts: 3  (2026-12-04T11:53:05Z)
  URL: https://digitaservice.com/crm/hooks/<id>/fail
  Why failed: gave up after 3 attempts; last: HTTP 503: server error, may be temporary
    #1  2026-12-04T11:53:05Z  503  140ms  retry
    #2  2026-12-04T11:53:06Z  503  150ms  retry
    #3  2026-12-04T11:53:08Z  503  160ms  give_up
```

## How it works

1. **Send.** `send.php` builds a fake event with a random `event_id` and a pseudonymous player ID, encodes it to JSON once, saves it in the log as `pending`, and delivers it.
2. **Sign.** Each attempt signs `<timestamp>.<body>` with HMAC-SHA256 and sends `X-Drimify-Timestamp` and `X-Drimify-Signature`. The timestamp and signature are fresh on every attempt; the body is not re-encoded.
3. **Retry.** 5xx, timeouts and 429 are retried; 404 once; 401, 400 and other 4xx are not. At most 3 attempts, with backoff (about 1 s, then 2 s) and jitter. HTTPS only, certificate verified, no redirects, 5 s timeout. Details and reasons: [SECURITY.md](SECURITY.md#retry-policy).
4. **No duplicates.** The `event_id` stays the same on every attempt, so the client can ignore one it already has.
5. **Log.** Every attempt and the final status go to a SQLite database.

## Files

| File | Purpose |
|---|---|
| `send.php` | Entry point: builds, saves and delivers one event |
| `deliver.php` | One signed attempt, the retry policy, the retry loop |
| `sign.php` | HMAC-SHA256 signature |
| `config.php` | Reads `.env`, fails closed |
| `db.php` | Delivery log in SQLite |
| `log.php` | Prints the delivery log |
| `check_signature.php` | Checks signing against the example in the brief |
| `test_policy.php` | Checks the retry policy without network |
| `negative_test.php` | Sends a forged, a tampered and a replayed request |

## How I tested it

| Check | Command | Result |
|---|---|---|
| Signing matches the brief's example | `php check_signature.php` | `OK`, body 256 bytes |
| Missing `.env`, non-https URL | see `config.php` | Program stops with a clear error |
| Normal delivery | `php send.php` | 200; Drimify log shows signature `valid`, timestamp age 0 |
| Retries | `php send.php flaky` | 503, 503, 200 |
| Giving up | `php send.php fail` | 3 × 503, `failed` with reason |
| Timeout | `php send.php slow` | each attempt stopped at 5 s, `failed` |
| Retry policy for every status | `php test_policy.php` | all checks pass |
| Attacks are refused | `php negative_test.php` | 401, 401, 400 in the Drimify log |
| Log | `php log.php` | every attempt, code, status, reason |
| No secrets in the repo | `git status`, GitHub page | `.env` and the database are not tracked |

I checked results on both sides: my own output and the Drimify request log (`/log/<id>`).

## Where the data lives

In a SQLite file, `deliveries.sqlite`, next to the code. It is created on first run with mode 600 (owner only) and is ignored by Git.

**Why SQLite:** one file, no server to install, real SQL with constraints, enough for one sender. A real service would use a shared database (for example PostgreSQL) so that several workers can deliver at once.

```sql
CREATE TABLE events (
    event_id       TEXT PRIMARY KEY,           -- same on every attempt
    event_type     TEXT NOT NULL,
    url            TEXT NOT NULL,
    payload        TEXT NOT NULL,              -- the exact JSON that is signed and sent
    status         TEXT NOT NULL CHECK (status IN ('pending', 'delivered', 'failed')),
    attempts       INTEGER NOT NULL DEFAULT 0,
    failure_reason TEXT,                       -- why it failed
    created_at     TEXT NOT NULL,
    updated_at     TEXT NOT NULL
);

CREATE TABLE delivery_attempts (
    id           INTEGER PRIMARY KEY AUTOINCREMENT,
    event_id     TEXT NOT NULL REFERENCES events(event_id),
    attempt_no   INTEGER NOT NULL,
    sent_at      TEXT NOT NULL,
    http_status  INTEGER,                      -- NULL on timeout
    duration_ms  INTEGER NOT NULL,
    error        TEXT,                         -- e.g. the timeout message
    action       TEXT NOT NULL,                -- delivered / retry / give_up
    reason       TEXT NOT NULL,
    reply_start  TEXT                          -- first 200 characters of the reply
);
```

No secret or signature is stored. All queries use prepared statements.

## What isn't done, and what I'd do next

- **Retries run in the same process.** The program waits between attempts. Next: a queue and a worker, with the next attempt time stored in `events`, so retries survive a restart and can last hours or days.
- **Longer retry schedule** in production, with the same backoff and jitter.
- **Many clients:** a table of endpoints, one secret per client, rotation with two active secrets.
- **SSRF protection** once clients set their own URLs.
- **Asymmetric signatures** (Ed25519) so that a leak on the client side cannot forge events.
- **Log retention** and encryption at rest; alerts on repeated 401s.
- **Automated tests** with a local fake endpoint instead of the shared test server.
