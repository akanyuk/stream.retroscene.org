<?php
/**
 * JSONL chat store.
 *
 * State lives above the document root in <repo>/var/chat:
 *   messages.jsonl  one message record per line, append-only until compacted
 *   state.json      {"next_id":N,"epoch":"<32 hex>"}
 *   rate.json       {"<uid>":[<unix timestamp>, ...]}
 *   presence.json   {"<uid>":{"name":"...","since":N,"last_seen":N,"last_post":N|null}}
 *   chat.lock       flock() target for message/rate writers
 *   presence.lock   flock() target for presence writers
 *
 * Readers never lock: writers always replace whole files through a temporary
 * file and rename(), so a reader sees either the old or the new version.
 *
 * Mutators fail closed. Losing the lock, encountering an unreadable or
 * unparsable file, or failing an atomic write aborts the operation and is
 * reported as false; nothing is silently skipped and no write happens
 * unlocked.
 */

const CHAT_RETENTION_SECONDS = 259200;
const CHAT_MAX_MESSAGES = 5000;
const CHAT_MAX_LENGTH = 256;
const CHAT_RATE_INTERVAL = 2;
const CHAT_RATE_WINDOW = 30;
const CHAT_RATE_MAX = 10;
const CHAT_PRESENCE_TTL = 45;
const CHAT_PRESENCE_MAX = 500;
const CHAT_PRESENCE_WRITE_INTERVAL = 5;

/**
 * Absolute path of the chat store directory (above the document root).
 */
function chatStoreDir(): string {
    $env = getenv('CHAT_DATA_DIR');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return dirname(__DIR__) . '/var/chat';
}

/**
 * Reads the online list, dropping entries older than the presence TTL.
 *
 * Returns uid => ['name', 'since', 'last_seen', 'last_post']. A missing or
 * unreadable presence file is an empty list; presence is best-effort and must
 * never take the chat down.
 */
function chatStorePresenceRead(string $dir, int $now): array {
    $data = chatStoreLoadJsonFile($dir . '/presence.json');
    if (!is_array($data)) {
        return array();
    }
    $cutoff = $now - CHAT_PRESENCE_TTL;
    $online = array();
    foreach ($data as $key => $row) {
        $uid = (int) $key;
        if ($uid <= 0 || !is_array($row)) {
            continue;
        }
        $lastSeen = isset($row['last_seen']) && is_numeric($row['last_seen'])
            ? (int) $row['last_seen']
            : 0;
        if ($lastSeen <= $cutoff) {
            continue;
        }
        $name = isset($row['name']) && is_string($row['name']) ? trim($row['name']) : '';
        if ($name === '') {
            continue;
        }
        $since = isset($row['since']) && is_numeric($row['since']) ? (int) $row['since'] : $lastSeen;
        if ($since <= 0 || $since > $lastSeen) {
            $since = $lastSeen;
        }
        $lastPost = isset($row['last_post']) && is_numeric($row['last_post']) && (int) $row['last_post'] > 0
            ? (int) $row['last_post']
            : null;
        $online[$uid] = array(
            'name' => $name,
            'since' => $since,
            'last_seen' => $lastSeen,
            'last_post' => $lastPost,
        );
    }
    return $online;
}

/**
 * Creates or refreshes one presence record.
 *
 * Returns false on a lock/read/write failure. A repeat within
 * CHAT_PRESENCE_WRITE_INTERVAL is a successful no-op unless $force is true.
 */
function chatStorePresenceTouch(
    string $dir,
    int $uid,
    string $name,
    int $now,
    ?int $lastPost = null,
    bool $force = false
): bool {
    if ($uid <= 0 || $name === '') {
        return false;
    }
    if (!chatStoreEnsureDir($dir)) {
        return false;
    }
    $lock = chatStorePresenceLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $data = chatStoreLoadJsonFile($dir . '/presence.json');
        if (!is_array($data)) {
            $data = array();
        }
        $cutoff = $now - CHAT_PRESENCE_TTL;
        $kept = array();
        foreach ($data as $key => $row) {
            $id = (int) $key;
            if ($id <= 0 || !is_array($row)) {
                continue;
            }
            $lastSeen = isset($row['last_seen']) && is_numeric($row['last_seen'])
                ? (int) $row['last_seen']
                : 0;
            if ($lastSeen <= $cutoff) {
                continue;
            }
            $kept[$id] = array(
                'name' => isset($row['name']) && is_string($row['name']) ? $row['name'] : '',
                'since' => isset($row['since']) && is_numeric($row['since']) ? (int) $row['since'] : $lastSeen,
                'last_seen' => $lastSeen,
                'last_post' => isset($row['last_post']) && is_numeric($row['last_post']) && (int) $row['last_post'] > 0
                    ? (int) $row['last_post']
                    : null,
            );
        }

        $existing = isset($kept[$uid]) ? $kept[$uid] : null;
        if (!$force && $existing !== null && $now - $existing['last_seen'] < CHAT_PRESENCE_WRITE_INTERVAL) {
            return true;
        }
        $since = $existing !== null && $existing['since'] > 0 ? $existing['since'] : $now;
        $post = $existing !== null && $existing['last_post'] !== null ? $existing['last_post'] : 0;
        if ($lastPost !== null && $lastPost > $post) {
            $post = $lastPost;
        }
        $kept[$uid] = array(
            'name' => $name,
            'since' => $since,
            'last_seen' => $now,
            'last_post' => $post > 0 ? $post : null,
        );
        if (count($kept) > CHAT_PRESENCE_MAX) {
            uasort($kept, static function (array $a, array $b): int {
                return $b['last_seen'] <=> $a['last_seen'];
            });
            $kept = array_slice($kept, 0, CHAT_PRESENCE_MAX, true);
        }
        $json = json_encode(
            $kept,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
        );
        return is_string($json) && chatStoreWriteAtomic($dir . '/presence.json', $json);
    } finally {
        chatStoreUnlock($lock);
    }
}

/**
 * Takes the exclusive presence writer lock; returns the handle or null.
 */
function chatStorePresenceLock(string $dir) {
    $handle = @fopen($dir . '/presence.lock', 'c');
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
 * Reads the message log, dropping expired records and capping the result.
 *
 * Returns ['epoch' => string, 'messages' => [...]], ordered by id ascending.
 * A missing store is an empty store with the constant epoch 'empty'.
 * Returns false when
 * state.json or messages.jsonl exists but cannot be read or parsed as a whole.
 */
function chatStoreRead(string $dir, int $now): array|false {
    $state = chatStoreLoadState($dir);
    if ($state === false) {
        return false;
    }
    $messages = chatStoreLoadMessages($dir);
    if ($messages === false) {
        return false;
    }
    $messages = chatStoreApplyRetention($messages, $now);
    chatStoreSortMessages($messages);
    if (count($messages) > CHAT_MAX_MESSAGES) {
        $messages = array_slice($messages, -CHAT_MAX_MESSAGES);
    }
    return [
        'epoch' => $state === null ? 'empty' : $state['epoch'],
        'messages' => $messages,
    ];
}

/**
 * Appends one record and returns it with the assigned id.
 *
 * Returns false when the lock, a read, the id reservation or the log write
 * fails. An id gap after a failed write is acceptable; an id is never reused.
 */
function chatStoreAppend(string $dir, array $record, int $now): array|false {
    if (!chatStoreEnsureDir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $messages = chatStoreLoadMessages($dir);
        if ($messages === false) {
            return false;
        }
        $state = chatStoreLoadState($dir);
        if ($state === false) {
            return false;
        }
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
            'system' => !empty($record['system']),
            'accent' => in_array(($record['accent'] ?? ''), array('gold', 'silver'), true)
                ? (string) $record['accent']
                : '',
        ];
        // Reserve the id before the message write so a crash can only skip an
        // id, never duplicate one.
        $state['next_id'] = $entry['id'] + 1;
        if (!chatStoreWriteAtomic($dir . '/state.json', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            return false;
        }

        $messages[] = $entry;
        $messages = chatStoreApplyRetention($messages, $now);
        if (count($messages) > CHAT_MAX_MESSAGES) {
            $messages = array_slice($messages, -CHAT_MAX_MESSAGES);
        }
        chatStoreSortMessages($messages);
        if (!chatStoreWriteMessages($dir, $messages)) {
            return false;
        }

        return $entry;
    } finally {
        chatStoreUnlock($lock);
    }
}

/**
 * Marks one message as deleted (tombstone) and blanks its text.
 *
 * Returns false when the id is not present, the lock cannot be taken, a read
 * fails or the write fails.
 */
function chatStoreDelete(string $dir, int $id, string $deletedBy = ''): bool {
    if (!is_dir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $messages = chatStoreLoadMessages($dir);
        if ($messages === false) {
            return false;
        }
        $found = false;
        foreach ($messages as $index => $message) {
            if ($message['id'] === $id) {
                $messages[$index]['deleted'] = true;
                $messages[$index]['text'] = '';
                if ($deletedBy !== '') {
                    $messages[$index]['deleted_by'] = $deletedBy;
                }
                $found = true;
            }
        }
        if (!$found) {
            return false;
        }
        chatStoreSortMessages($messages);
        if (!chatStoreWriteMessages($dir, $messages)) {
            return false;
        }
        return true;
    } finally {
        chatStoreUnlock($lock);
    }
}

/**
 * Removes one message from the store permanently (used for tombstones).
 *
 * Writes the new log first and rotates the epoch last, so lock-free clients
 * reset their feed and stop rendering the removed tombstone.
 */
function chatStorePurge(string $dir, int $id): bool {
    if (!is_dir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $messages = chatStoreLoadMessages($dir);
        if ($messages === false) {
            return false;
        }
        $state = chatStoreLoadState($dir);
        if ($state === false) {
            return false;
        }
        if ($state === null) {
            $nextId = 1;
            foreach ($messages as $message) {
                $nextId = max($nextId, $message['id'] + 1);
            }
            $state = ['next_id' => $nextId, 'epoch' => chatStoreNewEpoch()];
        }

        $found = false;
        foreach ($messages as $index => $message) {
            if ($message['id'] === $id) {
                array_splice($messages, $index, 1);
                $found = true;
                break;
            }
        }
        if (!$found) {
            return false;
        }

        if (!chatStoreWriteMessages($dir, $messages)) {
            return false;
        }
        $state['epoch'] = chatStoreNewEpoch();
        if (!chatStoreWriteAtomic($dir . '/state.json', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            return false;
        }
        return true;
    } finally {
        chatStoreUnlock($lock);
    }
}

/**
 * Deletes every message and starts a new epoch; the id sequence continues.
 *
 * The log is emptied first and state.json is replaced afterwards, so a
 * lock-free reader never observes a new epoch together with old messages.
 *
 * Returns false on any lock, read or write failure.
 */
function chatStoreClear(string $dir): bool {
    if (!chatStoreEnsureDir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $messages = chatStoreLoadMessages($dir);
        if ($messages === false) {
            return false;
        }
        $state = chatStoreLoadState($dir);
        if ($state === false) {
            return false;
        }
        if ($state === null) {
            $nextId = 1;
            foreach ($messages as $message) {
                $nextId = max($nextId, $message['id'] + 1);
            }
            $state = ['next_id' => $nextId, 'epoch' => chatStoreNewEpoch()];
        }
        // Readers never lock, so write the empty log before the new epoch.
        // In the window between the two renames a reader can still see the old
        // epoch with an already emptied log (an empty feed), which is harmless;
        // the opposite order would briefly show a new epoch with the old
        // messages and make clients re-fetch history they just cleared.
        if (!chatStoreWriteAtomic($dir . '/messages.jsonl', '')) {
            return false;
        }
        $state['epoch'] = chatStoreNewEpoch();
        if (!chatStoreWriteAtomic($dir . '/state.json', json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            return false;
        }
        return true;
    } finally {
        chatStoreUnlock($lock);
    }
}

/**
 * Returns true when $uid may post at $now, recording the accepted attempt.
 *
 * At most one post per CHAT_RATE_INTERVAL seconds and at most CHAT_RATE_MAX
 * posts per CHAT_RATE_WINDOW seconds. Returns false when the lock cannot be
 * taken, rate.json cannot be read/parsed or the write fails, so the caller
 * rejects the post.
 */
function chatStoreRateAllowed(string $dir, int $uid, int $now): bool {
    if (!chatStoreEnsureDir($dir)) {
        return false;
    }
    $lock = chatStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    try {
        $rate = chatStoreLoadJsonFile($dir . '/rate.json');
        if ($rate === false) {
            return false;
        }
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
        if (!chatStoreWriteAtomic($dir . '/rate.json', json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE))) {
            return false;
        }
        return $allowed;
    } finally {
        chatStoreUnlock($lock);
    }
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
 * Takes the exclusive writer lock; returns the handle, or null on failure.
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
 * Reads state.json.
 *
 * Returns null when the file is missing (a fresh store), false when it exists
 * but cannot be read or parsed, otherwise ['next_id' => int, 'epoch' => string].
 */
function chatStoreLoadState(string $dir): array|false|null {
    $path = $dir . '/state.json';
    if (!file_exists($path)) {
        return null;
    }
    $state = chatStoreLoadJsonFile($path);
    if ($state === false) {
        return false;
    }
    if (!isset($state['next_id'], $state['epoch'])) {
        return false;
    }
    if (!is_numeric($state['next_id']) || !is_string($state['epoch']) || $state['epoch'] === '') {
        return false;
    }
    return ['next_id' => (int)$state['next_id'], 'epoch' => $state['epoch']];
}

/**
 * Decodes a JSON file to an array.
 *
 * Returns [] when the file is missing, false when it exists but cannot be read
 * or is not a JSON object/array.
 */
function chatStoreLoadJsonFile(string $path): array|false {
    if (!file_exists($path)) {
        return [];
    }
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return false;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : false;
}

/**
 * Reads messages.jsonl, skipping blank and malformed lines, sorted by id.
 *
 * Returns false when the file exists but cannot be read as a whole.
 */
function chatStoreLoadMessages(string $dir): array|false {
    $path = $dir . '/messages.jsonl';
    if (!file_exists($path)) {
        return [];
    }
    if (!is_file($path)) {
        return false;
    }
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return false;
    }
    if ($raw === '') {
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
        $message = [
            'id' => (int)$record['id'],
            'uid' => (int)$record['uid'],
            'name' => $record['name'],
            'text' => $record['text'],
            'posted' => (int)$record['posted'],
            'deleted' => !empty($record['deleted']),
            'system' => !empty($record['system']),
            'accent' => isset($record['accent']) && is_string($record['accent'])
                ? $record['accent']
                : '',
        ];
        if (isset($record['deleted_by']) && is_string($record['deleted_by'])) {
            $message['deleted_by'] = $record['deleted_by'];
        }
        $messages[] = $message;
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
 * Serializes the message list to the JSONL format; false when the write fails.
 */
function chatStoreWriteMessages(string $dir, array $messages): bool {
    $lines = [];
    foreach ($messages as $message) {
        $lines[] = json_encode($message, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
    return chatStoreWriteAtomic($dir . '/messages.jsonl', $content);
}

/**
 * Writes $content through a temporary file and rename(); false on failure.
 */
function chatStoreWriteAtomic(string $path, string $content): bool {
    $tmp = @tempnam(dirname($path), 'tmp');
    if ($tmp === false) {
        return false;
    }
    if (@file_put_contents($tmp, $content) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $path)) {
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
