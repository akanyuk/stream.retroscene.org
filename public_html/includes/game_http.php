<?php
/**
 * Pure rules for the offline ZEPPELIN RUN game.
 *
 * These helpers do not touch storage, sessions or superglobals. The API and
 * the persistent board layer consume them, and tests/game_http_test.php pins
 * the anti-cheat and announcement wording without a web server.
 */

const GAME_MAX_SCORE = 100000;
const GAME_SCORE_RATE = 20;
const GAME_SCORE_GRACE = 50;
const GAME_MIN_ELAPSED = 3;
const GAME_TOP_N = 10;
const GAME_NAME_MAX = 32;
const GAME_TITLE_MAX = 32;
const GAME_DAY_TZ_DEFAULT = 'Europe/Moscow';

/**
 * Calendar day (YYYY-MM-DD) of $now in $tz, falling back to the default zone
 * when the configured timezone is not a valid identifier.
 */
function gameDayKey(int $now, string $tz): string {
    try {
        $zone = new DateTimeZone($tz);
    } catch (Throwable $e) {
        $zone = new DateTimeZone(GAME_DAY_TZ_DEFAULT);
    }
    return (new DateTimeImmutable('@'.$now))->setTimezone($zone)->format('Y-m-d');
}

/**
 * Whether a finished run's score is plausible for the elapsed time.
 *
 * The client may only score in multiples of 10, the run has to last at least
 * GAME_MIN_ELAPSED seconds, and the score may not exceed the allowed rate
 * plus a small grace allowance. Negative and oversized scores are rejected.
 */
function gameScoreAllowed(int $score, int $elapsed): bool {
    if ($score < 0 || $score > GAME_MAX_SCORE) {
        return false;
    }
    if ($score % 10 !== 0) {
        return false;
    }
    if ($elapsed < GAME_MIN_ELAPSED) {
        return false;
    }
    return $score <= $elapsed * GAME_SCORE_RATE + GAME_SCORE_GRACE;
}

/**
 * Player name safe to store and display: control characters become spaces,
 * whitespace is collapsed, invalid UTF-8 or an empty result becomes null, and
 * names longer than $max characters are cut with a single ellipsis.
 */
function gameCleanName(string $name, int $max = GAME_NAME_MAX): ?string {
    if ($max < 1 || preg_match('//u', $name) !== 1) {
        return null;
    }
    $clean = preg_replace('/[\x00-\x1F\x7F]/', ' ', $name);
    $clean = preg_replace('/\s+/u', ' ', $clean);
    $clean = trim($clean);
    if ($clean === '') {
        return null;
    }
    if (function_exists('mb_strlen')) {
        $length = mb_strlen($clean, 'UTF-8');
    } else {
        // '//u' matches every position including the end, so a non-empty
        // string yields one match more than its character count.
        $count = preg_match_all('//u', $clean, $matches);
        $length = ($count === false || $clean === '') ? 0 : $count - 1;
    }
    if ($length > $max) {
        if (function_exists('mb_substr')) {
            $cut = mb_substr($clean, 0, $max - 1, 'UTF-8');
        } else {
            $chars = preg_split('//u', $clean, -1, PREG_SPLIT_NO_EMPTY);
            $cut = implode('', array_slice($chars, 0, $max - 1));
        }
        return $cut.'…';
    }
    return $clean;
}

/**
 * Chat announcement for any new board record, or null when the run did not
 * improve either board.
 *
 * $result has `today` and `alltime` keys, each with `rank` and `improved`,
 * exactly as gameStoreSubmit() reports them. A rank outside the top 10 is
 * reported without a rank suffix.
 */
function gameAnnouncementText(string $player, int $score, array $result): ?string {
    $name = gameCleanName($player, 24);
    if ($name === null) {
        return null;
    }
    $today = isset($result['today']) && is_array($result['today']) ? $result['today'] : array();
    $alltime = isset($result['alltime']) && is_array($result['alltime']) ? $result['alltime'] : array();
    $todayImproved = !empty($today['improved']);
    $alltimeImproved = !empty($alltime['improved']);
    if (!$todayImproved && !$alltimeImproved) {
        return null;
    }
    $todayRank = isset($today['rank']) && is_numeric($today['rank']) ? (int) $today['rank'] : null;
    $alltimeRank = isset($alltime['rank']) && is_numeric($alltime['rank']) ? (int) $alltime['rank'] : null;

    if ($todayImproved && $alltimeImproved) {
        return '🏆 '.$name.' set a new record! TODAY'
            .($todayRank !== null ? ' #'.$todayRank : '')
            .' · ALL TIME'.($alltimeRank !== null ? ' #'.$alltimeRank : '')
            .' — '.$score;
    }
    if ($todayImproved) {
        return '🏆 '.$name.' set a new TODAY record'
            .($todayRank !== null ? ' at #'.$todayRank : '')
            .' — '.$score;
    }
    return '🏆 '.$name.' set a new ALL TIME record'
        .($alltimeRank !== null ? ' at #'.$alltimeRank : '')
        .' — '.$score;
}

/**
 * Accent for a record announcement: gold when the improved board is first,
 * silver for any other place.
 */
function gameAnnouncementTone(array $result): string {
    $today = isset($result['today']) && is_array($result['today']) ? $result['today'] : array();
    $alltime = isset($result['alltime']) && is_array($result['alltime']) ? $result['alltime'] : array();
    $todayRank = isset($today['rank']) && is_numeric($today['rank']) ? (int) $today['rank'] : null;
    $alltimeRank = isset($alltime['rank']) && is_numeric($alltime['rank']) ? (int) $alltime['rank'] : null;
    if ((!empty($today['improved']) && $todayRank === 1)
        || (!empty($alltime['improved']) && $alltimeRank === 1)) {
        return 'gold';
    }
    return 'silver';
}

/**
 * Author shown for system messages posted by the game.
 */
function gameSystemAuthor(string $gameTitle): string {
    $title = gameCleanName($gameTitle, GAME_TITLE_MAX);
    return $title === null ? 'ZEPPELIN RUN' : $title;
}

/**
 * Public leaderboard rows: the first GAME_TOP_N entries in their existing
 * order, reduced to name, score and timestamp (the uid never leaves the API).
 */
function gamePublicBoard(array $rows): array {
    $public = array();
    foreach (array_slice($rows, 0, GAME_TOP_N) as $row) {
        $public[] = array(
            'name' => isset($row['name']) ? $row['name'] : '',
            'score' => isset($row['score']) ? $row['score'] : 0,
            'ts' => isset($row['ts']) ? $row['ts'] : 0,
        );
    }
    return $public;
}

/**
 * The signed-in player's own row on a full, already sorted board: score and
 * 1-based rank, without exposing the uid.
 */
function gameUserBoard(array $rows, int $uid): ?array {
    foreach ($rows as $index => $row) {
        if (isset($row['uid']) && (int) $row['uid'] === $uid) {
            return array(
                'score' => (int) $row['score'],
                'rank' => $index + 1,
            );
        }
    }
    return null;
}
