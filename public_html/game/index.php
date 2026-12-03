<?php
$const = include __DIR__.'/../const.php';
require_once __DIR__.'/../includes/chat_token.php';
header('Cache-Control: no-store');

$siteConfig = @include dirname(__DIR__, 2).'/site-config.php';
if (!is_array($siteConfig)) {
        $siteConfig = array();
}

$gameTitle = $const['gameTitle'] ?? 'ZEPPELIN RUN';
$assetVersion = (string) max(
        (int) @filemtime(__DIR__.'/assets/game.css'),
        (int) @filemtime(__DIR__.'/assets/game.js'),
        (int) @filemtime(__DIR__.'/assets/leaderboard.js')
);

$ssoSecret = isset($siteConfig['chatSsoSecret']) && is_string($siteConfig['chatSsoSecret'])
        ? $siteConfig['chatSsoSecret']
        : '';

$gameUser = null;
if ($const['chatEnabled'] && $ssoSecret !== '' && isset($_COOKIE['stream_chat']) && is_string($_COOKIE['stream_chat'])) {
        $claims = chatCookieDecode($_COOKIE['stream_chat'], $ssoSecret, time());
        if ($claims !== null) {
                $gameUser = array('name' => $claims['name']);
        }
}

$saving = $const['chatEnabled'] && $ssoSecret !== '';
$loginUrl = rtrim($const['chatEventsUrl'], '/').'/sso?return_to='.rawurlencode('/');

$config = array(
        'title' => $gameTitle,
        'api' => '/game/api.php',
        'user' => $gameUser,
        'saving' => $saving,
        'loginUrl' => $loginUrl,
);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
<link rel="stylesheet" href="/game/assets/game.css?v=<?php echo $assetVersion; ?>">
</head>
<body>
<div id="game-stage">
        <canvas id="c" width="320" height="180" aria-label="<?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> game field"></canvas>
</div>
<?php if ($gameUser === null): ?>
<div id="game-status">
<?php if ($saving): ?><a href="<?php echo htmlspecialchars($loginUrl, ENT_QUOTES, 'UTF-8'); ?>" target="_blank" rel="noopener">Log in via events to save scores</a>
<?php else: ?>Scores are read-only
<?php endif; ?>
</div>
<?php endif; ?>
<div id="diag" aria-hidden="true">{}</div>
<script>
window.gameConfig = <?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
</script>
<script src="/game/assets/leaderboard.js?v=<?php echo $assetVersion; ?>" defer></script>
<script src="/game/assets/game.js?v=<?php echo $assetVersion; ?>" defer></script>
</body>
</html>
