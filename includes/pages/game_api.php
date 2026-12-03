<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

/**
 * JSON API for the offline ZEPPELIN RUN leaderboard.
 *
 *   GET  ?action=boards  public today/all-time boards, optional signed-in user
 *   POST ?action=start   issue a signed run token for a chat session
 *   POST ?action=finish  record a finished run and announce it in chat
 *
 * Board state lives in gameStoreDir(); identity comes only from the signed
 * stream_chat cookie. Everything fails closed: unreadable storage answers 503,
 * a missing or tampered session answers 401, and writes require both this
 * origin and the XHR marker.
 */

$const = include __DIR__ . '/../const.php';
$siteConfig = @include dirname(__DIR__, 2) . '/site-config.php';
if (!is_array($siteConfig)) {
    $siteConfig = array();
}

require_once __DIR__ . '/../chat_token.php';
require_once __DIR__ . '/../chat_http.php';
require_once __DIR__ . '/../chat_store.php';
require_once __DIR__ . '/../game_http.php';
require_once __DIR__ . '/../game_token.php';
require_once __DIR__ . '/../game_store.php';

const GAME_API_BODY_LIMIT = 65536;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/**
 * Sends one JSON response and ends the request.
 */
function gameApiRespond(int $status, array $body): never {
    http_response_code($status);
    $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    echo $json === false ? '{"ok":false,"error":"Storage unavailable"}' : $json;
    exit;
}

/**
 * Sends an error response with the given generic client message.
 */
function gameApiFail(int $status, string $error): never {
    gameApiRespond($status, array('ok' => false, 'error' => $error));
}

/**
 * True when the request used $expected as its method.
 */
function gameApiMethod(string $expected): bool {
    $method = isset($_SERVER['REQUEST_METHOD']) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
    return strtoupper($method) === $expected;
}

/**
 * Appends a rejection to the audit log, never leaking secrets or user text.
 */
function gameApiAudit(string $dir, int $now, string $reason, int $uid = 0): void {
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
        ? preg_replace('/[^0-9a-fA-F:.]/', '', $_SERVER['REMOTE_ADDR'])
        : '';
    // Bound unauthenticated origin/session failures so a single client cannot
    // flood the audit log before authenticating.
    if (!gameStoreRateAllowed($dir, 'audit', hash('sha256', 'audit|'.$ip), 30, 60, $now)) {
        return;
    }
    gameStoreAudit($dir, 'api '.$reason.' ip='.$ip.' uid='.$uid, $now);
}

/**
 * Resolves the signed-in chat session, or null.
 */
function gameApiSession(string $cookie, string $secret, int $now): ?array {
    if ($cookie === '' || $secret === '') {
        return null;
    }
    $claims = chatCookieDecode($cookie, $secret, $now);
    if ($claims === null) {
        return null;
    }
    $name = gameCleanName($claims['name']);
    if ($name === null) {
        return null;
    }
    return array('uid' => (int) $claims['uid'], 'name' => $name);
}

/**
 * Reads and decodes the request body, or null when it is missing, too large
 * or not a JSON object.
 */
function gameApiJsonBody(int $limit): ?array {
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($length > $limit) {
        return null;
    }
    $raw = @file_get_contents('php://input', false, null, 0, $limit + 1);
    if (!is_string($raw) || strlen($raw) > $limit || $raw === '') {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

/**
 * Builds the public `boards` payload from loaded rows.
 */
function gameApiBoards(array $today, array $alltime, int $now, string $tz, ?array $user, ?array $me, bool $saving): array {
    return array(
        'ok' => true,
        'today' => array(
            'date' => gameDayKey($now, $tz),
            'scores' => gamePublicBoard($today),
        ),
        'alltime' => array(
            'scores' => gamePublicBoard($alltime),
        ),
        'user' => $user,
        'me' => $me,
        'saving' => $saving,
    );
}

$gameTitle = isset($const['gameTitle']) && is_string($const['gameTitle']) && $const['gameTitle'] !== ''
    ? $const['gameTitle']
    : 'ZEPPELIN RUN';
$tz = isset($const['gameDayTimezone']) && is_string($const['gameDayTimezone'])
    ? $const['gameDayTimezone']
    : GAME_DAY_TZ_DEFAULT;
$chatEnabled = !empty($const['chatEnabled']);
$ssoSecret = isset($siteConfig['chatSsoSecret']) && is_string($siteConfig['chatSsoSecret'])
    ? $siteConfig['chatSsoSecret']
    : '';
$saving = $chatEnabled && $ssoSecret !== '';
$dir = gameStoreDir();
$now = time();
$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$cookie = isset($_COOKIE['stream_chat']) && is_string($_COOKIE['stream_chat'])
    ? $_COOKIE['stream_chat']
    : '';

if ($action === 'boards') {
    if (!gameApiMethod('GET')) {
        header('Allow: GET');
        gameApiFail(405, 'Method not allowed');
    }
    $today = gameStoreRead($dir, 'today', $now, $tz);
    $alltime = gameStoreRead($dir, 'alltime', $now, $tz);
    if ($today === false || $alltime === false) {
        gameApiAudit($dir, $now, 'boards storage');
        gameApiFail(503, 'Storage unavailable');
    }
    $user = null;
    $me = null;
    if ($saving) {
        $session = gameApiSession($cookie, $ssoSecret, $now);
        if ($session !== null) {
            $user = array('name' => $session['name']);
            $me = array(
                'today' => gameUserBoard($today, $session['uid']),
                'alltime' => gameUserBoard($alltime, $session['uid']),
            );
        }
    }
    gameStorePrune($dir, $now, $tz);
    gameApiRespond(200, gameApiBoards($today, $alltime, $now, $tz, $user, $me, $saving));
}

if ($action === 'start') {
    if (!gameApiMethod('POST')) {
        header('Allow: POST');
        gameApiFail(405, 'Method not allowed');
    }
    if (!chatIsSameOrigin($_SERVER)) {
        gameApiAudit($dir, $now, 'start origin');
        gameApiFail(403, 'Forbidden');
    }
    if (!$saving) {
        gameApiFail(503, 'Saving is disabled');
    }
    $session = gameApiSession($cookie, $ssoSecret, $now);
    if ($session === null) {
        gameApiAudit($dir, $now, 'start session');
        gameApiFail(401, 'Not authenticated');
    }
    if (!gameStoreRateAllowed($dir, 'start', (string) $session['uid'], GAME_STARTS_PER_HOUR, 3600, $now)) {
        gameApiAudit($dir, $now, 'start rate', $session['uid']);
        gameApiFail(429, 'Too many requests');
    }
    $token = gameTokenIssue($dir, $session['uid'], $now);
    if ($token === null) {
        gameApiAudit($dir, $now, 'start storage', $session['uid']);
        gameApiFail(503, 'Storage unavailable');
    }
    gameApiRespond(200, array('ok' => true, 'token' => $token));
}

if ($action === 'finish') {
    if (!gameApiMethod('POST')) {
        header('Allow: POST');
        gameApiFail(405, 'Method not allowed');
    }
    if (!chatIsSameOrigin($_SERVER)) {
        gameApiAudit($dir, $now, 'finish origin');
        gameApiFail(403, 'Forbidden');
    }
    if (!$saving) {
        gameApiFail(503, 'Saving is disabled');
    }
    $session = gameApiSession($cookie, $ssoSecret, $now);
    if ($session === null) {
        gameApiAudit($dir, $now, 'finish session');
        gameApiFail(401, 'Not authenticated');
    }
    $body = gameApiJsonBody(GAME_API_BODY_LIMIT);
    if ($body === null || !isset($body['token'], $body['score'])
        || !is_string($body['token']) || $body['token'] === ''
        || !is_int($body['score'])) {
        gameApiAudit($dir, $now, 'finish body', $session['uid']);
        gameApiFail(400, 'Invalid request');
    }
    $gameSecret = gameTokenSecret($dir);
    if ($gameSecret === null) {
        gameApiAudit($dir, $now, 'finish storage', $session['uid']);
        gameApiFail(503, 'Storage unavailable');
    }
    $claims = gameTokenVerify($body['token'], $gameSecret, $session['uid'], $now);
    if ($claims === null) {
        gameApiAudit($dir, $now, 'finish token', $session['uid']);
        gameApiFail(400, 'Invalid request');
    }
    if (!gameScoreAllowed($body['score'], $now - (int) $claims['start'])) {
        gameApiAudit($dir, $now, 'finish score', $session['uid']);
        gameApiFail(400, 'Invalid request');
    }
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
        ? $_SERVER['REMOTE_ADDR']
        : '';
    $ipKey = hash('sha256', $gameSecret.'|'.$ip);
    if (!gameStoreRateAllowed($dir, 'submit', $ipKey, GAME_SUBMITS_PER_MINUTE, 60, $now)) {
        gameApiAudit($dir, $now, 'finish rate', $session['uid']);
        gameApiFail(429, 'Too many requests');
    }
    if (gameStoreConsumeRun($dir, $body['token'], $session['uid'], $now, $gameSecret) === false) {
        gameApiAudit($dir, $now, 'finish replay', $session['uid']);
        gameApiFail(400, 'Invalid request');
    }
    $result = gameStoreSubmit($dir, $session['uid'], $session['name'], $body['score'], $now, $tz);
    if ($result === false) {
        gameApiAudit($dir, $now, 'finish submit', $session['uid']);
        gameApiFail(503, 'Storage unavailable');
    }
    $text = gameAnnouncementText($session['name'], $body['score'], $result);
    if ($text !== null && $saving && getenv('GAME_SKIP_ANNOUNCE') !== '1') {
        try {
            chatStoreAppend(chatStoreDir(), array(
                'uid' => 0,
                'name' => gameSystemAuthor($gameTitle),
                'text' => $text,
                'posted' => $now,
                'deleted' => false,
                'system' => true,
                'accent' => gameAnnouncementTone($result),
            ), $now);
        } catch (Throwable $e) {
            // A lost announcement never loses the saved score.
        }
    }
    gameStorePrune($dir, $now, $tz);
    $today = gameStoreRead($dir, 'today', $now, $tz);
    $alltime = gameStoreRead($dir, 'alltime', $now, $tz);
    if ($today === false || $alltime === false) {
        gameApiAudit($dir, $now, 'finish boards', $session['uid']);
        gameApiFail(503, 'Storage unavailable');
    }
    gameApiRespond(200, array(
        'ok' => true,
        'ranks' => array(
            'today' => $result['today']['rank'],
            'alltime' => $result['alltime']['rank'],
        ),
        'improved' => array(
            'today' => (bool) $result['today']['improved'],
            'alltime' => (bool) $result['alltime']['improved'],
        ),
        'me' => array(
            'today' => gameUserBoard($today, $session['uid']),
            'alltime' => gameUserBoard($alltime, $session['uid']),
        ),
        'boards' => array(
            'today' => array(
                'date' => gameDayKey($now, $tz),
                'scores' => gamePublicBoard($today),
            ),
            'alltime' => array(
                'scores' => gamePublicBoard($alltime),
            ),
        ),
    ));
}

gameApiFail(400, 'Invalid request');
