'use strict';

/* ============================================================
   ZEPPELIN RUN — leaderboard client
   Talks to /game/api.php. Never throws: failures turn into
   offline state so the game keeps running.
   ============================================================ */

(function () {
  const config = window.gameConfig || {};
  const api = typeof config.api === 'string' && config.api !== '' ? config.api : '/game/api.php';

  const state = {
    loaded: false,
    offline: false,
    saving: config.saving === true,
    user: config.user || null,
    me: null,
    today: { date: '', scores: [] },
    alltime: { scores: [] },
    tab: 'today',
  };

  let pending = null;

  function rank(value) {
    return typeof value === 'number' && value > 0 ? value : null;
  }

  function readBoards(data) {
    if (!data || data.ok !== true) return false;
    if (typeof data.saving === 'boolean') state.saving = data.saving;
    state.user = data.user && typeof data.user.name === 'string' ? { name: data.user.name } : null;
    state.me = data.me && typeof data.me === 'object' ? data.me : null;
    const today = data.today && typeof data.today === 'object' ? data.today : {};
    const alltime = data.alltime && typeof data.alltime === 'object' ? data.alltime : {};
    state.today = {
      date: typeof today.date === 'string' ? today.date : '',
      scores: Array.isArray(today.scores) ? today.scores : [],
    };
    state.alltime = {
      scores: Array.isArray(alltime.scores) ? alltime.scores : [],
    };
    state.loaded = true;
    state.offline = false;
    return true;
  }

  async function fetchJson(action, options) {
    const res = await fetch(api + '?action=' + action, options);
    let data = null;
    try {
      data = await res.json();
    } catch (e) {
      data = null;
    }
    return { res, data };
  }

  async function fetchBoards() {
    try {
      const { res, data } = await fetchJson('boards', {
        cache: 'no-store',
        credentials: 'same-origin',
      });
      if (!readBoards(data) || !res.ok) {
        state.loaded = true;
        state.offline = true;
      }
    } catch (e) {
      state.loaded = true;
      state.offline = true;
    }
    return state;
  }

  function load() {
    if (pending) return pending;
    pending = fetchBoards().finally(() => {
      pending = null;
    });
    return pending;
  }

  async function start() {
    try {
      const { res, data } = await fetchJson('start', {
        method: 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: '{}',
      });
      if (!res.ok || !data || data.ok !== true || typeof data.token !== 'string') {
        if (res.status === 401) state.user = null;
        if (res.status === 503) state.saving = false;
        return null;
      }
      return data.token;
    } catch (e) {
      return null;
    }
  }

  async function submit(score, token) {
    try {
      const { res, data } = await fetchJson('finish', {
        method: 'POST',
        cache: 'no-store',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/json',
          'X-Requested-With': 'XMLHttpRequest',
        },
        body: JSON.stringify({ token: token, score: score }),
      });
      if (!res.ok || !data || data.ok !== true) {
        if (res.status === 401) state.user = null;
        if (res.status >= 500) state.offline = true;
        return null;
      }
      const boards = data.boards || {};
      const today = boards.today || {};
      const alltime = boards.alltime || {};
      state.today = {
        date: typeof today.date === 'string' ? today.date : state.today.date,
        scores: Array.isArray(today.scores) ? today.scores : state.today.scores,
      };
      state.alltime = {
        scores: Array.isArray(alltime.scores) ? alltime.scores : state.alltime.scores,
      };
      state.loaded = true;
      state.offline = false;
      state.me = data.me && typeof data.me === 'object' ? data.me : state.me;
      const ranks = data.ranks || {};
      const improved = data.improved || {};
      return {
        today: rank(ranks.today),
        alltime: rank(ranks.alltime),
        improvedToday: improved.today === true,
        improvedAlltime: improved.alltime === true,
      };
    } catch (e) {
      state.offline = true;
      return null;
    }
  }

  function isAuthed() {
    return state.user !== null && typeof state.user === 'object';
  }

  function user() {
    return state.user;
  }

  function refresh() {
    return load();
  }

  window.GameBoard = {
    state: state,
    load: load,
    start: start,
    submit: submit,
    isAuthed: isAuthed,
    user: user,
    refresh: refresh,
  };

  window.addEventListener('focus', refresh);
  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) refresh();
  });
})();
