<?php
// Front controller: every dynamic request is dispatched here. The actual
// page and API code lives above the document root in includes/pages/.
define('STREAM_ROUTER', true);

$requestPath = parse_url(
        isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/',
        PHP_URL_PATH
);
if (!is_string($requestPath)) {
        $requestPath = '/';
}
$route = trim($requestPath, '/');

$routes = array(
        '' => 'live',
        'game' => 'game',
        'admin' => 'admin',
        'api/chat' => 'chat',
        'api/stats' => 'stats',
        'api/game' => 'game_api',
        'api/voting' => 'voting',
        'recordings' => 'recordings',
);

if (!isset($routes[$route])) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not found';
        exit;
}

require __DIR__.'/../includes/pages/'.$routes[$route].'.php';
