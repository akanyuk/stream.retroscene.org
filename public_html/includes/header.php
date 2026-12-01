<?php
if (!isset($const, $pageTitle)) {
        http_response_code(404);
        exit;
}
$activePage = isset($activePage) ? $activePage : '';
$viewingRecording = isset($viewingRecording) ? (bool) $viewingRecording : false;

$eventsUrl = isset($const['eventsUrl']) ? trim((string) $const['eventsUrl']) : '';
$eventsIcon = '';
if ($eventsUrl !== '') {
        $eventsParts = parse_url($eventsUrl);
        if (
                is_array($eventsParts) &&
                isset($eventsParts['scheme'], $eventsParts['host']) &&
                in_array(strtolower($eventsParts['scheme']), array('http', 'https'), true)
        ) {
                $eventsOrigin = strtolower($eventsParts['scheme']).'://'.$eventsParts['host']
                        .(isset($eventsParts['port']) ? ':'.$eventsParts['port'] : '');
                $eventsIcon = $eventsOrigin.'/assets/main/favicon/favicon-32x32.png';
        } else {
                $eventsUrl = '';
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
        <link href="/cover.css" rel="stylesheet">

        <link href="/assets/vendor/videojs/video-js-8.24.2.min.css" rel="stylesheet">
        <script src="/assets/vendor/videojs/video-8.24.2.min.js"></script>

        <title><?php echo htmlspecialchars($pageTitle, ENT_QUOTES, 'UTF-8')?></title>
</head>

<body class="text-center page-<?php echo htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>" data-viewing="<?php echo $viewingRecording ? 'recording' : 'live'; ?>">
        <div class="cover-container d-flex w-100 flex-column">
                <header class="masthead">
                        <div class="inner">
                                <h3 class="masthead-brand">
                                        <?php if ($eventsUrl !== ''): ?><a class="masthead-events" href="<?php echo htmlspecialchars($eventsUrl, ENT_QUOTES, 'UTF-8')?>" target="_blank" rel="noopener noreferrer" title="Events"><img src="<?php echo htmlspecialchars($eventsIcon, ENT_QUOTES, 'UTF-8')?>" alt="" width="24" height="24" loading="lazy"></a><?php endif;?><?php echo $const['header']?>
                                </h3>
                                <nav class="nav nav-masthead">
                                        <a id="nav-live" class="nav-link<?php echo !$viewingRecording ? ' active' : ''?>" href="/"><?php echo $viewingRecording ? 'Live' : 'Live (0)'; ?></a>
                                        <a id="nav-recordings" class="nav-link<?php echo $viewingRecording ? ' active' : ''?>" href="#recordingsPanel" data-bs-toggle="offcanvas" data-bs-target="#recordingsPanel" aria-controls="recordingsPanel" role="button">Recordings</a>
                                        <a class="nav-link nav-link-hls" href="<?php echo $const['hlsUrl']?>">[hls]</a>
                                </nav>
                        </div>
                </header>
                <main role="main" class="inner cover">
