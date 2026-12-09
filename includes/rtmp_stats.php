<?php
/**
 * nginx-rtmp statistics (rtmp_stat) for the /admin Stream tab.
 *
 * Production nginx exposes the stat XML on a loopback-only HTTP server:
 *
 *   server {
 *       listen 127.0.0.1:8099;
 *       location /stat { rtmp_stat all; }
 *   }
 *
 * The XML is parsed with plain string functions on purpose: the documented
 * deployment has no PHP XML extensions. Tag names and units match
 * nginx-rtmp 1.2.2 (the Debian package used on production):
 *
 *   <stream><time> is milliseconds; <bw_in>/<bw_out> are bits per second;
 *   <bytes_in>/<bytes_out> are bytes; a client is "publishing" when it has
 *   <publishing/> and is a player otherwise (the module emits no <playing/>).
 *
 * Only the <live> section of each application is reported; VOD playback
 * streams are ignored.
 */

const RTMP_STAT_DEFAULT_URL = 'http://127.0.0.1:8099/stat';
const RTMP_STAT_TIMEOUT = 0.5;

/**
 * Stat endpoint URL; RTMP_STAT_URL overrides it in tests.
 */
function rtmpStatUrl(): string {
    $url = getenv('RTMP_STAT_URL');
    if (is_string($url) && trim($url) !== '') {
        return trim($url);
    }
    return RTMP_STAT_DEFAULT_URL;
}

/**
 * True when RTMP_STAT_URL explicitly turns the tab off (local Docker stand,
 * which has no nginx RTMP module).
 */
function rtmpStatDisabled(): bool {
    $url = getenv('RTMP_STAT_URL');
    if (!is_string($url)) {
        return false;
    }
    return in_array(strtolower(trim($url)), array('off', 'none', 'disabled'), true);
}

/**
 * Fetches the stat XML. Returns ok/body/reason; network and HTTP failures are
 * reported as a short reason, never as PHP warnings.
 */
function rtmpStatFetch(): array {
    $url = rtmpStatUrl();
    $context = stream_context_create(array(
        'http' => array(
            'timeout' => RTMP_STAT_TIMEOUT,
            'ignore_errors' => true,
        ),
    ));
    $body = @file_get_contents($url, false, $context);
    $status = 0;
    $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
    if ($scheme === 'http' || $scheme === 'https') {
        // PHP 8.5 deprecates the locally scoped $http_response_header; every
        // supported PHP version has the replacement function.
        $headers = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers()
            : null;
        if (is_array($headers)) {
            foreach ($headers as $header) {
                if (preg_match('~^HTTP/\S+\s+(\d{3})~', (string) $header, $match)) {
                    $status = (int) $match[1];
                }
            }
        }
    }
    if (!is_string($body)) {
        return array('ok' => false, 'body' => '', 'reason' => rtmpStatFailureReason($status));
    }
    if ($status !== 0 && $status !== 200) {
        return array('ok' => false, 'body' => '', 'reason' => 'HTTP ' . $status);
    }
    return array('ok' => true, 'body' => $body, 'reason' => '');
}

/**
 * Turns the last suppressed stream error into a short displayable reason.
 */
function rtmpStatFailureReason(int $status): string {
    if ($status !== 0) {
        return 'HTTP ' . $status;
    }
    $error = error_get_last();
    $message = is_array($error) && isset($error['message'])
        ? strtolower((string) $error['message'])
        : '';
    if (strpos($message, 'timed out') !== false) {
        return 'timeout';
    }
    if (strpos($message, 'refused') !== false || strpos($message, 'no such file') !== false) {
        return 'connection refused';
    }
    return 'unreachable';
}

/**
 * Reads and parses the endpoint; stats is null unless ok is true.
 */
function rtmpStatLoad(): array {
    if (rtmpStatDisabled()) {
        return array('ok' => false, 'error' => 'disabled', 'reason' => '', 'stats' => null);
    }
    $fetched = rtmpStatFetch();
    if (!$fetched['ok']) {
        return array('ok' => false, 'error' => 'unavailable', 'reason' => $fetched['reason'], 'stats' => null);
    }
    $stats = rtmpStatParse($fetched['body']);
    if ($stats === null) {
        return array(
            'ok' => false,
            'error' => 'invalid',
            'reason' => $fetched['body'] === '' ? 'empty response' : 'unexpected content',
            'stats' => null,
        );
    }
    return array('ok' => true, 'error' => '', 'reason' => '', 'stats' => $stats);
}

/**
 * Decodes one XML text tag, strips control characters and trims the value.
 */
function rtmpStatText(string $block, string $tag): string {
    $quoted = preg_quote($tag, '~');
    if (!preg_match('~<' . $quoted . '>(.*?)</' . $quoted . '>~s', $block, $match)) {
        return '';
    }
    $value = html_entity_decode($match[1], ENT_QUOTES | ENT_XML1, 'UTF-8');
    $value = preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
    return trim((string) $value);
}

/**
 * Parses one non-negative integer tag; missing or malformed values are 0.
 */
function rtmpStatInt(string $block, string $tag): int {
    $value = rtmpStatText($block, $tag);
    if ($value === '' || !preg_match('/^\d+$/', $value)) {
        return 0;
    }
    return max(0, (int) $value);
}

/**
 * Parses one signed integer tag (A-V sync may be negative).
 */
function rtmpStatSignedInt(string $block, string $tag): int {
    $value = rtmpStatText($block, $tag);
    if ($value === '' || !preg_match('/^-?\d+$/', $value)) {
        return 0;
    }
    return (int) $value;
}

/**
 * True when the block carries the self-closing state tag (e.g. <publishing/>).
 */
function rtmpStatHasFlag(string $block, string $tag): bool {
    return (bool) preg_match('~<' . preg_quote($tag, '~') . '(?:\s*/|>)~', $block);
}

/**
 * Human label for one RTMP client. Clients pulled by our own services set
 * -rtmp_flashver (restream/recorder), so they can be named reliably.
 */
function rtmpStatClientLabel(array $client): string {
    if (($client['role'] ?? '') === 'publishing') {
        return 'Publishing';
    }
    $flashver = strtolower((string) ($client['flashver'] ?? ''));
    if (strpos($flashver, 'restream') !== false) {
        return 'Restream';
    }
    if (strpos($flashver, 'recorder') !== false) {
        return 'Recorder';
    }
    return 'Playing';
}

/**
 * Parses the rtmp_stat XML. Returns null when the body is not rtmp_stat XML.
 */
function rtmpStatParse(string $xml): ?array {
    if (!preg_match('~<rtmp(?:\s[^>]*)?>~', $xml) || strpos($xml, '</rtmp>') === false) {
        return null;
    }
    $stats = array(
        'version' => rtmpStatText($xml, 'nginx_rtmp_version'),
        'server_uptime' => rtmpStatInt($xml, 'uptime'),
        'streams' => array(),
    );
    if (!preg_match_all('~<application>(.*?)</application>~s', $xml, $apps)) {
        return $stats;
    }
    foreach ($apps[1] as $app) {
        $application = rtmpStatText($app, 'name');
        if (!preg_match('~<live>(.*?)</live>~s', $app, $live)) {
            continue;
        }
        if (!preg_match_all('~<stream>(.*?)</stream>~s', $live[1], $matches)) {
            continue;
        }
        foreach ($matches[1] as $stream) {
            $streamName = rtmpStatText($stream, 'name');
            $clients = array();
            if (preg_match_all('~<client>(.*?)</client>~s', $stream, $clientMatches)) {
                foreach ($clientMatches[1] as $client) {
                    $clientAddress = rtmpStatText($client, 'address');
                    if ($clientAddress === '') {
                        $clientAddress = rtmpStatText($client, 'remote_addr');
                    }
                    $clients[] = array(
                        'role' => rtmpStatHasFlag($client, 'publishing') ? 'publishing' : 'playing',
                        'address' => $clientAddress,
                        'flashver' => rtmpStatText($client, 'flashver'),
                        'uptime' => intdiv(rtmpStatInt($client, 'time'), 1000),
                        'dropped' => rtmpStatInt($client, 'dropped'),
                        'avsync' => rtmpStatSignedInt($client, 'avsync'),
                    );
                }
            }
            $stats['streams'][] = array(
                'application' => $application,
                'name' => $streamName,
                'uptime' => intdiv(rtmpStatInt($stream, 'time'), 1000),
                'bw_in' => rtmpStatInt($stream, 'bw_in'),
                'bw_out' => rtmpStatInt($stream, 'bw_out'),
                'bytes_in' => rtmpStatInt($stream, 'bytes_in'),
                'bytes_out' => rtmpStatInt($stream, 'bytes_out'),
                'nclients' => rtmpStatInt($stream, 'nclients'),
                'publishing' => rtmpStatHasFlag($stream, 'publishing'),
                'clients' => $clients,
            );
        }
    }
    return $stats;
}
