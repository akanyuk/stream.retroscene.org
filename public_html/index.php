<?php
$const = include(__DIR__.'/const.php');
$pageTitle = $const['titlePrefix'].' / live';
$activePage = 'live';
$chatScheme = (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== '' && strcasecmp($_SERVER['HTTPS'], 'off') !== 0) ? 'https' : 'http';
$chatReturnTo = $chatScheme.'://'.(isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '')
        .(isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/');
include __DIR__.'/includes/header.php';
?>
                        <div class="row g-3 live-layout">
                                <div class="col-lg-8 col-12">
                                        <video-js id="vid1" class="vjs-default-skin vjs-fluid" controls autoplay muted playsinline>
                                                <source src="<?php echo $const['hlsUrl']?>" type="application/x-mpegURL">
                                        </video-js>
                                </div>
<?php if ($const['chatEnabled']): ?>
                                <div class="col-lg-4 col-12">
                                        <section id="chat-panel" class="chat-panel" aria-label="Live chat">
                                                <div class="chat-header">Chat</div>
                                                <div id="chat-messages" class="chat-messages" aria-live="polite"></div>
                                                <button id="chat-new" class="chat-new" type="button" hidden>0 new messages &darr;</button>
                                                <div id="chat-status" class="chat-status" role="status"></div>
                                                <div id="chat-login" class="chat-login" hidden>
                                                        <a id="chat-login-link" href="<?php echo htmlspecialchars(rtrim($const['chatEventsUrl'], '/').'/sso?return_to='.rawurlencode($chatReturnTo), ENT_QUOTES, 'UTF-8')?>">Log in via events</a> to chat.
                                                </div>
                                                <form id="chat-form" class="chat-composer" hidden>
                                                        <textarea id="chat-text" class="chat-text" maxlength="1000" rows="1" placeholder="Message…"></textarea>
                                                        <div class="chat-composer-side">
                                                                <span class="chat-count">0/1000</span>
                                                                <button type="submit" class="btn btn-secondary btn-sm">Send</button>
                                                        </div>
                                                </form>
                                        </section>
                                </div>
<?php endif; ?>
                        </div>
<script>
window.chatEventsUrl = <?php echo json_encode($const['chatEventsUrl'], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
window.chatEventsBase = <?php echo json_encode(rtrim($const['chatEventsUrl'], '/'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
</script>
<script src="/chat.js"></script>
<?php include __DIR__.'/includes/footer.php'; ?>
