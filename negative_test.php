<?php

// Negative tests: the endpoint must refuse forged, tampered and replayed requests.
// Usage: php negative_test.php   (sends 3 requests)

require __DIR__ . '/config.php';
require __DIR__ . '/sign.php';

$config = load_config(__DIR__ . '/.env');
$url = $config['DRIMIFY_BASE_URL'] . '/hooks/' . $config['DRIMIFY_ID'];

function new_body(): string
{
    $event = [
        'event_id'    => 'evt_' . bin2hex(random_bytes(8)),
        'event_type'  => 'game.completed',
        'occurred_at' => gmdate('Y-m-d\TH:i:s\Z'),
        'game'        => ['id' => 'gm_4821', 'name' => 'Winter Spin the Wheel'],
        'player'      => ['id' => 'pl_' . bin2hex(random_bytes(3)), 'opted_in' => true],
        'result'      => ['score' => 100, 'won' => true, 'prize' => '10% discount code'],
    ];
    return json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

function post(string $url, string $body, int $timestamp, string $signature): string
{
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
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS      => CURLPROTO_HTTPS,
    ]);
    $response = curl_exec($ch);
    if ($response === false) {
        return 'no response (' . curl_error($ch) . ')';
    }
    return curl_getinfo($ch, CURLINFO_RESPONSE_CODE) . '  ' . substr($response, 0, 300);
}

$secret = $config['DRIMIFY_SECRET'];

// 1. Forged: signed with a wrong secret.
$body = new_body();
$ts = time();
echo "1. Wrong secret:     " . post($url, $body, $ts, sign('not-the-real-secret', $ts, $body)) . "\n";

// 2. Tampered: signed correctly, then the prize was changed.
$body = new_body();
$ts = time();
$signature = sign($secret, $ts, $body);
$tampered = str_replace('10% discount code', '100% discount code', $body);
echo "2. Tampered body:    " . post($url, $tampered, $ts, $signature) . "\n";

// 3. Replay: correct signature, but the timestamp is 10 minutes old.
$body = new_body();
$ts = time() - 600;
echo "3. Old timestamp:    " . post($url, $body, $ts, sign($secret, $ts, $body)) . "\n";
