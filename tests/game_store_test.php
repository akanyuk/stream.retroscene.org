<?php
require_once dirname(__DIR__) . '/public_html/includes/game_store.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}
$root = sys_get_temp_dir() . '/game-store-' . bin2hex(random_bytes(4));
mkdir($root, 0775, true);
register_shutdown_function(function () use ($root): void {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $file) { $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname()); }
    @rmdir($root);
});

$dir = $root . '/game';
assert_same('missing all-time board is empty', [], gameStoreRead($dir, 'alltime', 1000, 'Europe/Moscow'));

$first = gameStoreSubmit($dir, 7, 'Ada', 30, 1000, 'Europe/Moscow');
assert_same('first entry rank is 1', 1, $first['alltime']['rank']);
assert_same('first entry counts as entered', true, $first['alltime']['entered']);
assert_same('first entry counts as first', true, $first['alltime']['first']);
assert_same('first entry counts as improved', true, $first['alltime']['improved']);
gameStoreSubmit($dir, 8, 'Bob', 50, 1001, 'Europe/Moscow');
gameStoreSubmit($dir, 9, 'Cyd', 40, 1002, 'Europe/Moscow');
assert_same('boards sort by score then time', ['Bob', 'Cyd', 'Ada'], array_column(gameStoreRead($dir, 'alltime', 1002, 'Europe/Moscow'), 'name'));

$lower = gameStoreSubmit($dir, 7, 'Ada', 20, 1003, 'Europe/Moscow');
assert_same('lower score is not saved', 30, gameStoreRead($dir, 'alltime', 1003, 'Europe/Moscow')[2]['score']);
assert_same('lower score is not an entry', false, $lower['alltime']['entered']);
assert_same('lower score is not first', false, $lower['alltime']['first']);
assert_same('lower score is not improved', false, $lower['alltime']['improved']);

$higher = gameStoreSubmit($dir, 7, 'Ada', 60, 1004, 'Europe/Moscow');
assert_same('higher score takes rank 1', 1, $higher['alltime']['rank']);
assert_same('higher score takes first', true, $higher['alltime']['first']);
assert_same('higher score counts as improved', true, $higher['alltime']['improved']);

$day = gameDayKey(1000, 'Europe/Moscow');
assert_same('today file exists for the current day', true, is_file($dir . '/daily/' . $day . '.jsonl'));
$beforeMidnight = strtotime('2026-12-02 20:00:00 UTC'); // 23:00 Moscow, Dec 2
$afterMidnight = strtotime('2026-12-02 22:00:00 UTC'); // 01:00 Moscow, Dec 3
gameStoreSubmit($dir, 7, 'Ada', 10, $beforeMidnight, 'Europe/Moscow');
gameStoreSubmit($dir, 7, 'Ada', 20, $afterMidnight, 'Europe/Moscow');
assert_same('Moscow midnight keeps the previous day score', 10, gameStoreRead($dir, 'today', $beforeMidnight, 'Europe/Moscow')[0]['score']);
assert_same('Moscow midnight starts a fresh today board', 20, gameStoreRead($dir, 'today', $afterMidnight, 'Europe/Moscow')[0]['score']);
assert_same('both Moscow day files exist', true, is_file($dir . '/daily/2026-12-02.jsonl') && is_file($dir . '/daily/2026-12-03.jsonl'));

assert_same('delete removes a row', true, gameStoreDelete($dir, 'alltime', 8, 2000, 'Europe/Moscow'));
assert_same('delete leaves the other rows', ['Ada', 'Cyd'], array_column(gameStoreRead($dir, 'alltime', 2000, 'Europe/Moscow'), 'name'));
assert_same('clear empties the board', true, gameStoreClear($dir, 'alltime', 2000, 'Europe/Moscow'));
assert_same('cleared board reads empty', [], gameStoreRead($dir, 'alltime', 2000, 'Europe/Moscow'));

$old = $dir . '/daily/2020-01-01.jsonl';
file_put_contents($old, '');
gameStorePrune($dir, strtotime('2026-12-02 12:00:00 UTC'), 'Europe/Moscow');
assert_same('daily archive older than 30 days is removed', false, is_file($old));

$broken = $root . '/broken';
mkdir($broken . '/daily', 0775, true);
mkdir($broken . '/alltime.jsonl', 0775, true);
assert_same('corrupt board reads false', false, gameStoreRead($broken, 'alltime', 1000, 'Europe/Moscow'));
assert_same('submit fails closed on corrupt board', false, gameStoreSubmit($broken, 7, 'Ada', 10, 1000, 'Europe/Moscow'));

$longDir = $root . '/longname';
mkdir($longDir, 0775, true);
gameStoreSubmit($longDir, 11, str_repeat('X', 40), 10, 1000, 'Europe/Moscow');
$longRows = gameStoreRead($longDir, 'alltime', 1000, 'Europe/Moscow');
assert_same('stored board name is capped at 32 characters', 32, preg_match_all('/./us', $longRows[0]['name']));

$auditDir = $root . '/audit';
mkdir($auditDir, 0775, true);
$auditLine = str_repeat('x', 200) . "\n";
file_put_contents($auditDir . '/audit.log', str_repeat($auditLine, 7000));
gameStoreAudit($auditDir, 'trim trigger', 3000);
clearstatcache();
$auditSize = filesize($auditDir . '/audit.log');
$auditTail = file_get_contents($auditDir . '/audit.log');
assert_same('audit log is trimmed below the cap', true, $auditSize <= GAME_AUDIT_MAX_BYTES);
assert_same('audit log keeps the newest line', true, is_string($auditTail) && str_contains($auditTail, 'trim trigger'));


echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
