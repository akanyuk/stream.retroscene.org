<?php
/**
 * Public live-voting state cache.
 *
 * Cached state lives above the document root in <repo>/var/voting:
 *   state.json   {"alias":"<event>","fetched_at":N,"state":{...}}
 *   attempt.json {"alias":"<event>","attempted_at":N}  last failed fetch
 *   voting.lock  exclusive flock() target for the fetch-and-write path
 *
 * The cache is per events alias. A cached entry is served only to the alias
 * that wrote it; when the upstream call fails, the last good state may be
 * served as stale for a short grace period, and never past it. Another
 * event's state is never a fallback, even as stale.
 *
 * Readers never lock. Writers replace state.json through a temporary file and
 * rename(), so a reader sees either the old or the new version. The exclusive
 * lock coalesces a burst of requests into one upstream fetch; a failed fetch
 * writes attempt.json so a second failure inside the 2-second throttle window
 * is served from the cache without another upstream call.
 */

/**
 * Absolute path of the live-voting cache directory (above the document root).
 */
function votingStateDir(): string {
    $env = getenv('VOTING_DATA_DIR');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return dirname(__DIR__) . '/var/voting';
}

/**
 * Reads state.json.
 *
 * Returns ['alias' => string, 'fetched_at' => int, 'state' => array], or null
 * when the file is missing, unreadable, unparsable or shaped wrongly. A
 * damaged cache is treated as no cache; it is never handed to a caller.
 */
function votingStateRead(string $dir): ?array {
    $raw = @file_get_contents($dir . '/state.json');
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    if (!isset($data['alias']) || !is_string($data['alias'])) {
        return null;
    }
    if (!isset($data['fetched_at']) || !is_int($data['fetched_at'])) {
        return null;
    }
    if (!isset($data['state']) || !is_array($data['state'])) {
        return null;
    }
    return array(
        'alias' => $data['alias'],
        'fetched_at' => $data['fetched_at'],
        'state' => $data['state'],
    );
}

/**
 * Creates the cache directory when it does not exist yet.
 */
function votingStateEnsureDir(string $dir): bool {
    if (is_dir($dir)) {
        return true;
    }
    return @mkdir($dir, 0775, true) || is_dir($dir);
}

/**
 * Writes $content through a temporary file and rename(); false on failure.
 *
 * The temporary name is generated next to the destination, so the rename is
 * atomic on the same filesystem. fflush() makes the payload reach the kernel
 * before it becomes visible under the final name.
 */
function votingStateWriteAtomic(string $path, string $content): bool {
    $tmp = dirname($path) . '/state-' . getmypid() . '-' . bin2hex(random_bytes(6)) . '.tmp';
    $handle = @fopen($tmp, 'xb');
    if ($handle === false) {
        return false;
    }
    $written = @fwrite($handle, $content);
    $flushed = @fflush($handle);
    @fclose($handle);
    if ($written !== strlen($content) || !$flushed || !@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Stores the last good public state for $alias, stamped with $now.
 */
function votingStateWrite(string $dir, string $alias, array $state, int $now): bool {
    if (!votingStateEnsureDir($dir)) {
        return false;
    }
    $content = json_encode(
        array('alias' => $alias, 'fetched_at' => $now, 'state' => $state),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if (!is_string($content)) {
        return false;
    }
    return votingStateWriteAtomic($dir . '/state.json', $content);
}

/**
 * Reads attempt.json, the marker of the last failed fetch.
 *
 * Returns ['alias' => string, 'attempted_at' => int], or null when the file is
 * missing, unreadable, unparsable or shaped wrongly.
 */
function votingStateAttemptRead(string $dir): ?array {
    $raw = @file_get_contents($dir . '/attempt.json');
    if (!is_string($raw) || $raw === '') {
        return null;
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return null;
    }
    if (!isset($data['alias']) || !is_string($data['alias'])) {
        return null;
    }
    if (!isset($data['attempted_at']) || !is_int($data['attempted_at'])) {
        return null;
    }
    return array(
        'alias' => $data['alias'],
        'attempted_at' => $data['attempted_at'],
    );
}

/**
 * Records a failed upstream attempt for $alias at $now, so a burst of failures
 * inside the throttle window does not hit events again.
 */
function votingStateAttemptWrite(string $dir, string $alias, int $now): bool {
    if (!votingStateEnsureDir($dir)) {
        return false;
    }
    $content = json_encode(
        array('alias' => $alias, 'attempted_at' => $now),
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );
    if (!is_string($content)) {
        return false;
    }
    return votingStateWriteAtomic($dir . '/attempt.json', $content);
}

/**
 * Removes the failed-attempt marker; a successful fetch clears the throttle.
 */
function votingStateAttemptClear(string $dir): void {
    @unlink($dir . '/attempt.json');
}

/**
 * Takes the exclusive fetch lock; returns the handle, or null on failure.
 */
function votingStateLock(string $dir) {
    $handle = @fopen($dir . '/voting.lock', 'c');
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
 * Releases a handle returned by votingStateLock().
 */
function votingStateUnlock($handle): void {
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Returns the cached state for $alias, fetching from events when needed.
 *
 * Result is ['state' => array, 'stale' => bool], or null when there is no
 * usable state. A cached entry is fresh while its alias matches and its age is
 * at most $ttl. Otherwise $fetch runs under the exclusive lock and a successful
 * (array) result is written and returned with stale=false. A failed fetch is
 * recorded in attempt.json; a second request for the same alias inside the
 * 2-second throttle window returns the cache (stale) or null without calling
 * $fetch again. When $fetch fails, the previous state is returned with
 * stale=true only if the alias still matches and its age is at most $grace;
 * anything else is null.
 */
function votingStateCached(string $dir, string $alias, int $ttl, int $grace, int $now, callable $fetch): ?array {
    // Readers do not lock: a rename() gives them the old or the new file.
    $cached = votingStateRead($dir);
    if ($cached !== null && $cached['alias'] === $alias && $now - $cached['fetched_at'] <= $ttl) {
        return array('state' => $cached['state'], 'stale' => false);
    }

    if (!votingStateEnsureDir($dir)) {
        return null;
    }
    $lock = votingStateLock($dir);
    if ($lock === null) {
        return null;
    }
    try {
        // Another request may have refreshed the entry while we waited.
        $cached = votingStateRead($dir);
        if ($cached !== null && $cached['alias'] === $alias && $now - $cached['fetched_at'] <= $ttl) {
            return array('state' => $cached['state'], 'stale' => false);
        }

        // A fetch that just failed is not retried inside the throttle
        // window: serve what the cache still allows, or nothing.
        $attempt = votingStateAttemptRead($dir);
        if (
            $attempt !== null
            && $attempt['alias'] === $alias
            && $now >= $attempt['attempted_at']
            && $now - $attempt['attempted_at'] < 2
        ) {
            if ($cached !== null && $cached['alias'] === $alias && $now - $cached['fetched_at'] <= $grace) {
                return array('state' => $cached['state'], 'stale' => true);
            }
            return null;
        }

        try {
            $fetched = $fetch();
        } catch (Throwable $e) {
            // An upstream error is a failed fetch, not a broken endpoint.
            $fetched = null;
        }
        if (is_array($fetched)) {
            // A write failure only costs the next request a refetch; the
            // freshly fetched state is still good to serve now.
            votingStateWrite($dir, $alias, $fetched, $now);
            votingStateAttemptClear($dir);
            return array('state' => $fetched, 'stale' => false);
        }

        votingStateAttemptWrite($dir, $alias, $now);
        if ($cached !== null && $cached['alias'] === $alias && $now - $cached['fetched_at'] <= $grace) {
            return array('state' => $cached['state'], 'stale' => true);
        }
        return null;
    } finally {
        votingStateUnlock($lock);
    }
}
