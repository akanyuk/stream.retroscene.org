<?php
// Development router for PHP's built-in server. Existing files under
// public_html are served as-is; every other request goes to the front
// controller, mirroring the production nginx configuration.
$path = parse_url(
        isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '/',
        PHP_URL_PATH
);
if (!is_string($path) || $path === '') {
        $path = '/';
}

$root = realpath(__DIR__.'/public_html');
$file = realpath(__DIR__.'/public_html'.$path);
if (
        $path !== '/'
        && $root !== false
        && $file !== false
        && strpos($file, $root.DIRECTORY_SEPARATOR) === 0
        && is_file($file)
) {
        return false;
}

require __DIR__.'/public_html/index.php';
