<?php

require __DIR__ . '/sign.php';

$secret    = 'test_secret_example';
$timestamp = 1793614542;
$body      = '{"event_id":"evt_7f3c2a91","event_type":"game.completed","occurred_at":"2026-11-02T10:15:42Z","game":{"id":"gm_4821","name":"Winter Spin the Wheel"},"player":{"id":"pl_93b1e0","opted_in":true},"result":{"score":1250,"won":true,"prize":"10% discount code"}}';
$expected  = 'sha256=1a5c441f848fd37ef3032d3bfc66b2e5e5caff9820cbfb19b41ee3ad46acd390';

$actual = sign($secret, $timestamp, $body);

echo "Body length: " . strlen($body) . " bytes\n";
echo "Expected:    $expected\n";
echo "Got:         $actual\n";
echo hash_equals($expected, $actual) ? "OK: signature matches\n" : "FAIL: signature differs\n";