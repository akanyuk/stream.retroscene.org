<?php
/**
 * Unit tests for the restream settings and state helpers.
 *
 * Run: php tests/restream_config_test.php
 */

require_once dirname(__DIR__) . '/includes/restream.php';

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

function assert_contains(string $name, string $needle, array $haystack): void {
    global $failures, $assertions;
    $assertions++;
    if (in_array($needle, $haystack, true)) {
        echo "ok - $name\n";
    } else {
        $failures++;
        echo "not ok - $name\n";
        echo "    expected to contain: " . var_export($needle, true) . "\n";
        echo "    actual: " . var_export($haystack, true) . "\n";
    }
}

$root = sys_get_temp_dir() . '/restream-config-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
putenv('RESTREAM_DIR=' . $root . '/restream');
register_shutdown_function(function () use ($root): void {
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $file) {
        @chmod($file->getPathname(), 0600);
        $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($root);
});

$dir = restreamDir();
assert_same('dir honours RESTREAM_DIR', $root . '/restream', $dir);

$defaults = restreamLoad();
assert_same('default url is Twitch', 'rtmp://live.twitch.tv/app', $defaults['url']);
assert_same('default is disabled', false, $defaults['enabled']);
assert_same('default key is empty', '', $defaults['key']);

assert_same('mask hides an empty key', 'Not set', restreamMask(''));
assert_same('mask hides a two-character key', '••••', restreamMask('ab'));
assert_same('mask keeps the last two of a three-character key', '…bc', restreamMask('abc'));
assert_same('mask keeps the last two of an eight-character key', '…gh', restreamMask('abcdefgh'));
assert_same('mask keeps the last four of a nine-character key', '…fghi', restreamMask('abcdefghi'));
assert_same('mask keeps the last four of a twelve-character key', '…ijkl', restreamMask('abcdefghijkl'));
assert_same('mask keeps the first five and last four of a long key', 'abcde…jklm', restreamMask('abcdefghijklm'));
assert_same('mask never equals the full key', true, restreamMask('abcdefghijklm') !== 'abcdefghijklm');

assert_same('valid default config has no errors', array(), restreamValidate($defaults));
assert_contains('http scheme is rejected', 'RTMP URL must start with rtmp:// or rtmps:// and include a host.',
    restreamValidate(array('enabled' => false, 'url' => 'http://example.org/app', 'key' => '')));
assert_contains('missing host is rejected', 'RTMP URL must start with rtmp:// or rtmps:// and include a host.',
    restreamValidate(array('enabled' => false, 'url' => 'rtmp:///app', 'key' => '')));
assert_contains('space in url is rejected', 'RTMP URL must be 1–255 characters with no spaces or control characters.',
    restreamValidate(array('enabled' => false, 'url' => 'rtmp://example.org/a b', 'key' => '')));
assert_contains('enabling without a key is refused', 'Set a stream key first.',
    restreamValidate(array('enabled' => true, 'url' => 'rtmp://live.twitch.tv/app', 'key' => '')));
assert_contains('space in key is refused', 'The stream key may be at most 255 characters with no spaces or control characters.',
    restreamValidate(array('enabled' => true, 'url' => 'rtmp://live.twitch.tv/app', 'key' => 'live bad')));
assert_contains('masked key is refused', 'Enter the full stream key, not the masked value.',
    restreamValidate(array('enabled' => false, 'url' => 'rtmp://live.twitch.tv/app', 'key' => 'live_…abcd')));
assert_contains('non-ASCII key is refused', 'The stream key may contain only printable ASCII characters.',
    restreamValidate(array('enabled' => false, 'url' => 'rtmp://live.twitch.tv/app', 'key' => "live_\xC3\xA9")));
assert_same('rtmps url is accepted', array(),
    restreamValidate(array('enabled' => true, 'url' => 'rtmps://live-api-s.twitch.tv:443/rtmp', 'key' => 'live_ok')));

$saved = restreamSave(array('enabled' => true, 'url' => 'rtmp://127.0.0.1/live', 'key' => 'live_secret'));
assert_same('save succeeds', true, $saved);
$configPath = $dir . '/config';
assert_same('config file exists', true, is_file($configPath));
assert_same('config file is 0600', 0600, fileperms($configPath) & 0777);
$lines = file($configPath, FILE_IGNORE_NEW_LINES);
assert_same('config has three lines', 3, count($lines));
assert_same('config keeps the key', 'live_secret', $lines[2]);

$loaded = restreamLoad();
assert_same('reload keeps enabled', true, $loaded['enabled']);
assert_same('reload keeps url', 'rtmp://127.0.0.1/live', $loaded['url']);
assert_same('reload keeps key', 'live_secret', $loaded['key']);

@unlink($configPath);
assert_same('missing config falls back to defaults', 'rtmp://live.twitch.tv/app', restreamLoad()['url']);
file_put_contents($configPath, "1\n");
assert_same('truncated config enables with default url', true, restreamLoad()['enabled']);
assert_same('truncated config keeps the default url', 'rtmp://live.twitch.tv/app', restreamLoad()['url']);
assert_same('truncated config has an empty key', '', restreamLoad()['key']);
@chmod($configPath, 0000);
assert_same('unreadable config falls back to defaults', 'rtmp://live.twitch.tv/app', restreamLoad()['url']);
@chmod($configPath, 0600);
@unlink($configPath);

$status = restreamStatus();
assert_same('missing state is unknown', 'unknown', $status['state']);
assert_same('missing state has no pid', 0, $status['pid']);

$statePath = $dir . '/state';
file_put_contents($statePath, "running\n4242\n1700000000\n1700000005\nffmpeg: connection lost\n");
$status = restreamStatus();
assert_same('state is parsed', 'running', $status['state']);
assert_same('pid is parsed', 4242, $status['pid']);
assert_same('since is parsed', 1700000000, $status['since']);
assert_same('last error time is parsed', 1700000005, $status['last_error_at']);
assert_same('last error is parsed', 'ffmpeg: connection lost', $status['last_error']);

touch($statePath, time() - 60);
assert_same('old state is stale', 'stale', restreamStatus()['state']);
@unlink($statePath);

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
