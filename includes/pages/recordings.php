<?php
if (!defined('STREAM_ROUTER')) { http_response_code(404); exit; }

// The archive lives in the offcanvas panel on the single live page now.
$target = '/';
if (isset($_GET['file']) && is_string($_GET['file']) && $_GET['file'] !== '') {
        $target .= '?file='.rawurlencode($_GET['file']);
}
header('Location: '.$target, true, 301);
exit;
