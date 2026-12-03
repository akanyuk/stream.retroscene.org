<?php
if (!isset($const, $pageTitle)) {
        http_response_code(404);
        exit;
}
$activePage = isset($activePage) ? $activePage : '';
$viewingRecording = isset($viewingRecording) ? (bool) $viewingRecording : false;

$icon = isset($const['icon']) ? trim((string) $const['icon']) : '';
$iconLink = isset($const['iconLink']) ? trim((string) $const['iconLink']) : '';
$iconSrc = '';
$iconHref = '';

if ($iconLink !== '') {
        $linkParts = parse_url($iconLink);
        if (
                is_array($linkParts) &&
                isset($linkParts['scheme'], $linkParts['host']) &&
                in_array(strtolower($linkParts['scheme']), array('http', 'https'), true)
        ) {
                $linkOrigin = strtolower($linkParts['scheme']).'://'.$linkParts['host']
                        .(isset($linkParts['port']) ? ':'.$linkParts['port'] : '');
                $iconHref = $iconLink;
                $iconSrc = $linkOrigin.'/assets/main/favicon/favicon-32x32.png';
        }
}

if ($icon !== '') {
        $iconParts = parse_url($icon);
        $isRelative = strpos($icon, '/') === 0 && strpos($icon, '//') !== 0;
        $isHttp = is_array($iconParts) && isset($iconParts['scheme'], $iconParts['host'])
                && in_array(strtolower($iconParts['scheme']), array('http', 'https'), true);
        if ($isRelative || $isHttp) {
                $iconSrc = $icon;
        }
}
?>
<!DOCTYPE html>
<html lang="en">

<head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

        <link href="/favicon.ico" rel="shortcut icon" />

        <link rel="stylesheet" href="/assets/vendor/bootstrap/bootstrap-5.3.9.min.css">
        <script src="/assets/vendor/bootstrap/bootstrap-5.3.9.bundle.min.js"></script>
        <link href="/assets/css/cover.css?v=<?php echo (int) @filemtime(__DIR__.'/../assets/css/cover.css'); ?>" rel="stylesheet">

        <link href="/assets/vendor/videojs/video-js-8.24.2.min.css" rel="stylesheet">
        <script src="/assets/vendor/videojs/video-8.24.2.min.js"></script>

        <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8')?></title>
</head>

<body class="text-center page-<?php echo htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>" data-viewing="<?php echo $viewingRecording ? 'recording' : 'live'; ?>">
        <div class="cover-container d-flex w-100 flex-column">
                <header class="masthead">
                        <div class="inner">
                                <h3 class="masthead-brand">
                                        <?php if ($iconSrc !== ''): ?><?php if ($iconHref !== ''): ?><a class="masthead-events" href="<?php echo htmlspecialchars($iconHref, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer" title="Events"><img src="<?php echo htmlspecialchars($iconSrc, ENT_QUOTES, 'UTF-8')?>" alt="" loading="lazy"></a><?php else: ?><span class="masthead-events"><img src="<?php echo htmlspecialchars($iconSrc, ENT_QUOTES, 'UTF-8')?>" alt="" loading="lazy"></span><?php endif; ?><?php endif; ?><?php echo $const['header']?>
                                </h3>
                                <nav class="nav nav-masthead">
                                        <a id="nav-live" class="nav-link<?php echo !$viewingRecording ? ' active' : ''?>" href="/"><?php echo $viewingRecording ? 'Live' : 'Live (0)'; ?></a>
                                        <a id="nav-recordings" class="nav-link<?php echo $viewingRecording ? ' active' : ''?>" href="#recordingsPanel" data-bs-toggle="offcanvas" data-bs-target="#recordingsPanel" aria-controls="recordingsPanel" role="button">Recordings</a>
                                        <a class="nav-link nav-link-hls" href="<?php echo $const['hlsUrl']?>">[hls]</a>
                                </nav>
                        </div>
                </header>
                <main role="main" class="inner cover">
