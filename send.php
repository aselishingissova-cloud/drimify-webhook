<?php

// Sends one signed game.completed event to the Drimify test endpoint.
// Usage: php send.php            (normal endpoint)
//        php send.php flaky      (or: fail, slow)

require __DIR__ . '/config.php';
require __DIR__ . '/sign.php';

$config = load_config(__DIR__ . '/.env');

// Only known test endpoints are allowed (input validation).
$allowed = ['' => '', 'fail' => '/fail', 'slow' => '/slow', 'flaky' => '/flaky'];
$mode = $argv[1] ?? '';
if (!array_key_exists($mode, $allowed)) {
    fail("Unknown endpoint '$mode'. Use: fail, slow, flaky, or nothing.");
}
$url = $config['DRIMIFY_BASE_URL'] . '/hooks/' . $config['DRIMIFY_ID'] . $allowed[$mode];

// 1. Create a fake event. The player is a pseudonymous ID only (data minimisation).
$event = [
    'event_id'    => 'evt_' . bin2hex(random_bytes(8)),
    'event_type'  => 'game.completed',
    'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
    'game'        => ['id' => 'gm_4821', 'name' => 'Winter Spin the Wheel'],
    'player'      => ['id' => 'pl_' . bin2hex(random_bytes(3)), 'opted_in' => true],
    'result'      => ['score' => random_int(0, 2000), 'won' => true, 'prize' => '10% discount code'],
];

// Encode once. These exact bytes are both signed and sent.
$body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

// 2. Sign with the current time.
$timestamp = time();
$signature = sign($config['DRIMIFY_SECRET'], $timestamp, $body);

// 3. Send over HTTPS only, certificate checked, no redirects, 5 second limit.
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
    CURLOPT_TIMEOUT        => 5,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_SSL_VERIFYHOST => 2,
    CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
]);

$started  = microtime(true);
$response = curl_exec($ch);
$seconds  = round(microtime(true) - $started, 2);
$status   = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
$error    = curl_error($ch);

echo "Event:   {$event['event_id']}\n";
echo "URL:     $url\n";
echo "Time:    {$seconds}s\n";

if ($response === false) {
    echo "Result:  no response ($error)\n";
    exit(1);
}

echo "Status:  $status\n";
// The reply is untrusted input: show only the first 500 characters.
echo "Reply:   " . substr($response, 0, 500) . "\n";
