<?php
require_once dirname(__DIR__) . '/public_html/includes/game_token.php';
require_once dirname(__DIR__) . '/public_html/includes/game_store.php';

$failures = 0;
$assertions = 0;
function assert_same(string $name, $expected, $actual): void {
    global $failures, $assertions;
    $assertions++;
    if ($expected === $actual) { echo "ok - $name\n"; }
    else { $failures++; echo "not ok - $name\n    expected: " . var_export($expected, true) . "\n    actual:   " . var_export($actual, true) . "\n"; }
}
$dir = sys_get_temp_dir() . '/game-token-' . bin2hex(random_bytes(4));
mkdir($dir, 0775, true);
register_shutdown_function(function () use ($dir): void {
    foreach (glob($dir . '/{,.}*', GLOB_BRACE) as $file) { if (is_file($file)) @unlink($file); }
    @rmdir($dir);
});

$secret = gameTokenSecret($dir);
assert_same('secret is 64 hex characters', 1, preg_match('/^[0-9a-f]{64}$/', (string)$secret));
$again = gameTokenSecret($dir);
assert_same('secret is stable across calls', $secret, $again);
assert_same('secret has no left-over temporary files', 1, count(glob($dir . '/secret*')));
$token = gameTokenIssue($dir, 7, 1000);
assert_same('token is issued', true, is_string($token) && $token !== '');
$claims = gameTokenVerify($token, $secret, 7, 1000);
assert_same('token claims carry the uid', 7, $claims['uid']);
assert_same('token claims carry the start', 1000, $claims['start']);
assert_same('wrong uid is rejected', null, gameTokenVerify($token, $secret, 8, 1000));

$used = gameStoreConsumeRun($dir, $token, 7, 1005, $secret);
assert_same('first consume returns elapsed 5', 5, $used['elapsed']);
assert_same('replay is rejected', false, gameStoreConsumeRun($dir, $token, 7, 1006, $secret));
$other = gameTokenIssue($dir, 7, 1000);
assert_same('wrong uid cannot consume', false, gameStoreConsumeRun($dir, $other, 8, 1001, $secret));
assert_same('expired token cannot be consumed', false, gameStoreConsumeRun($dir, $other, 7, 2801, $secret));

assert_same('first rate check is allowed', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1000));
assert_same('second rate check is allowed', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1001));
assert_same('third rate check is denied', false, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1002));
assert_same('rate window expires', true, gameStoreRateAllowed($dir, 'submit', 'ip', 2, 10, 1011));

gameStoreAudit($dir, 'bad score 125 uid=7', 1000);
assert_same('audit line is written', true, strpos((string)@file_get_contents($dir . '/audit.log'), 'bad score 125 uid=7') !== false);

echo "\n$assertions assertions, $failures failure(s)\n";
exit($failures === 0 ? 0 : 1);
