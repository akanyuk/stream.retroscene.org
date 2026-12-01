<?php
$const = include(__DIR__.'/const.php');
$recDir = __DIR__.'/../rec';
$activeWindow = 5;
$files = array_values(array_filter(
        array_diff(scandir($recDir), array('.', '..')),
        function ($f) use ($recDir, $activeWindow) {
                if ($f[0] === '.' || !is_file($recDir.'/'.$f)) {
                        return false;
                }
                $mtime = @filemtime($recDir.'/'.$f);
                return $mtime !== false && (time() - $mtime) >= $activeWindow;
        }
));

if (isset($_GET['file']) && $_GET['file'] && file_exists($recDir.'/'.$_GET['file'])) {
        $file = $_GET['file'];
} else {
        $file = reset($files);
}

define('RECORDINGS_FUNCTIONS', true);
require __DIR__.'/includes/format.php';

function formatTitle($const, $file = "") {
        if ($file == "") {
                return  'No recordings found';
        }

        return $const['titlePrefix'].' / Recordings / '.formatName($file);
}

$pageTitle = formatTitle($const, $file);
$activePage = 'recordings';
include __DIR__.'/includes/header.php';
?>
<?php if (empty($files)): ?>
                        <p>No recordings found</p>
<?php else: ?>
                        <div class="row">
                                <div class="col-md-10 col-sm-12">
                                        <video-js id="vid1" class="vjs-default-skin vjs-fluid" controls playsinline>
                                                <source src="/rec/<?php echo $file?>">
                                        </video-js>
                                </div>
                                <div class="col-md-2 col-sm-12">
                                        <div class="recording-links">
<?php foreach($files as $f): ?>
                                                <a id="recording" data-file="<?php echo $f?>" <?php echo $f == $file ? 'class="active"' : ''?> href="/rec/<?php echo $f?>"><?php echo formatName($f)?></a>
<?php endforeach;?>
                                        </div>
                                </div>
                        </div>
<?php endif; ?>
<script>
document.querySelectorAll('a[id="recording"]').forEach(function (link) {
        link.addEventListener('click', function (e) {
                e.preventDefault();

                document.querySelectorAll('a[id="recording"]').forEach(function (l) {
                        l.classList.remove('active');
                });
                this.classList.add('active');

                var title = <?php echo json_encode($const['titlePrefix'].' / Recordings / ', JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)?> + this.textContent;
                document.title = title;
                window.history.pushState('', title, '?file=' + encodeURIComponent(this.dataset.file));

                player.pause();
                player.src('/rec/' + this.dataset.file);
                player.load();
                player.play();
        });
});
</script>
<?php include __DIR__.'/includes/footer.php'; ?>
