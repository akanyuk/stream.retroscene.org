<?php
$const = include(__DIR__.'/const.php');
$pageTitle = $const['titlePrefix'].' / live';
$activePage = 'live';
include __DIR__.'/includes/header.php';
?>
                        <video-js id="vid1" class="vjs-default-skin vjs-fluid" controls autoplay muted playsinline>
                                <source src="<?php echo $const['hlsUrl']?>" type="application/x-mpegURL">
                        </video-js>
<?php include __DIR__.'/includes/footer.php'; ?>
