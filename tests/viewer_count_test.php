<?php
/**
 * Unit tests for the HLS viewer count helpers.
 *
 * Run: php tests/viewer_count_test.php
 */

require_once dirname(__DIR__) . '/includes/viewer_count.php';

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

$root = sys_get_temp_dir() . '/viewer-count-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
register_shutdown_function(function () use ($root): void {
    foreach (glob($root . '/*') as $file) {
        @unlink($file);
    }
    @rmdir($root);
});

$state = $root . '/viewers.json';
$backend = $root . '/backend.json';
putenv('VIEWERS_FILE=' . $state);
putenv('VIEWERS_URL=file://' . $backend);

$now = time();

file_put_contents($state, json_encode(array(
    'fresh' => $now,
    'edge' => $now - VIEWER_WINDOW,
    'stale' => $now - VIEWER_WINDOW - 1,
    'future' => $now + 300,
    'broken' => 'not-a-timestamp',
)));
assert_same('ping counts fresh entries inside the window', 3, viewerPingCount($now));
assert_same('an earlier reference time also counts the stale entry', 4, viewerPingCount($now - 30));

@unlink($state);
assert_same('a missing state file is empty', 0, viewerPingCount($now));

file_put_contents($state, '{broken');
assert_same('a broken state file is empty', 0, viewerPingCount($now));

file_put_contents($backend, json_encode(array(
    'streams' => array('main' => 7),
    'updatedAt' => 123,
)));
$parsed = viewerBackendCount();
assert_same('backend count is read', 7, $parsed['count']);
assert_same('backend timestamp is read', 123, $parsed['updated_at']);

file_put_contents($backend, json_encode(array('streams' => array())));
$parsed = viewerBackendCount();
assert_same('a missing main stream counts zero', 0, $parsed['count']);
assert_same('a missing updatedAt is zero', 0, $parsed['updated_at']);

file_put_contents($backend, '<html>oops</html>');
assert_same('a non-JSON backend response is unavailable', null, viewerBackendCount());

@unlink($backend);
assert_same('a missing backend is unavailable', null, viewerBackendCount());

file_put_contents($state, json_encode(array('fresh' => $now, 'stale' => $now - 120)));
$summary = viewerCount();
assert_same('the summary falls back to page-ping', 'ping', $summary['source']);
assert_same('the ping summary counts fresh entries', 1, $summary['count']);

file_put_contents($backend, json_encode(array('streams' => array('main' => 4), 'updatedAt' => 99)));
$summary = viewerCount();
assert_same('the summary prefers the backend', 'backend', $summary['source']);
assert_same('the backend summary carries its count', 4, $summary['count']);
assert_same('the backend summary carries its timestamp', 99, $summary['updated_at']);

putenv('VIEWERS_FILE');
putenv('VIEWERS_URL');
assert_same('the default state file is var/viewers.json', dirname(__DIR__) . '/var/viewers.json', viewerStateFile());
assert_same('the default backend URL is the local counter', 'http://127.0.0.1:9966/views', viewerBackendUrl());

if ($failures > 0) {
    echo "not ok - $failures of $assertions assertions failed\n";
    exit(1);
}
echo "ok - all $assertions assertions passed\n";
