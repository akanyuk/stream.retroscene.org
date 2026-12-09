<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

// Admin UI: reachable only by its direct link (/admin); no navigation entry points here.
define('RECORDINGS_FUNCTIONS', true);
require __DIR__.'/../format.php';
require __DIR__.'/../restream.php';
require __DIR__.'/../rtmp_stats.php';
require __DIR__.'/../viewer_count.php';
require __DIR__.'/../chat_token.php';

const ADMIN_SESSION = 'stream_admin_sid';
const ADMIN_LOGOUT_COOKIE = 'stream_admin_logout';
const ADMIN_IDLE = 3600;
define('ADMIN_CONFIG', getenv('STREAM_ADMIN_CONFIG') ?: __DIR__.'/../../site-config.php');
const ADMIN_REC_DIR = __DIR__.'/../../rec';

header('Cache-Control: no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow');

function adminEsc($value, $flags = ENT_QUOTES) {
        return htmlspecialchars((string) $value, $flags, 'UTF-8');
}

/**
 * Last lines of a text file, reading at most the last $bytes of it.
 */
function adminTail(string $path, int $bytes = 262144, int $lines = 50): array {
        $size = @filesize($path);
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
                return array();
        }
        $start = ($size !== false && $size > $bytes) ? $size - $bytes : 0;
        if ($start > 0 && @fseek($handle, $start) !== 0) {
                @rewind($handle);
                $start = 0;
        }
        $data = @stream_get_contents($handle);
        @fclose($handle);
        if (!is_string($data) || $data === '') {
                return array();
        }
        $parts = preg_split('/\r?\n/', $data);
        if (!is_array($parts)) {
                return array();
        }
        if ($start > 0 && $parts !== array()) {
                array_shift($parts); // partial first line
        }
        $parts = array_values(array_filter($parts, function ($line) {
                return $line !== '';
        }));
        return array_slice($parts, -$lines);
}

function adminPageStart($title) {
        header('Content-Type: text/html; charset=utf-8');
        ?><!DOCTYPE html>
<html lang="en">
<head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex,nofollow">
        <title><?php echo adminEsc($title)?></title>
        <link rel="stylesheet" href="/assets/vendor/bootstrap/bootstrap-5.3.9.min.css">
        <link href="/assets/css/cover.css?v=<?php echo (int) @filemtime(dirname(__DIR__, 2).'/public_html/assets/css/cover.css'); ?>" rel="stylesheet">
        <style>
                html { background-color: transparent; }
                body.admin-body { display: block; text-align: left; box-shadow: none; background-image: none; }
                .admin-wrap { max-width: 56em; margin: 0 auto; padding: 2rem 1rem 4rem; }
                .admin-card { background: rgba(255, 255, 255, .06); border: 1px solid rgba(255, 255, 255, .15); border-radius: .5rem; padding: 1.25rem; }
                .admin-card .form-control { max-width: 34em; }
                .admin-card > summary { cursor: pointer; font-weight: 700; }
                .admin-body .form-text { color: rgba(255, 255, 255, .7); }
                .admin-tabs { display: flex; gap: .25rem; margin-bottom: 1.5rem; border-bottom: 1px solid rgba(255, 255, 255, .15); }
                .admin-tab { padding: .5rem .9rem; font-weight: 700; color: rgba(255, 255, 255, .6); background: transparent; border: 0; border-bottom: 2px solid transparent; }
                .admin-tab:hover, .admin-tab:focus { color: #fff; }
                .admin-tab.active { color: #fff; border-bottom-color: #fff; }
                .recording-download { color: rgba(255, 255, 255, .7); text-decoration: underline; }
                .recording-download:hover, .recording-download:focus { color: #fff; }
                #admin-panel-game tbody .btn-danger { width: 5.5rem; }
                #admin-panel-game pre { max-height: 24em; overflow: auto; background: rgba(0, 0, 0, .25); border-radius: .35rem; padding: .75rem; }
                .table-dark { --bs-table-bg: transparent; }
        </style>
</head>
<body class="admin-body text-white">
<div class="admin-wrap">
<?php
}

function adminPageEnd($defaultTab = 'stream') {
        ?>
</div>
<script>
(function () {
        var tabs = Array.prototype.slice.call(document.querySelectorAll('[data-admin-tab]'));
        var panels = Array.prototype.slice.call(document.querySelectorAll('[data-admin-panel]'));
        if (!tabs.length || !panels.length) {
                return;
        }
        var tabKey = 'streamAdminTab2';
        var current = '';

        function activate(name, updateHash) {
                var tab = null;
                var panel = null;
                tabs.forEach(function (item) {
                        if (item.getAttribute('data-admin-tab') === name) {
                                tab = item;
                        }
                        item.classList.toggle('active', item.getAttribute('data-admin-tab') === name);
                        item.setAttribute('aria-selected', item === tab ? 'true' : 'false');
                });
                panels.forEach(function (item) {
                        if (item.getAttribute('data-admin-panel') === name) {
                                panel = item;
                        }
                        item.hidden = item.getAttribute('data-admin-panel') !== name;
                });
                if (!tab || !panel) {
                        return false;
                }
                current = name;
                try {
                        sessionStorage.setItem(tabKey, name);
                } catch (error) {}
                if (updateHash) {
                        window.history.replaceState(null, '', '#' + name);
                }
                return true;
        }

        tabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                        if (activate(tab.getAttribute('data-admin-tab'), true)) {
                                try {
                                        window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
                                } catch (error) {
                                        window.scrollTo(0, 0);
                                }
                        }
                });
        });

        var initial = window.location.hash.replace(/^#/, '');
        if (!initial) {
                try {
                        initial = sessionStorage.getItem(tabKey) || '';
                } catch (error) {}
        }
        if (!activate(initial, false)) {
                activate('<?php echo adminEsc($defaultTab)?>', false);
        }
})();

(function () {
        var key = 'streamAdminScrollY';
        document.addEventListener('submit', function (event) {
                var form = event.target;
                if (!form || !form.hasAttribute('data-keep-scroll') || event.defaultPrevented) {
                        return;
                }
                try {
                        sessionStorage.setItem(key, String(window.scrollY));
                } catch (error) {}
        }, false);

        var restore = null;
        try {
                restore = sessionStorage.getItem(key);
                if (restore !== null) {
                        sessionStorage.removeItem(key);
                }
        } catch (error) {}
        if (restore !== null) {
                var top = parseInt(restore, 10);
                if (!isNaN(top)) {
                        window.addEventListener('load', function () {
                                try {
                                        window.scrollTo({ top: top, left: 0, behavior: 'instant' });
                                } catch (error) {
                                        window.scrollTo(0, top);
                                }
                        });
                }
        }
})();
</script>
</body>
</html>
<?php
}

function adminRenderFlash($flash) {
        if (!is_array($flash) || empty($flash['message'])) {
                return;
        }
        $type = isset($flash['type']) ? $flash['type'] : 'info';
        if (!in_array($type, array('success', 'danger', 'warning', 'info'), true)) {
                $type = 'info';
        }
        echo '<div class="alert alert-'.$type.'" role="alert">'.adminEsc($flash['message']).'</div>';
}

function adminLoadConfig() {
        if (!is_file(ADMIN_CONFIG)) {
                return null;
        }
        $config = @include ADMIN_CONFIG;
        return is_array($config) ? $config : null;
}

function adminSaveConfig($config) {
        $php = "<?php\n// Editable site settings generated by /admin; this file is gitignored.\nreturn ".var_export($config, true).";\n";
        $saved = @file_put_contents(ADMIN_CONFIG, $php, LOCK_EX) !== false;
        if ($saved && function_exists('opcache_invalidate')) {
                @opcache_invalidate(ADMIN_CONFIG, true);
        }
        return $saved;
}

function adminSessionStart() {
        if (session_status() === PHP_SESSION_ACTIVE) {
                return;
        }
        ini_set('session.gc_maxlifetime', (string) ADMIN_IDLE);
        session_name(ADMIN_SESSION);
        session_set_cookie_params(array(
                'lifetime' => 0,
                'path' => '/',
                'httponly' => true,
                'samesite' => 'Lax',
                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ));
        session_start();
}

function adminDestroySession() {
        $_SESSION = array();
        if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
        }
        session_destroy();
}

/**
 * Resolves the configured event alias (new key, legacy fallback), or ''.
 */
function adminEventAlias($config) {
        $alias = array_key_exists('eventAlias', $config)
                ? $config['eventAlias']
                : (isset($config['votingEventAlias']) ? $config['votingEventAlias'] : '');
        if (!is_string($alias)) {
                return '';
        }
        $alias = trim($alias);
        return preg_match('/^[a-z0-9_-]{1,32}$/D', $alias) === 1 ? $alias : '';
}

/**
 * Browser-facing events base URL, preferring the admin config snapshot.
 */
function adminEventsBase($config, $const) {
        $base = isset($config['chatEventsUrl']) && is_string($config['chatEventsUrl'])
                ? $config['chatEventsUrl']
                : (isset($const['chatEventsUrl']) ? (string) $const['chatEventsUrl'] : '');
        return rtrim($base, '/');
}

/**
 * Derives an operator session from the signed chat cookie.
 *
 * Returns ['uid' => int, 'name' => string] when the cookie carries a live
 * grant for the configured event, or null otherwise. No password is involved.
 */
function adminOperatorFromCookie($config, $now) {
        if (isset($_COOKIE[ADMIN_LOGOUT_COOKIE]) && $_COOKIE[ADMIN_LOGOUT_COOKIE] !== '') {
                return null;
        }
        if (empty($config['chatEnabled'])) {
                return null;
        }
        $secret = isset($config['chatSsoSecret']) && is_string($config['chatSsoSecret'])
                ? $config['chatSsoSecret']
                : '';
        if ($secret === '') {
                return null;
        }
        $alias = adminEventAlias($config);
        if ($alias === '') {
                return null;
        }
        $value = isset($_COOKIE['stream_chat']) && is_string($_COOKIE['stream_chat'])
                ? $_COOKIE['stream_chat']
                : '';
        if ($value === '') {
                return null;
        }
        $claims = chatCookieDecode($value, $secret, $now);
        if (!is_array($claims) || !chatOperatorActive($claims, $alias, $now)) {
                return null;
        }
        $uid = isset($claims['uid']) ? (int) $claims['uid'] : 0;
        $name = isset($claims['name']) && is_string($claims['name']) ? trim($claims['name']) : '';
        if ($uid <= 0 || $name === '') {
                return null;
        }
        return array('uid' => $uid, 'name' => $name);
}

function adminForbidden($message = 'You do not have access to this action.') {
        http_response_code(403);
        adminPageStart('Forbidden');
        echo '<h1 class="h4 mb-3">Forbidden</h1>';
        echo '<p>'.adminEsc($message).'</p>';
        adminPageEnd();
        exit;
}

function adminAuthed() {
        // Sessions created before roles existed belong to the owner.
        if (empty($_SESSION['role']) && !empty($_SESSION['admin'])) {
                $_SESSION['role'] = 'owner';
        }
        // Only the owner keeps a password session; operators come from the
        // signed chat cookie and are re-derived on every request.
        if (empty($_SESSION['role']) || $_SESSION['role'] !== 'owner') {
                if (!empty($_SESSION['role'])) {
                        $_SESSION = array();
                }
                return false;
        }
        $last = isset($_SESSION['last_activity']) ? (int) $_SESSION['last_activity'] : 0;
        if (time() - $last > ADMIN_IDLE) {
                $_SESSION = array();
                adminFlash('warning', 'Session expired. Please log in again.');
                return false;
        }
        $_SESSION['last_activity'] = time();
        return 'owner';
}

/**
 * Sets the local logout marker that suppresses operator auto-login.
 */
function adminSetLogoutMarker() {
        setcookie(ADMIN_LOGOUT_COOKIE, '1', array(
                'expires' => 0,
                'path' => '/',
                'samesite' => 'Lax',
        ));
}

/**
 * Clears the local logout marker after an explicit login.
 */
function adminClearLogoutMarker() {
        setcookie(ADMIN_LOGOUT_COOKIE, '', array(
                'expires' => time() - 42000,
                'path' => '/',
                'samesite' => 'Lax',
        ));
}

function adminCsrf() {
        if (empty($_SESSION['csrf']) || !is_string($_SESSION['csrf'])) {
                $_SESSION['csrf'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf'];
}

function adminCsrfOk($token) {
        return is_string($token) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $token);
}

function adminFlash($type, $message) {
        $_SESSION['flash'] = array('type' => $type, 'message' => $message);
}

function adminTakeFlash() {
        $flash = isset($_SESSION['flash']) ? $_SESSION['flash'] : null;
        unset($_SESSION['flash']);
        return $flash;
}

function adminRedirect($location = '/admin') {
        header('Location: '.$location, true, 303);
        exit;
}

function adminCleanText($value, $maxLength) {
        $value = trim(preg_replace('/[\x00-\x1F\x7F]/', '', (string) $value));
        if (strlen($value) > $maxLength) {
                return null;
        }
        return $value;
}

function adminRecDir() {
        $dir = realpath(ADMIN_REC_DIR);
        return $dir !== false ? $dir : null;
}

function adminRecFiles() {
        $dir = adminRecDir();
        if ($dir === null) {
                return array();
        }
        $files = array();
        foreach (glob($dir.'/*.mp4') as $path) {
                $real = realpath($path);
                if (is_file($path) && $real !== false && dirname($real) === $dir) {
                        $files[] = array(
                                'name' => basename($path),
                                'size' => (int) filesize($path),
                                'mtime' => (int) filemtime($path),
                        );
                }
        }
        usort($files, function ($a, $b) {
                if ($a['mtime'] === $b['mtime']) {
                        return strcmp($a['name'], $b['name']);
                }
                return $b['mtime'] <=> $a['mtime'];
        });
        return $files;
}

function adminRecPath($name) {
        $dir = adminRecDir();
        if (
                $dir === null ||
                !is_string($name) ||
                $name === '' ||
                basename($name) !== $name ||
                strpos($name, '\\') !== false ||
                strpos($name, "\0") !== false ||
                substr($name, -4) !== '.mp4'
        ) {
                return null;
        }
        $path = $dir.'/'.$name;
        if (!is_file($path)) {
                return null;
        }
        $real = realpath($path);
        if ($real === false || dirname($real) !== $dir) {
                return null;
        }
        return $path;
}

function adminFormatSize($bytes) {
        $units = array('B', 'KB', 'MB', 'GB', 'TB');
        $value = (float) $bytes;
        $unit = 0;
        while ($value >= 1024 && $unit < count($units) - 1) {
                $value /= 1024;
                $unit++;
        }
        if ($unit === 0) {
                return sprintf('%d %s', $bytes, $units[$unit]);
        }
        return sprintf('%.1f %s', $value, $units[$unit]);
}

function adminFormatDuration($seconds) {
        $seconds = max(0, (int) $seconds);
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $rest = $seconds % 60;
        if ($days > 0) {
                return sprintf('%dd %02d:%02d:%02d', $days, $hours, $minutes, $rest);
        }
        return sprintf('%02d:%02d:%02d', $hours, $minutes, $rest);
}

function adminFormatBitrate($bits) {
        $bits = max(0, (int) $bits);
        if ($bits >= 1000000) {
                return sprintf('%.1f Mbit/s', $bits / 1000000);
        }
        return sprintf('%d kbit/s', (int) round($bits / 1000));
}

require __DIR__.'/../chat_store.php';
require __DIR__.'/../game_store.php';

$const = require __DIR__.'/../const.php';

$config = adminLoadConfig();
if (
        $config === null ||
        !isset($config['password']) ||
        !is_string($config['password']) ||
        $config['password'] === ''
) {
        http_response_code(503);
        error_log('admin: site-config.php is missing, unreadable or has no password');
        adminPageStart('Admin is not configured');
        echo '<h1 class="h4 mb-3">Admin is not configured</h1>';
        echo '<p>Create <code>site-config.php</code> in the repository root from <code>site-config.example.php</code> and set a password.</p>';
        adminPageEnd();
        exit;
}

adminSessionStart();

$requestMethod = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
$action = isset($_POST['action']) ? (string) $_POST['action'] : '';

if ($requestMethod === 'POST') {
        $csrf = isset($_POST['csrf']) ? $_POST['csrf'] : null;
        if (!adminCsrfOk($csrf)) {
                http_response_code(403);
                adminPageStart('Forbidden');
                echo '<h1 class="h4 mb-3">Forbidden</h1>';
                echo '<p>Invalid request token.</p>';
                adminPageEnd();
                exit;
        }

        if ($action === 'login') {
                $password = isset($_POST['password']) ? (string) $_POST['password'] : '';
                $role = null;
                if (hash_equals($config['password'], $password)) {
                        session_regenerate_id(true);
                        $_SESSION = array(
                                'role' => 'owner',
                                'last_activity' => time(),
                                'csrf' => bin2hex(random_bytes(32)),
                        );
                        adminClearLogoutMarker();
                        adminRedirect();
                }
                sleep(1);
                adminFlash('danger', 'Wrong password.');
                adminRedirect();
        }

        $role = adminAuthed();
        $operatorSession = $role ? null : adminOperatorFromCookie($config, time());
        if (!$role && $operatorSession === null) {
                adminForbidden('Please log in again.');
        }
        $isOwner = $role === 'owner';

        if ($action === 'logout') {
                // End only the stream admin session; the events session stays.
                // The marker keeps the chat cookie from signing the operator
                // straight back in, and a fresh login clears it.
                adminSetLogoutMarker();
                setcookie('stream_chat', '', array(
                        'expires' => time() - 42000,
                        'path' => '/',
                        'httponly' => true,
                        'samesite' => 'Lax',
                ));
                adminDestroySession();
                adminRedirect('/admin');
        }

        $ownerActions = array('chat_toggle', 'save_settings', 'chat_clear');
        if (!$isOwner && in_array($action, $ownerActions, true)) {
                adminForbidden();
        }

        if ($action === 'save') {
                $titlePrefix = adminCleanText(isset($_POST['titlePrefix']) ? $_POST['titlePrefix'] : '', 100);
                $header = adminCleanText(isset($_POST['header']) ? $_POST['header'] : '', 1000);
                $icon = adminCleanText(isset($_POST['icon']) ? $_POST['icon'] : '', 300);
                $iconLink = adminCleanText(isset($_POST['iconLink']) ? $_POST['iconLink'] : '', 300);
                $gameTitle = adminCleanText(isset($_POST['gameTitle']) ? $_POST['gameTitle'] : '', 32);
                if ($titlePrefix === null || $header === null || $icon === null || $iconLink === null || $gameTitle === null) {
                        adminFlash('danger', 'A field is too long (title: 100 characters, header: 1000, icon/icon link: 300, game title: 32).');
                        adminRedirect();
                }
                if ($icon !== '') {
                        $iconParts = parse_url($icon);
                        $iconIsRelative = strpos($icon, '/') === 0 && strpos($icon, '//') !== 0;
                        $iconIsHttp = is_array($iconParts) && isset($iconParts['scheme'], $iconParts['host'])
                                && in_array(strtolower($iconParts['scheme']), array('http', 'https'), true);
                        if (!$iconIsRelative && !$iconIsHttp) {
                                adminFlash('danger', 'Icon must be an http(s) URL, a root-relative path, or empty.');
                                adminRedirect();
                        }
                }
                if ($iconLink !== '') {
                        $linkParts = parse_url($iconLink);
                        if (
                                !is_array($linkParts) ||
                                !isset($linkParts['scheme'], $linkParts['host']) ||
                                !in_array(strtolower($linkParts['scheme']), array('http', 'https'), true)
                        ) {
                                adminFlash('danger', 'Icon link must be a valid http(s) URL or empty.');
                                adminRedirect();
                        }
                }
                if ($titlePrefix === '' || $header === '') {
                        adminFlash('danger', 'Title prefix and header cannot be empty.');
                        adminRedirect();
                }
                $updated = $config;
                $updated['titlePrefix'] = $titlePrefix;
                $updated['header'] = $header;
                $updated['icon'] = $icon;
                $updated['iconLink'] = $iconLink;
                $updated['gameTitle'] = $gameTitle;
                unset($updated['eventsUrl'], $updated['footerText']);
                if (!adminSaveConfig($updated)) {
                        adminFlash('danger', 'Cannot write site-config.php. Check the file permissions.');
                        adminRedirect();
                }
                adminFlash('success', 'Saved.');
                adminRedirect();
        }

        if ($action === 'delete') {
                $name = isset($_POST['file']) ? (string) $_POST['file'] : '';
                $path = adminRecPath($name);
                if ($path === null) {
                        adminFlash('danger', 'Recording not found.');
                        adminRedirect();
                }
                if (@unlink($path)) {
                        adminFlash('success', 'Deleted '.$name.'.');
                } else {
                        adminFlash('danger', 'Could not delete '.$name.'.');
                }
                adminRedirect();
        }

        if ($action === 'delete_all') {
                $files = adminRecFiles();
                $deleted = 0;
                $failed = 0;
                foreach ($files as $f) {
                        $path = adminRecPath($f['name']);
                        if ($path !== null && @unlink($path)) {
                                $deleted++;
                        } else {
                                $failed++;
                        }
                }
                if ($failed > 0) {
                        adminFlash('warning', 'Deleted '.$deleted.', failed to delete '.$failed.'.');
                } elseif ($deleted > 0) {
                        adminFlash('success', 'Deleted '.$deleted.' recording(s).');
                } else {
                        adminFlash('info', 'No recordings to delete.');
                }
                adminRedirect();
        }

        if ($action === 'save_settings') {
                $alias = adminCleanText(isset($_POST['eventAlias']) ? $_POST['eventAlias'] : '', 32);
                if ($alias === null || ($alias !== '' && !preg_match('/^[a-z0-9_-]+$/', $alias))) {
                        adminFlash('danger', 'The event alias may contain only lowercase letters, digits, hyphens and underscores (up to 32 characters).');
                        adminRedirect();
                }
                $updated = $config;
                $updated['eventAlias'] = $alias;
                unset($updated['votingEventAlias']);
                if (!adminSaveConfig($updated)) {
                        adminFlash('danger', 'Cannot write site-config.php. Check the file permissions.');
                        adminRedirect();
                }
                adminFlash('success', 'Settings saved.');
                adminRedirect();
        }

        if ($action === 'chat_toggle') {
                $updated = $config;
                $updated['chatEnabled'] = empty($config['chatEnabled']);
                if (!adminSaveConfig($updated)) {
                        adminFlash('danger', 'Cannot write site-config.php. Check the file permissions.');
                        adminRedirect();
                }
                adminFlash('success', !empty($updated['chatEnabled']) ? 'Chat enabled.' : 'Chat disabled.');
                adminRedirect();
        }

        if ($action === 'voting_toggle') {
                $updated = $config;
                $votingWasEnabled = array_key_exists('votingEnabled', $config) ? (bool) $config['votingEnabled'] : true;
                $updated['votingEnabled'] = !$votingWasEnabled;
                if (!adminSaveConfig($updated)) {
                        adminFlash('danger', 'Cannot write site-config.php. Check the file permissions.');
                        adminRedirect();
                }
                adminFlash('success', !empty($updated['votingEnabled']) ? 'Live voting enabled.' : 'Live voting disabled.');
                adminRedirect();
        }

        if ($action === 'restream_save') {
                $current = restreamLoad();
                $postedKey = isset($_POST['restreamKey']) && is_string($_POST['restreamKey'])
                        ? trim($_POST['restreamKey'])
                        : '';
                $keyReplaced = $postedKey !== '';
                $candidate = array(
                        'enabled' => !empty($_POST['restreamEnabled']),
                        'url' => isset($_POST['restreamUrl']) && is_string($_POST['restreamUrl']) ? $_POST['restreamUrl'] : '',
                        'key' => $keyReplaced ? $postedKey : (string) $current['key'],
                );
                $errors = restreamValidate($candidate);
                if ($errors) {
                        adminFlash('danger', implode(' ', $errors));
                        adminRedirect();
                }
                if (!restreamSave($candidate)) {
                        adminFlash('danger', 'Cannot write restream settings. Check the permissions of var/restream.');
                        adminRedirect();
                }
                adminFlash('success', $keyReplaced ? 'Restream settings saved. Stream key replaced.' : 'Restream settings saved.');
                adminRedirect();
        }

        if ($action === 'restream_reset') {
                $current = restreamLoad();
                $candidate = array(
                        'enabled' => false,
                        'url' => (string) $current['url'],
                        'key' => '',
                );
                if (!restreamSave($candidate)) {
                        adminFlash('danger', 'Cannot write restream settings. Check the permissions of var/restream.');
                        adminRedirect();
                }
                adminFlash('success', 'Stream key cleared and restream disabled.');
                adminRedirect();
        }

        if ($action === 'chat_clear') {
                if (chatStoreClear(chatStoreDir())) {
                        adminFlash('success', 'Chat cleared.');
                } else {
                        adminFlash('danger', 'Could not clear the chat.');
                }
                adminRedirect();
        }

        if ($action === 'game_delete') {
                $gameBoard = isset($_POST['board']) ? (string) $_POST['board'] : '';
                $gameUid = isset($_POST['uid']) ? intval($_POST['uid']) : 0;
                if (($gameBoard !== 'today' && $gameBoard !== 'alltime') || $gameUid <= 0) {
                        adminFlash('danger', 'Invalid game entry.');
                        adminRedirect();
                }
                if ($gameBoard === 'alltime' && !$isOwner) {
                        adminForbidden();
                }
                if (gameStoreDelete(gameStoreDir(), $gameBoard, $gameUid, time(), $const['gameDayTimezone'])) {
                        adminFlash('success', 'Score deleted.');
                } else {
                        adminFlash('danger', 'Could not delete the score.');
                }
                adminRedirect();
        }

        adminFlash('danger', 'Unknown action.');
        adminRedirect();
}

$role = adminAuthed();
$operatorSession = $role ? null : adminOperatorFromCookie($config, time());
$isOwner = $role === 'owner';
$isOperator = $isOwner || $operatorSession !== null;
$loggedAs = $isOwner
        ? 'administrator'
        : (isset($operatorSession['name']) && is_string($operatorSession['name']) ? $operatorSession['name'] : 'administrator');
$eventsBase = adminEventsBase($config, $const);
$eventsReady = !empty($config['chatEnabled']) && !empty($config['chatSsoSecret']);
$flash = adminTakeFlash();
$csrf = adminCsrf();

if (!$isOperator) {
        adminPageStart('Admin login');
        echo '<h1 class="h4 mb-4">Stream admin</h1>';
        adminRenderFlash($flash);
        ?>
<div class="admin-card">
        <h2 class="h6">Event managers</h2>
<?php if ($eventsReady): ?>
        <p class="form-text">Sign in with the events account that manages this event.</p>
        <button class="btn btn-outline-light" type="button" id="admin-events-login">Log in via events</button>
        <p class="form-text mt-2 mb-0" id="admin-events-status"></p>
        <script>
        (function () {
                var eventsBase = <?php echo json_encode($eventsBase, JSON_UNESCAPED_SLASHES)?>;
                var button = document.getElementById('admin-events-login');
                var status = document.getElementById('admin-events-status');
                function goToEvents() {
                        location.href = eventsBase + '/sso?return_to=' + encodeURIComponent(location.origin + '/');
                }
                if (!button) {
                        return;
                }
                button.addEventListener('click', function () {
                        button.disabled = true;
                        status.textContent = 'Checking events…';
                        fetch(eventsBase + '/api/sso/identity', {
                                credentials: 'include',
                                headers: { Accept: 'application/json' }
                        }).then(function (response) {
                                if (!response.ok) {
                                        throw new Error('identity');
                                }
                                return response.json();
                        }).then(function (payload) {
                                if (!payload || typeof payload.token !== 'string' || !payload.token) {
                                        throw new Error('token');
                                }
                                return fetch('/api/chat?action=auth', {
                                        method: 'POST',
                                        credentials: 'same-origin',
                                        headers: {
                                                'Content-Type': 'application/json',
                                                'Accept': 'application/json',
                                                'X-Requested-With': 'XMLHttpRequest'
                                        },
                                        body: JSON.stringify({ token: payload.token })
                                });
                        }).then(function (response) {
                                if (!response.ok) {
                                        throw new Error('auth');
                                }
                                document.cookie = 'stream_admin_logout=; Max-Age=0; Path=/; SameSite=Lax';
                                location.reload();
                        }).catch(function () {
                                status.textContent = 'Events login is required.';
                                goToEvents();
                        });
                });
        })();
        </script>
<?php else: ?>
        <p class="form-text mb-0">Event login needs the chat enabled and a configured SSO secret.</p>
<?php endif; ?>
</div>
<details class="admin-card mt-3">
        <summary>Full access</summary>
        <form method="post" action="/admin" class="mt-3">
                <input type="hidden" name="action" value="login">
                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                <label class="form-label" for="password">Password</label>
                <input class="form-control" type="password" id="password" name="password" required autocomplete="current-password">
                <button class="btn btn-primary mt-3" type="submit">Log in</button>
        </form>
</details>
<p class="mt-3 mb-0"><a href="/">Back to the site</a></p>
<?php
        adminPageEnd();
        exit;
}

$files = adminRecFiles();
$totalSize = 0;
foreach ($files as $f) {
        $totalSize += $f['size'];
}

$chatConfigured = !empty($config['chatSsoSecret']);
$chatEnabled = !empty($config['chatEnabled']);
$votingEnabled = array_key_exists('votingEnabled', $config) ? (bool) $config['votingEnabled'] : true;
$votingAlias = adminEventAlias($config);

$restream = restreamLoad();
$restreamKeyMask = restreamMask((string) $restream['key']);
$restreamState = restreamStatus();
$restreamLog = adminTail(restreamDir() . '/restream.log');
$restreamLabelState = $restreamState['state'];
if (empty($restream['enabled'])) {
        if ($restreamLabelState === 'running') {
                $restreamLabelState = 'stopping';
        } elseif ($restreamLabelState !== 'stale' && $restreamLabelState !== 'unknown') {
                $restreamLabelState = 'off';
        }
}
$restreamLabels = array(
        'running' => 'Restreaming',
        'stopping' => 'Disabled (stopping)',
        'waiting' => 'Waiting for stream',
        'error' => 'Error — retrying',
        'off' => 'Disabled',
        'stale' => 'Not running (service stopped or not installed)',
        'unknown' => 'Not running (no state yet)',
);
$restreamLabel = isset($restreamLabels[$restreamLabelState]) ? $restreamLabels[$restreamLabelState] : 'Unknown';

$rtmpStats = rtmpStatLoad();
$rtmpStreams = array();
if ($rtmpStats['ok']) {
        foreach ($rtmpStats['stats']['streams'] as $stream) {
                if (!empty($stream['publishing'])) {
                        $rtmpStreams[] = $stream;
                }
        }
}
$rtmpLive = count($rtmpStreams) > 0;
$viewerStats = viewerCount();

$gameTodayKey = gameDayKey(time(), $const['gameDayTimezone']);
$gameToday = gameStoreRead(gameStoreDir(), 'today', time(), $const['gameDayTimezone']);
$gameAlltime = gameStoreRead(gameStoreDir(), 'alltime', time(), $const['gameDayTimezone']);
$gameBroken = ($gameToday === false || $gameAlltime === false);
$gameAudit = adminTail(gameStoreDir() . '/audit.log');

adminPageStart('Stream admin');
?>
<div class="d-flex justify-content-between align-items-center mb-4">
        <h1 class="h4 mb-0">Stream admin</h1>
        <div class="d-flex align-items-center gap-2">
                <span class="small text-white-50">Logged as <strong><?php echo adminEsc($loggedAs)?></strong></span>
                <a class="btn btn-sm btn-outline-light" href="/">View site</a>
                <form method="post" action="/admin" class="m-0">
                        <input type="hidden" name="action" value="logout">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <button class="btn btn-sm btn-outline-light" type="submit">Log out</button>
                </form>
        </div>
</div>
<?php adminRenderFlash($flash); ?>
<div class="admin-tabs" role="tablist" aria-label="Admin sections">
        <button type="button" class="admin-tab active" id="admin-tab-stream" data-admin-tab="stream" role="tab" aria-controls="admin-panel-stream" aria-selected="true">Stream</button>
        <button type="button" class="admin-tab" id="admin-tab-restream" data-admin-tab="restream" role="tab" aria-controls="admin-panel-restream" aria-selected="false">Restream</button>
        <button type="button" class="admin-tab" id="admin-tab-recordings" data-admin-tab="recordings" role="tab" aria-controls="admin-panel-recordings" aria-selected="false">Recordings</button>
        <button type="button" class="admin-tab" id="admin-tab-voting" data-admin-tab="voting" role="tab" aria-controls="admin-panel-voting" aria-selected="false">Voting</button>
        <button type="button" class="admin-tab" id="admin-tab-game" data-admin-tab="game" role="tab" aria-controls="admin-panel-game" aria-selected="false">Game</button>
        <button type="button" class="admin-tab" id="admin-tab-branding" data-admin-tab="branding" role="tab" aria-controls="admin-panel-branding" aria-selected="false">Branding</button>
<?php if ($isOwner): ?>
        <button type="button" class="admin-tab" id="admin-tab-settings" data-admin-tab="settings" role="tab" aria-controls="admin-panel-settings" aria-selected="false">Settings</button>
<?php endif; ?>
</div>
<section id="admin-panel-branding" class="admin-panel" data-admin-panel="branding" role="tabpanel" aria-labelledby="admin-tab-branding">
        <h2 class="h5 mb-3">Branding</h2>
<?php if (!$isOwner): ?>
        <p class="form-text">Event: <strong><?php echo adminEsc($votingAlias !== '' ? $votingAlias : 'not configured')?></strong></p>
<?php endif; ?>
        <form method="post" action="/admin" class="admin-card">
                <input type="hidden" name="action" value="save">
                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                <div class="mb-3">
                        <label class="form-label" for="titlePrefix">Title prefix</label>
                        <input class="form-control" type="text" id="titlePrefix" name="titlePrefix" maxlength="100" required value="<?php echo adminEsc($config['titlePrefix'])?>">
                </div>
                <div class="mb-3">
                        <label class="form-label" for="header">Header (HTML allowed)</label>
                        <textarea class="form-control" id="header" name="header" maxlength="1000" rows="4" required><?php echo adminEsc($config['header'])?></textarea>
                </div>
                <div class="mb-3">
                        <label class="form-label" for="icon">Icon</label>
                        <input class="form-control" type="text" id="icon" name="icon" maxlength="300" placeholder="https://example.org/icon.png" value="<?php echo adminEsc(isset($config['icon']) ? $config['icon'] : '')?>">
                        <div class="form-text">Image URL or root-relative path; shown 32 px high, proportionally, before the header.</div>
                </div>
                <div class="mb-3">
                        <label class="form-label" for="iconLink">Icon link</label>
                        <input class="form-control" type="url" id="iconLink" name="iconLink" maxlength="300" placeholder="https://events.retroscene.org/" value="<?php echo adminEsc(isset($config['iconLink']) ? $config['iconLink'] : (isset($config['eventsUrl']) ? $config['eventsUrl'] : ''))?>">
                        <div class="form-text">Shown as a small icon before the header; leave empty to hide it.</div>
                </div>
                <div class="mb-3">
                        <label class="form-label" for="gameTitle">Game title</label>
                        <input class="form-control" type="text" id="gameTitle" name="gameTitle" maxlength="32" value="<?php echo adminEsc(isset($config['gameTitle']) ? $config['gameTitle'] : '')?>">
                        <div class="form-text">Shown in the offline panel, game menu, iframe title and chat announcements. Empty means ZEPPELIN RUN.</div>
                        <div class="form-text">Cyrillic is transliterated on the in-game canvas; HTML and chat keep the original text.</div>
                </div>
                <button class="btn btn-primary" type="submit">Save</button>
        </form>
</section>
<section id="admin-panel-recordings" class="admin-panel" data-admin-panel="recordings" role="tabpanel" aria-labelledby="admin-tab-recordings" hidden>
        <h2 class="h5 mb-3">Recordings</h2>
<?php if (empty($files)): ?>
        <p>No recordings.</p>
<?php else: ?>
        <div class="d-flex justify-content-between align-items-center gap-2 mb-3">
                <p class="text-white-50 mb-0"><?php echo count($files)?> recording(s), <?php echo adminEsc(adminFormatSize($totalSize))?> total.</p>
                <form method="post" action="/admin" class="m-0" data-keep-scroll onsubmit="return confirm('Delete ALL recordings? This cannot be undone.')">
                        <input type="hidden" name="action" value="delete_all">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <button class="btn btn-sm btn-danger" type="submit">Delete all (<?php echo count($files)?>)</button>
                </form>
        </div>
        <table class="table table-dark table-sm align-middle">
                <thead>
                        <tr>
                                <th scope="col">Recording</th>
                                <th scope="col" class="text-end">Size</th>
                                <th scope="col" class="text-end"></th>
                        </tr>
                </thead>
                <tbody>
<?php foreach ($files as $f): ?>
                        <tr>
                                <td>
                                        <?php echo adminEsc(formatName($f['name']))?>
                                        <div class="small"><a class="recording-download" href="/rec/<?php echo htmlspecialchars(rawurlencode($f['name']), ENT_QUOTES, 'UTF-8')?>" download="<?php echo adminEsc($f['name'])?>" title="Download <?php echo adminEsc($f['name'])?>"><?php echo adminEsc($f['name'])?></a></div>
                                </td>
                                <td class="text-end"><?php echo adminEsc(adminFormatSize($f['size']))?></td>
                                <td class="text-end">
                                        <form method="post" action="/admin" class="m-0" data-keep-scroll onsubmit="return confirm('Delete this recording? This cannot be undone.')">
                                                <input type="hidden" name="action" value="delete">
                                                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                                                <input type="hidden" name="file" value="<?php echo adminEsc($f['name'])?>">
                                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                </td>
                        </tr>
<?php endforeach;?>
                </tbody>
        </table>
<?php endif; ?>
</section>
<section id="admin-panel-stream" class="admin-panel" data-admin-panel="stream" role="tabpanel" aria-labelledby="admin-tab-stream" hidden>
        <h2 class="h5 mb-3">Stream</h2>
<?php if (!$rtmpStats['ok']): ?>
        <div class="admin-card mb-3">
<?php if ($rtmpStats['error'] === 'disabled'): ?>
                <p class="mb-0">Stream statistics are disabled in this environment.</p>
                <p class="form-text mb-0">Set <code>RTMP_STAT_URL</code> to a reachable <code>rtmp_stat</code> endpoint to enable this tab.</p>
<?php elseif ($rtmpStats['error'] === 'invalid'): ?>
                <p class="mb-0">Unexpected stats response<span class="text-white-50"> (<?php echo adminEsc($rtmpStats['reason'])?>)</span>.</p>
                <p class="form-text mb-0">The XML is read from <code><?php echo adminEsc(rtmpStatUrl())?></code> when this page loads.</p>
<?php else: ?>
                <p class="mb-0">Stats endpoint unavailable<span class="text-white-50"> (<?php echo adminEsc($rtmpStats['reason'])?>)</span>.</p>
                <p class="form-text mb-0">The XML is read from <code><?php echo adminEsc(rtmpStatUrl())?></code> when this page loads.</p>
<?php endif; ?>
                <button class="btn btn-sm btn-outline-light mt-3" type="button" id="stream-refresh">Refresh</button>
        </div>
<?php else: ?>
        <div class="admin-card mb-3">
                <p class="mb-0">Stream is <strong><?php echo $rtmpLive ? 'Live' : 'Offline'?></strong>.</p>
<?php if ($rtmpStats['stats']['server_uptime'] > 0 || $rtmpStats['stats']['version'] !== ''): ?>
                <p class="mb-0 text-white-50">
<?php if ($rtmpStats['stats']['server_uptime'] > 0): ?>RTMP server up for <?php echo adminEsc(adminFormatDuration($rtmpStats['stats']['server_uptime']))?><?php endif; ?>
<?php if ($rtmpStats['stats']['version'] !== ''): ?><?php echo $rtmpStats['stats']['server_uptime'] > 0 ? ', ' : ''?>nginx-rtmp <?php echo adminEsc($rtmpStats['stats']['version'])?><?php endif; ?>
                </p>
<?php endif; ?>
                <p class="form-text mb-0">The snapshot is read when this page loads and shows only active publishers.</p>
                <p class="form-text mb-0">The table lists RTMP clients only (publisher, restream or recorder).</p>
                <button class="btn btn-sm btn-outline-light mt-3" type="button" id="stream-refresh">Refresh</button>
        </div>
<?php endif; ?>
        <div class="admin-card mb-3">
                <p class="mb-0">HLS viewers: <strong><?php echo (int) $viewerStats['count']?></strong>.</p>
                <p class="form-text mb-0"><?php echo $viewerStats['source'] === 'backend' ? 'Live count from hls-view-counter.' : 'Live count from the page-ping fallback (60-second window); open the live page to register a viewer.'?></p>
        </div>
<?php if ($rtmpStats['ok']): ?>
<?php if (!$rtmpLive): ?>
        <p>No publisher connected.</p>
<?php endif; ?>
<?php foreach ($rtmpStreams as $stream): ?>
        <div class="admin-card mb-3">
                <p class="small text-white-50 mb-3">
                        Publishing for <?php echo adminEsc(adminFormatDuration($stream['uptime']))?>
                        · <?php echo adminEsc(adminFormatBitrate($stream['bw_in']))?> in, <?php echo adminEsc(adminFormatBitrate($stream['bw_out']))?> out
                        · <?php echo (int) $stream['nclients']?> client(s)
                        · <?php echo adminEsc(adminFormatSize($stream['bytes_in']))?> received, <?php echo adminEsc(adminFormatSize($stream['bytes_out']))?> sent
                </p>
<?php if (empty($stream['clients'])): ?>
                <p class="mb-0">No clients connected.</p>
<?php else: ?>
                <div class="table-responsive">
                <table class="table table-dark table-sm align-middle mb-0">
                        <thead>
                                <tr>
                                        <th scope="col">Role</th>
                                        <th scope="col">Address</th>
                                        <th scope="col">Flash version</th>
                                        <th scope="col" class="text-end">Time</th>
                                        <th scope="col" class="text-end">Dropped</th>
                                        <th scope="col" class="text-end" title="Audio timestamp minus video timestamp, milliseconds; 0 means in sync">A-V (ms)</th>
                                </tr>
                        </thead>
                        <tbody>
<?php foreach ($stream['clients'] as $client): ?>
<?php $isPlaying = $client['role'] !== 'publishing'; ?>
<?php $clientLabel = rtmpStatClientLabel($client); ?>
                                <tr>
                                        <td><span class="badge <?php echo $isPlaying ? 'text-bg-success' : 'text-bg-secondary'?>"><?php echo adminEsc($clientLabel)?></span></td>
                                        <td><code><?php echo adminEsc($client['address'] !== '' ? $client['address'] : '—')?></code></td>
                                        <td><?php echo adminEsc($client['flashver'] !== '' ? $client['flashver'] : '—')?></td>
                                        <td class="text-end"><?php echo adminEsc(adminFormatDuration($client['uptime']))?></td>
                                        <td class="text-end"><?php echo (int) $client['dropped']?></td>
                                        <td class="text-end"><?php echo (int) $client['avsync']?></td>
                                </tr>
<?php endforeach;?>
                        </tbody>
                </table>
                </div>
<?php endif; ?>
        </div>
<?php endforeach;?>
<?php endif; ?>
<script>
(function () {
        var refresh = document.getElementById('stream-refresh');
        if (!refresh) {
                return;
        }
        refresh.addEventListener('click', function () {
                window.location.reload();
        });
})();
</script>
</section>
<section id="admin-panel-game" class="admin-panel" data-admin-panel="game" role="tabpanel" aria-labelledby="admin-tab-game" hidden>
        <h2 class="h5 mb-3">Game</h2>
<?php if ($gameBroken): ?>
        <p class="text-danger">Could not read the game boards. Check the permissions of <code>var/game</code>.</p>
<?php else: ?>
        <h3 class="h6 mb-3">Today (<?php echo adminEsc($gameTodayKey)?>)</h3>
<?php if (empty($gameToday)): ?>
        <p>No scores today.</p>
<?php else: ?>
        <table class="table table-dark table-sm align-middle">
                <thead>
                        <tr>
                                <th scope="col">#</th>
                                <th scope="col">User</th>
                                <th scope="col" class="text-end">Score</th>
                                <th scope="col">Time</th>
                                <th scope="col" class="text-end"></th>
                        </tr>
                </thead>
                <tbody>
<?php foreach ($gameToday as $gameRank => $row): ?>
                        <tr>
                                <td><?php echo $gameRank + 1?></td>
                                <td><?php echo adminEsc($row['name'])?></td>
                                <td class="text-end"><?php echo (int) $row['score']?></td>
                                <td class="text-nowrap small text-white-50"><?php echo adminEsc(date('Y-m-d H:i:s', (int) $row['ts']))?></td>
                                <td class="text-end">
                                        <form method="post" action="/admin" class="m-0" data-keep-scroll>
                                                <input type="hidden" name="action" value="game_delete">
                                                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                                                <input type="hidden" name="board" value="today">
                                                <input type="hidden" name="uid" value="<?php echo (int) $row['uid']?>">
                                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                </td>
                        </tr>
<?php endforeach;?>
                </tbody>
        </table>
<?php endif; ?>
        <h3 class="h6 mb-3 mt-4">All time</h3>
<?php if (empty($gameAlltime)): ?>
        <p>No all-time scores.</p>
<?php else: ?>
        <table class="table table-dark table-sm align-middle">
                <thead>
                        <tr>
                                <th scope="col">#</th>
                                <th scope="col">User</th>
                                <th scope="col" class="text-end">Score</th>
                                <th scope="col">Time</th>
<?php if ($isOwner): ?>
                                <th scope="col" class="text-end"></th>
<?php endif; ?>
                        </tr>
                </thead>
                <tbody>
<?php foreach ($gameAlltime as $gameRank => $row): ?>
                        <tr>
                                <td><?php echo $gameRank + 1?></td>
                                <td><?php echo adminEsc($row['name'])?></td>
                                <td class="text-end"><?php echo (int) $row['score']?></td>
                                <td class="text-nowrap small text-white-50"><?php echo adminEsc(date('Y-m-d H:i:s', (int) $row['ts']))?></td>
<?php if ($isOwner): ?>
                                <td class="text-end">
                                        <form method="post" action="/admin" class="m-0" data-keep-scroll>
                                                <input type="hidden" name="action" value="game_delete">
                                                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                                                <input type="hidden" name="board" value="alltime">
                                                <input type="hidden" name="uid" value="<?php echo (int) $row['uid']?>">
                                                <button class="btn btn-sm btn-danger" type="submit">Delete</button>
                                        </form>
                                </td>
<?php endif; ?>
                        </tr>
<?php endforeach;?>
                </tbody>
        </table>
<?php endif; ?>
<?php endif; ?>
        <h3 class="h6 mt-4 mb-2">Audit</h3>
        <pre class="small mb-0"><?php echo adminEsc(implode("\n", $gameAudit), ENT_QUOTES | ENT_SUBSTITUTE)?></pre>
</section>
<section id="admin-panel-voting" class="admin-panel" data-admin-panel="voting" role="tabpanel" aria-labelledby="admin-tab-voting" hidden>
        <h2 class="h5 mb-3">Voting</h2>
        <div class="admin-card mb-3">
                <p class="mb-0">Live voting is <strong><?php echo $votingEnabled ? 'enabled' : 'disabled'?></strong>.</p>
                <form method="post" action="/admin" class="mt-3">
                        <input type="hidden" name="action" value="voting_toggle">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <button class="btn btn-sm <?php echo $votingEnabled ? 'btn-outline-light' : 'btn-success'?>" type="submit"><?php echo $votingEnabled ? 'Disable voting' : 'Enable voting'?></button>
                </form>
        </div>
        <div class="admin-card mb-3">
                <h3 class="h6">Event alias</h3>
<?php if ($votingAlias === ''): ?>
                <p class="mb-0">No event alias is set, so live voting and operator access stay off. Set it in Settings.</p>
<?php else: ?>
                <p class="mb-0 font-monospace"><?php echo adminEsc($votingAlias)?></p>
<?php endif; ?>
                <div class="form-text">The alias is read-only here; the owner edits it in Settings.</div>
        </div>
<?php if (!$chatConfigured || !$chatEnabled): ?>
        <div class="alert alert-warning" role="alert">
                Chat SSO is not available, so live voting stays off on the live page until chat is configured and enabled.
        </div>
<?php endif; ?>
</section>
<section id="admin-panel-restream" class="admin-panel" data-admin-panel="restream" role="tabpanel" aria-labelledby="admin-tab-restream" hidden>
        <h2 class="h5 mb-3">Restream</h2>
        <div class="admin-card mb-3">
                <p class="mb-0">Restream is <strong><?php echo adminEsc($restreamLabel)?></strong>.</p>
<?php if ($restreamState['since'] > 0): ?>
                <p class="mb-0 text-white-50">Since <?php echo adminEsc(date('Y-m-d H:i:s', $restreamState['since']))?>.</p>
<?php endif; ?>
<?php if ($restreamState['last_error'] !== '' && $restreamState['last_error_at'] > 0): ?>
                <p class="mb-0 text-danger">Last error at <?php echo adminEsc(date('Y-m-d H:i:s', $restreamState['last_error_at']))?>: <?php echo adminEsc($restreamState['last_error'])?></p>
<?php endif; ?>
                <p class="form-text mb-0">The status is read when this page loads. The restream follows the live stream and reconnects on its own.</p>
                <button class="btn btn-sm btn-outline-light mt-3" type="button" id="restream-refresh">Refresh</button>
        </div>
        <form method="post" action="/admin" class="admin-card">
                <input type="hidden" name="action" value="restream_save">
                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" id="restreamEnabled" name="restreamEnabled" value="1"<?php echo $restream['enabled'] ? ' checked' : ''?>>
                        <label class="form-check-label" for="restreamEnabled">Restream while the stream is live</label>
                </div>
                <div class="mb-3">
                        <label class="form-label" for="restreamUrl">RTMP URL</label>
                        <input class="form-control" type="text" id="restreamUrl" name="restreamUrl" maxlength="255" required value="<?php echo adminEsc($restream['url'])?>">
                        <div class="form-text">Twitch: <code>rtmp://live.twitch.tv/app</code>. The stream key is appended to this URL.</div>
                </div>
                <div class="mb-3">
                        <label class="form-label" for="restreamKey">Stream key</label>
                        <div class="form-text mb-2">Current key: <code><?php echo adminEsc($restreamKeyMask)?></code></div>
                        <input class="form-control" type="password" id="restreamKey" name="restreamKey" maxlength="255" autocomplete="off" value="">
                        <div class="form-text">Leave blank to keep the current key; enter a new key to replace it. The full key is never displayed. Stored in <code>var/restream/config</code> (0600). Saving restarts a running push with the new settings.</div>
                </div>
                <button class="btn btn-primary" type="submit">Save</button>
        </form>
<?php if ($restream['key'] !== '' || $restream['enabled']): ?>
        <form method="post" action="/admin" class="admin-card mt-3" onsubmit="return confirm('Clear the saved stream key and disable restream? The key cannot be recovered.');">
                <input type="hidden" name="action" value="restream_reset">
                <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                <p class="form-text mb-2">Removes the saved key and turns restream off. The RTMP URL is kept.</p>
                <button class="btn btn-sm btn-danger" type="submit">Clear key &amp; disable restream</button>
        </form>
<?php endif; ?>
        <h3 class="h6 mt-4 mb-2">Log</h3>
        <pre class="small mb-0"><?php echo adminEsc(implode("\n", $restreamLog), ENT_QUOTES | ENT_SUBSTITUTE)?></pre>
<script>
(function () {
        var refresh = document.getElementById('restream-refresh');
        if (!refresh) {
                return;
        }
        refresh.addEventListener('click', function () {
                window.location.reload();
        });
})();
</script>
</section>
<?php if ($isOwner): ?>
<section id="admin-panel-settings" class="admin-panel" data-admin-panel="settings" role="tabpanel" aria-labelledby="admin-tab-settings" hidden>
        <h2 class="h5 mb-3">Settings</h2>
        <div class="admin-card mb-3">
                <h3 class="h6">Event alias</h3>
                <form method="post" action="/admin" class="mt-3">
                        <input type="hidden" name="action" value="save_settings">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <label class="form-label" for="eventAlias">events alias</label>
                        <input class="form-control" type="text" id="eventAlias" name="eventAlias" maxlength="32" pattern="[a-z0-9_-]*" placeholder="dh2027winter" value="<?php echo adminEsc($votingAlias)?>">
                        <div class="form-text">The event this stream serves. Users who manage it in events become operators; live voting follows the same alias. Empty disables both.</div>
                        <button class="btn btn-primary mt-3" type="submit">Save alias</button>
                </form>
        </div>
        <div class="admin-card mb-3">
                <h3 class="h6">Chat</h3>
                <p class="mb-0">Chat is <strong><?php echo $chatEnabled ? 'enabled' : 'disabled'?></strong><?php if ($chatEnabled && !$chatConfigured): ?> (inactive without <code>chatSsoSecret</code>)<?php endif; ?>.</p>
<?php if (!$chatConfigured): ?>
                <div class="alert alert-warning mt-3 mb-0" role="alert">
                        Set <code>chatSsoSecret</code> in <code>site-config.php</code>. The chat stays off on the live page until it is set.
                </div>
<?php endif; ?>
                <form method="post" action="/admin" class="mt-3">
                        <input type="hidden" name="action" value="chat_toggle">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <button class="btn btn-sm <?php echo $chatEnabled ? 'btn-outline-light' : 'btn-success'?>" type="submit"><?php echo $chatEnabled ? 'Disable chat' : 'Enable chat'?></button>
                </form>
                <form method="post" action="/admin" class="mt-3" onsubmit="return confirm('Clear all chat messages? This resets every feed.')">
                        <input type="hidden" name="action" value="chat_clear">
                        <input type="hidden" name="csrf" value="<?php echo adminEsc($csrf)?>">
                        <button class="btn btn-sm btn-danger" type="submit">Clear chat</button>
                </form>
        </div>
        <div class="admin-card">
                <h3 class="h6">Operators</h3>
                <p class="form-text mb-0">Operators are events users who manage the alias above. They get the admin panel and Branding by signing in with their events account, either on the live page or with <em>Log in via events</em> here.</p>
        </div>
</section>
<?php endif; ?>
<?php
adminPageEnd();
