<?php
require_once dirname(__DIR__) . '/public_html/includes/game_http.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}

$utc = strtotime('2026-12-02 23:30:00 UTC');
assert_same('Moscow day rolls at midnight', '2026-12-03', gameDayKey($utc, 'Europe/Moscow'));
assert_same('invalid timezone falls back to Moscow', '2026-12-03', gameDayKey($utc, 'Not/AZone'));
assert_same('score 120 at 10s is allowed', true, gameScoreAllowed(120, 10));
assert_same('score 260 at 10s is too high', false, gameScoreAllowed(260, 10));
assert_same('negative score is rejected', false, gameScoreAllowed(-10, 10));
assert_same('non-multiple of 10 is rejected', false, gameScoreAllowed(125, 10));
assert_same('short run is rejected', false, gameScoreAllowed(20, 2));
assert_same('zero score at 3s is valid on the wire', true, gameScoreAllowed(0, 3));
assert_same('name strips controls and trims', 'Ada Lovelace', gameCleanName(" Ada\nLovelace\x07 "));
assert_same('name rejects invalid UTF-8', null, gameCleanName("bad\xC3\x28utf8"));
assert_same('name truncates with ellipsis', 'Ada…', gameCleanName('Ada Lovelace', 4));
assert_same('name truncates multibyte characters by count', '🙂…', gameCleanName('🙂🙂🙂', 2));
assert_same('default leaderboard name cap is 32 characters', str_repeat('A', 31).'…', gameCleanName(str_repeat('A', 40)));
assert_same('system author has no trophy', 'ZEPPELIN RUN', gameSystemAuthor('ZEPPELIN RUN'));
assert_same('both-board improvement announces', '🏆 Vasya set a new record! TODAY #3 · ALL TIME #7 — 120', gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 3, 'improved' => true],
    'alltime' => ['rank' => 7, 'improved' => true],
]));
assert_same('today-only improvement announces', '🏆 Vasya set a new TODAY record at #1 — 120', gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 1, 'improved' => true],
    'alltime' => ['rank' => 4, 'improved' => false],
]));
assert_same('all-time improvement outside top 10 announces without rank', '🏆 Vasya set a new ALL TIME record — 120', gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => null, 'improved' => false],
    'alltime' => ['rank' => null, 'improved' => true],
]));
assert_same('non-improving run is silent', null, gameAnnouncementText('Vasya', 120, [
    'today' => ['rank' => 3, 'improved' => false],
    'alltime' => ['rank' => 7, 'improved' => false],
]));
assert_same('first place announcement is gold', 'gold', gameAnnouncementTone([
    'today' => ['rank' => 1, 'improved' => true],
    'alltime' => ['rank' => 7, 'improved' => true],
]));
assert_same('lower place announcement is silver', 'silver', gameAnnouncementTone([
    'today' => ['rank' => 3, 'improved' => true],
    'alltime' => ['rank' => 7, 'improved' => true],
]));
assert_same('public board strips uid', [['name' => 'Ada', 'score' => 20, 'ts' => 1000]], gamePublicBoard([
    ['uid' => 7, 'name' => 'Ada', 'score' => 20, 'ts' => 1000],
]));
assert_same('user board finds score and rank', ['score' => 20, 'rank' => 1], gameUserBoard([
    ['uid' => 7, 'name' => 'Ada', 'score' => 20, 'ts' => 1000],
], 7));
assert_same('user board misses another uid', null, gameUserBoard([
    ['uid' => 7, 'name' => 'Ada', 'score' => 20, 'ts' => 1000],
], 8));

echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
