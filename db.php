<?php

// Delivery log in SQLite. One file, no server.
// Security: prepared statements only (no SQL injection), file readable by the owner only,
// no secret or signature is ever stored, the client's reply is cut to 200 characters.

const DB_FILE = __DIR__ . '/deliveries.sqlite';

function open_db(string $path = DB_FILE): PDO
{
    $isNew = !file_exists($path);

    $db = new PDO('sqlite:' . $path);
    $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $db->exec('PRAGMA foreign_keys = ON');

    if ($isNew) {
        chmod($path, 0600);   // owner only
    }

    $db->exec("
        CREATE TABLE IF NOT EXISTS events (
            event_id       TEXT PRIMARY KEY,
            event_type     TEXT NOT NULL,
            url            TEXT NOT NULL,
            payload        TEXT NOT NULL,
            status         TEXT NOT NULL CHECK (status IN ('pending', 'delivered', 'failed')),
            attempts       INTEGER NOT NULL DEFAULT 0,
            failure_reason TEXT,
            created_at     TEXT NOT NULL,
            updated_at     TEXT NOT NULL
        )
    ");
    $db->exec("
        CREATE TABLE IF NOT EXISTS delivery_attempts (
            id           INTEGER PRIMARY KEY AUTOINCREMENT,
            event_id     TEXT NOT NULL REFERENCES events(event_id),
            attempt_no   INTEGER NOT NULL,
            sent_at      TEXT NOT NULL,
            http_status  INTEGER,
            duration_ms  INTEGER NOT NULL,
            error        TEXT,
            action       TEXT NOT NULL,
            reason       TEXT NOT NULL,
            reply_start  TEXT
        )
    ");

    return $db;
}

function now(): string
{
    return gmdate('Y-m-d\TH:i:s\Z');
}

// Saved before the first attempt, so an event is never lost if the program stops midway.
function save_event(PDO $db, array $event, string $url, string $body): void
{
    $stmt = $db->prepare('
        INSERT INTO events (event_id, event_type, url, payload, status, created_at, updated_at)
        VALUES (:id, :type, :url, :payload, :status, :now, :now)
    ');
    $stmt->execute([
        ':id'      => $event['event_id'],
        ':type'    => $event['event_type'],
        ':url'     => $url,
        ':payload' => $body,
        ':status'  => 'pending',
        ':now'     => now(),
    ]);
}

function log_attempt(PDO $db, string $eventId, array $a): void
{
    $stmt = $db->prepare('
        INSERT INTO delivery_attempts
            (event_id, attempt_no, sent_at, http_status, duration_ms, error, action, reason, reply_start)
        VALUES (:id, :n, :sent, :status, :ms, :error, :action, :reason, :reply)
    ');
    $stmt->execute([
        ':id'     => $eventId,
        ':n'      => $a['attempt'],
        ':sent'   => $a['sent_at'],
        ':status' => $a['status'],
        ':ms'     => (int) round($a['seconds'] * 1000),
        ':error'  => $a['error'],
        ':action' => $a['action'],
        ':reason' => $a['reason'],
        ':reply'  => substr($a['reply'], 0, 200),
    ]);
}

function finish_event(PDO $db, string $eventId, string $status, int $attempts, ?string $reason): void
{
    $stmt = $db->prepare('
        UPDATE events
        SET status = :status, attempts = :attempts, failure_reason = :reason, updated_at = :now
        WHERE event_id = :id
    ');
    $stmt->execute([
        ':status'   => $status,
        ':attempts' => $attempts,
        ':reason'   => $status === 'failed' ? $reason : null,
        ':now'      => now(),
        ':id'       => $eventId,
    ]);
}
