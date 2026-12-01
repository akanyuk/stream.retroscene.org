<?php
if (!isset($const, $pageTitle)) {
        http_response_code(404);
        exit;
}
$activePage = isset($activePage) ? $activePage : '';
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

<body class="text-center page-<?php echo htmlspecialchars($activePage, ENT_QUOTES, 'UTF-8'); ?>">
        <div class="cover-container d-flex w-100 h-100 p-3 mx-auto flex-column">
                <header class="masthead mb-auto">
                        <div class="inner">
                                <h3 class="masthead-brand">
                                        <?php echo htmlspecialchars($const['header'], ENT_QUOTES, 'UTF-8')?>
                                        <span id="num-viewers" class="badge text-bg-primary badge-viewers" title="Viewers count"></span>
                                </h3>
                                <nav class="nav nav-masthead justify-content-center">
                                        <a class="nav-link<?php echo $activePage === 'live' ? ' active' : ''?>" href="/">Live</a>
                                        <a class="nav-link<?php echo $activePage === 'recordings' ? ' active' : ''?>" href="/recordings">Recordings</a>
                                        <a class="nav-link nav-link-hls" href="<?php echo $const['hlsUrl']?>">HLS</a>
                                </nav>
                        </div>
                </header>
                <main role="main" class="inner cover">
