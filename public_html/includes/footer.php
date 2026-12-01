<?php
if (!isset($const, $activePage)) {
        http_response_code(404);
        exit;
}
?>
                </main>

                <footer class="mastfoot mt-auto">
                        <div class="inner">
                                <p><?php echo htmlspecialchars(isset($const['footerText']) ? $const['footerText'] : '', ENT_QUOTES, 'UTF-8')?></p>
                        </div>
                </footer>
        </div>

<script>
const player = document.getElementById('vid1') ? videojs('vid1') : null;
const livePage = <?php echo $activePage === 'live' ? 'true' : 'false'; ?>;
const liveStatsUrl = '/stats.php?live=1';

<?php if ($activePage === 'live'): ?>
if (player) {
        player.ready(function () {
                player.muted(true);
                var playPromise = player.play();
                if (playPromise && playPromise.catch) {
                        playPromise.catch(function () {});
                }
        });
}
<?php endif; ?>

setInterval(updateNumViewers, 10000);
updateNumViewers();
function updateNumViewers() {
        if (document.body.getAttribute('data-viewing') === 'recording') {
                return;
        }
        fetch(liveStatsUrl).then(response => response.json()).then(response => {
                var status = document.getElementById('stream-status');
                if (!status) {
                        return;
                }
                var count = response.streams && response.streams.main != undefined ? response.streams.main : 0;
                status.className = 'stream-status is-live';
                status.textContent = 'live (' + count + ')';
        }).catch(function () {});
}
</script>
<?php if ($activePage === 'live'): ?>
<script src="/live.js"></script>
<?php endif; ?>

</body>
</html>
