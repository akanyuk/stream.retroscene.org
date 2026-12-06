<?php
/**
 * Unit tests for the stream operator-access client.
 *
 * Run: php tests/operator_http_test.php
 */

require_once dirname(__DIR__) . '/includes/operator_http.php';

$failures = 0;
$assertions = 0;

function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) {
        echo "ok - $name\n";
    } else {
        $failures++;
        echo "not ok - $name\n";
        echo "    expected: " . var_export($expected, true) . "\n";
        echo "    actual:   " . var_export($actual, true) . "\n";
    }
}

$body = '{"action":"access","alias":"dh2027winter","uid":42,"ts":1760000000}';
assert_same('canonical', "stream-admin-access\n".$body, operatorCanonical($body));
assert_same('signature', 'd23070bec4ae712065709c842c9aa917b708aae3e57ab5e411d67838b28495d7',
    operatorSign($body, 'test-secret'));
assert_same('events url', 'https://e.example/api/stream/admin-access',
    operatorAccessUrl('https://e.example/'));
assert_same('request body', $body, operatorAccessBody('dh2027winter', 42, 1760000000));
assert_same('request body rejects a zero uid', null, operatorAccessBody('dh2027winter', 0, 1760000000));

assert_same('payload true', true, operatorAccessPayload(['ok' => true, 'operator' => true]));
assert_same('payload false', false, operatorAccessPayload(['ok' => true, 'operator' => false]));
assert_same('payload missing operator', null, operatorAccessPayload(['ok' => true]));
assert_same('payload non-bool', null, operatorAccessPayload(['ok' => true, 'operator' => 1]));
assert_same('payload not ok', null, operatorAccessPayload(['ok' => false, 'operator' => true]));
assert_same('payload not an array', null, operatorAccessPayload('true'));

echo "\n" . ($failures === 0 ? "all $assertions assertions passed\n" : "$failures of $assertions assertions failed\n");
exit($failures === 0 ? 0 : 1);
