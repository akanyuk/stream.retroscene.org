/**
 * Live voting client for the stream frontend.
 *
 * One public state endpoint drives the nav item, the offcanvas list and the
 * popup over the live player. Every string comes from the events site and is
 * therefore untrusted: it is always written with textContent and screenshot
 * URLs are accepted only when they are absolute http(s) URLs.
 */
(function () {
  'use strict';

  var config = window.streamVoting;
  if (!config || config.enabled !== true || !config.stateUrl) {
    return;
  }

  var nav = document.getElementById('nav-voting');
  var panel = document.getElementById('votingPanel');
  var panelNote = document.getElementById('voting-panel-note');
  var panelList = document.getElementById('voting-panel-list');
  var panelGuest = document.getElementById('voting-panel-guest');
  var recordingsPanel = document.getElementById('recordingsPanel');
  var popup = document.getElementById('voting-popup');
  if (!popup) {
    return;
  }

  var card = document.getElementById('voting-popup-card');
  var categoryEl = document.getElementById('voting-popup-category');
  var pill = document.getElementById('voting-popup-pill');
  var titleEl = document.getElementById('voting-popup-title');
  var authorEl = document.getElementById('voting-popup-author');
  var scaleEl = document.getElementById('voting-popup-scale');
  var moreEl = document.getElementById('voting-popup-more');
  var statusEl = document.getElementById('voting-popup-status');
  var guestEl = document.getElementById('voting-popup-guest');
  var closeButton = popup.querySelector('.voting-popup-close');
  var offlinePanel = document.getElementById('offline-panel');
  var chatPanel = document.getElementById('chat-panel');
  var liveVideo = document.querySelector('.live-video');

  var stateUrl = config.stateUrl;
  var pollMs = typeof config.pollMs === 'number' && config.pollMs > 0
    ? config.pollMs
    : 5000;
  // The headless UI test runs with a hidden document; never set in production.
  var forceVisible = config.forceVisible === true;
  var announcementMs = 5000;
  var mobileQuery = window.matchMedia
    ? window.matchMedia('(max-width: 991.98px)')
    : null;

  var votingState = null;
  var user = null;
  var stale = false;
  var myVotes = {};
  var lastUserKey = null;
  var dismissedWork = null;
  var pendingWorkID = null;
  var pollTimer = null;
  var polling = false;
  var compact = false;
  var shownWorkID = null;
  var lastCurrentId = null;
  var lastMineAt = 0;
  var mineInFlight = false;
  var mineSeq = 0;

  var announcementKey = null;
  var announcementActive = false;
  var announcementRemaining = 0;
  var announcementStarted = 0;
  var announcementTimer = null;
  var seenAnnouncements = Object.create(null);

  function clearNode(node) {
    if (!node) {
      return;
    }
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function isMobile() {
    return !!(mobileQuery && mobileQuery.matches);
  }

  // The decision is the chat column, not the viewport: a phone in portrait has
  // a full width chat and room for the 5x2 card, while a narrow column (320 px
  // phones, split layouts) only fits the pill.
  function isWideChat() {
    return !!(chatPanel && chatPanel.clientWidth >= 360);
  }

  function defaultCompact() {
    return isMobile() && !isWideChat();
  }

  function applyCompact() {
    popup.classList.toggle(
      'is-compact',
      compact && isMobile() && !isWideChat()
    );
  }

  /**
   * On desktop the popup is centered over the video column, not the whole
   * viewport: the chat column makes the viewport center visibly off.
   */
  function positionPopup() {
    if (isMobile() || !liveVideo) {
      popup.style.left = '';
      popup.style.right = '';
      return;
    }
    var rect = liveVideo.getBoundingClientRect();
    if (!rect.width) {
      return;
    }
    popup.style.left = (rect.left + rect.width / 2) + 'px';
    popup.style.right = 'auto';
  }

  function setStatus(text) {
    if (statusEl) {
      statusEl.textContent = text || '';
    }
  }

  var toastEl = document.getElementById('voting-toast');
  var toastTimer = null;
  var toastMs = 4000;

  // One message at a time: a new toast replaces the visible one and restarts
  // the timer. Absent markup simply turns the toast off.
  function showToast(text) {
    if (!toastEl) {
      return;
    }
    if (toastTimer !== null) {
      window.clearTimeout(toastTimer);
      toastTimer = null;
    }
    toastEl.textContent = text || '';
    toastEl.hidden = false;
    toastTimer = window.setTimeout(function () {
      toastTimer = null;
      toastEl.hidden = true;
      toastEl.textContent = '';
    }, toastMs);
  }

  // The compact pill shows the work title, the viewer's own vote and a
  // chevron affordance (the chevron itself is drawn by CSS ::after).
  function updatePill(work) {
    if (!pill) {
      return;
    }
    var vote = work ? myVotes[work.id] : null;
    pill.textContent = work
      ? work.title + (vote ? ' · ' + vote : '')
      : '';
  }

  /**
   * The current work is explicit in the state now. A null or unknown id means
   * no work is on stage, never a fallback to the last one started.
   */
  function currentWork() {
    if (!votingState || votingState.current === null
      || votingState.current === undefined) {
      return null;
    }
    var works = votingState.works || [];
    var id = String(votingState.current);
    for (var i = 0; i < works.length; i += 1) {
      if (String(works[i].id) === id) {
        return works[i];
      }
    }
    return null;
  }

  function currentId() {
    var work = currentWork();
    return work ? String(work.id) : null;
  }

  function normalizeVotes(map) {
    var clean = {};
    if (!map || typeof map !== 'object') {
      return clean;
    }
    Object.keys(map).forEach(function (key) {
      clean[key] = Number(map[key]);
    });
    return clean;
  }

  // --- Visibility ----------------------------------------------------------

  function anyOffcanvasOpen() {
    // Bootstrap adds .showing synchronously and .show only after the
    // transition, so both count as open while the panel is visible.
    return !!document.querySelector('.offcanvas.show, .offcanvas.showing');
  }

  function canShowPopup() {
    if (!votingState || !votingState.open) {
      return false;
    }
    if (window.streamIsOnline !== true) {
      return false;
    }
    if (document.body.dataset.viewing === 'recording') {
      return false;
    }
    if (!offlinePanel || !offlinePanel.hidden) {
      return false;
    }
    if (anyOffcanvasOpen()) {
      return false;
    }
    if (document.fullscreenElement) {
      return false;
    }
    return true;
  }

  function showPopup() {
    popup.hidden = false;
  }

  function hidePopup() {
    popup.hidden = true;
  }

  // --- Announcement timer --------------------------------------------------

  function stopAnnouncementTimer() {
    if (announcementTimer !== null) {
      window.clearInterval(announcementTimer);
      announcementTimer = null;
    }
  }

  function pauseAnnouncement() {
    if (!announcementActive || announcementTimer === null) {
      return;
    }
    var elapsed = Date.now() - announcementStarted;
    announcementRemaining -= elapsed;
    if (announcementRemaining < 0) {
      announcementRemaining = 0;
    }
    stopAnnouncementTimer();
  }

  function resumeAnnouncement() {
    if (!announcementActive || announcementTimer !== null) {
      return;
    }
    if (document.hidden || !canShowPopup()) {
      return;
    }
    announcementStarted = Date.now();
    announcementTimer = window.setInterval(function () {
      if (Date.now() - announcementStarted >= announcementRemaining) {
        finishAnnouncement();
      }
    }, 100);
  }

  function cancelAnnouncement() {
    if (!announcementActive && announcementKey === null) {
      return;
    }
    stopAnnouncementTimer();
    announcementActive = false;
    announcementKey = null;
    announcementRemaining = 0;
    popup.classList.remove('is-announcement');
  }

  function finishAnnouncement() {
    stopAnnouncementTimer();
    var key = announcementKey;
    announcementActive = false;
    announcementKey = null;
    announcementRemaining = 0;
    popup.classList.remove('is-announcement');
    if (key) {
      seenAnnouncements[key] = true;
    }
    renderPopup();
  }

  function announcementKeyFor(type, announcement) {
    return type + '|' + announcement.title + '|'
      + (announcement.description || '');
  }

  // A plaque that leaves the state may come back later; forget that it was
  // already shown so the next appearance announces itself again.
  function pruneSeenAnnouncements() {
    var present = Object.create(null);
    if (votingState) {
      if (votingState.coming) {
        present[announcementKeyFor('coming', votingState.coming)] = true;
      }
      if (votingState.end) {
        present[announcementKeyFor('end', votingState.end)] = true;
      }
    }
    Object.keys(seenAnnouncements).forEach(function (key) {
      if (!present[key]) {
        delete seenAnnouncements[key];
      }
    });
  }

  // --- Rendering -----------------------------------------------------------

  function renderNav() {
    if (!nav) {
      return;
    }
    nav.hidden = !(votingState && votingState.open);
  }

  function renderScale(container, work, source) {
    clearNode(container);
    if (!user || !work.options || !work.options.length) {
      container.hidden = true;
      return;
    }
    container.hidden = false;
    var active = myVotes[work.id];
    var disabled = pendingWorkID !== null
      && String(pendingWorkID) === String(work.id);

    work.options.forEach(function (value) {
      var button = document.createElement('button');
      var isActive = active !== undefined && String(active) === String(value);
      button.type = 'button';
      button.className = 'voting-scale-btn';
      button.setAttribute('data-work-id', String(work.id));
      button.setAttribute('data-vote', String(value));
      button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      button.setAttribute(
        'aria-label',
        'Vote ' + String(value) + (isActive ? ' (click to clear)' : '')
      );
      button.textContent = String(value);
      if (isActive) {
        button.classList.add('active');
      }
      button.disabled = disabled;
      button.addEventListener('click', function () {
        castVote(work, value, source);
      });
      container.appendChild(button);
    });
  }

  function renderMore() {
    if (moreEl) {
      clearNode(moreEl);
      moreEl.hidden = true;
    }
    if (!titleEl) {
      return;
    }
    var old = titleEl.querySelector('.voting-popup-more-link');
    if (old) {
      old.remove();
    }
    var total = votingState && votingState.works
      ? votingState.works.length
      : 0;
    var extra = currentWork() ? total - 1 : total;
    if (extra <= 0) {
      return;
    }
    var link = document.createElement('button');
    link.type = 'button';
    link.className = 'voting-popup-more-link voting-popup-more-inline';
    link.textContent = '+' + extra + (extra === 1 ? ' more work' : ' more works');
    link.addEventListener('click', function (event) {
      event.preventDefault();
      event.stopPropagation();
      openPanel(panel);
    });
    titleEl.appendChild(document.createTextNode(' '));
    titleEl.appendChild(link);
  }

  function startAnnouncement(type, key) {
    stopAnnouncementTimer();
    announcementKey = key;
    announcementActive = true;
    announcementRemaining = announcementMs;
    announcementStarted = 0;
    popup.classList.add('is-announcement');
    popup.classList.remove('is-current');

    var label = type === 'coming' ? 'COMING UP' : 'COMPO END';
    if (categoryEl) {
      var category = votingState && votingState.category
        ? votingState.category
        : '';
      categoryEl.textContent = category;
      categoryEl.hidden = !category;
    }
    if (pill) {
      pill.textContent = label;
    }
    if (titleEl) {
      titleEl.textContent = label;
    }
    if (authorEl) {
      authorEl.textContent = '';
      authorEl.hidden = true;
    }
    if (scaleEl) {
      clearNode(scaleEl);
      scaleEl.hidden = true;
    }
    if (moreEl) {
      clearNode(moreEl);
      moreEl.hidden = true;
    }
    if (guestEl) {
      guestEl.hidden = true;
    }
    compact = defaultCompact();
    applyCompact();
    setStatus('');
    showPopup();
    resumeAnnouncement();
  }

  function showWorkCard() {
    var work = currentWork();
    if (!work) {
      shownWorkID = null;
      dismissedWork = null;
      hidePopup();
      return;
    }
    if (dismissedWork !== null && String(dismissedWork) === String(work.id)) {
      hidePopup();
      return;
    }

    if (shownWorkID === null || String(shownWorkID) !== String(work.id)) {
      if (shownWorkID !== null) {
        dismissedWork = null;
      }
      shownWorkID = work.id;
      compact = defaultCompact();
      applyCompact();
      setStatus('');
    }
    applyCompact();
    popup.classList.remove('is-announcement');
    popup.classList.add('is-current');

    if (categoryEl) {
      categoryEl.textContent = '';
      categoryEl.hidden = true;
    }
    if (pill) {
      updatePill(work);
    }
    if (titleEl) {
      titleEl.textContent = work.title;
    }
    if (authorEl) {
      authorEl.textContent = '';
      authorEl.hidden = true;
    }
    if (scaleEl) {
      renderScale(scaleEl, work, 'popup');
    }
    if (guestEl) {
      guestEl.hidden = !!user;
    }
    renderMore();
    showPopup();
  }

  function renderPopup() {
    if (!canShowPopup()) {
      hidePopup();
      cancelAnnouncement();
      return;
    }

    // A work on stage always owns the popup; a malformed state that carries
    // both a current work and a plaque resolves in favour of the work.
    if (currentWork()) {
      cancelAnnouncement();
      showWorkCard();
      return;
    }

    var announcement = votingState.coming || votingState.end;
    if (announcement) {
      var type = votingState.coming ? 'coming' : 'end';
      var key = announcementKeyFor(type, announcement);
      if (announcementActive && announcementKey === key) {
        showPopup();
        return;
      }
      if (!seenAnnouncements[key]) {
        startAnnouncement(type, key);
        return;
      }
    }
    cancelAnnouncement();
    shownWorkID = null;
    dismissedWork = null;
    hidePopup();
  }

  function appendPlaqueBlock(label) {
    if (!panelList) {
      return;
    }
    var wrap = document.createElement('div');
    wrap.className = 'voting-panel-plaque';

    var heading = document.createElement('div');
    heading.className = 'voting-panel-heading';
    heading.textContent = label;
    wrap.appendChild(heading);

    panelList.appendChild(wrap);
  }

  function appendWorkBlock(work) {
    if (!panelList) {
      return;
    }
    var isCurrent = votingState && votingState.current !== null
      && votingState.current !== undefined
      && String(work.id) === String(votingState.current);
    var wrap = document.createElement('div');
    wrap.className = isCurrent
      ? 'voting-panel-work voting-panel-work-current'
      : 'voting-panel-work';

    var title = document.createElement('div');
    title.className = 'voting-panel-work-title';
    title.textContent = work.position + '. ' + work.title;
    wrap.appendChild(title);

    if (isCurrent) {
      var badge = document.createElement('span');
      badge.className = 'voting-panel-current';
      badge.textContent = 'CURRENT';
      wrap.appendChild(badge);
    }

    if (work.screenshot && /^https?:\/\//i.test(work.screenshot)) {
      var screenshot = document.createElement('img');
      screenshot.className = 'voting-panel-screenshot';
      screenshot.src = work.screenshot;
      screenshot.alt = work.title;
      screenshot.loading = 'lazy';
      screenshot.referrerPolicy = 'no-referrer';
      wrap.appendChild(screenshot);
    }

    if (user && work.options && work.options.length) {
      var scale = document.createElement('div');
      scale.className = 'voting-panel-scale';
      renderScale(scale, work, 'panel');
      wrap.appendChild(scale);
    }
    panelList.appendChild(wrap);
  }

  function renderPanel() {
    if (!panel || !panelList) {
      return;
    }
    clearNode(panelList);
    if (panelGuest) {
      panelGuest.hidden = !!user;
    }

    if (!votingState || !votingState.open) {
      if (panelNote) {
        panelNote.textContent = 'Live voting is not open right now.';
      }
      return;
    }

    if (panelNote) {
      panelNote.textContent = votingState.category
        ? votingState.category
        : 'Live voting';
      if (stale) {
        panelNote.textContent += ' · updating…';
      }
    }

    // A work on stage owns the panel too: a malformed state carrying both a
    // current work and a plaque must not show the plaque next to it.
    var showPlaques = currentWork() === null;

    if (showPlaques && votingState.coming) {
      appendPlaqueBlock('COMING UP');
    }

    var works = (votingState.works || []).slice().sort(function (a, b) {
      return a.position - b.position;
    });
    works.forEach(appendWorkBlock);

    if (showPlaques && votingState.end) {
      appendPlaqueBlock('COMPO END');
    }

    if (!works.length && showPlaques && !votingState.coming
      && !votingState.end) {
      var empty = document.createElement('p');
      empty.className = 'voting-panel-empty';
      empty.textContent = 'No works to vote on yet.';
      panelList.appendChild(empty);
    }
  }

  function renderAll() {
    renderNav();
    renderPanel();
    renderPopup();
  }

  // --- Voting --------------------------------------------------------------

  function clearUser() {
    user = null;
    myVotes = {};
    lastUserKey = '';
    pendingWorkID = null;
    renderAll();
  }

  function castVote(work, value, source) {
    if (pendingWorkID !== null || !user) {
      return;
    }
    var current = myVotes[work.id];
    var sameValue = current !== undefined && String(current) === String(value);
    var target = sameValue ? 0 : Number(value);
    if (!isFinite(target)) {
      return;
    }

    pendingWorkID = work.id;
    setStatus('');
    // The popup closes as soon as the vote is sent: the viewer has seen the
    // card and does not need it again while the request is in flight. A panel
    // vote only dismisses a card that shows the very same work.
    if (source === 'popup') {
      dismissedWork = work.id;
      cancelAnnouncement();
      hidePopup();
    } else if (source === 'panel' && String(work.id) === currentId()) {
      dismissedWork = work.id;
    }
    renderAll();

    var url = stateUrl + (stateUrl.indexOf('?') === -1 ? '?' : '&')
      + 'action=vote';
    fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ workID: work.id, vote: target })
    }).then(function (response) {
      if (response.status === 401) {
        return { unauthorized: true };
      }
      if (!response.ok) {
        throw new Error('vote failed');
      }
      return response.json();
    }).then(function (result) {
      if (result && result.unauthorized) {
        clearUser();
        showToast('Please log in to vote.');
        return;
      }
      var voted = result && result.voted && typeof result.voted === 'object'
        ? normalizeVotes(result.voted)
        : null;
      if (voted) {
        var key = String(work.id);
        if (Object.prototype.hasOwnProperty.call(voted, key)) {
          var returned = Number(voted[key]);
          if (returned === 0) {
            delete myVotes[work.id];
          } else {
            myVotes[work.id] = returned;
          }
        } else if (target === 0) {
          delete myVotes[work.id];
        } else {
          myVotes[work.id] = target;
        }
      } else if (target === 0) {
        delete myVotes[work.id];
      } else {
        myVotes[work.id] = target;
      }
      updatePill(work);
      pendingWorkID = null;
      renderAll();
    }).catch(function () {
      pendingWorkID = null;
      showToast('Vote failed. Try again.');
      renderAll();
    });
  }

  // --- State polling -------------------------------------------------------

  function fetchMyVotes(expectedKey) {
    // A user switch may arrive while the previous session still has a mine
    // request in flight; that request is discarded by the key check below,
    // so this one must not be skipped for it.
    var seq = ++mineSeq;
    mineInFlight = true;
    lastMineAt = Date.now();
    var url = stateUrl + (stateUrl.indexOf('?') === -1 ? '?' : '&')
      + 'action=mine';
    fetch(url, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    }).then(function (response) {
      if (response.status === 401) {
        if (lastUserKey === expectedKey) {
          clearUser();
        }
        return null;
      }
      if (!response.ok) {
        return null;
      }
      return response.json();
    }).then(function (data) {
      if (!data || lastUserKey !== expectedKey) {
        return;
      }
      myVotes = normalizeVotes(data.voted);
      renderAll();
    }).catch(function () {}).then(function () {
      if (seq === mineSeq) {
        mineInFlight = false;
      }
    });
  }

  // The viewer's own votes are never part of the shared state cache: they are
  // fetched per session, on a trigger and at most every 15 seconds unless a
  // trigger asks for a forced refresh.
  function maybeRefreshMine(force) {
    if (!user || !lastUserKey) {
      return;
    }
    if (mineInFlight) {
      return;
    }
    if (!force && lastMineAt && Date.now() - lastMineAt < 15000) {
      return;
    }
    fetchMyVotes(lastUserKey);
  }

  function applyState(data) {
    if (!data || data.enabled === false) {
      votingState = null;
      stale = false;
      user = null;
      myVotes = {};
      lastUserKey = '';
      dismissedWork = null;
      lastCurrentId = null;
      shownWorkID = null;
      lastMineAt = 0;
      mineInFlight = false;
      cancelAnnouncement();
      pruneSeenAnnouncements();
      closePanel();
      renderAll();
      return;
    }

    var wasOpen = !!(votingState && votingState.open);
    stale = !!data.stale;
    votingState = data.state && typeof data.state === 'object'
      ? data.state
      : null;
    var nextUser = data.user && typeof data.user === 'object' ? data.user : null;
    var nextUserKey = nextUser && typeof nextUser.name === 'string'
      ? nextUser.name
      : '';
    var userChanged = nextUserKey !== lastUserKey;
    var open = !!(votingState && votingState.open);

    pruneSeenAnnouncements();

    // A new work on stage is a fresh card: whatever the viewer dismissed
    // before no longer applies, and the popup starts in its initial shape.
    var nextCurrentId = currentId();
    var currentChanged = nextCurrentId !== lastCurrentId;
    if (currentChanged) {
      lastCurrentId = nextCurrentId;
      dismissedWork = null;
      compact = defaultCompact();
      applyCompact();
    }

    user = nextUser;
    if (!open) {
      dismissedWork = null;
      if (wasOpen) {
        closePanel();
      }
    }

    if (userChanged) {
      lastUserKey = nextUserKey;
      myVotes = {};
      lastMineAt = 0;
      if (user) {
        fetchMyVotes(nextUserKey);
      }
    } else if (currentChanged) {
      maybeRefreshMine(true);
    }

    renderAll();
  }

  function schedulePoll() {
    if (pollTimer !== null) {
      window.clearTimeout(pollTimer);
      pollTimer = null;
    }
    if (!forceVisible && document.hidden) {
      return;
    }
    pollTimer = window.setTimeout(poll, pollMs);
  }

  function poll() {
    if (pollTimer !== null) {
      window.clearTimeout(pollTimer);
      pollTimer = null;
    }
    if ((!forceVisible && document.hidden) || polling) {
      return;
    }
    polling = true;
    fetch(stateUrl, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    }).then(function (response) {
      if (response.status === 503) {
        // The kill switch answers 503 {"enabled":false}; an already open page
        // must clear itself instead of keeping the last good state. Any other
        // 503 body is an ordinary transient failure.
        return response.json().catch(function () {
          return null;
        }).then(function (data) {
          if (data && data.enabled === false) {
            applyState(data);
            return { killSwitch: true };
          }
          throw new Error('state failed');
        });
      }
      if (!response.ok) {
        throw new Error('state failed');
      }
      return response.json();
    }).then(function (data) {
      if (!data || !data.killSwitch) {
        applyState(data);
        maybeRefreshMine(false);
      }
    }).catch(function () {
      // Keep the last good state; the next poll tries again.
    }).then(function () {
      polling = false;
      schedulePoll();
    });
  }

  // --- Bootstrap offcanvas integration -----------------------------------

  function openPanel(target) {
    if (!target || !window.bootstrap || !window.bootstrap.Offcanvas) {
      return;
    }
    window.bootstrap.Offcanvas.getOrCreateInstance(target).show();
  }

  function hidePanel(target) {
    if (!target || !window.bootstrap || !window.bootstrap.Offcanvas) {
      return;
    }
    var instance = window.bootstrap.Offcanvas.getInstance(target);
    if (instance) {
      instance.hide();
    }
  }

  function closePanel() {
    hidePanel(panel);
  }

  /**
   * Hides the popup for an opening or fully shown offcanvas.
   *
   * Bootstrap dispatches show.bs.offcanvas before adding .showing/.show, so
   * renderPopup() cannot see the open panel yet. An announcement already on
   * screen counts as seen; a new one that arrives while the panel is open
   * still gets its turn after the panel closes.
   */
  function suspendPopupForPanel() {
    if (announcementActive && announcementKey) {
      seenAnnouncements[announcementKey] = true;
    }
    hidePopup();
    cancelAnnouncement();
  }

  // --- Event wiring --------------------------------------------------------

  document.addEventListener('show.bs.offcanvas', function (event) {
    var target = event.target;
    if (target === panel) {
      hidePanel(recordingsPanel);
      maybeRefreshMine(true);
    } else if (target === recordingsPanel) {
      hidePanel(panel);
    }
    suspendPopupForPanel();
  });

  document.addEventListener('shown.bs.offcanvas', function () {
    suspendPopupForPanel();
  });

  document.addEventListener('hidden.bs.offcanvas', function () {
    renderPopup();
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      if (pollTimer !== null) {
        window.clearTimeout(pollTimer);
        pollTimer = null;
      }
      pauseAnnouncement();
      return;
    }
    poll();
    maybeRefreshMine(true);
    if (announcementActive) {
      resumeAnnouncement();
    }
  });

  window.addEventListener('focus', function () {
    maybeRefreshMine(true);
  });

  document.addEventListener('fullscreenchange', function () {
    renderPopup();
  });

  // live.js updates body[data-viewing] from its own popstate handler, so a
  // history navigation between live and a recording must re-check the popup
  // even though no stream status event fires.
  window.addEventListener('popstate', function () {
    renderPopup();
  });

  if (window.MutationObserver) {
    new MutationObserver(function () {
      renderPopup();
    }).observe(document.body, {
      attributes: true,
      attributeFilter: ['data-viewing']
    });
  }

  window.addEventListener('stream-status', function () {
    renderPopup();
  });

  if (offlinePanel && window.MutationObserver) {
    new MutationObserver(function () {
      renderPopup();
    }).observe(offlinePanel, {
      attributes: true,
      attributeFilter: ['hidden']
    });
  }

  if (mobileQuery) {
    if (typeof mobileQuery.addEventListener === 'function') {
      mobileQuery.addEventListener('change', function () {
        compact = defaultCompact();
        applyCompact();
        positionPopup();
      });
    } else if (typeof mobileQuery.addListener === 'function') {
      mobileQuery.addListener(function () {
        compact = defaultCompact();
        applyCompact();
        positionPopup();
      });
    }
  }

  // Crossing the 360 px chat width flips between the pill and the full card
  // without waiting for the next poll.
  if (chatPanel && window.ResizeObserver) {
    var wideChat = isWideChat();
    new ResizeObserver(function () {
      var nextWide = isWideChat();
      if (nextWide === wideChat) {
        return;
      }
      wideChat = nextWide;
      compact = defaultCompact();
      applyCompact();
    }).observe(chatPanel);
  }

  if (liveVideo && window.ResizeObserver) {
    new ResizeObserver(positionPopup).observe(liveVideo);
  }
  window.addEventListener('resize', positionPopup);
  window.addEventListener('scroll', positionPopup, { passive: true });
  window.addEventListener('load', positionPopup);
  positionPopup();

  // Keep popup interactions from reaching page-level gesture handlers (for
  // example the autoplay-unmute listener), so expanding the pill cannot
  // resume or unmute the video behind it.
  popup.addEventListener('pointerdown', function (event) {
    event.stopPropagation();
  });
  popup.addEventListener('click', function (event) {
    event.stopPropagation();
  });

  popup.addEventListener('mouseenter', pauseAnnouncement);
  popup.addEventListener('mouseleave', function () {
    if (announcementActive) {
      resumeAnnouncement();
    }
  });
  popup.addEventListener('focusin', pauseAnnouncement);
  popup.addEventListener('focusout', function (event) {
    if (announcementActive
      && (!event.relatedTarget || !popup.contains(event.relatedTarget))) {
      resumeAnnouncement();
    }
  });

  if (closeButton) {
    closeButton.addEventListener('click', function () {
      if (announcementActive) {
        var key = announcementKey;
        cancelAnnouncement();
        if (key) {
          seenAnnouncements[key] = true;
        }
        var work = currentWork();
        if (work && String(dismissedWork) !== String(work.id)) {
          renderPopup();
        } else {
          hidePopup();
        }
        return;
      }
      var current = currentWork();
      if (current) {
        dismissedWork = current.id;
      }
      cancelAnnouncement();
      hidePopup();
    });
  }

  function expandCard() {
    if (!isMobile()) {
      return;
    }
    compact = false;
    applyCompact();
  }

  if (pill) {
    pill.setAttribute('role', 'button');
    pill.tabIndex = 0;
    pill.addEventListener('click', expandCard);
    pill.addEventListener('keydown', function (event) {
      if (event.key === 'Enter' || event.key === ' ') {
        event.preventDefault();
        expandCard();
      }
    });
  }

  if (card) {
    card.addEventListener('click', function (event) {
      if (popup.classList.contains('is-compact')
        && event.target !== closeButton) {
        expandCard();
      }
    });
  }

  // The guest call to action starts at the top of the list, before the works,
  // so it is visible without scrolling and replaces the vote buttons.
  if (panelGuest && panelList && panelList.parentNode) {
    panelList.parentNode.insertBefore(panelGuest, panelList);
  }

  poll();
})();
