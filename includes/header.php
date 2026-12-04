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
<html lang="en"<?php echo $const['chatEnabled'] ? ' class="has-chat"' : ''; ?>>

<head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, shrink-to-fit=no">

        <link href="/favicon.ico" rel="shortcut icon" />

        <link rel="stylesheet" href="/assets/vendor/bootstrap/bootstrap-5.3.9.min.css">
        <script src="/assets/vendor/bootstrap/bootstrap-5.3.9.bundle.min.js"></script>
        <link href="/assets/css/cover.css?v=<?php echo (int) @filemtime(dirname(__DIR__).'/public_html/assets/css/cover.css'); ?>" rel="stylesheet">

        <link href="/assets/vendor/videojs/video-js-8.24.2.min.css" rel="stylesheet">
        <script src="/assets/vendor/videojs/video-8.24.2.min.js"></script>

        <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8')?></title>
</head>

<body class="text-center page-<?php echo htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>" data-viewing="<?php echo $viewingRecording ? 'recording' : 'live'; ?>">
        <div class="cover-container d-flex w-100 flex-column">
                <header class="masthead">
                        <div class="inner">
                                <h3 class="masthead-brand">
                                        <?php if ($iconSrc !== ''): ?><?php if ($iconHref !== ''): ?><a class="masthead-events" href="<?php echo htmlspecialchars($iconHref, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer" title="Events"><img src="<?php echo htmlspecialchars($iconSrc, ENT_QUOTES, 'UTF-8')?>" alt="" loading="lazy"></a><?php else: ?><span class="masthead-events"><img src="<?php echo htmlspecialchars($iconSrc, ENT_QUOTES, 'UTF-8')?>" alt="" loading="lazy"></span><?php endif; ?><?php endif; ?><span class="masthead-title"><?php echo $const['header']?></span>
                                </h3>
                                <nav class="nav nav-masthead">
                                        <a id="nav-live" class="nav-link<?php echo !$viewingRecording ? ' active' : ''?>" href="/" aria-label="Live" title="Live"><svg class="nav-icon bi bi-broadcast" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3.05 3.05a7 7 0 0 0 0 9.9.5.5 0 0 1-.707.707 8 8 0 0 1 0-11.314.5.5 0 0 1 .707.707m2.122 2.122a4 4 0 0 0 0 5.656.5.5 0 1 1-.708.708 5 5 0 0 1 0-7.072.5.5 0 0 1 .708.708m5.656-.708a.5.5 0 0 1 .708 0 5 5 0 0 1 0 7.072.5.5 0 1 1-.708-.708 4 4 0 0 0 0-5.656.5.5 0 0 1 0-.708m2.122-2.12a.5.5 0 0 1 .707 0 8 8 0 0 1 0 11.313.5.5 0 0 1-.707-.707 7 7 0 0 0 0-9.9.5.5 0 0 1 0-.707zM10 8a2 2 0 1 1-4 0 2 2 0 0 1 4 0"/></svg><span class="nav-label">Live</span><span id="nav-live-count" class="nav-count" hidden></span></a>
                                        <a id="nav-recordings" class="nav-link<?php echo $viewingRecording ? ' active' : ''?>" href="#recordingsPanel" data-bs-toggle="offcanvas" data-bs-target="#recordingsPanel" aria-controls="recordingsPanel" role="button" aria-label="Recordings" title="Recordings"><svg class="nav-icon bi bi-collection-play" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M2 3a.5.5 0 0 0 .5.5h11a.5.5 0 0 0 0-1h-11A.5.5 0 0 0 2 3m2-2a.5.5 0 0 0 .5.5h7a.5.5 0 0 0 0-1h-7A.5.5 0 0 0 4 1m2.765 5.576A.5.5 0 0 0 6 7v5a.5.5 0 0 0 .765.424l4-2.5a.5.5 0 0 0 0-.848z"/><path d="M1.5 14.5A1.5 1.5 0 0 1 0 13V6a1.5 1.5 0 0 1 1.5-1.5h13A1.5 1.5 0 0 1 16 6v7a1.5 1.5 0 0 1-1.5 1.5zm13-1a.5.5 0 0 0 .5-.5V6a.5.5 0 0 0-.5-.5h-13A.5.5 0 0 0 1 6v7a.5.5 0 0 0 .5.5z"/></svg><span class="nav-label">Recordings</span></a>
<?php if ($const['votingEnabled']): ?>
                                        <a id="nav-voting" class="nav-link" href="#votingPanel" data-bs-toggle="offcanvas" data-bs-target="#votingPanel" aria-controls="votingPanel" role="button" aria-label="Voting" title="Voting" hidden><svg class="nav-icon bi bi-check2-square" xmlns="http://www.w3.org/2000/svg" width="16" height="16" fill="currentColor" viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 14.5A1.5 1.5 0 0 1 1.5 13V3A1.5 1.5 0 0 1 3 1.5h8a.5.5 0 0 1 0 1H3a.5.5 0 0 0-.5.5v10a.5.5 0 0 0 .5.5h10a.5.5 0 0 0 .5-.5V8a.5.5 0 0 1 1 0v5a1.5 1.5 0 0 1-1.5 1.5z"/><path d="m8.354 10.354 7-7a.5.5 0 0 0-.708-.708L8 9.293 5.354 6.646a.5.5 0 1 0-.708.708l3 3a.5.5 0 0 0 .708 0"/></svg><span class="nav-label">Voting</span></a>
<?php endif; ?>
                                        <a class="nav-link nav-link-hls" href="<?php echo $const['hlsUrl']?>">[hls]</a>
                                </nav>
                        </div>
                </header>
                <main role="main" class="inner cover">
