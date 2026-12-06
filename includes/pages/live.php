<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

$const = include(__DIR__.'/../const.php');
header('Cache-Control: no-store');

$recDir = dirname(__DIR__, 2).'/rec';
$activeWindow = 5;
$files = array_values(array_filter(
        array_diff(scandir($recDir), array('.', '..')),
        function ($f) use ($recDir, $activeWindow) {
                if ($f[0] === '.' || !is_file($recDir.'/'.$f)) {
                        return false;
                }
                $mtime = @filemtime($recDir.'/'.$f);
                return $mtime !== false && (time() - $mtime) >= $activeWindow;
        }
));
usort($files, function ($a, $b) use ($recDir) {
        $ta = (int) @filemtime($recDir.'/'.$a);
        $tb = (int) @filemtime($recDir.'/'.$b);
        return $tb <=> $ta;
});

define('RECORDINGS_FUNCTIONS', true);
require __DIR__.'/../format.php';

$initialFile = null;
if (isset($_GET['file']) && is_string($_GET['file']) && in_array($_GET['file'], $files, true)) {
        $initialFile = $_GET['file'];
}
$viewingRecording = $initialFile !== null;

$pageTitle = $const['titlePrefix'].' / '.($viewingRecording ? 'Recordings / '.formatName($initialFile) : 'live');
$activePage = 'live';

$chatScheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strcasecmp($_SERVER['HTTPS'], 'off') !== 0) ? 'https' : 'http';
$chatReturnTo = $chatScheme.'://'.(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '')
        .(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/');

$gameTitle = $const['gameTitle'] ?? 'ZEPPELIN RUN';

// The offline panel only needs to know whether the visitor is signed in so it
// can hide the login prompt. The chat cookie is decoded only when the chat is
// on and the secret exists; the uid, name and secret are never rendered.
require_once __DIR__.'/../chat_token.php';
$configFile = getenv('STREAM_CONFIG') ?: dirname(__DIR__, 2).'/site-config.php';
$siteConfig = is_file($configFile) ? @include $configFile : array();
if (!is_array($siteConfig)) {
        $siteConfig = array();
}
$chatSsoSecret = isset($siteConfig['chatSsoSecret']) && is_string($siteConfig['chatSsoSecret'])
        ? $siteConfig['chatSsoSecret']
        : '';
$offlineAuthed = false;
if ($const['chatEnabled'] && $chatSsoSecret !== '' && isset($_COOKIE['stream_chat']) && is_string($_COOKIE['stream_chat'])) {
        $claims = chatCookieDecode($_COOKIE['stream_chat'], $chatSsoSecret, time());
        if ($claims !== null) {
                $offlineAuthed = true;
        }
}
$offlineSaving = $const['chatEnabled'] && $chatSsoSecret !== '';
$offlineLoginUrl = rtrim($const['chatEventsUrl'], '/').'/sso?return_to='.rawurlencode($chatReturnTo);
$votingEventsBase = rtrim($const['chatEventsUrl'], '/');
$votingSsoUrl = $votingEventsBase.'/sso?return_to='.rawurlencode($chatReturnTo);

include __DIR__.'/../header.php';
?>
                        <div class="live-layout<?php echo $const['chatEnabled'] ? '' : ' live-layout-no-chat'; ?>">
                                <div class="live-video">
                                        <div class="video-frame">
                                                <video-js id="vid1" class="vjs-default-skin vjs-fill" controls<?php echo $viewingRecording ? ' autoplay' : ''; ?> muted playsinline>
<?php if ($viewingRecording): ?>
                                                        <source src="/rec/<?php echo htmlspecialchars(rawurlencode($initialFile), ENT_QUOTES, 'UTF-8')?>" type="video/mp4">
<?php else: ?>
                                                        <source src="<?php echo $const['hlsUrl']?>" type="application/x-mpegURL">
<?php endif; ?>
                                                </video-js>
                                                <div id="rec-label" class="rec-label"<?php echo $viewingRecording ? '' : ' hidden'; ?>>Playing: <?php echo htmlspecialchars(formatName($initialFile), ENT_QUOTES, 'UTF-8'); ?></div>
                                                <div id="offline-panel" class="offline-panel" hidden>
                                                        <div id="offline-intro">
                                                                <div class="offline-card offline-card-stream">
                                                                        <div class="offline-title">
                                                                                <span class="offline-icon-slot">
                                                                                        <svg class="offline-icon" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                                                                                                <path d="M3.05 3.05a7 7 0 0 0 0 9.9.5.5 0 0 1-.707.707 8 8 0 0 1 0-11.314.5.5 0 0 1 .707.707m2.122 2.122a4 4 0 0 0 0 5.656.5.5 0 1 1-.708.708 5 5 0 0 1 0-7.072.5.5 0 0 1 .708.708m5.656-.708a.5.5 0 0 1 .708 0 5 5 0 0 1 0 7.072.5.5 0 1 1-.708-.708 4 4 0 0 0 0-5.656.5.5 0 0 1 0-.708m2.122-2.12a.5.5 0 0 1 .707 0 8 8 0 0 1 0 11.313.5.5 0 0 1-.707-.707 7 7 0 0 0 0-9.9.5.5 0 0 1 0-.707zM10 8a2 2 0 1 1-4 0 2 2 0 0 1 4 0"/>
                                                                                                <path d="M1.9 1.9 14.1 14.1" fill="none" stroke="#ff6b6b" stroke-width="1.6" stroke-linecap="round"/>
                                                                                        </svg>
                                                                                </span>
                                                                                <span>Stream is offline</span>
                                                                        </div>
<?php if (!empty($files)): $latest = $files[0]; ?>
                                                                        <a id="offline-recording" class="offline-recording-link" href="/rec/<?php echo htmlspecialchars(rawurlencode($latest), ENT_QUOTES, 'UTF-8')?>" download="<?php echo htmlspecialchars($latest, ENT_QUOTES, 'UTF-8')?>" data-file="<?php echo htmlspecialchars($latest, ENT_QUOTES, 'UTF-8')?>" data-title="<?php echo htmlspecialchars(formatName($latest), ENT_QUOTES, 'UTF-8')?>">Watch latest recording</a>
<?php endif; ?>
                                                                </div>
                                                                <div class="offline-card offline-card-game">
                                                                        <a id="offline-play" class="offline-game-link" href="/game/">
                                                                                <svg class="offline-blimp" viewBox="2 8 55 26" aria-hidden="true" focusable="false" shape-rendering="crispEdges">
                                                                                        <defs>
                                                                                                <clipPath id="offline-blimp-hull"><ellipse cx="30" cy="20" rx="17" ry="8.5"/></clipPath>
                                                                                        </defs>
                                                                                        <g fill="#d70000" stroke="#000" stroke-width="1">
                                                                                                <path d="M4 13 L22 14.5 L22 16 L6 17 Z"/>
                                                                                                <path d="M4 27 L22 25.5 L22 24 L6 23 Z"/>
                                                                                        </g>
                                                                                        <ellipse cx="30" cy="20" rx="17" ry="8.5" fill="#fff"/>
                                                                                        <g clip-path="url(#offline-blimp-hull)">
                                                                                                <rect x="12" y="23.2" width="36" height="6" fill="#d7d7d7"/>
                                                                                                <rect x="12" y="18" width="36" height="4" fill="#ff0000"/>
                                                                                        </g>
                                                                                        <ellipse cx="30" cy="20" rx="17" ry="8.5" fill="none" stroke="#000" stroke-width="2"/>
                                                                                        <rect x="20" y="26" width="20" height="7" fill="#000"/>
                                                                                        <rect x="21" y="27" width="18" height="5" fill="#0000d7"/>
                                                                                        <g fill="#ffff00">
                                                                                                <rect x="23" y="28" width="2" height="2"/>
                                                                                                <rect x="28" y="28" width="2" height="2"/>
                                                                                                <rect x="33" y="28" width="2" height="2"/>
                                                                                        </g>
                                                                                        <rect x="21" y="32" width="18" height="1" fill="#000"/>
                                                                                        <ellipse cx="48" cy="20" rx="3" ry="5.5" fill="#4a4a4a" stroke="#000" stroke-width="1"/>
                                                                                        <g class="offline-blimp-prop" fill="#fff">
                                                                                                <rect x="47" y="13.5" width="2" height="13"/>
                                                                                                <rect x="44" y="19" width="8" height="2"/>
                                                                                        </g>
                                                                                        <rect x="47" y="19" width="2" height="2" fill="#000"/>
                                                                                </svg>
                                                                                <span class="offline-game-text">
                                                                                        <span class="offline-game-kicker">Play</span>
                                                                                        <span class="offline-game-title"><?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></span>
                                                                                </span>
                                                                        </a>
<?php if ($offlineSaving): ?>
                                                                        <div id="offline-user" class="offline-user"<?php echo $offlineAuthed ? ' hidden' : ''; ?>>
                                                                                <a href="<?php echo htmlspecialchars($offlineLoginUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener">Log in via events to save scores</a>
                                                                        </div>
<?php else: ?>
                                                                        <div id="offline-user" class="offline-user">Scores are read-only</div>
<?php endif; ?>
                                                                </div>
                                                        </div>
                                                        <div id="offline-game" hidden>
                                                                <button id="offline-game-close" type="button" aria-label="Close game"><span class="offline-game-close-mark" aria-hidden="true">×</span><span class="offline-game-close-label">Close game</span></button>
                                                                <iframe id="offline-game-frame" data-src="/game/" title="<?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"></iframe>
                                                        </div>
                                                </div>
                                                <div id="offline-live" class="offline-live" hidden>
                                                        <span>Stream is live</span>
                                                        <button id="offline-watch-live" class="btn btn-danger btn-sm" type="button">Watch live</button>
                                                </div>
                                        </div>
                                </div>
<?php if ($const['chatEnabled']): ?>
                                <div class="live-chat">
                                        <section id="chat-panel" class="chat-panel" aria-label="Live chat">
                                                <div class="chat-head">
                                                        <button id="chat-online-toggle" class="chat-online-toggle" type="button" aria-expanded="false" aria-controls="chat-online-list"><span id="chat-online-label">Online (0)</span></button>
                                                </div>
                                                <div id="chat-online-list" class="chat-online-list" aria-label="Online users" hidden></div>
                                                <div id="chat-messages" class="chat-messages" aria-live="polite"></div>
                                                <button id="chat-new" class="chat-new" type="button" hidden>0 new messages &darr;</button>
                                                <div id="chat-status" class="chat-status" role="status"></div>
                                                <div id="chat-login" class="chat-login" hidden>
                                                        <a id="chat-login-link" href="<?php echo htmlspecialchars(rtrim($const['chatEventsUrl'], '/').'/sso?return_to='.rawurlencode($chatReturnTo), ENT_QUOTES, 'UTF-8')?>">Log in via events</a> to chat.
                                                </div>
                                                <form id="chat-form" class="chat-composer" hidden>
                                                        <textarea id="chat-text" class="chat-text" maxlength="256" rows="1" placeholder="Message…"></textarea>
                                                        <div class="chat-composer-side">
                                                                <span class="chat-count">0/256</span>
                                                                <button type="submit" class="btn btn-secondary btn-sm">Send</button>
                                                        </div>
                                                </form>
                                        </section>
<?php if ($const['votingEnabled']): ?>
                                        <div id="voting-popup" class="voting-popup" hidden>
                                                <div id="voting-popup-card" class="voting-popup-card" role="dialog" aria-labelledby="voting-popup-title">
                                                        <div id="voting-popup-category" class="voting-popup-category" hidden></div>
                                                        <button type="button" class="voting-popup-close" aria-label="Dismiss voting card">&times;</button>
                                                        <div id="voting-popup-pill" class="voting-popup-pill"></div>
                                                        <div id="voting-popup-title" class="voting-popup-title"></div>
                                                        <div id="voting-popup-author" class="voting-popup-author"></div>
                                                        <div id="voting-popup-scale" class="voting-popup-scale"></div>
                                                        <div id="voting-popup-more" class="voting-popup-more" hidden></div>
                                                        <div id="voting-popup-status" class="voting-popup-status" role="status"></div>
                                                        <div id="voting-popup-guest" class="voting-popup-guest" hidden><a href="<?php echo htmlspecialchars($votingSsoUrl, ENT_QUOTES, 'UTF-8'); ?>">Log in via events</a> to vote.</div>
                                                </div>
                                        </div>
<?php endif; ?>
                                </div>
<?php endif; ?>
                        </div>

<div class="offcanvas offcanvas-end recordings-panel" tabindex="-1" id="recordingsPanel" aria-labelledby="recordingsPanelLabel">
        <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="recordingsPanelLabel">Recordings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
<?php if (empty($files)): ?>
                <p class="recording-empty">No recordings found</p>
<?php else: ?>
                <div class="recording-links">
<?php foreach ($files as $f): ?>
                        <a class="recording-link<?php echo $f === $initialFile ? ' active' : ''?>" data-file="<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8')?>" data-title="<?php echo htmlspecialchars(formatName($f), ENT_QUOTES, 'UTF-8')?>" href="/rec/<?php echo htmlspecialchars(rawurlencode($f), ENT_QUOTES, 'UTF-8')?>" download="<?php echo htmlspecialchars($f, ENT_QUOTES, 'UTF-8')?>"><?php echo htmlspecialchars(formatName($f), ENT_QUOTES, 'UTF-8')?></a>
<?php endforeach; ?>
                </div>
<?php endif; ?>
        </div>
</div>
<?php if ($const['votingEnabled']): ?>
<div class="offcanvas offcanvas-end voting-panel" tabindex="-1" id="votingPanel" aria-labelledby="votingPanelLabel">
        <div class="offcanvas-header">
                <h5 class="offcanvas-title" id="votingPanelLabel">Live voting</h5>
                <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Close"></button>
        </div>
        <div class="offcanvas-body">
                <p id="voting-panel-note" class="voting-panel-note"></p>
                <div id="voting-panel-list" class="voting-panel-list"></div>
                <p id="voting-panel-guest" class="voting-panel-guest" hidden><a href="<?php echo htmlspecialchars($votingSsoUrl, ENT_QUOTES, 'UTF-8'); ?>">Log in via events</a> to vote.</p>
        </div>
</div>
<?php endif; ?>
<script>
window.chatEventsUrl = <?php echo json_encode($const['chatEventsUrl'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.chatEventsBase = <?php echo json_encode(rtrim($const['chatEventsUrl'], '/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.streamLive = {
        url: <?php echo json_encode($const['hlsUrl'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        liveTitle: <?php echo json_encode($const['titlePrefix'].' / live', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        recordingTitle: <?php echo json_encode($const['titlePrefix'].' / Recordings / ', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>
};
window.streamInitialFile = <?php echo json_encode($initialFile, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
<?php if ($const['votingEnabled']): ?>
window.streamEventsBase = <?php echo json_encode($votingEventsBase, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.streamVoting = {
        enabled: true,
        stateUrl: '/api/voting',
        ssoUrl: <?php echo json_encode($votingSsoUrl, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>,
        pollMs: <?php echo (int) (getenv('VOTING_TEST_POLL_MS') ?: 5000); ?>,
        forceVisible: <?php echo getenv('VOTING_TEST_FORCE_VISIBLE') === '1' ? 'true' : 'false'; ?>
};
<?php endif; ?>
</script>
<script src="/assets/js/chat.js?v=<?php echo (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/js/chat.js'); ?>"></script>
                </main>
<?php if ($const['votingEnabled']): ?>
                <div id="voting-toast" class="voting-toast" role="status" aria-live="polite" hidden></div>
<?php endif; ?>
        </div>

<script>
const player = document.getElementById('vid1') ? videojs('vid1') : null;
const liveStatsUrl = '/api/stats?live=1';

function startUnmuted(instance) {
        if (!instance) {
                return;
        }
        instance.ready(function () {
                instance.muted(false);
                var playPromise = instance.play();
                if (playPromise && playPromise.catch) {
                        playPromise.catch(function () {
                                // Browsers block unmuted autoplay; fall back to
                                // muted playback and unmute on the first gesture.
                                instance.muted(true);
                                var mutedPlay = instance.play();
                                if (mutedPlay && mutedPlay.catch) {
                                        mutedPlay.catch(function () {});
                                }
                                function unmute() {
                                        instance.muted(false);
                                        document.removeEventListener('pointerdown', unmute);
                                        document.removeEventListener('keydown', unmute);
                                }
                                document.addEventListener('pointerdown', unmute, { once: true });
                                document.addEventListener('keydown', unmute, { once: true });
                        });
                }
        });
}
startUnmuted(player);

window.streamIsOnline = false;
setInterval(updateNumViewers, 10000);
updateNumViewers();
function setLiveCount(count) {
        var counter = document.getElementById('nav-live-count');
        if (!counter) {
                return;
        }
        if (count > 0) {
                counter.textContent = String(count);
                counter.hidden = false;
        } else {
                counter.textContent = '';
                counter.hidden = true;
        }
}
function updateNumViewers() {
        var liveLink = document.getElementById('nav-live');
        if (!liveLink) {
                return;
        }
        if (document.body.getAttribute('data-viewing') === 'recording') {
                setLiveCount(0);
                return;
        }
        if (!window.streamIsOnline) {
                setLiveCount(0);
                return;
        }
        fetch(liveStatsUrl).then(response => response.json()).then(response => {
                var count = response.streams && response.streams.main != undefined
                        ? Number(response.streams.main)
                        : 0;
                setLiveCount(count > 0 ? count : 0);
        }).catch(function () {});
}
</script>
<script src="/assets/js/live.js?v=<?php echo (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/js/live.js'); ?>"></script>
<?php if ($const['votingEnabled']): ?>
<script src="/assets/js/voting.js?v=<?php echo (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/js/voting.js'); ?>"></script>
<?php endif; ?>

</body>
</html>
