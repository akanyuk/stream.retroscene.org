<?php
/**
 * Unit tests for the public live-voting state cache.
 *
 * Run: php tests/voting_store_test.php
 */

require_once dirname(__DIR__) . '/includes/voting_store.php';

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

$dir = sys_get_temp_dir() . '/voting-store-' . getmypid();
remove_tree($dir);
@mkdir($dir, 0775, true);
register_shutdown_function(static function () use ($dir): void {
    remove_tree($dir);
});

// VOTING_DATA_DIR redirects the cache for tests and deployments.
$previousEnv = getenv('VOTING_DATA_DIR');
putenv('VOTING_DATA_DIR=' . sys_get_temp_dir() . '/voting-store-env-' . getmypid());
assert_same('VOTING_DATA_DIR overrides the cache dir', sys_get_temp_dir() . '/voting-store-env-' . getmypid(), votingStateDir());
putenv('VOTING_DATA_DIR');
assert_same('default cache dir sits above the document root', dirname(__DIR__) . '/var/voting', votingStateDir());
if ($previousEnv !== false) {
    putenv('VOTING_DATA_DIR=' . $previousEnv);
}

// A missing state file reads as an empty cache.
assert_same('missing cache reads null', null, votingStateRead($dir));

$calls = 0;
$fetch = function () use (&$calls) { $calls++; return ['open'=>true,'works'=>[]]; };

$first = votingStateCached($dir, 'demo', 2, 30, 1000, $fetch);
assert_same('fresh fetch calls', 1, $calls);
assert_same('fresh state', true, $first['state']['open']);
assert_same('fresh result is not stale', false, $first['stale']);
assert_same('fresh fetch writes the entry', [
    'alias' => 'demo',
    'fetched_at' => 1000,
    'state' => ['open' => true, 'works' => []],
], votingStateRead($dir));

$second = votingStateCached($dir, 'demo', 2, 30, 1001, $fetch);
assert_same('cache hit calls', 1, $calls);
assert_same('cache hit stale', false, $second['stale']);
assert_same('cache hit state', true, $second['state']['open']);
assert_same('cache hit keeps the stored timestamp', 1000, votingStateRead($dir)['fetched_at']);

// The TTL boundary is inclusive: age 2 is still fresh with a 2 s TTL.
votingStateCached($dir, 'demo', 2, 30, 1002, $fetch);
assert_same('ttl boundary is fresh', 1, $calls);

// Upstream failure inside the grace window serves the last good state as stale.
$failedCalls = 0;
$failed = votingStateCached($dir, 'demo', 2, 30, 1005, function () use (&$failedCalls) {
    $failedCalls++;
    return null;
});
assert_same('stale state kept', true, $failed['stale']);
assert_same('stale state open', true, $failed['state']['open']);
assert_same('stale attempt still fetches', 1, $failedCalls);
assert_same('failed fetch leaves the entry untouched', [
    'alias' => 'demo',
    'fetched_at' => 1000,
    'state' => ['open' => true, 'works' => []],
], votingStateRead($dir));

// A second failure inside the 2-second throttle window must not hit events.
$throttled = votingStateCached($dir, 'demo', 2, 30, 1006, function () use (&$failedCalls) {
    $failedCalls++;
    return null;
});
assert_same('failure throttle skips a second fetch', 1, $failedCalls);
assert_same('failure throttle serves stale', true, $throttled['stale']);
assert_same('failure throttle state', true, $throttled['state']['open']);
assert_same('failure throttle records the attempt', [
    'alias' => 'demo',
    'attempted_at' => 1005,
], votingStateAttemptRead($dir));

$gone = votingStateCached($dir, 'demo', 2, 30, 1031, function () { return null; });
assert_same('grace expired', null, $gone);
assert_same('grace expiry leaves the entry untouched', 1000, votingStateRead($dir)['fetched_at']);

// Grace boundary is inclusive too: age 30 is still servable.
assert_same('grace boundary is stale', true, votingStateCached($dir, 'demo', 2, 30, 1030, function () {
    return null;
})['stale']);

// A different alias must never see demo's cached state, not even as stale.
$otherCalls = 0;
$other = votingStateCached($dir, 'other', 2, 30, 1005, function () use (&$otherCalls) {
    $otherCalls++;
    return ['open'=>false];
});
assert_same('alias mismatch refetches', 1, $otherCalls);
assert_same('alias mismatch state', false, $other['state']['open']);
assert_same('alias mismatch is not stale', false, $other['stale']);
assert_same('alias mismatch replaces the entry', [
    'alias' => 'other',
    'fetched_at' => 1005,
    'state' => ['open' => false],
], votingStateRead($dir));

// Alias mismatch plus a failing fetch cannot fall back to another event state.
assert_same('other alias has no stale fallback', null, votingStateCached($dir, 'demo', 2, 30, 1006, function () {
    return null;
}));

// A hand-written entry is readable and a fetched_at is always required.
assert_same('write returns true', true, votingStateWrite($dir, 'demo', ['open' => true, 'works' => []], 2000));
assert_same('written timestamp is kept', 2000, votingStateRead($dir)['fetched_at']);
assert_same('written alias is kept', 'demo', votingStateRead($dir)['alias']);
assert_same('same alias can serve stale after the ttl', true, votingStateCached($dir, 'demo', 2, 30, 2003, function () {
    return null;
})['stale']);

// Non-array fetch results are failures, not cacheable states.
assert_same('non-array fetch falls back to stale', true, votingStateCached($dir, 'demo', 2, 30, 2006, function () {
    return false;
})['stale']);
assert_same('non-array fetch is not cached', 2000, votingStateRead($dir)['fetched_at']);

// Broken JSON is ignored, so a corrupt cache cannot serve a state.
file_put_contents($dir . '/state.json', '{"alias":');
assert_same('broken json reads null', null, votingStateRead($dir));
assert_same('broken json has no stale fallback', null, votingStateCached($dir, 'demo', 2, 30, 2009, function () {
    return null;
}));
assert_same('broken json is replaced by a fresh fetch', true, votingStateCached($dir, 'demo', 2, 30, 2011, function () {
    return ['open' => true, 'works' => []];
})['state']['open']);
assert_same('fresh fetch repairs the timestamp', 2011, votingStateRead($dir)['fetched_at']);

// A structurally wrong entry is rejected instead of trusted.
file_put_contents($dir . '/state.json', json_encode(['alias' => 7, 'fetched_at' => 2004, 'state' => []]));
assert_same('non-string alias reads null', null, votingStateRead($dir));
file_put_contents($dir . '/state.json', json_encode(['alias' => 'demo', 'fetched_at' => '2004', 'state' => []]));
assert_same('non-int fetched_at reads null', null, votingStateRead($dir));
file_put_contents($dir . '/state.json', json_encode(['alias' => 'demo', 'fetched_at' => 2004, 'state' => 'no']));
assert_same('non-array state reads null', null, votingStateRead($dir));

// Atomic writes leave no temporary files behind.
votingStateWrite($dir, 'demo', ['open' => true, 'works' => []], 3000);
assert_same('a throwing fetch falls back to stale', true, votingStateCached($dir, 'demo', 2, 30, 3003, function () {
    throw new RuntimeException('upstream down');
})['stale']);
assert_same('a throwing fetch keeps the last good timestamp', 3000, votingStateRead($dir)['fetched_at']);
$entries = array_values(array_diff(scandir($dir), ['.', '..']));
sort($entries);
assert_same('store holds only state, attempt and lock files', ['attempt.json', 'state.json', 'voting.lock'], $entries);

remove_tree($dir);
assert_same('temp dir removed', false, is_dir($dir));

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
