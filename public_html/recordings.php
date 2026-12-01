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

function formatName($file = "") {
        $base = pathinfo($file, PATHINFO_FILENAME);
        $parts = explode('-', $base);

        // Optional prefix before the YYYY-MM-DD-HH-MM[-SS] date/time.
        if (count($parts) > 5 && !preg_match('/^\d{4}$/', $parts[0])) {
                array_shift($parts);
        }

        if (count($parts) < 5) {
                return $base;
        }

        list($y, $mon, $d, $h, $min) = $parts;
        $result = $y.'.'.$mon.'.'.$d.' '.$h.':'.$min;

        if (isset($parts[5])) {
                $result .= ':'.$parts[5];
        }

        return $result;
}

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

                var title = "<?php echo $const['titlePrefix']?> / Recordings / " + this.textContent;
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
