<?php
/**
 * Unit tests for the JSONL chat store.
 *
 * Run: php tests/chat_store_test.php
 */

require_once dirname(__DIR__) . '/includes/chat_store.php';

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

function skip(string $name): void {
    global $assertions;
    $assertions++;
    echo "ok - $name # SKIP\n";
}

function remove_tree(string $path): void {
    if (!is_dir($path)) {
        if (is_file($path)) {
            @unlink($path);
        }
        return;
    }
    foreach (scandir($path) as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        remove_tree($path . '/' . $entry);
    }
    @rmdir($path);
}

$root = sys_get_temp_dir() . '/chat-store-' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($root): void {
    remove_tree($root);
});

$dir = $root . '/main';
mkdir($dir, 0775, true);

// The helper resolves to <repo>/var/chat, which is where production state lives.
assert_same(
    'store dir resolves to the repository var/chat',
    dirname(__DIR__) . '/var/chat',
    chatStoreDir()
);

// A missing store is an empty store with the constant epoch 'empty'.
$emptyDir = $root . '/empty';
mkdir($emptyDir, 0775, true);
$empty = chatStoreRead($emptyDir, 1000);
assert_same('missing store is empty', [], $empty['messages']);
assert_same('missing store returns the empty epoch', 'empty', $empty['epoch']);
assert_same('missing store epoch is stable across reads', 'empty', chatStoreRead($emptyDir, 1001)['epoch']);
$emptyAppend = chatStoreAppend($emptyDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'first', 'posted' => 1000], 1000);
assert_same('append into a fresh store assigns id 1', 1, $emptyAppend['id']);
$emptyAfterAppend = chatStoreRead($emptyDir, 1000);
assert_same('store epoch changes from empty after append', true, $emptyAfterAppend['epoch'] !== 'empty');
assert_same('store epoch is 32 hex after append', 1, preg_match('/^[0-9a-f]{32}$/', $emptyAfterAppend['epoch']));
assert_same('store epoch is stable after append', $emptyAfterAppend['epoch'], chatStoreRead($emptyDir, 1001)['epoch']);

// Unreadable log: fail closed and never overwrite the path.
$brokenDir = $root . '/broken';
mkdir($brokenDir, 0775, true);
file_put_contents($brokenDir . '/state.json', json_encode(['next_id' => 1, 'epoch' => str_repeat('b', 32)]));
mkdir($brokenDir . '/messages.jsonl', 0775, true);
assert_same('read returns false when the log cannot be read', false, chatStoreRead($brokenDir, 1000));
assert_same('append returns false when the log cannot be read', false, chatStoreAppend($brokenDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'x', 'posted' => 1000], 1000));
assert_same('delete returns false when the log cannot be read', false, chatStoreDelete($brokenDir, 1));
assert_same('clear returns false when the log cannot be read', false, chatStoreClear($brokenDir));
assert_same('failed append does not overwrite the log', true, is_dir($brokenDir . '/messages.jsonl'));
rmdir($brokenDir . '/messages.jsonl');
$recovered = chatStoreAppend($brokenDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'recovered', 'posted' => 1000], 1000);
assert_same('append works after the unreadable log is cleaned up', 1, $recovered['id']);
assert_same('read works after the unreadable log is cleaned up', ['recovered'], array_column(chatStoreRead($brokenDir, 1000)['messages'], 'text'));

// Unparsable state: fail closed on both read and mutation.
$badStateDir = $root . '/badstate';
mkdir($badStateDir, 0775, true);
chatStoreAppend($badStateDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'seed', 'posted' => 1000], 1000);
file_put_contents($badStateDir . '/state.json', '{broken');
assert_same('read returns false for unparsable state', false, chatStoreRead($badStateDir, 1000));
assert_same('append returns false for unparsable state', false, chatStoreAppend($badStateDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'x', 'posted' => 1001], 1001));

// Unreadable rate state: fail closed so the caller rejects the post.
$rateFailDir = $root . '/ratefail';
mkdir($rateFailDir, 0775, true);
mkdir($rateFailDir . '/rate.json', 0775, true);
assert_same('rate returns false when rate state cannot be read', false, chatStoreRateAllowed($rateFailDir, 42, 1000));

// Atomic write failure: the mutation reports false and leaves the log intact.
$writeFailDir = $root . '/writefail';
mkdir($writeFailDir, 0775, true);
chatStoreAppend($writeFailDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'seed', 'posted' => 1000], 1000);
chmod($writeFailDir, 0555);
// Root ignores directory permissions, so the chmod-based case only works for
// an unprivileged user; verify the permission actually took effect instead of
// trusting chmod().
$writeProtected = !(function_exists('posix_geteuid') && posix_geteuid() === 0) && !is_writable($writeFailDir);
try {
    if ($writeProtected) {
        $failedAppend = chatStoreAppend($writeFailDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'blocked', 'posted' => 1001], 1001);
        assert_same('append returns false when the atomic write fails', false, $failedAppend);
        assert_same('failed write leaves the log unchanged', ['seed'], array_column(chatStoreRead($writeFailDir, 1001)['messages'], 'text'));
    } else {
        skip('append returns false when the atomic write fails');
        skip('failed write leaves the log unchanged');
    }
} finally {
    chmod($writeFailDir, 0775);
}

$first = chatStoreAppend($dir, ['uid' => 7, 'name' => 'Ada', 'text' => 'hello', 'posted' => 1000], 1000);
$second = chatStoreAppend($dir, ['uid' => 8, 'name' => 'Bob', 'text' => 'hi', 'posted' => 1001], 1001);
assert_same('append assigns id 1', 1, $first['id']);
assert_same('append assigns id 2', 2, $second['id']);
assert_same('append defaults deleted to false', false, $first['deleted']);

$read = chatStoreRead($dir, 1100);
assert_same('read returns both messages in id order', [1, 2], array_column($read['messages'], 'id'));
assert_same('read keeps message text', ['hello', 'hi'], array_column($read['messages'], 'text'));
assert_same('read keeps message owner', [7, 8], array_column($read['messages'], 'uid'));
assert_same('read returns a 32 hex epoch', 32, strlen($read['epoch']));
assert_same('read epoch is hex', 1, preg_match('/^[0-9a-f]{32}$/', $read['epoch']));

$system = chatStoreAppend($dir, [
    'uid' => 0,
    'name' => 'ZEPPELIN RUN',
    'text' => '🏆 Ada entered the TOP 10! TODAY #1 — 20',
    'posted' => 1002,
    'system' => true,
    'accent' => 'gold',
], 1002);
assert_same('system flag is stored', true, $system['system']);
assert_same('system accent is stored', 'gold', $system['accent']);
$user = chatStoreAppend($dir, ['uid' => 9, 'name' => 'Cyd', 'text' => 'hi', 'posted' => 1003], 1003);
assert_same('user messages default to non-system', false, $user['system']);
$messages = chatStoreRead($dir, 1003)['messages'];
assert_same('history exposes the system flag', true, $messages[2]['system']);

// The retention window is 72 hours.
assert_same('retention is 72 hours', 259200, CHAT_RETENTION_SECONDS);

// Retention: a record older than the 72-hour window is dropped on append and never read.
$retentionDir = $root . '/retention';
mkdir($retentionDir, 0775, true);
chatStoreAppend($retentionDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'stale', 'posted' => 1000 - CHAT_RETENTION_SECONDS - 1], 1000);
$kept = chatStoreAppend($retentionDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'fresh', 'posted' => 1000], 1000);
assert_same('expired append is not read', ['fresh'], array_column(chatStoreRead($retentionDir, 1000)['messages'], 'text'));
$rawMessages = (string)file_get_contents($retentionDir . '/messages.jsonl');
assert_same('expired append is absent from the file', false, str_contains($rawMessages, 'stale'));

// Read-side retention: an on-disk record past the window is ignored.
file_put_contents(
    $retentionDir . '/messages.jsonl',
    json_encode(['id' => $kept['id'], 'uid' => 7, 'name' => 'Ada', 'text' => 'fresh', 'posted' => 1000, 'deleted' => false]) . "\n"
);
assert_same('read drops records older than the retention window', [], chatStoreRead($retentionDir, 1000 + CHAT_RETENTION_SECONDS + 1)['messages']);
assert_same('read keeps records exactly at the retention boundary', 1, count(chatStoreRead($retentionDir, 1000 + CHAT_RETENTION_SECONDS)['messages']));

// Cap: only the newest 5000 messages remain. Seeding the bulk of the log in
// one write keeps the suite fast; the appends below still exercise the
// over-cap append path (each one reads, compacts and rewrites the log).
$capDir = $root . '/cap';
mkdir($capDir, 0775, true);
$seed = '';
for ($i = 1; $i <= 4999; $i++) {
    $seed .= json_encode(['id' => $i, 'uid' => 7, 'name' => 'Ada', 'text' => 'm' . $i, 'posted' => 1000, 'deleted' => false]) . "\n";
}
file_put_contents($capDir . '/messages.jsonl', $seed);
file_put_contents($capDir . '/state.json', json_encode(['next_id' => 5000, 'epoch' => str_repeat('a', 32)]));
for ($i = 5000; $i <= 5002; $i++) {
    chatStoreAppend($capDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'm' . $i, 'posted' => 1000], 1000);
}
$cap = chatStoreRead($capDir, 1000)['messages'];
assert_same('cap keeps exactly 5000 messages', 5000, count($cap));
assert_same('cap keeps the newest messages (first id)', 3, $cap[0]['id']);
assert_same('cap keeps the newest messages (last id)', 5002, $cap[4999]['id']);

// Tombstones: delete blanks the text but keeps the record.
$deleteDir = $root . '/delete';
mkdir($deleteDir, 0775, true);
chatStoreAppend($deleteDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'alpha', 'posted' => 1000], 1000);
chatStoreAppend($deleteDir, ['uid' => 8, 'name' => 'Bob', 'text' => 'beta', 'posted' => 1001], 1001);
assert_same('delete reports success for an existing id', true, chatStoreDelete($deleteDir, 1, 'Ada'));
assert_same('delete reports failure for a missing id', false, chatStoreDelete($deleteDir, 99));
$deleted = chatStoreRead($deleteDir, 1100)['messages'];
assert_same('tombstone record is still returned', [1, 2], array_column($deleted, 'id'));
assert_same('tombstone has deleted true', true, $deleted[0]['deleted']);
assert_same('tombstone text is empty', '', $deleted[0]['text']);
assert_same('tombstone records the deleter name', 'Ada', $deleted[0]['deleted_by']);
assert_same('other records are untouched', 'beta', $deleted[1]['text']);

// Purge: a tombstone can be removed from the log entirely, clients refetch.
$purgeEpoch = chatStoreRead($deleteDir, 1100)['epoch'];
assert_same('purge reports success for an existing id', true, chatStorePurge($deleteDir, 1));
assert_same('purge reports failure for a missing id', false, chatStorePurge($deleteDir, 99));
$purged = chatStoreRead($deleteDir, 1100);
assert_same('purge removes the record', [2], array_column($purged['messages'], 'id'));
assert_same('purge generates a new epoch', true, $purged['epoch'] !== $purgeEpoch);
$stateAfterPurge = json_decode((string)file_get_contents($deleteDir . '/state.json'), true);
assert_same('purge keeps next_id', 3, (int)$stateAfterPurge['next_id']);

// Clear: empty log, fresh epoch, next append continues the id sequence.
$clearDir = $root . '/clear';
mkdir($clearDir, 0775, true);
chatStoreAppend($clearDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'one', 'posted' => 1000], 1000);
$epochBefore = chatStoreRead($clearDir, 1000)['epoch'];
assert_same('clear succeeds', true, chatStoreClear($clearDir));
$cleared = chatStoreRead($clearDir, 1000);
assert_same('clear empties the message list', [], $cleared['messages']);
assert_same('clear keeps the epoch format', 1, preg_match('/^[0-9a-f]{32}$/', $cleared['epoch']));
assert_same('clear generates a new epoch', true, $cleared['epoch'] !== $epochBefore);
$stateAfterClear = json_decode((string)file_get_contents($clearDir . '/state.json'), true);
assert_same('clear keeps next_id', 2, (int)$stateAfterClear['next_id']);
$afterClear = chatStoreAppend($clearDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'two', 'posted' => 1002], 1002);
assert_same('append after clear keeps the id sequence', 2, $afterClear['id']);

// Clear ordering: the log is emptied before the epoch changes, so a lock-free
// reader in the window between the two renames sees the old epoch and an empty
// feed, never the new epoch together with the old messages.
$orderDir = $root . '/order';
mkdir($orderDir, 0775, true);
chatStoreAppend($orderDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'stale', 'posted' => 1000], 1000);
$orderEpoch = chatStoreRead($orderDir, 1000)['epoch'];
file_put_contents($orderDir . '/messages.jsonl', '');
$midClear = chatStoreRead($orderDir, 1000);
assert_same('reader between clear writes sees an empty feed', [], $midClear['messages']);
assert_same('reader between clear writes sees the old epoch', $orderEpoch, $midClear['epoch']);

// Rate limit: 2 s interval and at most 10 accepted posts in a 30 s window.
$rateDir = $root . '/rate';
mkdir($rateDir, 0775, true);
assert_same('rate allows the first post', true, chatStoreRateAllowed($rateDir, 42, 1000));
assert_same('rate blocks a post 1 s later', false, chatStoreRateAllowed($rateDir, 42, 1001));
assert_same('rate allows a post 2 s later', true, chatStoreRateAllowed($rateDir, 42, 1002));
assert_same('rate blocks another post in the same second', false, chatStoreRateAllowed($rateDir, 42, 1003));
$rateAllowed = [];
foreach ([1004, 1006, 1008, 1010, 1012, 1014, 1016, 1018] as $at) {
    $rateAllowed[$at] = chatStoreRateAllowed($rateDir, 42, $at);
}
assert_same('rate allows eight further posts spaced 2 s apart', array_fill_keys([1004, 1006, 1008, 1010, 1012, 1014, 1016, 1018], true), $rateAllowed);
assert_same('rate blocks the 11th post in the window', false, chatStoreRateAllowed($rateDir, 42, 1020));
assert_same('rate is per user id', true, chatStoreRateAllowed($rateDir, 43, 1020));
assert_same('rate allows again once the window has passed', true, chatStoreRateAllowed($rateDir, 42, 1100));

// Two sequential writers never lose a record.
$writersDir = $root . '/writers';
mkdir($writersDir, 0775, true);
chatStoreAppend($writersDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'w1', 'posted' => 1000], 1000);
chatStoreAppend($writersDir, ['uid' => 8, 'name' => 'Bob', 'text' => 'w2', 'posted' => 1001], 1001);
assert_same('two sequential writers keep both records', ['w1', 'w2'], array_column(chatStoreRead($writersDir, 1100)['messages'], 'text'));

// Malformed trailing lines are skipped rather than fatal.
$malformedDir = $root . '/malformed';
mkdir($malformedDir, 0775, true);
chatStoreAppend($malformedDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'good', 'posted' => 1000], 1000);
file_put_contents($malformedDir . '/messages.jsonl', "{not json\n" . '{"id":"x"}' . "\n", FILE_APPEND);
$malformed = chatStoreRead($malformedDir, 1000)['messages'];
assert_same('malformed trailing line is ignored', 1, count($malformed));
assert_same('valid record before the malformed line survives', 'good', $malformed[0]['text']);
$afterMalformed = chatStoreAppend($malformedDir, ['uid' => 7, 'name' => 'Ada', 'text' => 'later', 'posted' => 1001], 1001);
assert_same('append works after a malformed line', 2, $afterMalformed['id']);
assert_same('append after a malformed line does not reuse ids', ['good', 'later'], array_column(chatStoreRead($malformedDir, 1100)['messages'], 'text'));

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
