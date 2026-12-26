<?php
// Copy this file to site-config.php (repo root, gitignored) and set a password.
// The live copy is read and written by /admin; keep it outside the document root.
return array(
        // Owner password for /admin. Required: /admin answers 503 while it is empty.
        'password' => '',
        // Plain-text prefix appended before the page title in the browser tab.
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
        // The events event this stream serves: live voting and operator access
        // both use this alias. Empty disables both.
        'eventAlias' => '',
        // Stream-side kill switch for live voting; false hides the voting UI
        // and makes /api/voting answer 503.
        'votingEnabled' => true,
        // Enable the chat panel on the live page. The chat is effective only
        // when chatSsoSecret is also non-empty.
        'chatEnabled' => false,
        // Shared HMAC secret with the events site (events sso.chat_secret).
        // Also signs operator-access and live-voting requests; never expose it.
        'chatSsoSecret' => '',
        // events base URL used by the chat SSO and the browser identity calls.
        // Local development: 'http://localhost' (events on port 80).
        'chatEventsUrl' => 'https://events.retroscene.org',
        // No operator password: any events user who manages `eventAlias`
        // becomes an operator after signing in to the chat.
);
