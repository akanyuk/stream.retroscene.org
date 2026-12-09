<?php
/**
 * Unit tests for the nginx-rtmp stat helpers.
 *
 * Run: php tests/rtmp_stats_test.php
 */

// The module must not touch the deprecated $http_response_header variable;
// the deprecation can be raised while the file is compiled.
$deprecations = array();
set_error_handler(function (int $errno, string $errstr) use (&$deprecations): bool {
    if ($errno === E_DEPRECATED) {
        $deprecations[] = $errstr;
    }
    return true;
});
require_once dirname(__DIR__) . '/includes/rtmp_stats.php';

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

function assert_true(string $name, bool $actual): void {
    assert_same($name, true, $actual);
}

$root = sys_get_temp_dir() . '/rtmp-stats-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
register_shutdown_function(function () use ($root): void {
    foreach (glob($root . '/*') as $file) {
        @unlink($file);
    }
    @rmdir($root);
});

// The endpoint URL is configurable for tests and falls back to production.
putenv('RTMP_STAT_URL=http://127.0.0.1:9999/stat');
assert_same('URL honours RTMP_STAT_URL', 'http://127.0.0.1:9999/stat', rtmpStatUrl());
putenv('RTMP_STAT_URL');
assert_same('URL falls back to the loopback endpoint', 'http://127.0.0.1:8099/stat', rtmpStatUrl());

$live = <<<'XML'
<?xml version="1.0" encoding="utf-8" ?>
<rtmp>
<nginx_version>1.26.3</nginx_version>
<nginx_rtmp_version>1.2.2</nginx_rtmp_version>
<pid>123</pid>
<uptime>3600</uptime>
<naccepted>5</naccepted>
<server>
<application>
<name>live-123</name>
<live>
<stream>
<name>main</name>
<time>65000</time>
<bw_in>2500000</bw_in>
<bw_out>120000</bw_out>
<bytes_in>1048576</bytes_in>
<bytes_out>2048</bytes_out>
<meta><video><width>1920</width><height>1080</height><frame_rate>60</frame_rate><codec>H264</codec></video><audio><codec>AAC</codec></audio></meta>
<nclients>2</nclients>
<client>
<id>1</id>
<address>203.0.113.5</address>
<time>65000</time>
<flashver>FMLE/3.0 (compatible; FMSc/1.0)</flashver>
<pageurl></pageurl>
<dropped>0</dropped>
<avsync>0</avsync>
<timestamp>64000</timestamp>
<publishing/>
<active/>
</client>
<client>
<id>2</id>
<address>127.0.0.1</address>
<time>5000</time>
<flashver>LNX 9,0,124,2</flashver>
<dropped>3</dropped>
<avsync>-12</avsync>
<timestamp>4000</timestamp>
<active/>
</client>
<publishing/>
<active/>
</stream>
</live>
</application>
<application><name>empty-app</name><live><nclients>0</nclients></live></application>
</server>
</rtmp>
XML;

$stats = rtmpStatParse($live);
assert_true('live XML parses', is_array($stats));
assert_same('nginx-rtmp version', '1.2.2', $stats['version']);
assert_same('server uptime is seconds', 3600, $stats['server_uptime']);
assert_same('one live stream is reported', 1, count($stats['streams']));

$stream = $stats['streams'][0];
assert_same('application name', 'live-123', $stream['application']);
assert_same('stream name', 'main', $stream['name']);
assert_same('stream uptime converts ms to seconds', 65, $stream['uptime']);
assert_same('incoming bitrate is bits/s', 2500000, $stream['bw_in']);
assert_same('outgoing bitrate is bits/s', 120000, $stream['bw_out']);
assert_same('received bytes', 1048576, $stream['bytes_in']);
assert_same('sent bytes', 2048, $stream['bytes_out']);
assert_same('client count', 2, $stream['nclients']);
assert_true('stream is publishing', $stream['publishing']);
assert_same('two clients parsed', 2, count($stream['clients']));

$publisher = $stream['clients'][0];
assert_same('publisher role', 'publishing', $publisher['role']);
assert_same('publisher address', '203.0.113.5', $publisher['address']);
assert_same('publisher flashver', 'FMLE/3.0 (compatible; FMSc/1.0)', $publisher['flashver']);
assert_same('publisher uptime', 65, $publisher['uptime']);

$player = $stream['clients'][1];
assert_same('client without publishing is playing', 'playing', $player['role']);
assert_same('player address', '127.0.0.1', $player['address']);
assert_same('player dropped packets', 3, $player['dropped']);
assert_same('A-V sync keeps its sign', -12, $player['avsync']);

$publisher = $stream['clients'][0];
assert_same('publisher label', 'Publishing', rtmpStatClientLabel($publisher));
assert_same('restream label', 'Restream', rtmpStatClientLabel(array('role' => 'playing', 'flashver' => 'restream/1.0')));
assert_same('recorder label', 'Recorder', rtmpStatClientLabel(array('role' => 'playing', 'flashver' => 'Recorder/1.0')));
assert_same('generic player label', 'Playing', rtmpStatClientLabel(array('role' => 'playing', 'flashver' => 'LNX 9,0,124,2')));
assert_same('label is case-insensitive', 'Restream', rtmpStatClientLabel(array('role' => 'playing', 'flashver' => 'RESTREAM')));

$offline = '<rtmp><nginx_rtmp_version>1.2.2</nginx_rtmp_version><uptime>5</uptime><server/></rtmp>';
$offlineStats = rtmpStatParse($offline);
assert_true('offline XML parses', is_array($offlineStats));
assert_same('offline has no streams', 0, count($offlineStats['streams']));
assert_same('offline server uptime', 5, $offlineStats['server_uptime']);

$multiple = <<<'XML'
<rtmp><nginx_rtmp_version>1.2.2</nginx_rtmp_version><uptime>10</uptime><server>
<application><name>one</name><live><stream><name>alpha</name><time>1000</time><nclients>1</nclients><client><address>10.0.0.1</address><publishing/></client><publishing/></stream></live></application>
<application><name>two</name><live><stream><name>beta</name><time>2000</time><nclients>1</nclients><client><address>10.0.0.2</address><publishing/></client><publishing/></stream></live></application>
</server></rtmp>
XML;
$multipleStats = rtmpStatParse($multiple);
assert_same('all applications are reported', 2, count($multipleStats['streams']));
assert_same('first stream application', 'one', $multipleStats['streams'][0]['application']);
assert_same('second stream name', 'beta', $multipleStats['streams'][1]['name']);

$playOnly = '<rtmp><nginx_rtmp_version>1.2.2</nginx_rtmp_version><uptime>1</uptime><server>'
    . '<application><name>live-123</name><play><stream><name>main</name><active/><nclients>1</nclients>'
    . '<client><address>127.0.0.1</address><active/></client></stream></play></application>'
    . '</server></rtmp>';
assert_same('VOD play streams are ignored', 0, count(rtmpStatParse($playOnly)['streams']));

$escaped = '<rtmp><nginx_rtmp_version>1.2.2</nginx_rtmp_version><uptime>1</uptime><server>'
    . '<application><name>live-123</name><live><stream><name>main</name><time>1000</time><nclients>1</nclients>'
    . '<client><address>127.0.0.1</address><flashver>OBS &amp; &lt;x&gt;</flashver><publishing/></client>'
    . '<publishing/></stream></live></application></server></rtmp>';
$escapedStats = rtmpStatParse($escaped);
assert_same('XML entities are decoded', 'OBS & <x>', $escapedStats['streams'][0]['clients'][0]['flashver']);

assert_same('plain HTML is not stats XML', null, rtmpStatParse('<html><body>not found</body></html>'));
assert_same('an empty body is not stats XML', null, rtmpStatParse(''));

// Fetch/load through the file:// wrapper exercises the success path without a server.
$fixture = $root . '/stat.xml';
file_put_contents($fixture, $live);
putenv('RTMP_STAT_URL=file://' . $fixture);
$loaded = rtmpStatLoad();
assert_true('load reports ok for a valid fixture', $loaded['ok']);
assert_same('load returns parsed stats', 'main', $loaded['stats']['streams'][0]['name']);

// PHP 8.5 deprecates the locally scoped $http_response_header variable; the
// fetch must use http_get_last_response_headers() instead.
putenv('RTMP_STAT_URL=http://127.0.0.1:1/stat');
rtmpStatLoad();
putenv('RTMP_STAT_URL=file://' . $fixture);
rtmpStatLoad();
restore_error_handler();
assert_same('header access emits no deprecation', 0, count($deprecations));

putenv('RTMP_STAT_URL=off');
assert_true('off disables the endpoint', rtmpStatDisabled());
assert_same('disabled endpoint state', 'disabled', rtmpStatLoad()['error']);
putenv('RTMP_STAT_URL');
assert_same('the default endpoint stays enabled', false, rtmpStatDisabled());

file_put_contents($fixture, '<html>oops</html>');
putenv('RTMP_STAT_URL=file://' . $fixture);
$invalid = rtmpStatLoad();
assert_same('non-XML body is invalid', 'invalid', $invalid['error']);
assert_true('invalid response carries a reason', $invalid['reason'] !== '');

file_put_contents($fixture, '');
putenv('RTMP_STAT_URL=file://' . $fixture);
$empty = rtmpStatLoad();
assert_same('empty body is invalid', 'invalid', $empty['error']);
assert_same('empty body reason', 'empty response', $empty['reason']);

putenv('RTMP_STAT_URL=file://' . $root . '/missing.xml');
$missing = rtmpStatLoad();
assert_same('missing file is unavailable', 'unavailable', $missing['error']);
assert_true('unavailable response carries a reason', $missing['reason'] !== '');

putenv('RTMP_STAT_URL=http://127.0.0.1:1/stat');
$refused = rtmpStatLoad();
assert_same('refused connection is unavailable', 'unavailable', $refused['error']);
assert_true('refused connection carries a reason', $refused['reason'] !== '');

putenv('RTMP_STAT_URL');

if ($failures > 0) {
    echo "not ok - $failures of $assertions assertions failed\n";
    exit(1);
}
echo "ok - all $assertions assertions passed\n";
