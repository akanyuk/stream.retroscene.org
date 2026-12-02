<?php
/**
 * Signed run tokens for the offline ZEPPELIN RUN game.
 *
 * A run token proves that a run was started by the API and lets the API
 * measure how long it lasted. Tokens are compact
 * base64url(json) . '.' . base64url(HMAC-SHA256) strings whose claims are
 * uid, start and nonce.
 *
 * The HMAC key lives next to the boards in <dir>/secret, is created on first
 * use from 32 random bytes (64 hex characters) and is readable only by the
 * owner. Every function fails closed (null/false) when the key is unavailable.
 */

const GAME_RUN_TTL = 1800;
const GAME_STARTS_PER_HOUR = 60;
const GAME_SUBMITS_PER_MINUTE = 20;

/**
 * Reads the HMAC key from <dir>/secret, publishing it atomically when missing.
 *
 * The key is first written to an owner-only temporary file in $dir and then
 * linked to <dir>/secret, which fails instead of replacing a key that another
 * request published in the meantime. The temporary file is always removed.
 *
 * Returns the 64-character hex key, or null when it cannot be read or
 * written.
 */
function gameTokenSecret(string $dir): ?string {
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return null;
    }
    $path = $dir . '/secret';
    if (!file_exists($path)) {
        $published = gameTokenPublishSecret($dir, $path);
        if ($published !== null) {
            return $published;
        }
        // Another request won the race (or publishing failed): read its key.
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw)) {
        return null;
    }
    $secret = trim($raw);
    return preg_match('/^[0-9a-f]{64}$/', $secret) === 1 ? $secret : null;
}

/**
 * Writes a fresh key to a 0600 temporary file and links it to $path.
 *
 * Returns the key when this call published it, null when another request
 * already did or the file could not be published. The temporary file is
 * removed in every case.
 */
function gameTokenPublishSecret(string $dir, string $path): ?string {
    try {
        $secret = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        return null;
    }
    $tmp = @tempnam($dir, 'secret');
    if ($tmp === false) {
        return null;
    }
    $written = @file_put_contents($tmp, $secret) === strlen($secret);
    if ($written) {
        @chmod($tmp, 0600);
    }
    $linked = $written && @link($tmp, $path);
    @unlink($tmp);
    return $linked ? $secret : null;
}

/**
 * Issues a run token for $uid at $now; null when the key is unavailable.
 */
function gameTokenIssue(string $dir, int $uid, int $now): ?string {
    $secret = gameTokenSecret($dir);
    if ($secret === null) {
        return null;
    }
    try {
        $nonce = bin2hex(random_bytes(16));
    } catch (Throwable $e) {
        return null;
    }
    $json = json_encode(
        ['uid' => $uid, 'start' => $now, 'nonce' => $nonce],
        JSON_UNESCAPED_SLASHES
    );
    if ($json === false) {
        return null;
    }
    $payload = gameTokenBase64UrlEncode($json);
    $signature = gameTokenBase64UrlEncode(hash_hmac('sha256', $payload, $secret, true));
    return $payload . '.' . $signature;
}

/**
 * Validates $token and returns its claims, or null when anything is off.
 *
 * Rejects a malformed token, a bad signature, malformed JSON, a non-numeric
 * or missing uid/start/nonce, a uid mismatch, a start in the future and a
 * token older than GAME_RUN_TTL seconds.
 */
function gameTokenVerify(string $token, string $secret, int $uid, int $now): ?array {
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    $payload = gameTokenBase64UrlDecode($parts[0]);
    $provided = gameTokenBase64UrlDecode($parts[1]);
    if ($payload === false || $provided === false) {
        return null;
    }
    $expected = hash_hmac('sha256', $parts[0], $secret, true);
    if (!hash_equals($expected, $provided)) {
        return null;
    }
    $claims = json_decode($payload, true);
    if (!is_array($claims)) {
        return null;
    }
    if (!isset($claims['uid'], $claims['start'], $claims['nonce'])) {
        return null;
    }
    if (!is_numeric($claims['uid']) || !is_numeric($claims['start'])) {
        return null;
    }
    if (!is_string($claims['nonce']) || $claims['nonce'] === '') {
        return null;
    }
    $tokenUid = (int)$claims['uid'];
    $start = (int)$claims['start'];
    if ($tokenUid !== $uid) {
        return null;
    }
    if ($start > $now) {
        return null;
    }
    if ($now - $start > GAME_RUN_TTL) {
        return null;
    }
    return ['uid' => $tokenUid, 'start' => $start, 'nonce' => $claims['nonce']];
}

/**
 * Unpadded base64url encoding of $data.
 */
function gameTokenBase64UrlEncode(string $data): string {
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

/**
 * Decodes an unpadded base64url string; false when it is not canonical.
 */
function gameTokenBase64UrlDecode(string $data): string|false {
    if (preg_match('/^[A-Za-z0-9_-]*$/', $data) !== 1) {
        return false;
    }
    $padded = strtr($data, '-_', '+/');
    $remainder = strlen($padded) % 4;
    if ($remainder === 1) {
        return false;
    }
    if ($remainder > 0) {
        $padded .= str_repeat('=', 4 - $remainder);
    }
    return base64_decode($padded, true);
}
