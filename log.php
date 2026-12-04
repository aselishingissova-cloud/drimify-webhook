<?php

// Shows the delivery log: the latest events and every attempt for each.
// Usage: php log.php        (last 10 events)
//        php log.php 3      (last 3 events)

require __DIR__ . '/db.php';

if (!file_exists(DB_FILE)) {
    echo "No deliveries yet. Run: php send.php\n";
    exit(0);
}

$limit = max(1, min(50, (int) ($argv[1] ?? 10)));
$db = open_db();

$events = $db->prepare('SELECT * FROM events ORDER BY created_at DESC, rowid DESC LIMIT :limit');
$events->bindValue(':limit', $limit, PDO::PARAM_INT);
$events->execute();

$attempts = $db->prepare('SELECT * FROM delivery_attempts WHERE event_id = :id ORDER BY attempt_no');

foreach ($events as $e) {
    echo "{$e['event_id']}  {$e['status']}  attempts: {$e['attempts']}  ({$e['created_at']})\n";
    echo "  URL: {$e['url']}\n";
    if ($e['failure_reason'] !== null) {
        echo "  Why failed: {$e['failure_reason']}\n";
    }
    $attempts->execute([':id' => $e['event_id']]);
    foreach ($attempts as $a) {
        $code = $a['http_status'] ?? '---';
        echo "    #{$a['attempt_no']}  {$a['sent_at']}  $code  {$a['duration_ms']}ms  {$a['action']}\n";
    }
    echo "\n";
}
