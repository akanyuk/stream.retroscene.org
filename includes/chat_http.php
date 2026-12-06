<?php
/**
 * Pure HTTP-boundary helpers for the chat API and its feed protocol.
 *
 * They take explicit inputs (a $_SERVER snapshot and a store result) instead
 * of reading superglobals, so tests/chat_http_test.php can pin the same-origin
 * rule and the history payload without spinning up a web server.
 */

/**
 * Scheme of the request behind $server.
 *
 * A front proxy may leave HTTPS empty inside nginx; "off" also means plain
 * HTTP, every other non-empty value ("on", "1", ...) means HTTPS.
 */
function chatRequestScheme(array $server): string {
    $https = isset($server['HTTPS']) ? (string) $server['HTTPS'] : '';
    return ($https !== '' && strcasecmp($https, 'off') !== 0) ? 'https' : 'http';
}

/**
 * The origin $server was addressed to.
 */
function chatCurrentOrigin(array $server): string {
    $host = isset($server['HTTP_HOST']) ? (string) $server['HTTP_HOST'] : '';
    return chatRequestScheme($server).'://'.$host;
}

/**
 * True only for a request that carries this origin and the XHR marker.
 * A missing Origin is treated as foreign.
 */
function chatIsSameOrigin(array $server): bool {
    $origin = isset($server['HTTP_ORIGIN']) ? (string) $server['HTTP_ORIGIN'] : '';
    $requestedWith = isset($server['HTTP_X_REQUESTED_WITH']) ? (string) $server['HTTP_X_REQUESTED_WITH'] : '';
    if ($origin === '' || strcasecmp($requestedWith, 'XMLHttpRequest') !== 0) {
        return false;
    }
    return strcasecmp($origin, chatCurrentOrigin($server)) === 0;
}

/**
 * Builds the `history` response from a store result.
 *
 * $store is the array returned by chatStoreRead(): ['epoch' => string,
 * 'messages' => [...]]. Messages are limited to ids greater than $afterId,
 * while `deleted` lists every tombstone id regardless of $afterId so clients
 * can learn about deletions of messages they already hold. `epoch` passes
 * through unchanged and lets clients detect a clear. `online` is the already
 * prepared presence list (name, me, since, last_post).
 */
function chatHistoryPayload(array $store, int $afterId, array $online = array(), bool $operator = false): array {
    $messages = array();
    $deleted = array();
    foreach (($store['messages'] ?? array()) as $message) {
        if (!empty($message['deleted'])) {
            $deletedBy = $message['deleted_by'] ?? '';
            $deleted[] = array(
                'id' => (int) $message['id'],
                'by' => is_string($deletedBy) ? $deletedBy : '',
            );
        }
        if ((int) $message['id'] > $afterId) {
            $messages[] = $message;
        }
    }
    return array(
        'enabled' => true,
        'epoch' => (string) ($store['epoch'] ?? ''),
        'messages' => $messages,
        'deleted' => $deleted,
        'online' => array_values($online),
        'operator' => $operator,
    );
}
