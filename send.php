<?php

// Sends one signed game.completed event, with retries.
// Usage: php send.php            (normal endpoint)
//        php send.php flaky      (or: fail, slow)

require __DIR__ . '/config.php';
require __DIR__ . '/sign.php';
require __DIR__ . '/deliver.php';
require __DIR__ . '/db.php';

$config = load_config(__DIR__ . '/.env');

// Only known test endpoints are allowed (input validation).
$allowed = ['' => '', 'fail' => '/fail', 'slow' => '/slow', 'flaky' => '/flaky'];
$mode = $argv[1] ?? '';
if (!array_key_exists($mode, $allowed)) {
    fail("Unknown endpoint '$mode'. Use: fail, slow, flaky, or nothing.");
}
$url = $config['DRIMIFY_BASE_URL'] . '/hooks/' . $config['DRIMIFY_ID'] . $allowed[$mode];

// Encode once. These exact bytes are signed and sent on every attempt.
$event = build_event();
$body  = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

echo "Event:  {$event['event_id']}\n";
echo "URL:    $url\n";

// Save the event first (status pending), then deliver and log every attempt.
$db = open_db();
save_event($db, $event, $url, $body);
$result = deliver($db, $event['event_id'], $url, $config['DRIMIFY_SECRET'], $body);

echo "Final:  {$result['status']} - {$result['reason']}\n";
exit($result['status'] === 'delivered' ? 0 : 1);
