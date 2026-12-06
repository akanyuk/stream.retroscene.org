/**
 * Single-page player switching: live HLS stream or a saved recording.
 * Recordings are listed in the offcanvas panel rendered by index.php.
 */
(function () {
  'use strict';

  var config = window.streamLive;
  var video = window.videojs && typeof window.videojs.getPlayer === 'function'
    ? window.videojs.getPlayer('vid1')
    : null;
  if (!config || !video || !config.url) {
    return;
  }

  var links = Array.prototype.slice.call(document.querySelectorAll('a.recording-link'));
  var byFile = Object.create(null);
  var navLive = document.getElementById('nav-live');
  var navRecordings = document.getElementById('nav-recordings');
  var panel = document.getElementById('recordingsPanel');
  var offlinePanel = document.getElementById('offline-panel');
  var offlineRecording = document.getElementById('offline-recording');
  var offlineIntro = document.getElementById('offline-intro');
  var offlineGame = document.getElementById('offline-game');
  var offlineGameFrame = document.getElementById('offline-game-frame');
  var offlineGameClose = document.getElementById('offline-game-close');
  var offlineLive = document.getElementById('offline-live');
  var offlinePlay = document.getElementById('offline-play');
  var offlineWatchLive = document.getElementById('offline-watch-live');
  var gameOpen = false;
  var livePending = false;
  var streamState = { online: false, known: false, checking: false };
  // How often an open page checks whether the live playlist appeared.
  var LIVE_CHECK_INTERVAL = 5000;
  // Set for a live HLS source until the first seek to its live edge.
  var liveSeekPending = false;

  links.forEach(function (link) {
    byFile[link.getAttribute('data-file')] = link;
  });

  function currentFileFromUrl() {
    try {
      return new URLSearchParams(window.location.search).get('file');
    } catch (error) {
      return null;
    }
  }

  function setNav(recording) {
    if (navLive) {
      navLive.classList.toggle('active', !recording);
    }
    if (navRecordings) {
      navRecordings.classList.toggle('active', recording);
    }
    document.body.setAttribute('data-viewing', recording ? 'recording' : 'live');
    if (typeof window.updateNumViewers === 'function') {
      window.updateNumViewers();
    }
  }

  function setTitle(recording, link) {
    document.title = recording && link
      ? config.recordingTitle + link.getAttribute('data-title')
      : config.liveTitle;
  }

  function setViewingState(recording, link) {
    var label = document.getElementById('rec-label');
    if (label) {
      label.hidden = !recording;
      label.textContent = recording && link ? 'Playing: ' + link.getAttribute('data-title') : '';
    }
    if (navLive) {
      var counter = document.getElementById('nav-live-count');
      if (counter) {
        counter.textContent = '';
        counter.hidden = true;
      }
    }
  }

  function setOffline(visible) {
    if (!offlinePanel) {
      return;
    }
    if (gameOpen) {
      // An open game keeps the panel on screen whatever the stream does; the
      // player only gets the "Stream is live" offer back.
      offlinePanel.hidden = false;
      if (offlineGame) {
        offlineGame.hidden = false;
      }
      if (offlineIntro) {
        offlineIntro.hidden = true;
      }
      if (offlineLive) {
        offlineLive.hidden = visible;
      }
      return;
    }
    offlinePanel.hidden = !visible;
    if (offlineGame) {
      offlineGame.hidden = true;
    }
    if (offlineIntro) {
      offlineIntro.hidden = !visible;
    }
    if (offlineLive) {
      offlineLive.hidden = true;
    }
  }

  // Keeps the offline panel on screen with the "Stream is live" offer, even
  // while a game is open or the player has not chosen to watch live yet.
  function showLiveOffer() {
    if (!offlinePanel) {
      return;
    }
    offlinePanel.hidden = false;
    if (offlineGame) {
      offlineGame.hidden = !gameOpen;
    }
    if (offlineIntro) {
      offlineIntro.hidden = true;
    }
    if (offlineLive) {
      offlineLive.hidden = false;
    }
  }

  function openGame() {
    if (!offlineGame || !offlineGameFrame) {
      return;
    }
    if (!offlineGameFrame.getAttribute('src')) {
      // Lazy and persistent: the src is set once so closing and reopening
      // keeps the same paused run.
      offlineGameFrame.addEventListener('load', function () {
        try {
          offlineGameFrame.contentWindow.focus();
        } catch (error) {}
      });
      offlineGameFrame.src = offlineGameFrame.getAttribute('data-src') || '/game/';
    }
    gameOpen = true;
    if (offlinePanel) {
      offlinePanel.hidden = false;
    }
    if (offlineIntro) {
      offlineIntro.hidden = true;
    }
    if (offlineLive) {
      offlineLive.hidden = true;
    }
    offlineGame.hidden = false;
    // Reopening must hand keyboard control back to the game at once; the load
    // listener above only fires on the first navigation.
    try {
      offlineGameFrame.contentWindow.focus();
    } catch (error) {}
  }

  function closeGame() {
    if (!gameOpen) {
      return;
    }
    gameOpen = false;
    if (offlineGameFrame && offlineGameFrame.contentWindow) {
      try {
        offlineGameFrame.contentWindow.postMessage({ type: 'game-pause' }, window.location.origin);
      } catch (error) {}
    }
    if (offlineGame) {
      offlineGame.hidden = true;
    }
    if (offlinePanel) {
      offlinePanel.hidden = false;
    }
    if (streamState.online) {
      livePending = true;
      if (offlineIntro) {
        offlineIntro.hidden = true;
      }
      if (offlineLive) {
        offlineLive.hidden = false;
      }
      if (offlineWatchLive) {
        offlineWatchLive.focus();
      }
    } else {
      if (offlineLive) {
        offlineLive.hidden = true;
      }
      if (offlineIntro) {
        offlineIntro.hidden = false;
      }
      if (offlinePlay) {
        offlinePlay.focus();
      }
    }
  }

  function checkStream() {
    if (streamState.checking) {
      return;
    }
    streamState.checking = true;
    var url = config.url + (config.url.indexOf('?') === -1 ? '?' : '&') + '_=' + Date.now();
    fetch(url, { method: 'HEAD', cache: 'no-store' }).then(function (response) {
      var online = response.ok;
      var wasOnline = streamState.online;
      streamState.online = online;
      streamState.known = true;
      window.streamIsOnline = online;
      window.dispatchEvent(new CustomEvent('stream-status', { detail: { online: online } }));
      if (typeof window.updateNumViewers === 'function') {
        window.updateNumViewers();
      }
      if (document.body.getAttribute('data-viewing') === 'recording') {
        livePending = false;
        setOffline(false);
        if (offlineLive) {
          // The banner lives outside the offline panel so it can stay visible
          // over a recording without dimming it.
          offlineLive.hidden = !online;
        }
        return;
      }
      if (online) {
        if (!wasOnline) {
          if (gameOpen) {
            livePending = true;
          } else {
            playLive(false);
            return;
          }
        }
        if (gameOpen || livePending) {
          // Never hide the offer and never start HLS behind an open game or
          // over the banner the user has not clicked yet.
          showLiveOffer();
        } else {
          setOffline(false);
        }
      } else {
        livePending = false;
        setOffline(true);
        video.pause();
      }
    }).catch(function () {
      streamState.online = false;
      streamState.known = true;
      window.streamIsOnline = false;
      window.dispatchEvent(new CustomEvent('stream-status', { detail: { online: false } }));
      livePending = false;
      if (typeof window.updateNumViewers === 'function') {
        window.updateNumViewers();
      }
      if (document.body.getAttribute('data-viewing') === 'recording') {
        if (offlineLive) {
          offlineLive.hidden = true;
        }
      } else {
        setOffline(true);
        video.pause();
      }
    }).then(function () {
      streamState.checking = false;
    });
  }

  function hidePanel() {
    if (!panel || !window.bootstrap || !window.bootstrap.Offcanvas) {
      return;
    }
    window.bootstrap.Offcanvas.getOrCreateInstance(panel).hide();
  }

  // VHS starts a live playlist three target durations behind its end, but a
  // cold autoplay can land at the oldest segment instead. Pull the first live
  // playback to the current live edge once per source load; recordings and
  // later manual seeks are left alone.
  function liveTechUsesVhs() {
    try {
      var tech = video.tech && video.tech(true);
      return !!(tech && tech.vhs);
    } catch (error) {
      return false;
    }
  }

  function seekLiveEdge() {
    if (!liveSeekPending) {
      return;
    }
    if (document.body.getAttribute('data-viewing') === 'recording') {
      liveSeekPending = false;
      return;
    }
    // Native HLS (Safari) already starts near the live edge; only VHS needs
    // the explicit seek.
    if (!liveTechUsesVhs()) {
      return;
    }
    var seekable = video.seekable();
    if (!seekable || !seekable.length) {
      return;
    }
    var target = seekable.end(seekable.length - 1);
    if (!isFinite(target) || target <= 0) {
      return;
    }
    liveSeekPending = false;
    var current = video.currentTime();
    if (!isFinite(current) || Math.abs(current - target) < 0.5) {
      return;
    }
    video.currentTime(target);
  }

  video.on('loadedmetadata', seekLiveEdge);
  video.on('canplay', seekLiveEdge);

  function startPlayback(source) {
    liveSeekPending = !!(source && source.type === 'application/x-mpegURL');
    video.pause();
    video.src(source);
    video.load();
    var playPromise = video.play();
    if (playPromise && playPromise.catch) {
      playPromise.catch(function () {});
    }
  }

  function playLive(pushState) {
    closeGame();
    livePending = false;
    setViewingState(false);
    setNav(false);
    setTitle(false);
    if (pushState) {
      window.history.pushState({}, '', '/');
    }
    if (streamState.online) {
      setOffline(false);
      startPlayback({ src: config.url, type: 'application/x-mpegURL' });
    } else {
      setOffline(true);
      video.pause();
      if (!streamState.checking) {
        checkStream();
      }
    }
  }

  function playRecording(file, pushState) {
    closeGame();
    livePending = false;
    var link = byFile[file];
    if (!link) {
      return false;
    }
    setOffline(false);
    if (offlineLive) {
      offlineLive.hidden = !streamState.online;
    }
    startPlayback({ src: '/rec/' + encodeURIComponent(file), type: 'video/mp4' });
    setViewingState(true, link);
    setNav(true);
    setTitle(true, link);
    links.forEach(function (item) {
      item.classList.toggle('active', item === link);
    });
    if (pushState) {
      window.history.pushState({ file: file }, '', '/?file=' + encodeURIComponent(file));
    }
    return true;
  }

  links.forEach(function (link) {
    link.addEventListener('click', function (event) {
      event.preventDefault();
      hidePanel();
      playRecording(link.getAttribute('data-file'), true);
    });
  });

  if (navLive) {
    navLive.addEventListener('click', function (event) {
      event.preventDefault();
      hidePanel();
      playLive(true);
    });
  }

  if (offlineRecording) {
    offlineRecording.addEventListener('click', function (event) {
      event.preventDefault();
      playRecording(offlineRecording.getAttribute('data-file'), true);
    });
  }

  if (offlinePlay) {
    // The card is a real link to /game/; a plain activation opens the embedded,
    // persistent game instead, while modified clicks and middle clicks keep the
    // href (new tab/window) and JS-less browsers navigate normally.
    offlinePlay.addEventListener('click', function (event) {
      if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
        return;
      }
      event.preventDefault();
      openGame();
    });
  }

  if (offlineGameClose) {
    offlineGameClose.addEventListener('click', function () {
      closeGame();
    });
  }

  if (offlineWatchLive) {
    offlineWatchLive.addEventListener('click', function () {
      closeGame();
      playLive(false);
    });
  }

  window.addEventListener('popstate', function () {
    var file = currentFileFromUrl();
    if (file && playRecording(file, false)) {
      return;
    }
    playLive(false);
  });

  // The server already rendered the recording source for a valid ?file= link.
  var initial = window.streamInitialFile || null;
  if (initial && byFile[initial]) {
    setViewingState(true, byFile[initial]);
    setNav(true);
    setTitle(true, byFile[initial]);
    links.forEach(function (item) {
      item.classList.toggle('active', item === byFile[initial]);
    });
  } else {
    setViewingState(false);
    setNav(false);
    setTitle(false);
    // The server rendered the live source; seek it to the edge on first play.
    liveSeekPending = true;
  }

  checkStream();
  window.setInterval(checkStream, LIVE_CHECK_INTERVAL);
})();
