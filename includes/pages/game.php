<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

$const = include __DIR__.'/../const.php';
require_once __DIR__.'/../chat_token.php';
header('Cache-Control: no-store');

$siteConfig = @include dirname(__DIR__, 2).'/site-config.php';
if (!is_array($siteConfig)) {
        $siteConfig = array();
}

$gameTitle = $const['gameTitle'] ?? 'ZEPPELIN RUN';
$assetVersion = (string) max(
        (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/game/game.css'),
        (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/game/game.js'),
        (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/game/leaderboard.js')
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

$config = array(
        'title' => $gameTitle,
        'api' => '/api/game',
        'user' => $gameUser,
        'saving' => $saving,
);
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?></title>
<link rel="stylesheet" href="/assets/game/game.css?v=<?php echo $assetVersion; ?>">
</head>
<body>
<div id="game-stage">
        <canvas id="c" width="320" height="180" aria-label="<?php echo htmlspecialchars($gameTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?> game field"></canvas>
</div>
<div id="diag" aria-hidden="true">{}</div>
<script>
window.gameConfig = <?php echo json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE); ?>;
</script>
<script src="/assets/game/leaderboard.js?v=<?php echo $assetVersion; ?>" defer></script>
<script src="/assets/game/game.js?v=<?php echo $assetVersion; ?>" defer></script>
</body>
</html>
