<?php
/**
 * Unit tests for the chat presence store.
 *
 * Run: php tests/chat_presence_test.php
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

$root = sys_get_temp_dir() . '/chat-presence-' . bin2hex(random_bytes(4));
register_shutdown_function(function () use ($root): void {
    remove_tree($root);
});

// CHAT_DATA_DIR redirects the store for the API integration test.
putenv('CHAT_DATA_DIR=' . $root . '/env');
assert_same('CHAT_DATA_DIR overrides the store dir', $root . '/env', chatStoreDir());
putenv('CHAT_DATA_DIR');

$dir = $root . '/main';
mkdir($dir, 0775, true);

// A missing file is an empty list.
assert_same('missing presence is empty', [], chatStorePresenceRead($dir, 1000));

// First heartbeat creates the record.
assert_same('first touch succeeds', true, chatStorePresenceTouch($dir, 7, 'Ada', 1000));
$first = chatStorePresenceRead($dir, 1000);
assert_same('first touch lists the user', ['Ada'], array_column($first, 'name'));
assert_same('since starts at the first heartbeat', 1000, $first[7]['since']);
assert_same('last_seen starts at the first heartbeat', 1000, $first[7]['last_seen']);
assert_same('last_post starts empty', null, $first[7]['last_post']);

// A duplicate heartbeat inside the coalescing window is a no-op.
assert_same('early duplicate succeeds', true, chatStorePresenceTouch($dir, 7, 'Ada', 1002));
$unchanged = chatStorePresenceRead($dir, 1002);
assert_same('early duplicate keeps last_seen', 1000, $unchanged[7]['last_seen']);

// After the interval the record moves, preserving since.
assert_same('later heartbeat succeeds', true, chatStorePresenceTouch($dir, 7, 'Ada', 1006));
$moved = chatStorePresenceRead($dir, 1006);
assert_same('later heartbeat updates last_seen', 1006, $moved[7]['last_seen']);
assert_same('later heartbeat preserves since', 1000, $moved[7]['since']);

// A post updates last_seen and last_post even inside the coalescing window.
assert_same('posting touch succeeds', true, chatStorePresenceTouch($dir, 7, 'Ada', 1010, 1010, true));
$posted = chatStorePresenceRead($dir, 1010);
assert_same('posting touch sets last_post', 1010, $posted[7]['last_post']);
assert_same('posting touch updates last_seen', 1010, $posted[7]['last_seen']);

// A second user is independent.
chatStorePresenceTouch($dir, 8, 'Bob', 1010);
$both = chatStorePresenceRead($dir, 1010);
assert_same('two users are listed', 2, count($both));
assert_same('both names are present', ['Ada', 'Bob'], array_values(array_column($both, 'name')));

// TTL: at 1052 Ada (1010) is still in, Bob is too; at 1056 both expire.
assert_same('users inside TTL are listed', 2, count(chatStorePresenceRead($dir, 1052)));
assert_same('users past TTL are dropped', [], chatStorePresenceRead($dir, 1056));

// A corrupt file is an empty list, and the next touch repairs it.
$broken = $root . '/broken';
mkdir($broken, 0775, true);
file_put_contents($broken . '/presence.json', '{"not json"');
assert_same('corrupt presence is empty', [], chatStorePresenceRead($broken, 2000));
assert_same('touch repairs a corrupt file', true, chatStorePresenceTouch($broken, 9, 'Eve', 2000));
assert_same('repaired presence lists the user', ['Eve'], array_column(chatStorePresenceRead($broken, 2000), 'name'));

// Cap: keep the 500 freshest entries.
$capped = $root . '/capped';
mkdir($capped, 0775, true);
$many = array();
for ($i = 1; $i <= 505; $i++) {
    $many[$i] = array('name' => 'U' . $i, 'since' => 2000, 'last_seen' => 2000, 'last_post' => null);
}
file_put_contents($capped . '/presence.json', json_encode($many));
assert_same('cap touch succeeds', true, chatStorePresenceTouch($capped, 999, 'New', 2001));
$cappedRows = chatStorePresenceRead($capped, 2001);
assert_same('presence is capped at 500', 500, count($cappedRows));
assert_same('the newest presence survives the cap', true, isset($cappedRows[999]));

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
