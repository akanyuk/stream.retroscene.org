<?php
/**
 * Chat API: public history, SSO token exchange and message posting.
 *
 * Every action answers JSON with Cache-Control: no-store. Only POST mutates
 * chat state, and every POST must carry this site's Origin together with the
 * X-Requested-With marker. The shared SSO secret is read from the untracked
 * site-config.php only and never leaves this process.
 */

$const = include __DIR__.'/const.php';
require __DIR__.'/includes/chat_token.php';
require __DIR__.'/includes/chat_store.php';

const CHAT_COOKIE = 'stream_chat';
const CHAT_COOKIE_TTL = 86400;
const CHAT_MAX_BODY = 65536;
const CHAT_MAX_TEXT = 1000;
const CHAT_MAX_NAME = 200;

$siteConfig = @include __DIR__.'/../site-config.php';
$ssoSecret = is_array($siteConfig) && isset($siteConfig['chatSsoSecret'])
        ? (string) $siteConfig['chatSsoSecret']
        : '';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * Sends a JSON $payload with $status and ends the request.
 */
function chatRespond(int $status, array $payload): void {
        http_response_code($status);
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
}

/**
 * Scheme of the current request, used for the origin and cookie checks.
 */
function chatRequestScheme(): string {
        $https = isset($_SERVER['HTTPS']) ? (string) $_SERVER['HTTPS'] : '';
        return ($https !== '' && strcasecmp($https, 'off') !== 0) ? 'https' : 'http';
}

/**
 * The origin this request was addressed to.
 */
function chatCurrentOrigin(): string {
        $host = isset($_SERVER['HTTP_HOST']) ? (string) $_SERVER['HTTP_HOST'] : '';
        return chatRequestScheme().'://'.$host;
}

/**
 * True only for a request that carries this origin and the XHR marker.
 * A missing Origin is treated as foreign.
 */
function chatIsSameOrigin(): bool {
        $origin = isset($_SERVER['HTTP_ORIGIN']) ? (string) $_SERVER['HTTP_ORIGIN'] : '';
        $requestedWith = isset($_SERVER['HTTP_X_REQUESTED_WITH']) ? (string) $_SERVER['HTTP_X_REQUESTED_WITH'] : '';
        if ($origin === '' || strcasecmp($requestedWith, 'XMLHttpRequest') !== 0) {
                return false;
        }
        return strcasecmp($origin, chatCurrentOrigin()) === 0;
}

/**
 * Rejects the request with 403 unless it is a same-origin XHR.
 */
function chatRequireSameOrigin(): void {
        if (!chatIsSameOrigin()) {
                chatRespond(403, array('error' => 'Forbidden'));
        }
}

/**
 * Rejects the request with 405 unless it is a POST.
 */
function chatRequirePost(): void {
        if ((isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : '') !== 'POST') {
                chatRespond(405, array('error' => 'Method not allowed'));
        }
}

/**
 * Decodes the JSON request body, or answers 400 and exits.
 */
function chatJsonBody(): array {
        $raw = file_get_contents('php://input');
        if ($raw === false || strlen($raw) > CHAT_MAX_BODY) {
                chatRespond(400, array('error' => 'Invalid request'));
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
                chatRespond(400, array('error' => 'Invalid request'));
        }
        return $data;
}

/**
 * UTF-8 length of $text, or null when $text is not valid UTF-8.
 */
function chatTextLength(string $text): ?int {
        if (preg_match('//u', $text) !== 1) {
                return null;
        }
        if (function_exists('mb_strlen')) {
                return mb_strlen($text, 'UTF-8');
        }
        // '//u' matches every position, including the end of the string, so a
        // non-empty text yields one match more than its character count.
        $count = preg_match_all('//u', $text, $matches);
        if ($count === false) {
                return null;
        }
        return $text === '' ? 0 : $count - 1;
}

/**
 * Strips control characters except tab and newline, then trims whitespace.
 */
function chatSanitizeText(string $text): string {
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text);
        return trim(is_string($text) ? $text : '');
}

/**
 * Prepares a display name for the session cookie.
 *
 * Returns null when the name is empty or too long after cleanup.
 */
function chatSanitizeName(string $name): ?string {
        $name = preg_replace('/[\x00-\x1F\x7F]/', ' ', $name);
        $name = trim(preg_replace('/\s+/', ' ', is_string($name) ? $name : ''));
        $length = chatTextLength($name);
        if ($length === null || $length < 1 || $length > CHAT_MAX_NAME) {
                return null;
        }
        return $name;
}

/**
 * Runs the rate check and distinguishes a denial from a storage failure.
 *
 * chatStoreRateAllowed reports both a denial and a failed lock/read/write as
 * false. A store that cannot accept writes is an error; otherwise the only
 * remaining reason for false is the per-user rate limit.
 */
function chatRateStatus(string $dir, int $uid, int $now): string {
        if (chatStoreRateAllowed($dir, $uid, $now)) {
                return 'ok';
        }
        if (!is_dir($dir) || !is_writable($dir)) {
                return 'error';
        }
        $rateFile = $dir.'/rate.json';
        if (is_file($rateFile)) {
                $raw = @file_get_contents($rateFile);
                if ($raw === false) {
                        return 'error';
                }
                json_decode($raw, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                        return 'error';
                }
        }
        return 'limited';
}

if (empty($const['chatEnabled']) || $ssoSecret === '') {
        chatRespond(503, array('error' => 'Chat is disabled'));
}

$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$now = time();
$dir = chatStoreDir();

switch ($action) {
case 'history':
        $afterId = isset($_GET['after_id']) ? max(0, (int) $_GET['after_id']) : 0;
        $data = chatStoreRead($dir, $now);
        if ($data === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        $messages = array();
        $deleted = array();
        foreach ($data['messages'] as $message) {
                if (!empty($message['deleted'])) {
                        $deleted[] = (int) $message['id'];
                }
                if ((int) $message['id'] > $afterId) {
                        $messages[] = $message;
                }
        }
        chatRespond(200, array(
                'enabled' => true,
                'epoch' => (string) $data['epoch'],
                'messages' => $messages,
                'deleted' => $deleted,
        ));
        break;

case 'auth':
        chatRequirePost();
        chatRequireSameOrigin();
        $body = chatJsonBody();
        $token = isset($body['token']) ? $body['token'] : null;
        if (!is_string($token) || $token === '') {
                chatRespond(400, array('error' => 'Invalid token'));
        }
        $claims = chatJwtVerify(
                $token,
                $ssoSecret,
                rtrim((string) $const['chatEventsUrl'], '/'),
                'stream',
                $now
        );
        if ($claims === null
                || !isset($claims['sub']) || !is_numeric($claims['sub']) || (int) $claims['sub'] <= 0
                || !isset($claims['realname']) || !is_string($claims['realname'])) {
                chatRespond(400, array('error' => 'Invalid token'));
        }
        $uid = (int) $claims['sub'];
        $name = chatSanitizeName((string) $claims['realname']);
        if ($name === null) {
                chatRespond(400, array('error' => 'Invalid token'));
        }
        $expires = $now + CHAT_COOKIE_TTL;
        $cookie = chatCookieEncode(array('uid' => $uid, 'name' => $name, 'exp' => $expires), $ssoSecret);
        setcookie(CHAT_COOKIE, $cookie, array(
                'expires' => $expires,
                'path' => '/',
                'secure' => chatRequestScheme() === 'https',
                'httponly' => true,
                'samesite' => 'Lax',
        ));
        chatRespond(200, array('user' => array('id' => $uid, 'name' => $name)));
        break;

case 'post':
        chatRequirePost();
        chatRequireSameOrigin();
        $cookieValue = isset($_COOKIE[CHAT_COOKIE]) ? $_COOKIE[CHAT_COOKIE] : '';
        $session = (is_string($cookieValue) && $cookieValue !== '')
                ? chatCookieDecode($cookieValue, $ssoSecret, $now)
                : null;
        if ($session === null || !isset($session['uid'], $session['name'])) {
                chatRespond(401, array('error' => 'Not authenticated'));
        }
        $uid = (int) $session['uid'];
        $name = (string) $session['name'];

        $body = chatJsonBody();
        $text = isset($body['text']) ? $body['text'] : null;
        if (!is_string($text)) {
                chatRespond(400, array('error' => 'Invalid message'));
        }
        $text = chatSanitizeText($text);
        $length = chatTextLength($text);
        if ($length === null || $length < 1 || $length > CHAT_MAX_TEXT) {
                chatRespond(400, array('error' => 'Invalid message'));
        }

        $rate = chatRateStatus($dir, $uid, $now);
        if ($rate === 'error') {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        if ($rate === 'limited') {
                chatRespond(429, array('error' => 'Too many messages'));
        }

        $entry = chatStoreAppend($dir, array(
                'uid' => $uid,
                'name' => $name,
                'text' => $text,
                'posted' => $now,
                'deleted' => false,
        ), $now);
        if ($entry === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        chatRespond(200, array('message' => $entry));
        break;

default:
        chatRespond(400, array('error' => 'Unknown action'));
}
