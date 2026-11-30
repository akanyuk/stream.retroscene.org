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

        <script src="/assets/vendor/jquery/jquery-3.5.1.slim.min.js"></script>
        <link rel="stylesheet" href="/assets/vendor/bootstrap/bootstrap-4.5.3.min.css">
        <script src="/assets/vendor/bootstrap/bootstrap-4.5.3.bundle.min.js"></script>
        <link href="/cover.css" rel="stylesheet">

        <link href="/assets/vendor/videojs/video-js-8.24.2.min.css" rel="stylesheet">
        <script src="/assets/vendor/videojs/video-8.24.2.min.js"></script>

        <title><?php echo $pageTitle?></title>
</head>

<body class="text-center">
        <div class="cover-container d-flex w-100 h-100 p-3 mx-auto flex-column">
                <header class="masthead mb-auto">
                        <div class="inner">
                                <h3 class="masthead-brand">
                                        <?php echo $const['header']?>
                                        <span id="num-viewers" class="badge badge-primary badge-viewers" title="Viewers count"></span>
                                </h3>
                                <nav class="nav nav-masthead justify-content-center">
                                        <a class="nav-link<?php echo $activePage === 'live' ? ' active' : ''?>" href="/">Live</a>
                                        <a class="nav-link<?php echo $activePage === 'recordings' ? ' active' : ''?>" href="/recordings">Recordings</a>
                                        <a class="nav-link nav-link-hls" href="<?php echo $const['hlsUrl']?>">HLS</a>
                                </nav>
                        </div>
                </header>
                <main role="main" class="inner cover">
