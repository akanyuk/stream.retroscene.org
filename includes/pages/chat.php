<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

/**
 * Chat API: public history, SSO token exchange and message posting.
 *
 * Every action answers JSON with Cache-Control: no-store. Only POST mutates
 * chat state, and every POST must carry this site's Origin together with the
 * X-Requested-With marker. The shared SSO secret is read from the untracked
 * site-config.php only and never leaves this process.
 */

$const = include __DIR__.'/../const.php';
require __DIR__.'/../chat_token.php';
require __DIR__.'/../chat_store.php';
require __DIR__.'/../chat_http.php';
require __DIR__.'/../operator_http.php';

const CHAT_COOKIE = 'stream_chat';
const CHAT_COOKIE_TTL = 86400;
const CHAT_MAX_BODY = 65536;
const CHAT_MAX_TEXT = 256;
const CHAT_MAX_NAME = 200;
const CHAT_OPERATOR_TTL = 300;
const CHAT_OPERATOR_REFRESH = 60;

$configFile = getenv('STREAM_CONFIG') ?: dirname(__DIR__, 2).'/site-config.php';
$siteConfig = is_file($configFile) ? @include $configFile : array();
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
 * Rejects the request with 403 unless it is a same-origin XHR.
 */
function chatRequireSameOrigin(): void {
        if (!chatIsSameOrigin($_SERVER)) {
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
        // Reject an oversized declared body before reading it into memory.
        if (isset($_SERVER['CONTENT_LENGTH']) && is_numeric($_SERVER['CONTENT_LENGTH'])
                && (int) $_SERVER['CONTENT_LENGTH'] > CHAT_MAX_BODY) {
                chatRespond(400, array('error' => 'Invalid request'));
        }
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
        // Collapse runs of blank lines (including whitespace-only lines) to one.
        $text = preg_replace('/\n[ \t]*(?:\n[ \t]*)+/', "\n\n", is_string($text) ? $text : '');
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
 * Decodes the signed chat cookie into ['uid' => int, 'name' => string].
 *
 * Returns null for a missing, tampered or expired cookie.
 */
function chatSessionFromCookie(string $secret, int $now): ?array {
        $value = isset($_COOKIE[CHAT_COOKIE]) && is_string($_COOKIE[CHAT_COOKIE])
                ? $_COOKIE[CHAT_COOKIE]
                : '';
        if ($value === '') {
                return null;
        }
        $sessionValue = chatCookieDecode($value, $secret, $now);
        if ($sessionValue === null || !isset($sessionValue['uid'], $sessionValue['name'])) {
                return null;
        }
        $uid = (int) $sessionValue['uid'];
        $name = (string) $sessionValue['name'];
        if ($uid <= 0 || $name === '') {
                return null;
        }
        $session = array('uid' => $uid, 'name' => $name, 'exp' => (int) $sessionValue['exp']);
        // Operator claims are optional; chatOperatorActive validates them.
        if (isset($sessionValue['op'])) {
                $session['op'] = $sessionValue['op'];
        }
        if (isset($sessionValue['op_alias'])) {
                $session['op_alias'] = $sessionValue['op_alias'];
        }
        if (isset($sessionValue['op_exp'])) {
                $session['op_exp'] = $sessionValue['op_exp'];
        }
        return $session;
}

/**
 * The configured event alias, trimmed, or an empty string when it is unusable.
 */
function chatEventAlias(array $const): string {
        $alias = isset($const['eventAlias']) && is_string($const['eventAlias']) ? trim($const['eventAlias']) : '';
        return preg_match('/^[a-z0-9_-]{1,32}$/D', $alias) === 1 ? $alias : '';
}

/**
 * Asks events whether $uid manages the configured event.
 *
 * Returns null when the alias is missing or the check cannot be made; callers
 * treat anything but true as "not an operator".
 */
function chatOperatorCheck(array $const, string $secret, int $uid, int $now): ?bool {
        $alias = chatEventAlias($const);
        if ($alias === '') {
                return null;
        }
        // Server-to-server calls may need another host than the browser-facing
        // URL (Docker: the browser uses localhost, PHP-FPM cannot).
        $base = getenv('OPERATOR_EVENTS_URL');
        if (!is_string($base) || $base === '') {
                $base = isset($const['chatEventsUrl']) ? (string) $const['chatEventsUrl'] : '';
        }
        return operatorCheckAccess($base, $secret, $alias, $uid, $now);
}

/**
 * Builds the signed chat cookie claims, including the operator grant.
 */
function chatSessionClaims(int $uid, string $name, int $expires, bool $operator, string $alias, int $now): array {
        $claims = array('uid' => $uid, 'name' => $name, 'exp' => $expires);
        if ($operator && $alias !== '') {
                $claims['op'] = 1;
                $claims['op_alias'] = $alias;
                $claims['op_exp'] = $now + CHAT_OPERATOR_TTL;
        }
        return $claims;
}

/**
 * Sends the signed chat session cookie.
 */
function chatSessionCookie(array $claims, string $secret, int $expires): void {
        setcookie(CHAT_COOKIE, chatCookieEncode($claims, $secret), array(
                'expires' => $expires,
                'path' => '/',
                'secure' => chatRequestScheme($_SERVER) === 'https',
                'httponly' => true,
                'samesite' => 'Lax',
        ));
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
        $session = chatSessionFromCookie($ssoSecret, $now);
        $meUid = $session !== null ? (int) $session['uid'] : 0;
        $online = array();
        foreach (chatStorePresenceRead($dir, $now) as $uid => $row) {
                $online[] = array(
                        'name' => $row['name'],
                        'me' => $uid === $meUid,
                        'since' => $row['since'],
                        'last_post' => $row['last_post'],
                );
        }
        usort($online, function (array $a, array $b): int {
                if ($a['me'] !== $b['me']) {
                        return $a['me'] ? -1 : 1;
                }
                return strcasecmp($a['name'], $b['name']);
        });
        $alias = chatEventAlias($const);
        $operator = $session !== null && chatOperatorActive($session, $alias, $now);
        chatRespond(200, chatHistoryPayload($data, $afterId, $online, $operator));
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
        $alias = chatEventAlias($const);
        $operator = $alias !== '' && chatOperatorCheck($const, $ssoSecret, $uid, $now) === true;
        chatSessionCookie(chatSessionClaims($uid, $name, $expires, $operator, $alias, $now), $ssoSecret, $expires);
        chatRespond(200, array(
                'user' => array('id' => $uid, 'name' => $name),
                'operator' => $operator,
        ));
        break;

case 'presence':
        chatRequirePost();
        chatRequireSameOrigin();
        $session = chatSessionFromCookie($ssoSecret, $now);
        if ($session === null) {
                chatRespond(401, array('error' => 'Not authenticated'));
        }
        if (!chatStorePresenceTouch($dir, (int) $session['uid'], (string) $session['name'], $now)) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        // Refresh the operator grant near its expiry; a failed check drops it.
        $alias = chatEventAlias($const);
        if ($alias !== '' && chatOperatorActive($session, $alias, $now)
                && (int) $session['op_exp'] - $now <= CHAT_OPERATOR_REFRESH) {
                $operator = chatOperatorCheck($const, $ssoSecret, (int) $session['uid'], $now) === true;
                $expires = (int) $session['exp'];
                chatSessionCookie(
                        chatSessionClaims((int) $session['uid'], (string) $session['name'], $expires, $operator, $alias, $now),
                        $ssoSecret,
                        $expires
                );
        }
        http_response_code(204);
        exit;

case 'delete':
        chatRequirePost();
        chatRequireSameOrigin();
        $session = chatSessionFromCookie($ssoSecret, $now);
        if ($session === null) {
                chatRespond(401, array('error' => 'Not authenticated'));
        }
        if (!chatOperatorActive($session, chatEventAlias($const), $now)) {
                chatRespond(403, array('error' => 'Forbidden'));
        }
        $body = chatJsonBody();
        $id = isset($body['id']) && is_int($body['id']) ? $body['id'] : 0;
        if ($id <= 0) {
                chatRespond(400, array('error' => 'Invalid message'));
        }
        $data = chatStoreRead($dir, $now);
        if ($data === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        $target = null;
        foreach ($data['messages'] as $message) {
                if ((int) $message['id'] === $id) {
                        $target = $message;
                        break;
                }
        }
        if ($target === null) {
                chatRespond(404, array('error' => 'Message not found'));
        }
        // Service messages (game trophies) are removed at once, without a
        // tombstone; the new epoch makes every client drop them.
        if (!empty($target['system'])) {
                if (!chatStorePurge($dir, $id)) {
                        chatRespond(503, array('error' => 'Chat storage is unavailable'));
                }
                $after = chatStoreRead($dir, $now);
                if ($after === false) {
                        chatRespond(503, array('error' => 'Chat storage is unavailable'));
                }
                chatRespond(200, array(
                        'ok' => true,
                        'id' => $id,
                        'purged' => true,
                        'epoch' => (string) $after['epoch'],
                ));
        }
        if (!chatStoreDelete($dir, $id, (string) $session['name'])) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        chatRespond(200, array(
                'ok' => true,
                'id' => $id,
                'deleted_by' => (string) $session['name'],
        ));
        break;

case 'purge':
        chatRequirePost();
        chatRequireSameOrigin();
        $session = chatSessionFromCookie($ssoSecret, $now);
        if ($session === null) {
                chatRespond(401, array('error' => 'Not authenticated'));
        }
        if (!chatOperatorActive($session, chatEventAlias($const), $now)) {
                chatRespond(403, array('error' => 'Forbidden'));
        }
        $body = chatJsonBody();
        $id = isset($body['id']) && is_int($body['id']) ? $body['id'] : 0;
        if ($id <= 0) {
                chatRespond(400, array('error' => 'Invalid message'));
        }
        $data = chatStoreRead($dir, $now);
        if ($data === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        $target = null;
        foreach ($data['messages'] as $message) {
                if ((int) $message['id'] === $id) {
                        $target = $message;
                        break;
                }
        }
        if ($target === null) {
                chatRespond(404, array('error' => 'Message not found'));
        }
        if (empty($target['deleted'])) {
                chatRespond(400, array('error' => 'Message is not deleted'));
        }
        if (!chatStorePurge($dir, $id)) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        $after = chatStoreRead($dir, $now);
        if ($after === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        chatRespond(200, array(
                'ok' => true,
                'id' => $id,
                'epoch' => (string) $after['epoch'],
        ));
        break;

case 'post':
        chatRequirePost();
        chatRequireSameOrigin();
        $session = chatSessionFromCookie($ssoSecret, $now);
        if ($session === null) {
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
                'system' => false,
        ), $now);
        if ($entry === false) {
                chatRespond(503, array('error' => 'Chat storage is unavailable'));
        }
        // Posting proves presence; a failed presence write must not lose the message.
        chatStorePresenceTouch($dir, $uid, $name, $now, $now, true);
        chatRespond(200, array('message' => $entry));
        break;

default:
        chatRespond(400, array('error' => 'Unknown action'));
}
