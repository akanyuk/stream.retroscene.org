<?php
/**
 * JSONL chat store.
 *
 * State lives above the document root in <repo>/var/chat:
 *   messages.jsonl  one message record per line, append-only until compacted
 *   state.json      {"next_id":N,"epoch":"<32 hex>"}
 *   rate.json       {"<uid>":[<unix timestamp>, ...]}
 *   chat.lock       flock() target for writers
 *
 * Readers never lock: writers always replace whole files through a temporary
 * file and rename(), so a reader sees either the old or the new version.
 */

const CHAT_RETENTION_SECONDS = 86400;
const CHAT_MAX_MESSAGES = 5000;
const CHAT_MAX_LENGTH = 1000;
const CHAT_RATE_INTERVAL = 2;
const CHAT_RATE_WINDOW = 30;
const CHAT_RATE_MAX = 10;

/**
 * Absolute path of the chat store directory (above the document root).
 */
function chatStoreDir(): string {
    return dirname(dirname(__DIR__)) . '/var/chat';
}

/**
 * Reads the message log, dropping expired records and capping the result.
 *
 * Returns ['epoch' => string, 'messages' => [...]], ordered by id ascending.
 * A missing store yields an empty epoch and no messages.
 */
function chatStoreRead(string $dir, int $now): array {
    $state = chatStoreLoadState($dir);
    $messages = chatStoreLoadMessages($dir);
    $messages = chatStoreApplyRetention($messages, $now);
    chatStoreSortMessages($messages);
    if (count($messages) > CHAT_MAX_MESSAGES) {
        $messages = array_slice($messages, -CHAT_MAX_MESSAGES);
    }
    return [
        'epoch' => $state === null ? '' : $state['epoch'],
        'messages' => $messages,
    ];
}

/**
 * Appends one record and returns it with the assigned id.
 */
function chatStoreAppend(string $dir, array $record, int $now): array {
    chatStoreEnsureDir($dir);
    $lock = chatStoreLock($dir);
    $messages = chatStoreLoadMessages($dir);
    $state = chatStoreLoadState($dir);
    if ($state === null) {
        $nextId = 1;
        foreach ($messages as $message) {
            $nextId = max($nextId, $message['id'] + 1);
        }
        $state = ['next_id' => $nextId, 'epoch' => chatStoreNewEpoch()];
    }

    $entry = [
        'id' => (int)$state['next_id'],
        'uid' => (int)($record['uid'] ?? 0),
        'name' => (string)($record['name'] ?? ''),
        'text' => (string)($record['text'] ?? ''),
        'posted' => (int)($record['posted'] ?? $now),
        'deleted' => !empty($record['deleted']),
    ];
    // Reserve the id before the message write so a crash can only skip an id,
    // never duplicate one.
    $state['next_id'] = $entry['id'] + 1;
    chatStoreWriteAtomic($dir . '/state.json', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

    $messages[] = $entry;
    $messages = chatStoreApplyRetention($messages, $now);
    if (count($messages) > CHAT_MAX_MESSAGES) {
        $messages = array_slice($messages, -CHAT_MAX_MESSAGES);
    }
    chatStoreSortMessages($messages);
    chatStoreWriteMessages($dir, $messages);

    chatStoreUnlock($lock);
    return $entry;
}

/**
 * Marks one message as deleted (tombstone) and blanks its text.
 *
 * Returns false when the id is not present.
 */
function chatStoreDelete(string $dir, int $id): bool {
    if (!is_dir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    $messages = chatStoreLoadMessages($dir);
    $found = false;
    foreach ($messages as $index => $message) {
        if ($message['id'] === $id) {
            $messages[$index]['deleted'] = true;
            $messages[$index]['text'] = '';
            $found = true;
        }
    }
    if ($found) {
        chatStoreSortMessages($messages);
        chatStoreWriteMessages($dir, $messages);
    }
    chatStoreUnlock($lock);
    return $found;
}

/**
 * Deletes every message and starts a new epoch; the id sequence continues.
 */
function chatStoreClear(string $dir): bool {
    chatStoreEnsureDir($dir);
    $lock = chatStoreLock($dir);
    $messages = chatStoreLoadMessages($dir);
    $state = chatStoreLoadState($dir);
    if ($state === null) {
        $nextId = 1;
        foreach ($messages as $message) {
            $nextId = max($nextId, $message['id'] + 1);
        }
        $state = ['next_id' => $nextId, 'epoch' => chatStoreNewEpoch()];
    }
    $state['epoch'] = chatStoreNewEpoch();
    chatStoreWriteAtomic($dir . '/state.json', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    chatStoreWriteAtomic($dir . '/messages.jsonl', '');
    chatStoreUnlock($lock);
    return true;
}

/**
 * Returns true when $uid may post at $now, recording the accepted attempt.
 *
 * At most one post per CHAT_RATE_INTERVAL seconds and at most CHAT_RATE_MAX
 * posts per CHAT_RATE_WINDOW seconds.
 */
function chatStoreRateAllowed(string $dir, int $uid, int $now): bool {
    chatStoreEnsureDir($dir);
    $lock = chatStoreLock($dir);
    $rate = chatStoreLoadJson($dir . '/rate.json');
    $kept = [];
    foreach ($rate as $key => $timestamps) {
        if (!is_array($timestamps)) {
            continue;
        }
        $pruned = [];
        foreach ($timestamps as $timestamp) {
            if (is_numeric($timestamp) && (int)$timestamp > $now - CHAT_RATE_WINDOW) {
                $pruned[] = (int)$timestamp;
            }
        }
        if ($pruned !== []) {
            $kept[(string)$key] = $pruned;
        }
    }

    $mine = $kept[(string)$uid] ?? [];
    $allowed = count($mine) < CHAT_RATE_MAX;
    if ($allowed) {
        foreach ($mine as $timestamp) {
            if ($timestamp > $now - CHAT_RATE_INTERVAL) {
                $allowed = false;
                break;
            }
        }
    }
    if ($allowed) {
        $mine[] = $now;
        $kept[(string)$uid] = $mine;
    }
    chatStoreWriteAtomic($dir . '/rate.json', json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    chatStoreUnlock($lock);
    return $allowed;
}

/**
 * Creates the store directory when it does not exist yet.
 */
function chatStoreEnsureDir(string $dir): bool {
    if (is_dir($dir)) {
        return true;
    }
    return mkdir($dir, 0775, true) || is_dir($dir);
}

/**
 * Takes the exclusive writer lock; returns the handle (or null on failure).
 */
function chatStoreLock(string $dir) {
    $handle = @fopen($dir . '/chat.lock', 'c');
    if ($handle === false) {
        return null;
    }
    if (!flock($handle, LOCK_EX)) {
        fclose($handle);
        return null;
    }
    return $handle;
}

/**
 * Releases a handle returned by chatStoreLock().
 */
function chatStoreUnlock($handle): void {
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Reads state.json, returning null when it is missing or invalid.
 */
function chatStoreLoadState(string $dir): ?array {
    $state = chatStoreLoadJson($dir . '/state.json');
    if (!is_array($state) || !isset($state['next_id'], $state['epoch'])) {
        return null;
    }
    if (!is_numeric($state['next_id']) || !is_string($state['epoch']) || $state['epoch'] === '') {
        return null;
    }
    return ['next_id' => (int)$state['next_id'], 'epoch' => $state['epoch']];
}

/**
 * Decodes a JSON file to an array, or returns [] when absent/invalid.
 */
function chatStoreLoadJson(string $path): array {
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : [];
}

/**
 * Reads messages.jsonl, skipping blank and malformed lines, sorted by id.
 */
function chatStoreLoadMessages(string $dir): array {
    $path = $dir . '/messages.jsonl';
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') {
        return [];
    }
    $messages = [];
    foreach (preg_split('/\r\n|\n|\r/', $raw) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $record = json_decode($line, true);
        if (!is_array($record)) {
            continue;
        }
        if (!isset($record['id'], $record['uid'], $record['name'], $record['text'], $record['posted'])) {
            continue;
        }
        if (!is_numeric($record['id']) || !is_numeric($record['uid']) || !is_numeric($record['posted'])) {
            continue;
        }
        if (!is_string($record['name']) || !is_string($record['text'])) {
            continue;
        }
        $messages[] = [
            'id' => (int)$record['id'],
            'uid' => (int)$record['uid'],
            'name' => $record['name'],
            'text' => $record['text'],
            'posted' => (int)$record['posted'],
            'deleted' => !empty($record['deleted']),
        ];
    }
    chatStoreSortMessages($messages);
    return $messages;
}

/**
 * Keeps only records inside the retention window.
 */
function chatStoreApplyRetention(array $messages, int $now): array {
    $cutoff = $now - CHAT_RETENTION_SECONDS;
    $kept = [];
    foreach ($messages as $message) {
        if ($message['posted'] >= $cutoff) {
            $kept[] = $message;
        }
    }
    return $kept;
}

/**
 * Sorts messages in place by id ascending.
 */
function chatStoreSortMessages(array &$messages): void {
    usort($messages, static function (array $a, array $b): int {
        return $a['id'] <=> $b['id'];
    });
}

/**
 * Serializes the message list to the JSONL format.
 */
function chatStoreWriteMessages(string $dir, array $messages): void {
    $lines = [];
    foreach ($messages as $message) {
        $lines[] = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
    chatStoreWriteAtomic($dir . '/messages.jsonl', $content);
}

/**
 * Writes $content through a temporary file and rename().
 */
function chatStoreWriteAtomic(string $path, string $content): bool {
    $tmp = tempnam(dirname($path), 'tmp');
    if ($tmp === false) {
        return false;
    }
    if (file_put_contents($tmp, $content) === false) {
        @unlink($tmp);
        return false;
    }
    if (!rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Generates a 32 hex character epoch marker.
 */
function chatStoreNewEpoch(): string {
    return bin2hex(random_bytes(16));
}
