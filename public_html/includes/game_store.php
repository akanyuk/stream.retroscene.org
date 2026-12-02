<?php
/**
 * Persistent and daily leaderboards for the offline ZEPPELIN RUN game.
 *
 * State lives above the document root in <repo>/var/game (or GAME_DATA_DIR):
 *   alltime.jsonl            one row per player, best score only
 *   daily/YYYY-MM-DD.jsonl   the same, scoped to one calendar day
 *   game.lock                flock() target for every mutation
 *
 * Rows are JSON objects: {"uid":int,"name":string,"score":int,"ts":int}.
 * Boards are ordered by score descending, then by the timestamp of the score
 * ascending.
 *
 * Readers never lock: writers replace whole files through a temporary file in
 * the same directory and rename(), so a reader sees either the old or the new
 * version. Missing boards are empty; unreadable or corrupt boards make readers
 * and writers fail closed with false.
 */

require_once __DIR__ . '/game_http.php';

const GAME_DAILY_ARCHIVE_DAYS = 30;

/**
 * Absolute path of the board store directory (above the document root).
 */
function gameStoreDir(): string {
    $env = getenv('GAME_DATA_DIR');
    if (is_string($env) && $env !== '') {
        return $env;
    }
    return dirname(dirname(__DIR__)) . '/var/game';
}

/**
 * Reads one board in leaderboard order.
 *
 * Returns [] when the board file is missing, false when it exists but cannot
 * be read or is not a regular file.
 */
function gameStoreRead(string $dir, string $board, int $now, string $tz): array|false {
    $rows = gameStoreLoadRows(gameStoreBoardFile($dir, $board, $now, $tz));
    if ($rows === false) {
        return false;
    }
    gameStoreSortRows($rows);
    return $rows;
}

/**
 * Records a score and reports how it placed on both boards.
 *
 * Only a strictly better score replaces an existing row. A score of zero or
 * less never creates a row. Both boards are updated under a single lock.
 *
 * Returns ['today' => [...], 'alltime' => [...]], each with:
 *   rank    1-based position in the full sorted board, or null outside the top
 *           GAME_TOP_N
 *   entered whether the submission is a new top-GAME_TOP_N entry
 *   first   whether it took rank 1 from a different position
 * Returns false when the boards cannot be read or written.
 */
function gameStoreSubmit(string $dir, int $uid, string $name, int $score, int $now, string $tz): array|false {
    $result = [
        'today' => ['rank' => null, 'entered' => false, 'first' => false],
        'alltime' => ['rank' => null, 'entered' => false, 'first' => false],
    ];
    if ($score <= 0) {
        return $result;
    }
    if (!gameStoreEnsureDir($dir) || !gameStoreEnsureDir($dir . '/daily')) {
        return false;
    }
    $lock = gameStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    $todayPath = gameStoreBoardFile($dir, 'today', $now, $tz);
    $alltimePath = gameStoreBoardFile($dir, 'alltime', $now, $tz);
    $today = gameStoreLoadRows($todayPath);
    $alltime = gameStoreLoadRows($alltimePath);
    if ($today === false || $alltime === false) {
        gameStoreUnlock($lock);
        return false;
    }
    $todayResult = gameStoreUpdateBoard($todayPath, $today, $uid, $name, $score, $now);
    if ($todayResult === false) {
        gameStoreUnlock($lock);
        return false;
    }
    $alltimeResult = gameStoreUpdateBoard($alltimePath, $alltime, $uid, $name, $score, $now);
    if ($alltimeResult === false) {
        gameStoreUnlock($lock);
        return false;
    }
    gameStoreUnlock($lock);
    return ['today' => $todayResult, 'alltime' => $alltimeResult];
}

/**
 * Removes a player's row from one board; true when the board is written or
 * already had no such row.
 */
function gameStoreDelete(string $dir, string $board, int $uid, int $now, string $tz): bool {
    if (!gameStoreEnsureDir($dir)) {
        return false;
    }
    $path = gameStoreBoardFile($dir, $board, $now, $tz);
    if (!gameStoreEnsureDir(dirname($path))) {
        return false;
    }
    $lock = gameStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    $rows = gameStoreLoadRows($path);
    if ($rows === false) {
        gameStoreUnlock($lock);
        return false;
    }
    $kept = [];
    foreach ($rows as $row) {
        if ($row['uid'] !== $uid) {
            $kept[] = $row;
        }
    }
    if (count($kept) === count($rows)) {
        gameStoreUnlock($lock);
        return true;
    }
    gameStoreSortRows($kept);
    $written = gameStoreWriteRows($path, $kept);
    gameStoreUnlock($lock);
    return $written;
}

/**
 * Empties one board.
 */
function gameStoreClear(string $dir, string $board, int $now, string $tz): bool {
    if (!gameStoreEnsureDir($dir)) {
        return false;
    }
    $path = gameStoreBoardFile($dir, $board, $now, $tz);
    if (!gameStoreEnsureDir(dirname($path))) {
        return false;
    }
    $lock = gameStoreLock($dir);
    if ($lock === null) {
        return false;
    }
    $written = gameStoreWriteAtomic($path, '');
    gameStoreUnlock($lock);
    return $written;
}

/**
 * Removes daily archives older than GAME_DAILY_ARCHIVE_DAYS days.
 *
 * The date is taken from the file name, never from the modification time.
 */
function gameStorePrune(string $dir, int $now, string $tz): void {
    $daily = $dir . '/daily';
    if (!is_dir($daily)) {
        return;
    }
    $lock = gameStoreLock($dir);
    if ($lock === null) {
        return;
    }
    try {
        $zone = new DateTimeZone($tz);
    } catch (Throwable $e) {
        $zone = new DateTimeZone(GAME_DAY_TZ_DEFAULT);
    }
    $cutoff = (new DateTimeImmutable(gameDayKey($now, $tz), $zone))
        ->modify('-'.GAME_DAILY_ARCHIVE_DAYS.' days')
        ->format('Y-m-d');
    $files = glob($daily . '/*.jsonl');
    if ($files !== false) {
        foreach ($files as $file) {
            if (!preg_match('/^(\d{4}-\d{2}-\d{2})\.jsonl$/', basename($file), $match)) {
                continue;
            }
            if ($match[1] < $cutoff) {
                @unlink($file);
            }
        }
    }
    gameStoreUnlock($lock);
}

/**
 * Absolute path of one board file.
 */
function gameStoreBoardFile(string $dir, string $board, int $now, string $tz): string {
    if ($board === 'today') {
        return $dir . '/daily/' . gameDayKey($now, $tz) . '.jsonl';
    }
    return $dir . '/alltime.jsonl';
}

/**
 * Creates the store directory when it does not exist yet.
 */
function gameStoreEnsureDir(string $dir): bool {
    if (is_dir($dir)) {
        return true;
    }
    return @mkdir($dir, 0775, true) || is_dir($dir);
}

/**
 * Takes the exclusive writer lock; returns the handle, or null on failure.
 */
function gameStoreLock(string $dir) {
    $handle = @fopen($dir . '/game.lock', 'c');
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
 * Releases a handle returned by gameStoreLock().
 */
function gameStoreUnlock($handle): void {
    if (is_resource($handle)) {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * Reads a board file.
 *
 * Returns [] when the file is missing, false when it exists but cannot be read
 * as a whole or is not a regular file. Malformed lines are skipped, and when a
 * player appears more than once the best score wins.
 */
function gameStoreLoadRows(string $path): array|false {
    if (!file_exists($path)) {
        return [];
    }
    if (!is_file($path)) {
        return false;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        return false;
    }
    $rows = [];
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        $record = json_decode($line, true);
        if (!is_array($record)) {
            continue;
        }
        if (!isset($record['uid'], $record['name'], $record['score'], $record['ts'])) {
            continue;
        }
        if (!is_numeric($record['uid']) || !is_numeric($record['score']) || !is_numeric($record['ts'])) {
            continue;
        }
        if (!is_string($record['name'])) {
            continue;
        }
        $uid = (int)$record['uid'];
        $row = [
            'uid' => $uid,
            'name' => $record['name'],
            'score' => (int)$record['score'],
            'ts' => (int)$record['ts'],
        ];
        if (!isset($rows[$uid]) || $row['score'] > $rows[$uid]['score']) {
            $rows[$uid] = $row;
        }
    }
    return array_values($rows);
}

/**
 * Sorts rows in place by score descending, then timestamp ascending.
 */
function gameStoreSortRows(array &$rows): void {
    usort($rows, static function (array $a, array $b): int {
        return ($b['score'] <=> $a['score'])
            ?: ($a['ts'] <=> $b['ts'])
            ?: ($a['uid'] <=> $b['uid']);
    });
}

/**
 * 1-based position of a player in an already sorted board, or null.
 */
function gameStoreRank(array $rows, int $uid): ?int {
    foreach ($rows as $index => $row) {
        if ($row['uid'] === $uid) {
            return $index + 1;
        }
    }
    return null;
}

/**
 * Applies one submission to an already loaded board and writes it when the
 * score improved.
 *
 * Returns the rank/entered/first report, or false when the write fails.
 */
function gameStoreUpdateBoard(string $path, array $rows, int $uid, string $name, int $score, int $now): array|false {
    $oldRank = gameStoreRank($rows, $uid);
    $oldScore = $oldRank === null ? null : $rows[$oldRank - 1]['score'];
    $changed = $oldRank === null || $score > $oldScore;
    if ($changed) {
        $kept = [];
        foreach ($rows as $row) {
            if ($row['uid'] !== $uid) {
                $kept[] = $row;
            }
        }
        $kept[] = ['uid' => $uid, 'name' => $name, 'score' => $score, 'ts' => $now];
        gameStoreSortRows($kept);
        if (!gameStoreWriteRows($path, $kept)) {
            return false;
        }
        $rows = $kept;
    }
    $newRank = gameStoreRank($rows, $uid);
    return [
        'rank' => ($newRank !== null && $newRank <= GAME_TOP_N) ? $newRank : null,
        'entered' => $changed
            && $newRank !== null
            && $newRank <= GAME_TOP_N
            && ($oldRank === null || $oldRank > GAME_TOP_N),
        'first' => $changed && $newRank === 1 && $oldRank !== 1,
    ];
}

/**
 * Serializes rows to the JSONL board format; false when encoding fails.
 */
function gameStoreWriteRows(string $path, array $rows): bool {
    $lines = [];
    foreach ($rows as $row) {
        $encoded = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($encoded === false) {
            return false;
        }
        $lines[] = $encoded;
    }
    $content = $lines === [] ? '' : implode("\n", $lines) . "\n";
    return gameStoreWriteAtomic($path, $content);
}

/**
 * Writes $content through a temporary file in the same directory and rename();
 * false on failure.
 */
function gameStoreWriteAtomic(string $path, string $content): bool {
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
