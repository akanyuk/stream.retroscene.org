<?php
/**
 * Unit tests for the chat HTTP boundary and the feed protocol helpers.
 *
 * Run: php tests/chat_http_test.php
 */

require_once dirname(__DIR__) . '/includes/chat_http.php';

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

$sameOrigin = [
    'HTTPS' => 'off',
    'HTTP_HOST' => 'stream.example',
    'HTTP_ORIGIN' => 'http://stream.example',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
];

// Same-origin gate.
assert_same('matching origin with the XHR header is accepted', true, chatIsSameOrigin($sameOrigin));
assert_same('wrong origin is rejected', false, chatIsSameOrigin(['HTTP_ORIGIN' => 'http://evil.example'] + $sameOrigin));
assert_same('missing X-Requested-With is rejected', false, chatIsSameOrigin(array_diff_key($sameOrigin, ['HTTP_X_REQUESTED_WITH' => true])));
assert_same('wrong X-Requested-With is rejected', false, chatIsSameOrigin(['HTTP_X_REQUESTED_WITH' => 'fetch'] + $sameOrigin));
assert_same('missing Origin is rejected', false, chatIsSameOrigin(array_diff_key($sameOrigin, ['HTTP_ORIGIN' => true])));

// HTTPS detection: 'off' means plain HTTP; any other non-empty value means HTTPS.
assert_same('HTTPS=on yields the https origin', 'https://stream.example', chatCurrentOrigin(['HTTPS' => 'on', 'HTTP_HOST' => 'stream.example']));
assert_same('HTTPS=1 yields the https origin', 'https://stream.example', chatCurrentOrigin(['HTTPS' => '1', 'HTTP_HOST' => 'stream.example']));
assert_same('HTTPS=off yields the http origin', 'http://stream.example', chatCurrentOrigin(['HTTPS' => 'off', 'HTTP_HOST' => 'stream.example']));
assert_same('missing HTTPS yields the http origin', 'http://stream.example', chatCurrentOrigin(['HTTP_HOST' => 'stream.example']));
assert_same('https page accepts its https origin', true, chatIsSameOrigin([
    'HTTPS' => 'on',
    'HTTP_HOST' => 'stream.example',
    'HTTP_ORIGIN' => 'https://stream.example',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
]));
assert_same('https page rejects an http origin', false, chatIsSameOrigin([
    'HTTPS' => 'on',
    'HTTP_HOST' => 'stream.example',
    'HTTP_ORIGIN' => 'http://stream.example',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
]));
assert_same('http page rejects an https origin', false, chatIsSameOrigin([
    'HTTPS' => 'off',
    'HTTP_HOST' => 'stream.example',
    'HTTP_ORIGIN' => 'https://stream.example',
    'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
]));

// History payload: after_id filters messages, tombstones always list, epoch passes.
$store = [
    'epoch' => 'abc123',
    'messages' => [
        ['id' => 4, 'uid' => 7, 'name' => 'Ada', 'text' => '', 'posted' => 1000, 'deleted' => true, 'deleted_by' => 'Mod'],
        ['id' => 5, 'uid' => 7, 'name' => 'Ada', 'text' => 'old', 'posted' => 1001, 'deleted' => false],
        ['id' => 6, 'uid' => 8, 'name' => 'Bob', 'text' => 'new', 'posted' => 1002, 'deleted' => false],
        ['id' => 7, 'uid' => 8, 'name' => 'Bob', 'text' => '', 'posted' => 1003, 'deleted' => true],
    ],
];
$payload = chatHistoryPayload($store, 5);
assert_same('history payload is enabled', true, $payload['enabled']);
assert_same('history payload passes the epoch through', 'abc123', $payload['epoch']);
assert_same('history payload only returns messages newer than after_id', [6, 7], array_column($payload['messages'], 'id'));
assert_same('a tombstone newer than after_id appears in messages', 7, $payload['messages'][1]['id']);
assert_same('deleted lists every tombstone id', [4, 7], array_column($payload['deleted'], 'id'));
assert_same('deleted carries the deleter name', ['Mod', ''], array_column($payload['deleted'], 'by'));
assert_same('deleted includes an id older than after_id', true, in_array(4, array_column($payload['deleted'], 'id'), true));
assert_same('empty after_id returns everything', [4, 5, 6, 7], array_column(chatHistoryPayload($store, 0)['messages'], 'id'));
assert_same('an empty store yields empty lists', [], chatHistoryPayload(['epoch' => 'e', 'messages' => []], 0)['deleted']);
$online = [
    ['name' => 'Ada', 'me' => true, 'since' => 900, 'last_post' => null],
    ['name' => 'Bob', 'me' => false, 'since' => 950, 'last_post' => 960],
];
$withOnline = chatHistoryPayload($store, 5, $online);
assert_same('history payload carries the online list', $online, $withOnline['online']);
assert_same('history payload defaults online to an empty list', [], chatHistoryPayload($store, 5)['online']);
assert_same('history payload is not operator by default', false, $withOnline['operator']);
assert_same('history payload carries the operator flag', true, chatHistoryPayload($store, 5, [], true)['operator']);

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
