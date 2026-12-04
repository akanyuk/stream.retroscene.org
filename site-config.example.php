<?php
// Copy this file to site-config.php (repo root, gitignored) and set a password.
// The live copy is read and written by /admin; keep it outside the document root.
return array(
        'password' => '',
        'titlePrefix' => 'DiHalt 2025 Winter',
        // May contain HTML; it is rendered as-is in the public header.
        'header' => 'DiHalt 2025 Winter',
        // Optional icon image (http(s) URL or root-relative path) and its link.
        'icon' => '',
        'iconLink' => '',
        // Game title shown in the offline panel, game menu, iframe title and
        // chat announcements; empty means ZEPPELIN RUN (max 32 characters).
        'gameTitle' => 'ZEPPELIN RUN',
        // Timezone for the daily game board reset (any PHP timezone identifier).
        'gameDayTimezone' => 'Europe/Moscow',
        // events live voting: event alias and a stream-side kill switch.
        'votingEventAlias' => '',
        'votingEnabled' => true,
        'chatEnabled' => false,
        'chatSsoSecret' => '',
        // events base URL used by the chat SSO and the browser identity calls.
        // Local development: 'http://localhost' (events on port 80).
        'chatEventsUrl' => 'https://events.retroscene.org',
        // Partial admin role: Recordings, Chat and Game, with read-only Branding.
        // The owner sets the password and enables the role in /admin → Settings.
        'operatorEnabled' => false,
        'operatorPassword' => '',
);
