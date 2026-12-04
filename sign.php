<?php

// Drimify signature: HMAC-SHA256 over the string "<timestamp>.<body>"
function sign(string $secret, int $timestamp, string $body): string
{
    $message = $timestamp . '.' . $body;
    return 'sha256=' . hash_hmac('sha256', $message, $secret);
}