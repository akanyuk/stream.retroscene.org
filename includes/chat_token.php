<?php
/**
 * Chat SSO tokens and cookie helpers.
 *
 * The events site signs a compact JWT-like token
 * base64url(header) . '.' . base64url(claims) . '.' . base64url(HMAC-SHA256)
 * with the shared `chatSsoSecret`; this site verifies it. The chat session
 * cookie uses the same secret over base64url(json) . '.' . base64url(HMAC).
 */

/**
 * Encodes $data as base64url (base64 without padding, URL-safe alphabet).
 */
function chatJwtBase64Url(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Decodes base64url $data, or returns null when it is not valid base64.
 */
function chatJwtBase64UrlDecode(string $data): ?string {
    $remainder = strlen($data) % 4;
    if ($remainder !== 0) {
        $data .= str_repeat('=', 4 - $remainder);
    }
    $decoded = base64_decode(strtr($data, '-_', '+/'), true);
    return $decoded === false ? null : $decoded;
}

/**
 * Signs $claims into a compact token with $secret (used by tests and fixtures).
 */
function chatJwtSign(array $claims, string $secret): string {
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $header = chatJwtBase64Url(json_encode(['alg' => 'HS256', 'typ' => 'JWT'], $flags));
    $payload = chatJwtBase64Url(json_encode($claims, $flags));
    $signature = chatJwtBase64Url(hash_hmac('sha256', "$header.$payload", $secret, true));
    return "$header.$payload.$signature";
}

/**
 * Returns the claims of a token issued by $issuer for $audience, or null when
 * it is malformed, signed with another secret, from another issuer/audience,
 * or expired at $now (`exp <= $now`).
 */
function chatJwtVerify(string $token, string $secret, string $issuer, string $audience, int $now): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 3) {
        return null;
    }
    [$header, $payload, $signature] = $parts;

    $expected = chatJwtBase64Url(hash_hmac('sha256', "$header.$payload", $secret, true));
    if (!hash_equals($expected, $signature)) {
        return null;
    }

    $json = chatJwtBase64UrlDecode($payload);
    if ($json === null) {
        return null;
    }
    $claims = json_decode($json, true);
    if (!is_array($claims)) {
        return null;
    }
    if (!isset($claims['iss']) || $claims['iss'] !== $issuer) {
        return null;
    }
    if (!isset($claims['aud']) || $claims['aud'] !== $audience) {
        return null;
    }
    if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int) $claims['exp'] <= $now) {
        return null;
    }
    return $claims;
}

/**
 * Whether $session carries a live operator grant for $alias at $now.
 *
 * `op` selects the operator mode, `op_alias` binds the grant to the event that
 * was checked, and `op_exp` bounds its life. A missing, malformed or expired
 * claim is never an operator.
 */
function chatOperatorActive(array $session, string $alias, int $now): bool {
    if (empty($session['op']) || !isset($session['op_alias']) || !is_string($session['op_alias'])) {
        return false;
    }
    if (!isset($session['op_exp']) || !is_int($session['op_exp'])) {
        return false;
    }
    if ($session['op_alias'] !== $alias) {
        return false;
    }
    return $session['op_exp'] > $now;
}

/**
 * Encodes chat session $claims into a signed cookie value.
 */
function chatCookieEncode(array $claims, string $secret): string {
    $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    $payload = chatJwtBase64Url(json_encode($claims, $flags));
    $signature = chatJwtBase64Url(hash_hmac('sha256', $payload, $secret, true));
    return "$payload.$signature";
}

/**
 * Returns the claims of a valid cookie value, or null when it is malformed,
 * signed with another secret, expired at $now, or missing a numeric uid or a
 * string name.
 */
function chatCookieDecode(string $value, string $secret, int $now): ?array {
    $parts = explode('.', $value);
    if (count($parts) !== 2) {
        return null;
    }
    [$payload, $signature] = $parts;

    $expected = chatJwtBase64Url(hash_hmac('sha256', $payload, $secret, true));
    if (!hash_equals($expected, $signature)) {
        return null;
    }

    $json = chatJwtBase64UrlDecode($payload);
    if ($json === null) {
        return null;
    }
    $claims = json_decode($json, true);
    if (!is_array($claims)) {
        return null;
    }
    if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int) $claims['exp'] <= $now) {
        return null;
    }
    if (!isset($claims['uid']) || !is_numeric($claims['uid'])) {
        return null;
    }
    if (!isset($claims['name']) || !is_string($claims['name'])) {
        return null;
    }
    return $claims;
}
