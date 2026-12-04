<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

/**
 * Live-voting API for the stream frontend.
 *
 *   GET  /api/voting               cached public state and the viewer
 *   GET  /api/voting?action=mine   the viewer's own votes
 *   POST /api/voting?action=vote   record or clear one vote
 *
 * Public state is cached for 2 s with a 30 s stale grace; per-user votes are
 * never cached. The events site owns the event, works and votes, and
 * authenticates every server-to-server call by HMAC over the raw body, so the
 * shared secret stays in this process. Viewer identity comes only from the
 * signed stream_chat cookie.
 */

$const = include __DIR__ . '/../const.php';

// The shared SSO secret is not part of $const; read it from the same config
// file const.php uses, so the STREAM_CONFIG test hook applies to both.
$configFile = getenv('STREAM_CONFIG') ?: dirname(__DIR__, 2) . '/site-config.php';
$siteConfig = is_file($configFile) ? @include $configFile : array();
if (!is_array($siteConfig)) {
    $siteConfig = array();
}
$ssoSecret = isset($siteConfig['chatSsoSecret']) && is_string($siteConfig['chatSsoSecret'])
    ? $siteConfig['chatSsoSecret']
    : '';

require_once __DIR__ . '/../voting_http.php';
require_once __DIR__ . '/../voting_store.php';
require_once __DIR__ . '/../chat_token.php';
require_once __DIR__ . '/../chat_http.php';

const VOTING_COOKIE = 'stream_chat';
const VOTING_MAX_BODY = 8192;

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Vary: Cookie');

/**
 * Sends one JSON response and ends the request.
 */
function votingRespond(int $status, array $payload): never {
    http_response_code($status);
    $json = json_encode(
        $payload,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    echo $json === false ? '{"error":"Unavailable"}' : $json;
    exit;
}

/**
 * Sends a generic error response.
 */
function votingFail(int $status, string $error): never {
    votingRespond($status, array('error' => $error));
}

/**
 * Upper-case request method; GET when the server did not provide one.
 */
function votingMethod(): string {
    return isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
}

/**
 * POSTs one signed body to the events endpoint.
 *
 * Returns ['status' => int, 'data' => decoded JSON] or null when the request
 * could not be made at all. A non-200 response is returned, not thrown, so the
 * caller can map a rejected vote differently from an unavailable upstream.
 */
function votingPostEvents(string $url, string $body, string $secret): ?array {
    $headers = "Content-Type: application/json\r\n"
        . "X-Stream-Signature: " . votingSign($body, $secret) . "\r\n"
        . "Content-Length: " . strlen($body) . "\r\n";
    $context = stream_context_create(array(
        'http' => array(
            'method' => 'POST',
            'header' => $headers,
            'content' => $body,
            'timeout' => 3,
            'ignore_errors' => true,
        ),
    ));
    $raw = @file_get_contents($url, false, $context);
    if (!is_string($raw)) {
        return null;
    }
    $status = 0;
    // PHP 8.5 deprecates the locally scoped $http_response_header variable.
    $responseHeaders = http_get_last_response_headers();
    if (is_array($responseHeaders)) {
        foreach ($responseHeaders as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})\b#', (string) $line, $match) === 1) {
                $status = (int) $match[1];
            }
        }
    }
    return array('status' => $status, 'data' => json_decode($raw, true));
}

/**
 * Reads at most VOTING_MAX_BODY bytes of the request body as a JSON object.
 *
 * Returns null when the body is missing, oversized or not a JSON object.
 */
function votingJsonBody(): ?array {
    $length = isset($_SERVER['CONTENT_LENGTH']) ? (int) $_SERVER['CONTENT_LENGTH'] : 0;
    if ($length > VOTING_MAX_BODY) {
        return null;
    }
    $raw = @file_get_contents('php://input', false, null, 0, VOTING_MAX_BODY + 1);
    if (!is_string($raw) || $raw === '' || strlen($raw) > VOTING_MAX_BODY) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : null;
}

// The kill switch answers before any identity or upstream work.
if (empty($const['votingEnabled']) || $ssoSecret === '') {
    votingRespond(503, array('enabled' => false));
}

$now = time();
$cookie = isset($_COOKIE[VOTING_COOKIE]) && is_string($_COOKIE[VOTING_COOKIE])
    ? $_COOKIE[VOTING_COOKIE]
    : '';
$claims = $cookie !== '' ? chatCookieDecode($cookie, $ssoSecret, $now) : null;
$uid = $claims !== null && isset($claims['uid']) ? (int) $claims['uid'] : 0;
$user = null;
if ($claims !== null && $uid > 0 && isset($claims['name']) && is_string($claims['name']) && $claims['name'] !== '') {
    $user = array('name' => $claims['name']);
} else {
    $uid = 0;
}

$eventsBase = getenv('VOTING_EVENTS_URL');
if (!is_string($eventsBase) || $eventsBase === '') {
    $eventsBase = isset($const['chatEventsUrl']) ? (string) $const['chatEventsUrl'] : '';
}
$eventsUrl = votingEventsUrl($eventsBase);
$alias = isset($const['votingEventAlias']) && is_string($const['votingEventAlias'])
    ? $const['votingEventAlias']
    : '';

$action = isset($_GET['action']) && is_string($_GET['action']) ? $_GET['action'] : '';
$method = votingMethod();

if ($method !== 'GET' && $method !== 'POST') {
    header('Allow: GET, POST');
    votingFail(405, 'Method not allowed');
}

switch ($action) {
case '':
    if ($method !== 'GET') {
        header('Allow: GET');
        votingFail(405, 'Method not allowed');
    }
    $fetch = function () use ($alias, $now, $eventsUrl, $ssoSecret) {
        $body = votingRequestBody('state', $alias, 0, $now);
        if ($body === null) {
            return null;
        }
        $result = votingPostEvents($eventsUrl, $body, $ssoSecret);
        if ($result === null || $result['status'] !== 200) {
            error_log('live voting upstream failed: '.($result === null ? 'no response' : 'status '.$result['status']).' url='.$eventsUrl);
            return null;
        }
        return votingStatePayload($result['data']);
    };
    $cached = votingStateCached(votingStateDir(), $alias, 2, 30, $now, $fetch);
    if ($cached === null) {
        votingRespond(200, array(
            'enabled' => true,
            'open' => false,
            'stale' => false,
            'user' => $user,
            'state' => null,
        ));
    }
    votingRespond(200, array(
        'enabled' => true,
        'open' => !empty($cached['state']['open']),
        'stale' => !empty($cached['stale']),
        'user' => $user,
        'state' => $cached['state'],
    ));

case 'mine':
    if ($method !== 'GET') {
        header('Allow: GET');
        votingFail(405, 'Method not allowed');
    }
    if ($user === null || $uid <= 0) {
        votingFail(401, 'Not authenticated');
    }
    $body = votingRequestBody('myVotes', $alias, $uid, $now);
    if ($body === null) {
        votingFail(503, 'Voting unavailable');
    }
    $result = votingPostEvents($eventsUrl, $body, $ssoSecret);
    if ($result === null || $result['status'] !== 200) {
        votingFail(503, 'Voting unavailable');
    }
    $voted = votingVotesPayload($result['data']);
    if ($voted === null) {
        votingFail(503, 'Voting unavailable');
    }
    votingRespond(200, array('ok' => true, 'voted' => (object) $voted));

case 'vote':
    if ($method !== 'POST') {
        header('Allow: POST');
        votingFail(405, 'Method not allowed');
    }
    if (!chatIsSameOrigin($_SERVER)) {
        votingFail(403, 'Forbidden');
    }
    if ($user === null || $uid <= 0) {
        votingFail(401, 'Not authenticated');
    }
    $input = votingJsonBody();
    if ($input === null) {
        votingFail(400, 'Invalid request');
    }
    $workID = isset($input['workID']) ? $input['workID'] : null;
    if (is_string($workID) && ctype_digit($workID)) {
        $workID = (int) $workID;
    }
    if (!is_int($workID) || $workID <= 0) {
        votingFail(400, 'Invalid request');
    }
    $vote = isset($input['vote']) ? $input['vote'] : null;
    if (!is_int($vote) || $vote < 0) {
        votingFail(400, 'Invalid request');
    }
    $clientIp = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
        ? $_SERVER['REMOTE_ADDR']
        : '';
    $userAgent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])
        ? $_SERVER['HTTP_USER_AGENT']
        : '';
    $body = votingRequestBody('vote', $alias, $uid, $now, array(
        'workID' => $workID,
        'vote' => $vote,
        'client_ip' => $clientIp,
        'user_agent' => $userAgent,
    ));
    if ($body === null) {
        votingFail(503, 'Voting unavailable');
    }
    $result = votingPostEvents($eventsUrl, $body, $ssoSecret);
    if ($result === null) {
        votingFail(503, 'Voting unavailable');
    }
    if ($result['status'] !== 200) {
        // The events site rejects an invalid or stale vote with 400; anything
        // else (signature, account, event or storage failure) is unavailable.
        if ($result['status'] === 400) {
            votingFail(400, 'Vote rejected');
        }
        votingFail(503, 'Voting unavailable');
    }
    $voted = votingVotesPayload($result['data']);
    if ($voted === null) {
        votingFail(503, 'Voting unavailable');
    }
    votingRespond(200, array('ok' => true, 'voted' => (object) $voted));

default:
    votingFail(400, 'Unknown action');
}
