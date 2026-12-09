<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

header('Content-type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__.'/../viewer_count.php';

$backend = viewerBackendCount();
if ($backend !== null) {
        $response = array(
                'streams' => array('main' => $backend['count']),
        );
        if ($backend['updated_at'] > 0) {
                $response['updatedAt'] = $backend['updated_at'];
        }
        echo json_encode($response);
        exit;
}

$viewerWindow = VIEWER_WINDOW;
$stateFile = viewerStateFile();
$views = 0;
$now = time();

$fh = @fopen($stateFile, 'c+');
if ($fh && flock($fh, LOCK_EX)) {
        $raw = stream_get_contents($fh);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
                $data = array();
        }

        foreach ($data as $id => $ts) {
                if (!is_int($ts) || $ts < $now - $viewerWindow) {
                        unset($data[$id]);
                }
        }

        if (isset($_GET['live']) && $_GET['live'] === '1') {
                $sid = isset($_COOKIE['stream_vsid']) && is_string($_COOKIE['stream_vsid'])
                        ? $_COOKIE['stream_vsid']
                        : '';
                if (!preg_match('/^[a-f0-9]{32}$/', $sid)) {
                        $sid = bin2hex(random_bytes(16));
                        setcookie('stream_vsid', $sid, array(
                                'expires' => $now + 86400,
                                'path' => '/',
                                'httponly' => true,
                                'samesite' => 'Lax',
                                'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
                        ));
                }
                $data[$sid] = $now;
        }

        rewind($fh);
        ftruncate($fh, 0);
        fwrite($fh, json_encode($data));
        fflush($fh);
        flock($fh, LOCK_UN);
        $views = count($data);
}
if ($fh) {
        fclose($fh);
}

echo json_encode(array('streams' => array('main' => $views)));
