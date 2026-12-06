<?php
/**
 * Unit tests for the live-voting signing, body and validation helpers.
 *
 * Run: php tests/voting_http_test.php
 */

require_once dirname(__DIR__) . '/includes/voting_http.php';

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

// Cross-repo fixture: keep this signature vector authoritative; it pins the
// canonical string and the HMAC algorithm shared with the events site.
$body = '{"action":"state","alias":"dh2027winter","ts":1760000000}';
assert_same('canonical', "stream-live-voting\n".$body, votingCanonical($body));
assert_same('signature', '9139bf626129d93429777dc23e5353bdb0b77585c71782e3b2d6fb3e8fc47c8f',
    votingSign($body, 'test-secret'));
assert_same('events url', 'https://e.example/api/stream/live-voting',
    votingEventsUrl('https://e.example/'));
assert_same('request body', '{"action":"state","alias":"demo","ts":1}',
    votingRequestBody('state', 'demo', 0, 1));
assert_same('request body with extras', '{"action":"vote","alias":"demo","ts":1,"workID":9,"vote":7}',
    votingRequestBody('vote', 'demo', 0, 1, ['workID'=>9,'vote'=>7]));

$normalized = votingStatePayload(['open'=>true,'category'=>'Demo','coming'=>null,'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,
    'startedAt'=>123,'screenshot'=>'https://e/1.png','options'=>[1,10]]]]);
assert_same('state work title', 'A', $normalized['works'][0]['title']);
assert_same('state work startedAt', 123, $normalized['works'][0]['startedAt']);
assert_same('bad state', null, votingStatePayload(['open'=>true,'works'=>'no']));
assert_same('votes', [1 => 7], votingVotesPayload(['voted'=>['1'=>7]]));

$const = ['chatEnabled'=>true];
assert_same('enabled', true, votingEffectiveEnabled(
    ['votingEnabled'=>true,'eventAlias'=>'dh2027winter'], $const));
assert_same('legacy alias key still works', true, votingEffectiveEnabled(
    ['votingEnabled'=>true,'votingEventAlias'=>'dh2027winter'], $const));
assert_same('eventAlias wins over the legacy key', true, votingEffectiveEnabled(
    ['votingEnabled'=>true,'votingEventAlias'=>'old','eventAlias'=>'new'], $const));
assert_same('disabled by an empty eventAlias', false, votingEffectiveEnabled(
    ['votingEnabled'=>true,'eventAlias'=>''], $const));
assert_same('disabled by toggle', false, votingEffectiveEnabled(
    ['votingEnabled'=>false,'votingEventAlias'=>'dh2027winter'], $const));
assert_same('disabled by legacy alias', false, votingEffectiveEnabled(
    ['votingEnabled'=>true,'votingEventAlias'=>''], $const));
assert_same('enabled by default', true, votingEffectiveEnabled(
    ['votingEventAlias'=>'demo'], $const));
assert_same('bad alias', false, votingEffectiveEnabled(
    ['votingEventAlias'=>'Demo!'], $const));

$withCurrent = votingStatePayload([
    'open'=>true, 'category'=>'Demo', 'current'=>2, 'coming'=>null, 'end'=>null,
    'works'=>[
        ['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]],
        ['id'=>2,'title'=>'B','competitionTitle'=>'Demo','position'=>2,'startedAt'=>2,'screenshot'=>'','options'=>[1]],
    ],
]);
assert_same('current accepted', 2, $withCurrent['current']);
assert_same('current missing is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'coming'=>null, 'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]]],
])['current']);
assert_same('current malformed is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'current'=>'x', 'coming'=>null, 'end'=>null, 'works'=>[],
]));
assert_same('current outside works is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'current'=>99, 'coming'=>null, 'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]]],
])['current']);

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
