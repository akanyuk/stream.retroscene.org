<?php
/**
 * Read-only HLS viewer count shared by /api/stats and the /admin Stream tab.
 *
 * Production nginx does not expose the audience through rtmp_stat: HLS viewers
 * are HTTP clients. The primary source is the local hls-view-counter backend
 * (127.0.0.1:9966); when it is unavailable, the page-ping state written by
 * /api/stats?live=1 is read instead (60-second window).
 *
 * VIEWERS_URL and VIEWERS_FILE override the backend URL and state file in
 * tests and on the local Docker stand.
 */

const VIEWER_BACKEND_TIMEOUT = 0.5;
const VIEWER_WINDOW = 60;

function viewerBackendUrl(): string {
    $url = getenv('VIEWERS_URL');
    if (is_string($url) && trim($url) !== '') {
        return trim($url);
    }
    return 'http://127.0.0.1:9966/views';
}

/**
 * Returns ['count' => int, 'updated_at' => int] or null when the backend is
 * unavailable or its response is not the expected JSON.
 */
function viewerBackendCount(): ?array {
    $context = stream_context_create(array(
        'http' => array('timeout' => VIEWER_BACKEND_TIMEOUT),
    ));
    $body = @file_get_contents(viewerBackendUrl(), false, $context);
    $data = json_decode(is_string($body) ? $body : '', true);
    if (!is_array($data) || !isset($data['streams']) || !is_array($data['streams'])) {
        return null;
    }
    return array(
        'count' => isset($data['streams']['main']) ? max(0, (int) $data['streams']['main']) : 0,
        'updated_at' => isset($data['updatedAt']) ? (int) $data['updatedAt'] : 0,
    );
}

/**
 * Directory of the page-ping state; same fallback to the system temp dir as
 * includes/pages/stats.php uses when var/ cannot be created.
 */
function viewerStateDir(): string {
    $dir = dirname(__DIR__) . '/var';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return sys_get_temp_dir();
    }
    return $dir;
}

function viewerStateFile(): string {
    $file = getenv('VIEWERS_FILE');
    if (is_string($file) && trim($file) !== '') {
        return trim($file);
    }
    return viewerStateDir() . '/viewers.json';
}

/**
 * Counts page-ping entries that are still inside the viewer window. Readers
 * do not lock the state file; a missing or broken file is simply empty.
 */
function viewerPingCount(int $now = 0): int {
    if ($now <= 0) {
        $now = time();
    }
    $raw = @file_get_contents(viewerStateFile());
    $data = json_decode(is_string($raw) ? $raw : '', true);
    if (!is_array($data)) {
        return 0;
    }
    $count = 0;
    foreach ($data as $ts) {
        if (is_int($ts) && $ts >= $now - VIEWER_WINDOW) {
            $count++;
        }
    }
    return $count;
}

/**
 * Current audience with its source: 'backend' (hls-view-counter) or 'ping'
 * (page-ping fallback).
 */
function viewerCount(): array {
    $backend = viewerBackendCount();
    if ($backend !== null) {
        return array(
            'count' => $backend['count'],
            'updated_at' => $backend['updated_at'],
            'source' => 'backend',
        );
    }
    return array(
        'count' => viewerPingCount(),
        'updated_at' => 0,
        'source' => 'ping',
    );
}
