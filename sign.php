<?php

// Подпись Drimify: HMAC-SHA256 над строкой "<timestamp>.<body>"
function sign(string $secret, int $timestamp, string $body): string
{
    $message = $timestamp . '.' . $body;
    return 'sha256=' . hash_hmac('sha256', $message, $secret);
}