<?php
require_once __DIR__.'/voting_http.php';

$const = array(
        'titlePrefix' => 'DiHalt 2025 Winter',
        'header' => 'DiHalt 2025 Winter',
        'icon' => '',
        'iconLink' => '',
        'hlsUrl' => '/hls/main.m3u8',
        'chatEventsUrl' => 'https://events.retroscene.org',
        'chatEnabled' => false,
        'gameTitle' => 'ZEPPELIN RUN',
        'gameDayTimezone' => 'Europe/Moscow',
        'eventAlias' => '',
        'votingEnabled' => true,
);

// Editable branding lives in the untracked site-config.php at the repo root.
// The password and other admin keys stay private; only these fields are exposed.
$siteConfig = array();
$configFile = getenv('STREAM_CONFIG') ?: dirname(__DIR__).'/site-config.php';
if (is_file($configFile)) {
        $siteConfig = @include $configFile;
        // An empty or broken config returns 1/null; fall back to defaults.
        if (!is_array($siteConfig)) {
                $siteConfig = array();
        }
        foreach (array('titlePrefix', 'header', 'icon', 'iconLink', 'chatEventsUrl', 'gameTitle', 'gameDayTimezone') as $key) {
                if (isset($siteConfig[$key]) && is_string($siteConfig[$key])) {
                        $const[$key] = $siteConfig[$key];
                }
        }
        // An empty configured game title falls back to the default.
        // gameDayTimezone is left raw; gameDayKey() validates it.
        if ($const['gameTitle'] === '') {
                $const['gameTitle'] = 'ZEPPELIN RUN';
        }
        if ($const['iconLink'] === '' && isset($siteConfig['eventsUrl']) && is_string($siteConfig['eventsUrl'])) {
                $const['iconLink'] = $siteConfig['eventsUrl'];
        }
        // `eventAlias` is the current key; an older config may still carry
        // `votingEventAlias`. The alias is used verbatim in events API calls,
        // so keep it free of stray whitespace from hand-edited configs.
        $alias = array_key_exists('eventAlias', $siteConfig)
                ? $siteConfig['eventAlias']
                : (isset($siteConfig['votingEventAlias']) ? $siteConfig['votingEventAlias'] : '');
        if (is_string($alias)) {
                $const['eventAlias'] = substr(trim($alias), 0, 32);
        }
        if (isset($siteConfig['chatEnabled'])) {
                $const['chatEnabled'] = (bool) $siteConfig['chatEnabled'];
        }
}

// The chat is on only when both the admin toggle and the SSO secret are set.
// The secret itself stays in site-config.php and is never copied into $const.
$const['chatEnabled'] = !empty($const['chatEnabled']) && !empty($siteConfig['chatSsoSecret']);

// Live voting needs a valid alias and an enabled chat; the config switch can
// additionally kill it. Validate the trimmed alias the same value exposes.
$votingConfig = $siteConfig;
$votingConfig['eventAlias'] = $const['eventAlias'];
$const['votingEnabled'] = votingEffectiveEnabled($votingConfig, $const);

return $const;
