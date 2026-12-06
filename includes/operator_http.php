<?php
/**
 * Stream-side client for the events operator-access endpoint.
 *
 * Requests are signed as HMAC-SHA256 over "stream-admin-access\n" . $body with
 * the shared chat SSO secret; the events site verifies that signature. The
 * check never throws: a failed request, a non-200 answer or a malformed body
 * is "unknown" (null), never "operator".
 */

/**
 * Returns the canonical string that the request signature covers.
 */
function operatorCanonical(string $body): string {
    return "stream-admin-access\n" . $body;
}

/**
 * Returns the lowercase hex HMAC-SHA256 signature for $body.
 */
function operatorSign(string $body, string $secret): string {
    return hash_hmac('sha256', operatorCanonical($body), $secret);
}

/**
 * Builds the exact signed body, or null when uid is not usable.
 */
function operatorAccessBody(string $alias, int $uid, int $now): ?string {
    if ($uid <= 0) {
        return null;
    }
    $body = array(
        'action' => 'access',
        'alias' => $alias,
        'uid' => $uid,
        'ts' => $now,
    );
    $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? null : $encoded;
}

/**
 * Returns the events admin-access endpoint for $base.
 */
function operatorAccessUrl(string $base): string {
    return rtrim($base, '/') . '/api/stream/admin-access';
}

/**
 * Validates an events access response, or null when it is unusable.
 */
function operatorAccessPayload($payload): ?bool {
    if (!is_array($payload)) {
        return null;
    }
    if (($payload['ok'] ?? null) !== true) {
        return null;
    }
    if (!array_key_exists('operator', $payload) || !is_bool($payload['operator'])) {
        return null;
    }
    return $payload['operator'];
}

/**
 * Asks events whether $uid manages $alias.
 *
 * Returns true/false when events answered, or null when the check could not be
 * made. The caller must treat null as "not an operator".
 */
function operatorCheckAccess(string $base, string $secret, string $alias, int $uid, int $now): ?bool {
    if ($secret === '' || $uid <= 0 || !preg_match('/^[a-z0-9_-]{1,32}$/D', $alias)) {
        return null;
    }
    $body = operatorAccessBody($alias, $uid, $now);
    if ($body === null) {
        return null;
    }
    $headers = "Content-Type: application/json\r\n"
        . "X-Stream-Signature: " . operatorSign($body, $secret) . "\r\n"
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
    $raw = @file_get_contents(operatorAccessUrl($base), false, $context);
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
    if ($status !== 200) {
        return null;
    }
    $decoded = json_decode($raw, true);
    return operatorAccessPayload($decoded);
}
