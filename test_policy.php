<?php

// Checks the retry policy without any network call.
// Usage: php test_policy.php

require __DIR__ . '/sign.php';
require __DIR__ . '/deliver.php';

// [status, attempt number, expected action]
$cases = [
    [200,  1, 'delivered'],
    [500,  1, 'retry'],
    [503,  1, 'retry'],
    [null, 1, 'retry'],     // timeout or network error
    [429,  1, 'retry'],
    [404,  1, 'retry'],     // one retry only...
    [404,  2, 'give_up'],   // ...then give up
    [401,  1, 'give_up'],
    [400,  1, 'give_up'],
    [422,  1, 'give_up'],   // any other 4xx
];

$failures = 0;
foreach ($cases as [$status, $attempt, $expected]) {
    [$action] = decide(['status' => $status, 'error' => 'timeout', 'retry_after' => null], $attempt);
    $ok = $action === $expected;
    $failures += $ok ? 0 : 1;
    printf("%-4s %-5s attempt %d -> %-9s %s\n", $ok ? 'OK' : 'FAIL', $status ?? 'none', $attempt, $action, $ok ? '' : "(expected $expected)");
}

// 429 asking for a longer wait than we accept: give up instead of hanging.
[$action] = decide(['status' => 429, 'retry_after' => 120], 1);
$ok = $action === 'give_up';
$failures += $ok ? 0 : 1;
printf("%-4s 429 with Retry-After: 120 -> %s\n", $ok ? 'OK' : 'FAIL', $action);

echo $failures === 0 ? "All policy checks passed\n" : "$failures check(s) failed\n";
exit($failures === 0 ? 0 : 1);
