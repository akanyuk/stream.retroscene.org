<?php
/**
 * Restream settings and runtime state.
 *
 * /admin writes var/restream/config; the production supervisor
 * (deploy/production/stream-restream.sh) reads it and writes
 * var/restream/state. Both files use a fixed line order so the shell side
 * needs no JSON parser:
 *
 *   config: enabled, url, key
 *   state:  state, pid, since, last_error_at, last_error
 *
 * The key never leaves this directory except into the admin form (masked) and
 * the supervisor's ffmpeg command line; it is not part of $const or the live
 * page.
 */

const RESTREAM_DEFAULT_URL = 'rtmp://live.twitch.tv/app';
const RESTREAM_STATE_MAX_AGE = 15;

/**
 * Directory that holds config, state and the log; RESTREAM_DIR overrides it in
 * tests and the local Docker stack.
 */
function restreamDir(): string {
    $dir = getenv('RESTREAM_DIR');
    if (is_string($dir) && $dir !== '') {
        return rtrim($dir, '/');
    }
    return dirname(__DIR__) . '/var/restream';
}

/**
 * Default settings used when no config file exists yet.
 */
function restreamDefaults(): array {
    return array(
        'enabled' => false,
        'url' => RESTREAM_DEFAULT_URL,
        'key' => '',
    );
}

/**
 * Returns the short, non-reversible identifier shown in /admin. The full key
 * must never be rendered in HTML.
 */
function restreamMask(string $key): string {
    $length = strlen($key);
    if ($length === 0) {
        return 'Not set';
    }
    if ($length <= 2) {
        return '••••';
    }
    if ($length <= 8) {
        return '…' . substr($key, -2);
    }
    if ($length <= 12) {
        return '…' . substr($key, -4);
    }
    return substr($key, 0, 5) . '…' . substr($key, -4);
}

/**
 * Reads the fixed-line config file, falling back per line to the defaults.
 */
function restreamLoad(): array {
    $config = restreamDefaults();
    $path = restreamDir() . '/config';
    if (!is_file($path) || !is_readable($path)) {
        return $config;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return $config;
    }
    if (isset($lines[0])) {
        $config['enabled'] = trim($lines[0]) === '1';
    }
    if (isset($lines[1]) && trim($lines[1]) !== '') {
        $config['url'] = trim($lines[1]);
    }
    if (isset($lines[2])) {
        $config['key'] = trim($lines[2]);
    }
    return $config;
}

/**
 * Validates a candidate config; returns human-readable errors (empty = ok).
 */
function restreamValidate(array $config): array {
    $errors = array();
    $url = isset($config['url']) && is_string($config['url']) ? trim($config['url']) : '';
    $key = isset($config['key']) && is_string($config['key']) ? trim($config['key']) : '';
    $enabled = !empty($config['enabled']);

    if ($url === '' || strlen($url) > 255 || preg_match('/[\x00-\x20\x7f]/', $url)) {
        $errors[] = 'RTMP URL must be 1–255 characters with no spaces or control characters.';
    } else {
        $parts = parse_url($url);
        if (
            !is_array($parts) ||
            !isset($parts['scheme'], $parts['host']) ||
            !in_array(strtolower($parts['scheme']), array('rtmp', 'rtmps'), true) ||
            $parts['host'] === ''
        ) {
            $errors[] = 'RTMP URL must start with rtmp:// or rtmps:// and include a host.';
        }
    }

    if ($key !== '' && (strlen($key) > 255 || preg_match('/[\x00-\x20\x7f]/', $key))) {
        $errors[] = 'The stream key may be at most 255 characters with no spaces or control characters.';
    } elseif ($key !== '' && (strpos($key, '…') !== false || strpos($key, '•') !== false)) {
        $errors[] = 'Enter the full stream key, not the masked value.';
    } elseif ($key !== '' && preg_match('/[^\x21-\x7E]/', $key)) {
        $errors[] = 'The stream key may contain only printable ASCII characters.';
    }
    if ($enabled && $key === '') {
        $errors[] = 'Set a stream key first.';
    }

    return $errors;
}

/**
 * Writes the config atomically with 0600 permissions; returns false on any
 * filesystem failure without raising a warning.
 */
function restreamSave(array $config): bool {
    $dir = restreamDir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    $lines = array(
        !empty($config['enabled']) ? '1' : '0',
        trim((string) $config['url']),
        trim((string) $config['key']),
    );
    $path = $dir . '/config';
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, implode("\n", $lines) . "\n") === false) {
        return false;
    }
    @chmod($tmp, 0600);
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    @chmod($path, 0600);
    return true;
}

/**
 * Reads the supervisor state. A state file older than RESTREAM_STATE_MAX_AGE
 * seconds means the service is not running, so the value becomes "stale".
 */
function restreamStatus(): array {
    $status = array(
        'state' => 'unknown',
        'pid' => 0,
        'since' => 0,
        'last_error_at' => 0,
        'last_error' => '',
        'updated_at' => 0,
    );
    $path = restreamDir() . '/state';
    if (!is_file($path) || !is_readable($path)) {
        return $status;
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES);
    if (!is_array($lines)) {
        return $status;
    }
    $state = isset($lines[0]) ? trim($lines[0]) : '';
    if (in_array($state, array('off', 'waiting', 'running', 'error'), true)) {
        $status['state'] = $state;
    }
    $status['pid'] = isset($lines[1]) ? max(0, (int) $lines[1]) : 0;
    $status['since'] = isset($lines[2]) ? max(0, (int) $lines[2]) : 0;
    $status['last_error_at'] = isset($lines[3]) ? max(0, (int) $lines[3]) : 0;
    $status['last_error'] = isset($lines[4]) ? trim($lines[4]) : '';
    $status['updated_at'] = (int) @filemtime($path);
    if ($status['updated_at'] > 0 && time() - $status['updated_at'] > RESTREAM_STATE_MAX_AGE) {
        $status['state'] = 'stale';
    }
    return $status;
}
