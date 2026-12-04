<?php

// Delivery with retries. Policy (decided in NOTES, based on RFC 9110, RFC 6585 and OWASP):
//   2xx            -> delivered
//   5xx, timeout   -> retry
//   429            -> retry, honour Retry-After (up to MAX_RETRY_AFTER seconds)
//   404            -> one retry only, in case it is temporary
//   401, 400, 4xx  -> give up at once: the same request cannot succeed

const MAX_ATTEMPTS    = 3;   // /flaky needs 3; /slow allows at most 3 a minute
const TIMEOUT_SECONDS = 5;   // from the brief
const MAX_RETRY_AFTER = 30;  // never wait longer than this for one retry

// A fake game.completed event. The player is a pseudonymous ID only (data minimisation).
function build_event(): array
{
    return [
        'event_id'    => 'evt_' . bin2hex(random_bytes(8)),
        'event_type'  => 'game.completed',
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'game'        => ['id' => 'gm_4821', 'name' => 'Winter Spin the Wheel'],
        'player'      => ['id' => 'pl_' . bin2hex(random_bytes(3)), 'opted_in' => true],
        'result'      => ['score' => random_int(0, 2000), 'won' => true, 'prize' => '10% discount code'],
    ];
}

// One attempt. A fresh timestamp and signature every time, so late retries are not stale.
function post_signed(string $url, string $secret, string $body): array
{
    $timestamp = time();
    $signature = sign($secret, $timestamp, $body);
    $headers   = [];
    $sentAt    = gmdate('Y-m-d\TH:i:s\Z', $timestamp);

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'X-Drimify-Timestamp: ' . $timestamp,
            'X-Drimify-Signature: ' . $signature,
        ],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => TIMEOUT_SECONDS,
        CURLOPT_CONNECTTIMEOUT => TIMEOUT_SECONDS,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
        // Collect response headers (we need Retry-After).
        CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$headers): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $headers[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return strlen($line);
        },
    ]);

    $started  = microtime(true);
    $response = curl_exec($ch);
    $seconds  = round(microtime(true) - $started, 2);

    if ($response === false) {
        return ['status' => null, 'error' => curl_error($ch), 'reply' => '',
                'seconds' => $seconds, 'retry_after' => null, 'sent_at' => $sentAt];
    }

    // Retry-After comes from outside: accept only a plain number of seconds.
    $retryAfter = $headers['retry-after'] ?? '';
    return [
        'status'      => curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
        'error'       => null,
        'reply'       => substr($response, 0, 500),   // untrusted input: keep it short
        'seconds'     => $seconds,
        'retry_after' => ctype_digit($retryAfter) ? (int) $retryAfter : null,
        'sent_at'     => $sentAt,
    ];
}

// What to do after one attempt: ['delivered' | 'retry' | 'give_up', reason].
function decide(array $r, int $attempt): array
{
    $s = $r['status'];

    if ($s === null) {
        return ['retry', 'no answer within ' . TIMEOUT_SECONDS . 's or network error (' . $r['error'] . ')'];
    }
    if ($s >= 200 && $s < 300) {
        return ['delivered', "HTTP $s"];
    }
    if ($s >= 500) {
        return ['retry', "HTTP $s: server error, may be temporary"];
    }
    if ($s === 429) {
        if ($r['retry_after'] !== null && $r['retry_after'] > MAX_RETRY_AFTER) {
            return ['give_up', "HTTP 429: asked to wait {$r['retry_after']}s, longer than " . MAX_RETRY_AFTER . 's'];
        }
        return ['retry', 'HTTP 429: too many requests, slowing down'];
    }
    if ($s === 404) {
        return $attempt < 2
            ? ['retry', 'HTTP 404: one retry in case it is temporary']
            : ['give_up', 'HTTP 404: endpoint not found'];
    }
    if ($s === 401) {
        return ['give_up', 'HTTP 401: signature refused, retrying with the same secret cannot fix it'];
    }
    return ['give_up', "HTTP $s: client error, the same request cannot succeed"];
}

// How long to wait before the next attempt.
function wait_seconds(array $r, int $attempt): float
{
    if ($r['status'] === 429 && $r['retry_after'] !== null) {
        return $r['retry_after'];
    }
    if ($r['status'] === 404) {
        return 5;
    }
    // Exponential backoff with jitter: about 1s, then 2s, plus up to 0.5s at random.
    return 2 ** ($attempt - 1) + random_int(0, 500) / 1000;
}

// Delivers one event. The body (and so the event_id) stays the same on every attempt.
// Every attempt and the final status go to the delivery log.
function deliver(PDO $db, string $eventId, string $url, string $secret, string $body): array
{
    $attempts = [];
    $reason   = '';

    for ($n = 1; $n <= MAX_ATTEMPTS; $n++) {
        $r = post_signed($url, $secret, $body);
        [$action, $reason] = decide($r, $n);
        if ($action === 'retry' && $n === MAX_ATTEMPTS) {
            $action = 'give_up';
            $reason = 'gave up after ' . MAX_ATTEMPTS . " attempts; last: $reason";
        }
        $attempt = ['attempt' => $n] + $r + ['action' => $action, 'reason' => $reason];
        $attempts[] = $attempt;
        log_attempt($db, $eventId, $attempt);

        $code = $r['status'] ?? '---';
        echo "  Attempt $n: $code in {$r['seconds']}s -> $action ($reason)\n";

        if ($action === 'delivered') {
            finish_event($db, $eventId, 'delivered', $n, null);
            return ['status' => 'delivered', 'reason' => $reason, 'attempts' => $attempts];
        }
        if ($action === 'give_up') {
            finish_event($db, $eventId, 'failed', $n, $reason);
            return ['status' => 'failed', 'reason' => $reason, 'attempts' => $attempts];
        }
        if ($n < MAX_ATTEMPTS) {
            $wait = wait_seconds($r, $n);
            echo "  Waiting {$wait}s\n";
            usleep((int) ($wait * 1_000_000));
        }
    }

    finish_event($db, $eventId, 'failed', MAX_ATTEMPTS, $reason);
    return ['status' => 'failed', 'reason' => $reason, 'attempts' => $attempts];
}
