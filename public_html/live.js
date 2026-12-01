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
      label.textContent = recording && link ? 'Recording: ' + link.getAttribute('data-title') : '';
    }
    if (navLive) {
      navLive.textContent = recording ? 'Live' : 'Live (0)';
    }
  }

  function hidePanel() {
    if (!panel || !window.bootstrap || !window.bootstrap.Offcanvas) {
      return;
    }
    window.bootstrap.Offcanvas.getOrCreateInstance(panel).hide();
  }

  function startPlayback(source) {
    video.pause();
    video.src(source);
    video.load();
    var playPromise = video.play();
    if (playPromise && playPromise.catch) {
      playPromise.catch(function () {});
    }
  }

  function playLive(pushState) {
    startPlayback({ src: config.url, type: 'application/x-mpegURL' });
    setViewingState(false);
    setNav(false);
    setTitle(false);
    if (pushState) {
      window.history.pushState({}, '', '/');
    }
  }

  function playRecording(file, pushState) {
    var link = byFile[file];
    if (!link) {
      return false;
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
  }
})();
