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
        'votingEventAlias' => '',
        'votingEnabled' => true,
);

// Editable branding lives in the untracked site-config.php at the repo root.
// The password and other admin keys stay private; only these fields are exposed.
$siteConfig = array();
$configFile = getenv('STREAM_CONFIG') ?: dirname(__DIR__).'/site-config.php';
if (is_file($configFile)) {
        $siteConfig = @include $configFile;
        if (is_array($siteConfig)) {
                foreach (array('titlePrefix', 'header', 'icon', 'iconLink', 'chatEventsUrl', 'gameTitle', 'gameDayTimezone', 'votingEventAlias') as $key) {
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
                // The alias is used verbatim in events API calls; keep it short
                // and free of stray whitespace from hand-edited configs.
                $const['votingEventAlias'] = substr(trim($const['votingEventAlias']), 0, 32);
                if (isset($siteConfig['chatEnabled'])) {
                        $const['chatEnabled'] = (bool) $siteConfig['chatEnabled'];
                }
                if (array_key_exists('votingEnabled', $siteConfig)) {
                        $const['votingEnabled'] = (bool) $siteConfig['votingEnabled'];
                }
        }
}

// The chat is on only when both the admin toggle and the SSO secret are set.
// The secret itself stays in site-config.php and is never copied into $const.
$const['chatEnabled'] = !empty($const['chatEnabled']) && !empty($siteConfig['chatSsoSecret']);

// Live voting needs a valid alias and an enabled chat; the config flag can
// additionally kill it without touching the chat.
$const['votingEnabled'] = votingEffectiveEnabled($siteConfig, $const);

return $const;
