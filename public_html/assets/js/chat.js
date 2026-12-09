/**
 * Live page chat client.
 *
 * Guests read the public history; a silent SSO probe against the events site
 * upgrades them to the composer without a visible redirect. Message text is
 * always inserted with textContent, and only plain http(s) URLs become links.
 */
(function () {
  'use strict';

  var POLL_VISIBLE = 3000;
  var POLL_HIDDEN = 10000;
  var NEAR_BOTTOM_PX = 48;
  var MAX_LENGTH = 256;
  var MESSAGE_COLORS = [
    '#ff5c5c', '#ffb74d', '#ffe94d', '#69f0ae',
    '#40c4ff', '#c792ff', '#ff6ec7', '#5effe3'
  ];
  var AUTH_TIMEOUT = 5000;
  var STATUS_TIMEOUT = 6000;
  var PRESENCE_VISIBLE = 15000;
  var PRESENCE_HIDDEN = 30000;

  var dom = chatDom();
  if (!dom.panel || !dom.messages || !dom.form || !dom.text) {
    return;
  }

  var chatEventsUrl = typeof window.chatEventsUrl === 'string' ? window.chatEventsUrl : '';
  var chatEventsBase = typeof window.chatEventsBase === 'string' && window.chatEventsBase
    ? window.chatEventsBase
    : chatEventsUrl.replace(/\/+$/, '');
  window.chatEventsBase = chatEventsBase;

  var state = {
    epoch: null,
    afterId: 0,
    elements: Object.create(null),
    quotedIndex: Object.create(null),
    pendingNew: 0,
    loadingHistory: false,
    reload: false,
    submitting: false,
    authPending: null,
    authed: null,
    operator: false,
    userName: '',
    online: [],
    onlineView: false,
    presenceTimer: null,
    presenceStopped: false,
    presenceRetried: false,
    pollTimer: null,
    statusTimer: null
  };

  /**
   * Collects the elements of the chat panel rendered by index.php.
   */
  function chatDom() {
    return {
      panel: document.getElementById('chat-panel'),
      messages: document.getElementById('chat-messages'),
      onlineToggle: document.getElementById('chat-online-toggle'),
      onlineLabel: document.getElementById('chat-online-label'),
      onlineList: document.getElementById('chat-online-list'),
      newButton: document.getElementById('chat-new'),
      status: document.getElementById('chat-status'),
      form: document.getElementById('chat-form'),
      text: document.getElementById('chat-text'),
      send: document.querySelector('#chat-form button[type="submit"]'),
      login: document.getElementById('chat-login'),
      loginLink: document.getElementById('chat-login-link'),
      count: document.querySelector('#chat-form .chat-count')
    };
  }

  /**
   * Splits text on plain http(s) URLs and returns a DocumentFragment with
   * text nodes and safe links.
   */
  function parseLinks(text) {
    var fragment = document.createDocumentFragment();
    var pattern = /(https?:\/\/[^\s]+)/i;
    var rest = String(text);

    while (rest) {
      var match = pattern.exec(rest);
      if (!match) {
        fragment.appendChild(document.createTextNode(rest));
        break;
      }
      if (match.index > 0) {
        fragment.appendChild(document.createTextNode(rest.slice(0, match.index)));
      }
      var url = match[0];
      var link = document.createElement('a');
      link.href = url;
      link.textContent = url;
      link.target = '_blank';
      link.rel = 'noopener noreferrer';
      fragment.appendChild(link);
      rest = rest.slice(match.index + url.length);
    }

    return fragment;
  }

  function pad(value) {
    return value < 10 ? '0' + value : String(value);
  }

  /**
   * HH:MM for a unix timestamp in the browser locale.
   */
  function formatTime(posted) {
    var seconds = Number(posted);
    if (!isFinite(seconds) || seconds <= 0) {
      return '';
    }
    var date = new Date(seconds * 1000);
    if (isNaN(date.getTime())) {
      return '';
    }
    try {
      return date.toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
    } catch (error) {
      return pad(date.getHours()) + ':' + pad(date.getMinutes());
    }
  }

  /**
   * Full local date and time for the native tooltip.
   */
  function formatFullTime(posted) {
    var seconds = Number(posted);
    if (!isFinite(seconds) || seconds <= 0) {
      return '';
    }
    var date = new Date(seconds * 1000);
    if (isNaN(date.getTime())) {
      return '';
    }
    try {
      return date.toLocaleString(undefined, {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        timeZoneName: 'short',
      });
    } catch (error) {
      return pad(date.getDate()) + '.' + pad(date.getMonth() + 1) + '.' + date.getFullYear()
        + ' ' + pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
    }
  }

  /**
   * Local calendar day key (YYYY-MM-DD) for a unix timestamp. Day boundaries
   * follow the browser timezone, the same zone as the visible HH:MM.
   */
  function dayKey(posted) {
    var seconds = Number(posted);
    if (!isFinite(seconds) || seconds <= 0) {
      return '';
    }
    var date = new Date(seconds * 1000);
    if (isNaN(date.getTime())) {
      return '';
    }
    return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
  }

  /**
   * Local day key of the moment the feed is rendered, so a feed that begins
   * today can omit its label and a page left open past midnight gains it.
   */
  function todayKey() {
    return dayKey(Math.floor(Date.now() / 1000));
  }

  /**
   * Absolute day label for the feed separator, in the browser locale: the
   * long month name, plus the year only when it differs from the current one.
   */
  function formatDayLabel(posted) {
    var seconds = Number(posted);
    if (!isFinite(seconds) || seconds <= 0) {
      return '';
    }
    var date = new Date(seconds * 1000);
    if (isNaN(date.getTime())) {
      return '';
    }
    var sameYear = date.getFullYear() === new Date().getFullYear();
    try {
      var options = { day: 'numeric', month: 'long' };
      if (!sameYear) {
        options.year = 'numeric';
      }
      return date.toLocaleDateString(undefined, options);
    } catch (error) {
      var label = pad(date.getDate()) + '.' + pad(date.getMonth() + 1);
      return sameYear ? label : label + '.' + date.getFullYear();
    }
  }

  /**
   * Stable 8-colour palette keyed by the author name, so a nickname keeps the
   * same message colour across visits and browsers.
   */
  function messageColor(name) {
    var text = String(name || 'anonymous');
    var hash = 2166136261;
    for (var i = 0; i < text.length; i += 1) {
      hash ^= text.charCodeAt(i);
      hash = Math.imul(hash, 16777619) >>> 0;
    }
    return MESSAGE_COLORS[hash % MESSAGE_COLORS.length];
  }

  function normalizeMessageText(value) {
    return String(value == null ? '' : value)
      .replace(/\n[ \t]*(?:\n[ \t]*)+/g, '\n\n');
  }

  /**
   * Splits leading "> " lines (the quote block) from the message body.
   */
  function splitQuote(text) {
    var lines = String(text).split('\n');
    var quoted = [];
    var index = 0;
    while (index < lines.length && lines[index].charAt(0) === '>') {
      quoted.push(lines[index].replace(/^>\s?/, ''));
      index += 1;
    }
    if (!quoted.length) {
      return { quote: '', body: String(text) };
    }
    return { quote: quoted.join('\n'), body: lines.slice(index).join('\n') };
  }

  /**
   * Inserts text into the composer at the caret, keeping the 256-char limit.
   */
  function insertComposerText(value) {
    if (!dom.form || dom.form.hidden || !dom.text) {
      return;
    }
    var text = dom.text.value;
    var start = typeof dom.text.selectionStart === 'number' ? dom.text.selectionStart : text.length;
    var end = typeof dom.text.selectionEnd === 'number' ? dom.text.selectionEnd : text.length;
    var inserted = String(value);
    var next = text.slice(0, start) + inserted + text.slice(end);
    var codePoints = Array.from(next);
    if (codePoints.length > MAX_LENGTH) {
      next = codePoints.slice(0, MAX_LENGTH).join('');
      start = Math.min(start, next.length);
    }
    dom.text.value = next;
    var caret = Math.min(start + inserted.length, next.length);
    try {
      dom.text.setSelectionRange(caret, caret);
    } catch (error) {}
    dom.text.focus();
    autosize();
    updateCount();
  }

  function quoteTextFor(record) {
    var text = normalizeMessageText(record.text);
    if (!text) {
      return '';
    }
    return text.split('\n').map(function (line) {
      return '> ' + line;
    }).join('\n') + '\n';
  }

  function quotedAuthor(quoteText) {
    var entry = state.quotedIndex[quoteText];
    return entry && entry.name ? entry.name : '';
  }

  function findQuotedElement(quoteText) {
    var entry = state.quotedIndex[quoteText];
    if (entry && entry.element && entry.element.isConnected) {
      return entry.element;
    }
    var ids = Object.keys(state.elements);
    for (var i = 0; i < ids.length; i += 1) {
      var element = state.elements[ids[i]];
      if (element.getAttribute('data-text') === quoteText) {
        return element;
      }
    }
    return null;
  }

  function scrollToQuoted(quoteText) {
    var target = findQuotedElement(quoteText);
    if (!target) {
      return;
    }
    var container = dom.messages;
    var targetRect = target.getBoundingClientRect();
    var containerRect = container.getBoundingClientRect();
    container.scrollTop += targetRect.top - containerRect.top
      - (container.clientHeight - targetRect.height) / 2;
    target.classList.remove('chat-message-highlight');
    void target.offsetWidth;
    target.classList.add('chat-message-highlight');
    window.setTimeout(function () {
      target.classList.remove('chat-message-highlight');
    }, 2000);
  }

  function appendQuoteBlock(body, quoteText) {
    var quote = document.createElement('div');
    quote.className = 'chat-quote';
    quote.setAttribute('data-quote', quoteText);
    quote.title = 'Go to quoted message';

    var author = document.createElement('div');
    author.className = 'chat-quote-author';
    author.textContent = (quotedAuthor(quoteText) || 'quoted message') + ':';

    var content = document.createElement('div');
    content.className = 'chat-quote-text';
    content.textContent = quoteText;

    quote.appendChild(author);
    quote.appendChild(content);
    body.appendChild(quote);
  }

  function fillMessageBody(element, record) {
    var body = element.querySelector('.chat-message-body');
    if (!body) {
      return;
    }
    if (record.deleted) {
      element.classList.add('tombstone');
      body.style.color = '';
      var deleter = record.deleted_by ? String(record.deleted_by) : '';
      body.textContent = deleter !== '' ? 'Message deleted by ' + deleter : 'Message deleted';
      syncModeration(element, element.chatRecord || record);
      return;
    }
    element.classList.remove('tombstone');
    var systemColor = record.accent === 'silver' ? '#d7d9e0' : '#ffd166';
    body.style.color = record.system ? systemColor : messageColor(record.name);
    body.textContent = '';
    syncModeration(element, element.chatRecord || record);
    var text = normalizeMessageText(record.text);
    if (record.system) {
      // Keep the trophy in its own span so a silver announcement can tint it.
      var rest = text;
      if (rest.indexOf('🏆') === 0) {
        var trophy = document.createElement('span');
        trophy.className = 'chat-trophy';
        trophy.textContent = '🏆';
        body.appendChild(trophy);
        rest = rest.slice(2);
      }
      if (rest !== '') {
        body.appendChild(parseLinks(rest));
      }
      return;
    }
    var parts = splitQuote(text);
    if (parts.quote !== '') {
      appendQuoteBlock(body, parts.quote);
    }
    if (parts.body !== '') {
      body.appendChild(parseLinks(parts.body));
    }
  }

  /**
   * Neighbouring rendered message, skipping day separators.
   */
  function siblingMessage(element, direction) {
    var node = direction < 0 ? element.previousElementSibling : element.nextElementSibling;
    while (node && !node.classList.contains('chat-message')) {
      node = direction < 0 ? node.previousElementSibling : node.nextElementSibling;
    }
    return node;
  }

  /**
   * Separator element rendered immediately before $element, if any.
   */
  function separatorBefore(element) {
    var node = element.previousElementSibling;
    return node && node.classList.contains('chat-day-separator') ? node : null;
  }

  /**
   * Builds the day separator for the message $element, using the day key and
   * label recorded at render time.
   */
  function createDaySeparator(element) {
    var separator = document.createElement('div');
    separator.className = 'chat-day-separator';
    separator.setAttribute('data-day', element.getAttribute('data-day') || '');
    separator.textContent = element.getAttribute('data-day-label') || '';
    return separator;
  }

  /**
   * Restores the day separators around one freshly inserted message: exactly
   * one separator before the first message of each local day. Only the touched
   * boundaries are reconciled, so a poll never rebuilds the whole feed.
   */
  function syncDayBoundaries(element) {
    var key = element.getAttribute('data-day') || '';
    if (key === '') {
      return;
    }
    var prev = siblingMessage(element, -1);
    var next = siblingMessage(element, 1);
    var previousKey = prev ? prev.getAttribute('data-day') || '' : '';

    var before = separatorBefore(element);
    if (prev && previousKey === key) {
      if (before) {
        before.remove();
      }
    } else if (!prev && key === todayKey()) {
      if (before) {
        before.remove();
      }
    } else {
      if (before && before.getAttribute('data-day') !== key) {
        before.remove();
        before = null;
      }
      if (!before) {
        dom.messages.insertBefore(createDaySeparator(element), element);
      }
    }

    if (!next) {
      return;
    }
    var nextKey = next.getAttribute('data-day') || '';
    var nextBefore = separatorBefore(next);
    if (nextKey === '' || nextKey === key) {
      if (nextBefore) {
        nextBefore.remove();
      }
      return;
    }
    if (!nextBefore) {
      dom.messages.insertBefore(createDaySeparator(next), next);
    }
  }

  /**
   * Keeps the first boundary honest: a feed that begins with today's messages
   * carries no date label, and the label appears when the page is still open
   * after midnight (or an older message lands at the top).
   */
  function syncFeedStart() {
    var first = dom.messages.firstElementChild;
    if (!first) {
      return;
    }
    var separator = first.classList.contains('chat-day-separator') ? first : null;
    var message = separator ? siblingMessage(separator, 1) : first;
    if (!message || !message.classList.contains('chat-message')) {
      return;
    }
    var key = message.getAttribute('data-day') || '';
    if (key === '') {
      return;
    }
    if (key === todayKey()) {
      if (separator) {
        separator.remove();
      }
      return;
    }
    if (!separator) {
      dom.messages.insertBefore(createDaySeparator(message), message);
    }
  }

  /**
   * Builds the element for one store record (live message or tombstone).
   */
  function renderMessage(record) {
    var element = document.createElement('div');
    element.className = 'chat-message';
    element.classList.toggle('chat-message-system', record.system === true);
    if (record.system === true) {
      element.classList.add('chat-message-system-' + (record.accent === 'silver' ? 'silver' : 'gold'));
    }
    element.setAttribute('data-id', String(record.id));
    element.setAttribute('data-name', record.name ? String(record.name) : 'anonymous');
    element.setAttribute('data-text', normalizeMessageText(record.text));
    var key = dayKey(record.posted);
    if (key !== '') {
      element.setAttribute('data-day', key);
      element.setAttribute('data-day-label', formatDayLabel(record.posted));
    }

    var head = document.createElement('div');
    head.className = 'chat-message-head';

    var name = document.createElement('span');
    name.className = 'chat-message-name';
    name.textContent = record.name ? String(record.name) : 'anonymous';

    var time = document.createElement('span');
    time.className = 'chat-message-time';
    time.textContent = formatTime(record.posted);
    var fullTime = formatFullTime(record.posted);
    if (fullTime !== '') {
      time.title = fullTime;
    }

    head.appendChild(name);
    head.appendChild(document.createTextNode(' · '));
    head.appendChild(time);
    element.appendChild(head);

    var body = document.createElement('div');
    body.className = 'chat-message-body';
    body.style.color = messageColor(record.name);
    element.appendChild(body);
    element.chatRecord = record;
    fillMessageBody(element, record);

    return element;
  }

  /**
   * Inserts a rendered message before the first message with a greater id, so
   * the feed always reads in ascending id order even when a locally posted
   * message is followed by a concurrent one with a smaller id.
   */
  function insertMessageOrdered(element, id) {
    var existing = dom.messages.querySelectorAll('.chat-message');
    for (var i = 0; i < existing.length; i += 1) {
      var otherId = Number(existing[i].getAttribute('data-id'));
      if (isFinite(otherId) && otherId > id) {
        dom.messages.insertBefore(element, existing[i]);
        return;
      }
    }
    dom.messages.appendChild(element);
  }

  /**
   * Appends a record once; returns true when it was newly rendered.
   *
   * The feed cursor is not advanced here: only applyHistory() moves it from a
   * server response. Otherwise a message posted locally would hide a
   * concurrent message with a smaller id, and the next poll would skip it.
   */
  function appendMessage(record) {
    var id = Number(record.id);
    if (!isFinite(id)) {
      return false;
    }
    if (state.elements[id]) {
      if (record.deleted) {
        markDeleted(id, record.deleted_by);
      }
      return false;
    }
    var element = renderMessage(record);
    state.elements[id] = element;
    insertMessageOrdered(element, id);
    syncDayBoundaries(element);
    syncFeedStart();
    var quotedText = normalizeMessageText(record.text);
    if (!record.system && quotedText !== '' && !record.deleted && !state.quotedIndex[quotedText]) {
      state.quotedIndex[quotedText] = {
        id: id,
        name: element.getAttribute('data-name') || 'anonymous',
        element: element
      };
    }
    return true;
  }

  /**
   * Turns an already rendered message into a tombstone.
   */
  function markDeleted(id, deletedBy) {
    var element = state.elements[id];
    if (!element) {
      return;
    }
    var record = element.chatRecord || {};
    record.deleted = true;
    record.text = '';
    record.deleted_by = deletedBy ? String(deletedBy) : '';
    element.chatRecord = record;
    fillMessageBody(element, record);
  }

  /**
   * Shows or hides the per-message moderation control for the current role.
   * A live message gets Delete; a tombstone gets Remove.
   */
  function syncModeration(element, record) {
    if (!element) {
      return;
    }
    var head = element.querySelector('.chat-message-head');
    if (!head) {
      return;
    }
    var actions = head.querySelector('.chat-message-actions');
    if (!state.operator) {
      if (actions) {
        actions.remove();
      }
      return;
    }
    if (!actions) {
      actions = document.createElement('span');
      actions.className = 'chat-message-actions';
      head.appendChild(actions);
    }
    actions.textContent = '';
    var button = document.createElement('button');
    button.type = 'button';
    button.className = 'chat-message-action';
    button.setAttribute('data-id', String(record.id));
    if (record.deleted) {
      button.classList.add('chat-message-purge');
      button.textContent = 'Remove';
      button.setAttribute('aria-label', 'Remove deleted message');
    } else {
      button.classList.add('chat-message-delete');
      button.textContent = '\u00d7';
      button.setAttribute('aria-label', 'Delete message by ' + (record.name ? String(record.name) : 'anonymous'));
    }
    actions.appendChild(button);
  }

  function refreshModeration() {
    Object.keys(state.elements).forEach(function (id) {
      var element = state.elements[id];
      syncModeration(element, element.chatRecord || {});
    });
  }

  function isNearBottom() {
    var element = dom.messages;
    return element.scrollHeight - element.scrollTop - element.clientHeight <= NEAR_BOTTOM_PX;
  }

  function scrollToBottom() {
    dom.messages.scrollTop = dom.messages.scrollHeight;
  }

  /**
   * Re-pins the feed after a layout change (for example the composer becoming
   * visible), which can shrink the scroll container after the first scroll.
   */
  function scrollToBottomSoon() {
    if (typeof window.requestAnimationFrame === 'function') {
      window.requestAnimationFrame(scrollToBottom);
    } else {
      window.setTimeout(scrollToBottom, 0);
    }
  }

  function hideNewPill() {
    state.pendingNew = 0;
    if (dom.newButton) {
      dom.newButton.textContent = '0 new messages ↓';
      dom.newButton.hidden = true;
    }
  }

  function showNewPill(count) {
    if (!dom.newButton) {
      return;
    }
    state.pendingNew += count;
    dom.newButton.textContent = state.pendingNew + ' new message'
      + (state.pendingNew === 1 ? '' : 's') + ' ↓';
    dom.newButton.hidden = state.onlineView;
  }

  function resetFeed() {
    state.elements = Object.create(null);
    state.quotedIndex = Object.create(null);
    state.afterId = 0;
    dom.messages.textContent = '';
    hideNewPill();
  }

  /**
   * Applies one history payload: epoch resets, de-duplication, tombstones and
   * the smart autoscroll.
   */
  function applyHistory(payload) {
    if (!payload || payload.enabled === false) {
      setStatus('Chat is unavailable');
      return;
    }

    applyOperator(payload.operator === true);

    var messages = Array.isArray(payload.messages) ? payload.messages : [];
    var deletedIds = Array.isArray(payload.deleted) ? payload.deleted : [];
    var epoch = payload.epoch == null ? '' : String(payload.epoch);

    if (state.epoch !== null && epoch !== state.epoch) {
      state.epoch = epoch;
      resetFeed();
      loadHistory();
      return;
    }
    state.epoch = epoch;

    var online = Array.isArray(payload.online) ? payload.online : [];
    updateOnline(online);
    online.forEach(function (user) {
      if (user && user.me && user.name) {
        state.userName = String(user.name);
      }
    });

    var nearBottom = isNearBottom();
    var added = 0;

    messages.forEach(function (record) {
      if (!record || record.id == null) {
        return;
      }
      if (appendMessage(record)) {
        added += 1;
      }
      var id = Number(record.id);
      if (isFinite(id) && id > state.afterId) {
        state.afterId = id;
      }
    });

    deletedIds.forEach(function (value) {
      var id = Number(value && typeof value === 'object' ? value.id : value);
      var by = value && typeof value === 'object' ? value.by : '';
      if (!isFinite(id)) {
        return;
      }
      markDeleted(id, by);
      if (id > state.afterId) {
        state.afterId = id;
      }
    });

    syncFeedStart();

    if (added > 0) {
      if (nearBottom) {
        scrollToBottom();
      } else {
        showNewPill(added);
      }
    }
  }

  /**
   * Fetches new messages after state.afterId and applies them.
   */
  function loadHistory() {
    if (state.loadingHistory) {
      state.reload = true;
      return Promise.resolve();
    }
    state.loadingHistory = true;

    var url = '/api/chat?action=history&after_id=' + encodeURIComponent(String(state.afterId));

    return fetch(url, {
      credentials: 'same-origin',
      cache: 'no-store',
      headers: { Accept: 'application/json' }
    }).then(function (response) {
      if (response.status === 503) {
        setStatus('Chat is unavailable');
        return null;
      }
      if (!response.ok) {
        return null;
      }
      return response.json();
    }).then(function (payload) {
      if (payload) {
        applyHistory(payload);
      }
    }).catch(function () {
      // Keep the last rendered state; the next poll retries.
    }).then(function () {
      state.loadingHistory = false;
      if (state.reload) {
        state.reload = false;
        loadHistory();
      }
    });
  }

  function poll() {
    loadHistory();
  }

  function schedulePolling() {
    clearInterval(state.pollTimer);
    state.pollTimer = setInterval(poll, document.hidden ? POLL_HIDDEN : POLL_VISIBLE);
  }

  /**
   * Keeps the offline game card in step with the chat login state.
   */
  function updateOfflinePrompt(authed) {
    var prompt = document.getElementById('offline-user');
    if (!prompt) {
      return;
    }
    if (!prompt.querySelector('a')) {
      return;
    }
    prompt.hidden = authed === true;
  }

  function showLogin() {
    var nearBottom = isNearBottom();
    state.authed = false;
    updateOfflinePrompt(false);
    if (dom.form) {
      dom.form.hidden = true;
    }
    if (dom.login) {
      dom.login.hidden = false;
    }
    if (dom.loginLink) {
      dom.loginLink.href = chatEventsBase + '/sso?return_to=' + encodeURIComponent(window.location.href);
    }
    applyLayout();
    if (nearBottom) {
      scrollToBottomSoon();
    }
  }

  /**
   * Applies the operator flag from the server payload and exposes it for the
   * moderation UI that will be added later.
   */
  function applyOperator(value) {
    var next = value === true;
    var changed = state.operator !== next;
    state.operator = next;
    var root = document.documentElement;
    if (state.operator) {
      root.setAttribute('data-operator', '1');
      if (dom.panel) {
        dom.panel.setAttribute('data-operator', '1');
      }
    } else {
      root.removeAttribute('data-operator');
      if (dom.panel) {
        dom.panel.removeAttribute('data-operator');
      }
    }
    if (!window.streamChat || typeof window.streamChat !== 'object') {
      window.streamChat = {};
    }
    window.streamChat.operator = state.operator;
    if (changed) {
      refreshModeration();
    }
  }

  function showComposer() {
    var nearBottom = isNearBottom();
    state.authed = true;
    updateOfflinePrompt(true);
    if (dom.login) {
      dom.login.hidden = true;
    }
    if (dom.form) {
      dom.form.hidden = false;
      autosize();
    }
    applyLayout();
    if (nearBottom) {
      scrollToBottomSoon();
    }
  }

  /**
   * Asks the events site for an SSO session and exchanges its token for this
   * site's HttpOnly chat cookie. Falls back to the visible login link.
   */
  function silentAuth() {
    if (state.authPending) {
      return state.authPending;
    }
    if (!chatEventsBase) {
      showLogin();
      return Promise.resolve(false);
    }

    var controller = typeof AbortController === 'function' ? new AbortController() : null;
    var timer = controller ? setTimeout(function () { controller.abort(); }, AUTH_TIMEOUT) : null;
    var options = {
      credentials: 'include',
      headers: { Accept: 'application/json' }
    };
    if (controller) {
      options.signal = controller.signal;
    }

    state.authPending = fetch(chatEventsBase + '/api/sso/identity', options).then(function (response) {
      clearTimeout(timer);
      timer = null;
      if (!response.ok) {
        throw new Error('identity');
      }
      return response.json();
    }).then(function (payload) {
      if (!payload || typeof payload.token !== 'string' || !payload.token) {
        throw new Error('token');
      }
      return fetch('/api/chat?action=auth', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        },
        body: JSON.stringify({ token: payload.token })
      });
    }).then(function (response) {
      if (!response.ok) {
        throw new Error('auth');
      }
      return response.json();
    }).then(function (payload) {
      state.authPending = null;
      if (!payload || !payload.user) {
        throw new Error('shape');
      }
      state.userName = payload.user.name ? String(payload.user.name) : state.userName;
      applyOperator(payload.operator === true);
      showComposer();
      return true;
    }).catch(function () {
      clearTimeout(timer);
      state.authPending = null;
      showLogin();
      return false;
    });

    return state.authPending;
  }

  /**
   * Sends one moderation action with the signed chat cookie.
   */
  function moderateRequest(action, id) {
    return fetch('/api/chat?action=' + action, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ id: id })
    }).then(function (response) {
      if (!response.ok) {
        throw new Error('moderation');
      }
      return response.json();
    });
  }

  /**
   * Soft-deletes one message optimistically; reverts when the server refuses.
   */
  function deleteMessage(element, id) {
    var record = element.chatRecord;
    if (record && record.system === true) {
      if (!window.confirm('Delete this service message permanently?')) {
        return;
      }
      moderateRequest('delete', id).then(function (payload) {
        if (payload && payload.epoch != null) {
          state.epoch = String(payload.epoch);
        }
        resetFeed();
        loadHistory();
      }).catch(function () {
        setStatus('Could not delete the message');
      });
      return;
    }
    if (!window.confirm('Delete this message?')) {
      return;
    }
    var original = element.chatRecord;
    var optimistic = Object.assign({}, original, {
      deleted: true,
      text: '',
      deleted_by: state.userName || 'moderator'
    });
    element.chatRecord = optimistic;
    fillMessageBody(element, optimistic);
    element.setAttribute('data-text', '');
    moderateRequest('delete', id).then(function (payload) {
      var record = element.chatRecord || optimistic;
      record.deleted = true;
      record.text = '';
      record.deleted_by = payload && payload.deleted_by
        ? String(payload.deleted_by)
        : (state.userName || '');
      element.chatRecord = record;
      fillMessageBody(element, record);
    }).catch(function () {
      element.chatRecord = original;
      fillMessageBody(element, original);
      setStatus('Could not delete the message');
    });
  }

  /**
   * Permanently removes an existing tombstone; the new epoch resets the feed.
   */
  function purgeMessage(id) {
    if (!window.confirm('Remove permanently? This also resets the feed for everyone.')) {
      return;
    }
    moderateRequest('purge', id).then(function (payload) {
      if (payload && payload.epoch != null) {
        state.epoch = String(payload.epoch);
      }
      resetFeed();
      loadHistory();
    }).catch(function () {
      setStatus('Could not remove the message');
    });
  }

  /**
   * Sends one message; retries once after a silent re-authentication on 401.
   */
  function postMessage(text, retried) {
    return fetch('/api/chat?action=post', {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      },
      body: JSON.stringify({ text: text })
    }).then(function (response) {
      if (response.status === 401) {
        if (retried) {
          showLogin();
          setStatus('Please log in to chat');
          return false;
        }
        return silentAuth().then(function (ok) {
          if (!ok) {
            setStatus('Please log in to chat');
            return false;
          }
          return postMessage(text, true);
        });
      }
      if (response.status === 429) {
        setStatus('Slow down');
        return false;
      }
      if (response.status === 503) {
        setStatus('Chat is unavailable');
        return false;
      }
      if (!response.ok) {
        setStatus('Could not send message');
        return false;
      }
      return response.json().then(function (payload) {
        if (payload && payload.message) {
          var nearBottom = isNearBottom();
          var added = appendMessage(payload.message);
          if (added && nearBottom) {
            scrollToBottom();
          } else if (added) {
            showNewPill(1);
          }
        }
        return true;
      });
    });
  }

  function onSubmit(event) {
    event.preventDefault();
    if (state.submitting) {
      return;
    }
    var text = dom.text.value.trim();
    if (!text) {
      return;
    }
    // Collapse runs of blank lines to one, matching the server.
    text = text.replace(/\n[ \t]*(?:\n[ \t]*)+/g, '\n\n');
    // Count and slice by code points, matching the server's UTF-8 length check;
    // string.length would count surrogate pairs as two and reject emoji early.
    var codePoints = Array.from(text);
    if (codePoints.length > MAX_LENGTH) {
      text = codePoints.slice(0, MAX_LENGTH).join('');
    }

    state.submitting = true;
    setStatus('');
    postMessage(text, false).catch(function () {
      setStatus('Network error');
      return false;
    }).then(function (sent) {
      state.submitting = false;
      if (sent) {
        dom.text.value = '';
        dom.text.style.height = '';
        autosize();
        updateCount();
      }
    });
  }

  function onTextKeydown(event) {
    if (event.key !== 'Enter' || event.shiftKey || event.isComposing || event.keyCode === 229) {
      return;
    }
    event.preventDefault();
    if (typeof dom.form.requestSubmit === 'function') {
      dom.form.requestSubmit();
    } else {
      dom.form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    }
  }

  function maxComposerHeight() {
    var style = window.getComputedStyle(dom.text);
    var lineHeight = parseFloat(style.lineHeight);
    if (!isFinite(lineHeight) || lineHeight <= 0) {
      lineHeight = 20;
    }
    var padding = (parseFloat(style.paddingTop) || 0) + (parseFloat(style.paddingBottom) || 0);
    return Math.ceil(lineHeight * 4 + padding);
  }

  function autosize() {
    var element = dom.text;
    if (!element || !element.offsetHeight) {
      return;
    }

    var style = window.getComputedStyle(element);
    var lineHeight = parseFloat(style.lineHeight);
    if (!isFinite(lineHeight) || lineHeight <= 0) {
      lineHeight = 20;
    }
    var padding = (parseFloat(style.paddingTop) || 0) + (parseFloat(style.paddingBottom) || 0);
    var border = (parseFloat(style.borderTopWidth) || 0) + (parseFloat(style.borderBottomWidth) || 0);
    var oneLineHeight = Math.ceil(lineHeight + padding + border);

    element.style.height = 'auto';
    var next = element.scrollHeight;
    var max = maxComposerHeight();
    if (max > 0 && next > max) {
      next = max;
    }
    element.style.height = next + 'px';

    if (dom.send) {
      if (element.offsetHeight <= oneLineHeight + 1) {
        dom.send.style.height = element.offsetHeight + 'px';
      } else {
        dom.send.style.height = '';
      }
    }
  }

  function updateCount() {
    if (!dom.count) {
      return;
    }
    dom.count.textContent = Array.from(dom.text.value).length + '/' + MAX_LENGTH;
  }

  function setStatus(text) {
    if (!dom.status) {
      return;
    }
    clearTimeout(state.statusTimer);
    state.statusTimer = null;
    dom.status.textContent = text || '';
    if (text) {
      state.statusTimer = setTimeout(function () {
        state.statusTimer = null;
        if (dom.status.textContent === text) {
          dom.status.textContent = '';
        }
      }, STATUS_TIMEOUT);
    }
  }

  /**
   * "just now" / "12m" / "1h 5m" from a number of seconds.
   */
  function compactDuration(seconds) {
    var value = Math.max(0, Math.floor(Number(seconds) || 0));
    if (value < 60) {
      return 'just now';
    }
    var minutes = Math.floor(value / 60);
    if (minutes < 60) {
      return minutes + 'm';
    }
    var hours = Math.floor(minutes / 60);
    var rest = minutes % 60;
    return hours + 'h' + (rest ? ' ' + rest + 'm' : '');
  }

  /**
   * Relative "just now" / "2m ago" text.
   */
  function agoText(seconds) {
    var value = Math.max(0, Math.floor(Number(seconds) || 0));
    return value < 60 ? 'just now' : compactDuration(value) + ' ago';
  }

  /**
   * Relative "wrote ..." text for the last message.
   */
  function lastMessageText(seconds) {
    return 'wrote ' + agoText(seconds);
  }

  /**
   * Metrics and tooltip for one online row.
   */
  function onlineMetrics(item, now) {
    var since = Number(item.since);
    var lastPost = item.last_post == null ? 0 : Number(item.last_post);
    var inChat = since > 0 ? Math.max(0, now - since) : 0;
    var sinceText = compactDuration(inChat);
    var lastAge = lastPost > 0 ? Math.max(0, now - lastPost) : 0;
    var lastText = lastPost > 0 ? lastMessageText(lastAge) : 'silent';
    var title = 'In chat: ' + sinceText;
    title += lastPost > 0 ? '; last message ' + agoText(lastAge) : '; no messages yet';
    return { text: sinceText + ' · ' + lastText, title: title };
  }

  /**
   * Rebuilds the online list, keeping its scroll position and sorting "you"
   * first, then by name.
   */
  function renderOnlineList() {
    if (!dom.onlineList) {
      return;
    }
    var scroll = dom.onlineList.scrollTop;
    dom.onlineList.textContent = '';

    if (state.online.length === 0) {
      var empty = document.createElement('div');
      empty.className = 'chat-online-empty';
      empty.textContent = 'No one is online yet';
      dom.onlineList.appendChild(empty);
      dom.onlineList.scrollTop = scroll;
      return;
    }

    var rows = state.online.slice().sort(function (a, b) {
      if (!!a.me !== !!b.me) {
        return a.me ? -1 : 1;
      }
      return String(a.name || '').localeCompare(String(b.name || ''), undefined, { sensitivity: 'base' });
    });
    var now = Math.floor(Date.now() / 1000);

    rows.forEach(function (item) {
      var name = String(item.name || '');
      var row = document.createElement('button');
      row.type = 'button';
      row.className = 'chat-online-row';
      row.setAttribute('data-name', name);

      var dot = document.createElement('span');
      dot.className = 'chat-online-dot';
      dot.style.backgroundColor = messageColor(name);
      row.appendChild(dot);

      var nameElement = document.createElement('span');
      nameElement.className = 'chat-online-name';
      nameElement.textContent = name;
      row.appendChild(nameElement);

      if (item.me) {
        var me = document.createElement('span');
        me.className = 'chat-online-me';
        me.textContent = '(you)';
        row.appendChild(me);
      }

      var metrics = document.createElement('span');
      metrics.className = 'chat-online-metrics';
      var info = onlineMetrics(item, now);
      metrics.textContent = info.text;
      metrics.title = info.title;
      row.appendChild(metrics);

      dom.onlineList.appendChild(row);
    });
    dom.onlineList.scrollTop = scroll;
  }

  /**
   * Applies the online list from one history payload.
   */
  function updateOnline(list) {
    var items = [];
    if (Array.isArray(list)) {
      list.forEach(function (item) {
        if (!item || typeof item.name !== 'string' || item.name === '') {
          return;
        }
        items.push({
          name: item.name,
          me: item.me === true,
          since: Number(item.since) || 0,
          last_post: item.last_post == null ? null : Number(item.last_post)
        });
      });
    }
    state.online = items;
    if (dom.onlineLabel && !state.onlineView) {
      dom.onlineLabel.textContent = 'Online (' + items.length + ')';
    }
    renderOnlineList();
  }

  /**
   * Shows/hides the chat feed, list and composer for the current mode.
   */
  function applyLayout() {
    if (!dom.onlineList) {
      return;
    }
    var open = state.onlineView;
    dom.messages.hidden = open;
    dom.onlineList.hidden = !open;
    if (dom.newButton) {
      dom.newButton.hidden = open || state.pendingNew === 0;
    }
    if (dom.status) {
      dom.status.hidden = open;
    }
    if (dom.login) {
      dom.login.hidden = open || state.authed !== false;
    }
    if (dom.form) {
      dom.form.hidden = open || state.authed !== true;
    }
    if (dom.onlineLabel) {
      dom.onlineLabel.textContent = open ? '← Chat' : 'Online (' + state.online.length + ')';
    }
    if (dom.onlineToggle) {
      dom.onlineToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }
  }

  /**
   * Switches between the chat feed and the online list.
   */
  function setOnlineView(open) {
    var next = !!open;
    if (!dom.onlineList || !dom.onlineToggle || state.onlineView === next) {
      return;
    }
    state.onlineView = next;
    applyLayout();
    if (next) {
      var first = dom.onlineList.querySelector('.chat-online-row');
      if (first) {
        first.focus();
      } else {
        dom.onlineToggle.focus();
      }
      dom.onlineList.scrollTop = 0;
    } else {
      dom.onlineToggle.focus();
    }
  }

  /**
   * One heartbeat request; the cookie is HttpOnly and sent automatically.
   */
  function presenceRequest() {
    return fetch('/api/chat?action=presence', {
      method: 'POST',
      credentials: 'same-origin',
      cache: 'no-store',
      headers: {
        'Accept': 'application/json',
        'X-Requested-With': 'XMLHttpRequest'
      }
    });
  }

  function schedulePresence() {
    clearTimeout(state.presenceTimer);
    if (state.presenceStopped) {
      return;
    }
    state.presenceTimer = setTimeout(function () {
      sendPresence();
    }, document.hidden ? PRESENCE_HIDDEN : PRESENCE_VISIBLE);
  }

  function sendPresence() {
    clearTimeout(state.presenceTimer);
    if (state.presenceStopped) {
      return Promise.resolve();
    }
    return presenceRequest().then(function (response) {
      if (response.status === 401 && !state.presenceRetried) {
        state.presenceRetried = true;
        return silentAuth().then(function (ok) {
          if (!ok) {
            state.presenceStopped = true;
            return null;
          }
          return presenceRequest().then(function (second) {
            if (second.status === 401 || second.status === 403 || second.status === 503) {
              state.presenceStopped = true;
            }
            return null;
          });
        });
      }
      if (response.status === 401 || response.status === 403 || response.status === 503) {
        state.presenceStopped = true;
      }
      return null;
    }).catch(function () {
      // A transient network error is retried on the next scheduled heartbeat.
    }).then(function () {
      if (!state.presenceStopped) {
        schedulePresence();
      }
    });
  }

  function init() {
    updateCount();
    applyLayout();

    dom.form.addEventListener('submit', onSubmit);
    dom.text.addEventListener('keydown', onTextKeydown);
    dom.text.addEventListener('input', function () {
      autosize();
      updateCount();
    });

    dom.messages.addEventListener('click', function (event) {
      var action = event.target.closest('.chat-message-delete, .chat-message-purge');
      if (action) {
        event.preventDefault();
        event.stopPropagation();
        var message = action.closest('.chat-message');
        if (!message) {
          return;
        }
        var id = Number(message.getAttribute('data-id'));
        if (!isFinite(id) || id <= 0) {
          return;
        }
        if (action.classList.contains('chat-message-purge')) {
          purgeMessage(id);
        } else {
          deleteMessage(message, id);
        }
        return;
      }
      var quote = event.target.closest('.chat-quote');
      if (quote) {
        event.preventDefault();
        scrollToQuoted(quote.getAttribute('data-quote') || '');
        return;
      }
      if (event.target.closest('a')) {
        return;
      }
      var message = event.target.closest('.chat-message');
      if (!message) {
        return;
      }
      if (message.classList.contains('chat-message-system')) {
        return;
      }
      if (event.target.closest('.chat-message-name')) {
        insertComposerText((message.getAttribute('data-name') || 'anonymous') + ', ');
        return;
      }
      if (!event.target.closest('.chat-message-body') || message.classList.contains('tombstone')) {
        return;
      }
      var quoteText = quoteTextFor({ text: message.getAttribute('data-text') });
      if (quoteText) {
        insertComposerText(quoteText);
      }
    });

    if (dom.newButton) {
      dom.newButton.addEventListener('click', function () {
        hideNewPill();
        scrollToBottom();
      });
    }

    dom.messages.addEventListener('scroll', function () {
      if (isNearBottom()) {
        hideNewPill();
      }
    });

    if (dom.onlineToggle) {
      dom.onlineToggle.addEventListener('click', function () {
        setOnlineView(!state.onlineView);
      });
    }

    if (dom.onlineList) {
      dom.onlineList.addEventListener('click', function (event) {
        var row = event.target.closest('.chat-online-row');
        if (!row) {
          return;
        }
        event.preventDefault();
        var name = row.getAttribute('data-name') || '';
        setOnlineView(false);
        if (name) {
          insertComposerText(name + ', ');
        }
      });
    }

    document.addEventListener('keydown', function (event) {
      if (event.key === 'Escape' && state.onlineView) {
        event.preventDefault();
        setOnlineView(false);
      }
    });

    document.addEventListener('visibilitychange', function () {
      schedulePolling();
      if (document.hidden) {
        schedulePresence();
        return;
      }
      sendPresence();
      if (dom.form.hidden && !state.authPending) {
        silentAuth();
      }
    });

    loadHistory();
    schedulePolling();
    sendPresence();
    silentAuth();
  }

  init();
})();
