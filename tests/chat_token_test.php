<?php
/**
 * Unit tests for the chat JWT and cookie helpers.
 *
 * Run: php tests/chat_token_test.php
 */

require_once dirname(__DIR__) . '/public_html/includes/chat_token.php';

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

$secret = '0123456789abcdef0123456789abcdef';
$issuer = 'https://events.retroscene.org';
$audience = 'stream';
$claims = [
    'iss' => $issuer,
    'aud' => $audience,
    'sub' => 42,
    'realname' => 'Test User',
    'iat' => 1000,
    'exp' => 1300,
    'jti' => 'abc',
];

$token = chatJwtSign($claims, $secret);
assert_same('jwt round-trip returns claims', $claims, chatJwtVerify($token, $secret, $issuer, $audience, 1001));
assert_same('jwt rejects wrong issuer', null, chatJwtVerify($token, $secret, 'https://evil.example', $audience, 1001));
assert_same('jwt rejects wrong audience', null, chatJwtVerify($token, $secret, $issuer, 'other', 1001));
assert_same('jwt rejects wrong secret', null, chatJwtVerify($token, 'x' . $secret, $issuer, $audience, 1001));
assert_same('jwt rejects expired token', null, chatJwtVerify($token, $secret, $issuer, $audience, 1300));
[$h, $p, $s] = explode('.', $token);
assert_same('jwt rejects tampered payload', null, chatJwtVerify($h . '.' . chatJwtBase64Url('{"sub":43}') . '.' . $s, $secret, $issuer, $audience, 1001));
assert_same('jwt rejects two-part token', null, chatJwtVerify($h . '.' . $p, $secret, $issuer, $audience, 1001));
// A correctly signed payload with invalid base64 characters: base64_decode() in
// non-strict mode would ignore the '!' and yield valid claims, so only the
// strict decode guard can reject it.
$badJwtPayload = '!!!!' . chatJwtBase64Url(json_encode($claims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$badJwtSignature = chatJwtBase64Url(hash_hmac('sha256', "$h.$badJwtPayload", $secret, true));
assert_same('jwt rejects malformed base64 payload', null, chatJwtVerify($h . '.' . $badJwtPayload . '.' . $badJwtSignature, $secret, $issuer, $audience, 1001));

$cookieClaims = ['uid' => 7, 'name' => 'Test User', 'exp' => 2000];
$cookie = chatCookieEncode($cookieClaims, $secret);
assert_same('cookie round-trip returns claims', $cookieClaims, chatCookieDecode($cookie, $secret, 1000));
assert_same('cookie rejects expired value', null, chatCookieDecode($cookie, $secret, 2000));
assert_same('cookie rejects wrong secret', null, chatCookieDecode($cookie, 'x' . $secret, 1000));
assert_same('cookie rejects value without dot', null, chatCookieDecode('nodot', $secret, 1000));
// Same idea for the cookie: the HMAC is valid, the payload's base64 is not.
$badCookiePayload = '!!!!' . chatJwtBase64Url(json_encode($cookieClaims, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
$badCookieSignature = chatJwtBase64Url(hash_hmac('sha256', $badCookiePayload, $secret, true));
assert_same('cookie rejects bad base64 payload', null, chatCookieDecode($badCookiePayload . '.' . $badCookieSignature, $secret, 1000));
assert_same('cookie rejects non-numeric uid', null, chatCookieDecode(chatCookieEncode(['uid' => 'abc', 'name' => 'Test User', 'exp' => 2000], $secret), $secret, 1000));
assert_same('cookie rejects missing name', null, chatCookieDecode(chatCookieEncode(['uid' => 7, 'exp' => 2000], $secret), $secret, 1000));

echo "# assertions: $assertions, failures: $failures\n";
exit($failures === 0 ? 0 : 1);
