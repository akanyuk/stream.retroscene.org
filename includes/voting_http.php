<?php
/**
 * Stream-side helpers for the events live-voting API.
 *
 * Requests are signed as HMAC-SHA256 over "stream-live-voting\n" . $body using
 * the shared chat SSO secret; the events site verifies that signature. The
 * validators here shape untrusted events responses before the stream trusts
 * or caches them.
 */

/**
 * Returns the canonical string that the request signature covers.
 */
function votingCanonical(string $body): string {
    return "stream-live-voting\n" . $body;
}

/**
 * Returns the lowercase hex HMAC-SHA256 signature for $body.
 */
function votingSign(string $body, string $secret): string {
    return hash_hmac('sha256', votingCanonical($body), $secret);
}

/**
 * Builds a signed-request body, or null when it cannot be encoded.
 *
 * Field order is fixed (action, alias, ts, uid, extras) so the events side can
 * verify the exact bytes; uid is included only for an authenticated request.
 */
function votingRequestBody(string $action, string $alias, int $uid, int $now, array $extra = array()): ?string {
    $body = array(
        'action' => $action,
        'alias' => $alias,
        'ts' => $now,
    );
    if ($uid > 0) {
        $body['uid'] = $uid;
    }
    foreach ($extra as $key => $value) {
        $body[$key] = $value;
    }
    $encoded = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return $encoded === false ? null : $encoded;
}

/**
 * Returns the events live-voting endpoint for $base.
 */
function votingEventsUrl(string $base): string {
    return rtrim($base, '/') . '/api/stream/live-voting';
}

/**
 * Validates and normalizes an events public-state response.
 *
 * Only the known public fields are copied; anything malformed yields null.
 */
function votingStatePayload($payload): ?array {
    if (!is_array($payload)) {
        return null;
    }
    if (!array_key_exists('open', $payload) || !is_bool($payload['open'])) {
        return null;
    }
    $state = array('open' => $payload['open']);

    $state['category'] = null;
    if (array_key_exists('category', $payload) && $payload['category'] !== null) {
        if (!is_string($payload['category'])) {
            return null;
        }
        $state['category'] = $payload['category'];
    }

    foreach (array('coming', 'end') as $key) {
        $state[$key] = null;
        if (!array_key_exists($key, $payload) || $payload[$key] === null) {
            continue;
        }
        $announcement = $payload[$key];
        if (!is_array($announcement) || !isset($announcement['title']) || !is_string($announcement['title'])) {
            return null;
        }
        $description = $announcement['description'] ?? '';
        if (!is_string($description)) {
            return null;
        }
        $state[$key] = array('title' => $announcement['title'], 'description' => $description);
    }

    $state['current'] = null;
    if (array_key_exists('current', $payload) && $payload['current'] !== null) {
        $current = $payload['current'];
        if (is_string($current) && ctype_digit($current)) {
            $current = (int) $current;
        }
        if (!is_int($current) || $current <= 0) {
            return null;
        }
    } else {
        $current = null;
    }

    if (!array_key_exists('works', $payload) || !is_array($payload['works']) || !array_is_list($payload['works'])) {
        return null;
    }
    $works = array();
    foreach ($payload['works'] as $work) {
        if (!is_array($work)) {
            return null;
        }
        if (!array_key_exists('id', $work)) {
            return null;
        }
        $id = $work['id'];
        if (is_string($id) && ctype_digit($id)) {
            $id = (int) $id;
        }
        if (!is_int($id) || $id <= 0) {
            return null;
        }
        if (!isset($work['title']) || !is_string($work['title'])) {
            return null;
        }
        if (!isset($work['competitionTitle']) || !is_string($work['competitionTitle'])) {
            return null;
        }
        if (!isset($work['position']) || !is_int($work['position'])) {
            return null;
        }
        $startedAt = $work['startedAt'] ?? 0;
        if (!is_int($startedAt)) {
            return null;
        }
        $screenshot = $work['screenshot'] ?? '';
        if (!is_string($screenshot)) {
            return null;
        }
        if ($screenshot !== '' && !preg_match('#^https?://#i', $screenshot)) {
            return null;
        }
        $options = $work['options'] ?? array();
        if (!is_array($options) || !array_is_list($options)) {
            return null;
        }
        $cleanOptions = array();
        foreach ($options as $option) {
            if (!is_int($option) && !is_string($option)) {
                return null;
            }
            $cleanOptions[] = $option;
        }
        $works[] = array(
            'id' => $id,
            'title' => $work['title'],
            'competitionTitle' => $work['competitionTitle'],
            'position' => $work['position'],
            'startedAt' => $startedAt,
            'screenshot' => $screenshot,
            'options' => $cleanOptions,
        );
    }
    $state['works'] = $works;
    if ($current !== null) {
        foreach ($works as $work) {
            if ($work['id'] === $current) {
                $state['current'] = $current;
                break;
            }
        }
    }
    return $state;
}

/**
 * Validates an events votes response and returns a workID => int map.
 */
function votingVotesPayload($payload): ?array {
    if (!is_array($payload) || !isset($payload['voted']) || !is_array($payload['voted'])) {
        return null;
    }
    $voted = array();
    foreach ($payload['voted'] as $workID => $vote) {
        if (is_string($workID) && ctype_digit($workID)) {
            $workID = (int) $workID;
        }
        if (!is_int($workID) || $workID <= 0) {
            return null;
        }
        if (is_string($vote) && preg_match('/^-?[0-9]+$/D', $vote)) {
            $vote = (int) $vote;
        }
        if (!is_int($vote)) {
            return null;
        }
        $voted[$workID] = $vote;
    }
    return $voted;
}

/**
 * Reports whether stream-side live voting should run.
 *
 * The kill switch disables only on an explicit false; the event alias must be
 * a safe slug; and the event chat must be enabled for the eligibility check.
 */
function votingEffectiveEnabled(array $siteConfig, array $const): bool {
    if (array_key_exists('votingEnabled', $siteConfig) && $siteConfig['votingEnabled'] === false) {
        return false;
    }
    // `eventAlias` is the current key; `votingEventAlias` is read only when
    // the new key is absent, so an explicitly empty alias disables voting.
    $alias = array_key_exists('eventAlias', $siteConfig)
        ? $siteConfig['eventAlias']
        : ($siteConfig['votingEventAlias'] ?? '');
    if (!is_string($alias) || !preg_match('/^[a-z0-9_-]{1,32}$/D', $alias)) {
        return false;
    }
    return !empty($const['chatEnabled']);
}
