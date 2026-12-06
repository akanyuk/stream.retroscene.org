'use strict';

/* ============================================================
   ZEPPELIN RUN — one life, 10 points per gap, ZX Spectrum colours
   Logical canvas 320×180, integer upscale, Canvas 2D.
   ============================================================ */

// ---------- world constants ----------
const W = 320;
const H = 180;
const GROUND_H = 16;
const CEILING = 0;

const GRAVITY = 400;        // px/s² — low so movement stays smooth
const FLAP = -100;          // impulse, px/s (climb ≈ 24 px over ~0.35 s)
const MAX_FALL = 65;        // px/s — fall speed cap
const SPEED_BASE = 50;      // px/s
const SPEED_GAIN = 0.2;     // bonus per point
const SPEED_CAP = 110;

const GAP_BY_STAGE = [62, 56, 48, 40];   // thresholds 0 / 10 / 25 / 50

const BUILDING_W = 26;
const PLAYER_X = 78;
const BLIMP_W = 48;
const BLIMP_H = 32;
const BLIMP_PX = 22;
const BLIMP_PY = 16;
const PROP_FPS = 28;        // sprite updates/s; 30° per frame keeps 840°/s
const PROP_FRAMES = 6;
const PROP_SPIN_DOWN = 0.6; // s — the propeller winds down after a crash
const PROP_GREY = '#4a4a4a'; // dark grey of the swept prop disc
const HIT_W = 14;           // hitbox noticeably smaller than the sprite
const HIT_H = 8;
const RESTART_DELAY = 2;    // s — Space / click ignored right after the crash

// The black sky and the non-Spectrum environment accents.
const BG = '#000000';
const SILHOUETTE = '#0b1020';
const BOARD_BORDER = '#3a3a3a';
const DATE_COLOR = '#D700D7';
const PAVEMENT = {
  base: '#555555',
  light: '#666666',
  dark: '#494949',
  grout: '#303030',
  top: '#8a8a8a',
};

// The 15 ZX Spectrum colours.
const COLORS = {
  black: '#000000',
  blue: '#0000D7',
  red: '#D70000',
  magenta: '#D700D7',
  green: '#00D700',
  cyan: '#00D7D7',
  yellow: '#D7D700',
  white: '#D7D7D7',
  brightBlue: '#0000FF',
  brightRed: '#FF0000',
  brightMagenta: '#FF00FF',
  brightGreen: '#00FF00',
  brightCyan: '#00FFFF',
  brightYellow: '#FFFF00',
  brightWhite: '#FFFFFF',
};

// ---------- ZX Spectrum 8×8 pixel font ----------
// Authentic ZX Spectrum 48K ROM character set (codes 0x20–0x7E).
// Each glyph is eight rows stored as hex bytes, MSB = leftmost pixel.
const FONT = {
  ' ': '0000000000000000',
  '!': '0010101010001000',
  '"': '0024240000000000',
  '#': '00247E24247E2400',
  '$': '00083E283E0A3E08',
  '%': '0062640810264600',
  '&': '001028102A443A00',
  '\'': '0008100000000000',
  '(': '0004080808080400',
  ')': '0020101010102000',
  '*': '000014083E081400',
  '+': '000008083E080800',
  ',': '0000000000080810',
  '-': '000000003E000000',
  '.': '0000000000181800',
  '/': '0000020408102000',
  '0': '003C464A52623C00',
  '1': '0018280808083E00',
  '2': '003C42023C407E00',
  '3': '003C420C02423C00',
  '4': '00081828487E0800',
  '5': '007E407C02423C00',
  '6': '003C407C42423C00',
  '7': '007E020408101000',
  '8': '003C423C42423C00',
  '9': '003C42423E023C00',
  ':': '0000001000001000',
  ';': '0000100000101020',
  '<': '0000040810080400',
  '=': '0000003E003E0000',
  '>': '0000100804081000',
  '?': '003C420408000800',
  '@': '003C4A565E403C00',
  'A': '003C42427E424200',
  'B': '007C427C42427C00',
  'C': '003C424040423C00',
  'D': '0078444242447800',
  'E': '007E407C40407E00',
  'F': '007E407C40404000',
  'G': '003C42404E423C00',
  'H': '0042427E42424200',
  'I': '003E080808083E00',
  'J': '0002020242423C00',
  'K': '0044487048444200',
  'L': '0040404040407E00',
  'M': '0042665A42424200',
  'N': '004262524A464200',
  'O': '003C424242423C00',
  'P': '007C42427C404000',
  'Q': '003C4242524A3C00',
  'R': '007C42427C444200',
  'S': '003C403C02423C00',
  'T': '00FE101010101000',
  'U': '0042424242423C00',
  'V': '0042424242241800',
  'W': '00424242425A2400',
  'X': '0042241818244200',
  'Y': '0082442810101000',
  'Z': '007E040810207E00',
  '[': '000E080808080E00',
  '\\': '0000402010080400',
  ']': '0070101010107000',
  '^': '0010385410101000',
  '_': '00000000000000FF',
  '`': '001C227820207E00',
  'a': '000038043C443C00',
  'b': '0020203C22223C00',
  'c': '00001C2020201C00',
  'd': '0004043C44443C00',
  'e': '0000384478403C00',
  'f': '000C101810101000',
  'g': '00003C44443C0438',
  'h': '0040407844444400',
  'i': '0010003010103800',
  'j': '0004000404042418',
  'k': '0020283030282400',
  'l': '0010101010100C00',
  'm': '0000685454545400',
  'n': '0000784444444400',
  'o': '0000384444443800',
  'p': '0000784444784040',
  'q': '00003C44443C0406',
  'r': '00001C2020202000',
  's': '0000384038047800',
  't': '0010381010100C00',
  'u': '0000444444443800',
  'v': '0000444428281000',
  'w': '0000445454542800',
  'x': '0000442810284400',
  'y': '00004444443C0438',
  'z': '00007C0810207C00',
  '{': '000E083008080E00',
  '|': '0008080808080800',
  '}': '0070100C10107000',
  '~': '0014280000000000',
};

const GLYPH_CACHE = new Map();
function glyph(ch) {
  let g = GLYPH_CACHE.get(ch);
  if (g) return g;
  const src = FONT[ch] || FONT['?'];
  g = [];
  for (let ry = 0; ry < 8; ry++) {
    const byte = parseInt(src.substr(ry * 2, 2), 16);
    const row = [];
    for (let rx = 7; rx >= 0; rx--) row.push(((byte >> rx) & 1) === 1);
    g.push(row);
  }
  GLYPH_CACHE.set(ch, g);
  return g;
}

function textWidth(str, scale) {
  return String(str).length * 8 * scale;
}

function text(g, str, x, y, scale, color, opts) {
  const o = opts || {};
  const s = String(str).toUpperCase();
  const w = textWidth(s, scale);
  let ox = x;
  if (o.align === 'center') ox = Math.round(x - w / 2);
  else if (o.align === 'right') ox = Math.round(x - w);
  if (o.shadow !== false) {
    g.fillStyle = o.shadowColor || COLORS.black;
    drawGlyphs(g, s, ox + scale, y + scale, scale, null);
  }
  g.fillStyle = color;
  drawGlyphs(g, s, ox, y, scale, color);
  return w;
}

function drawGlyphs(g, s, x, y, scale, color) {
  let cx = x;
  for (const ch of s) {
    const rows = glyph(ch);
    for (let ry = 0; ry < 8; ry++) {
      for (let rx = 0; rx < 8; rx++) {
        if (rows[ry][rx]) g.fillRect(cx + rx * scale, y + ry * scale, scale, scale);
      }
    }
    cx += 8 * scale;
  }
}

// ---------- helpers ----------
const clamp = (v, a, b) => (v < a ? a : v > b ? b : v);
const rand = (a, b) => a + Math.random() * (b - a);

function hash2(x, y) {
  let h = (x * 374761393 + y * 668265263) | 0;
  h = (h ^ (h >>> 13)) * 1274126177;
  h = h ^ (h >>> 16);
  return (h >>> 0) / 4294967296;
}

const store = {
  get(key, fallback) {
    try {
      const v = localStorage.getItem(key);
      return v === null ? fallback : v;
    } catch (e) {
      return fallback;
    }
  },
  set(key, value) {
    try {
      localStorage.setItem(key, String(value));
    } catch (e) { /* private mode — simply do not remember */ }
  },
};

// ---------- sound ----------
let actx = null;
let muted = store.get('zr_mute', '0') === '1';

function audio() {
  if (!actx) {
    const Ctx = window.AudioContext || window.webkitAudioContext;
    if (!Ctx) return null;
    try { actx = new Ctx(); } catch (e) { return null; }
  }
  if (actx.state === 'suspended') actx.resume().catch(() => {});
  return actx;
}

function tone(freq, dur, type, gain, slideTo) {
  if (muted) return;
  const ac = audio();
  if (!ac) return;
  const o = ac.createOscillator();
  const g = ac.createGain();
  o.type = type || 'square';
  o.frequency.setValueAtTime(freq, ac.currentTime);
  if (slideTo) o.frequency.exponentialRampToValueAtTime(Math.max(40, slideTo), ac.currentTime + dur);
  g.gain.setValueAtTime(gain || 0.04, ac.currentTime);
  g.gain.exponentialRampToValueAtTime(0.0001, ac.currentTime + dur);
  o.connect(g).connect(ac.destination);
  o.start();
  o.stop(ac.currentTime + dur + 0.02);
}

function noiseBurst(dur, gain) {
  if (muted) return;
  const ac = audio();
  if (!ac) return;
  const len = Math.max(1, Math.floor(ac.sampleRate * dur));
  const buf = ac.createBuffer(1, len, ac.sampleRate);
  const data = buf.getChannelData(0);
  for (let i = 0; i < len; i++) {
    data[i] = (Math.random() * 2 - 1) * (1 - i / len);
  }
  const src = ac.createBufferSource();
  src.buffer = buf;
  const filt = ac.createBiquadFilter();
  filt.type = 'lowpass';
  filt.frequency.setValueAtTime(1400, ac.currentTime);
  filt.frequency.exponentialRampToValueAtTime(220, ac.currentTime + dur);
  const g = ac.createGain();
  g.gain.value = gain || 0.12;
  src.connect(filt).connect(g).connect(ac.destination);
  src.start();
}

const sfx = {
  flap() { tone(500, 0.06, 'square', 0.035, 760); },
  score() { tone(880, 0.05, 'square', 0.035, 1180); },
  crash() { noiseBurst(0.35, 0.14); tone(180, 0.22, 'sawtooth', 0.05, 60); },
  ui() { tone(660, 0.04, 'triangle', 0.03, 880); },
};

// ---------- blimp sprite ----------
function makeBlimp(frame) {
  const cv = document.createElement('canvas');
  cv.width = BLIMP_W;
  cv.height = BLIMP_H;
  const g = cv.getContext('2d');
  const cx = 20;
  const cy = 16;
  const rx = 15.2;
  const ry = 7.4;
  // Squircle: a superellipse with exponent 4.
  const inside = (x, y, ex, ey) => {
    return Math.pow(Math.abs((x - cx) / ex), 4) + Math.pow(Math.abs((y - cy) / ey), 4) <= 1.03;
  };

  // Tail fins (drawn before the body so they tuck underneath).
  g.fillStyle = COLORS.red;
  g.fillRect(cx - rx - 7, cy - 9, 8, 4);
  g.fillRect(cx - rx - 4, cy - 6, 6, 4);
  g.fillRect(cx - rx - 7, cy + 4, 8, 4);
  g.fillRect(cx - rx - 4, cy + 2, 6, 4);
  g.fillStyle = COLORS.black;
  g.fillRect(cx - rx - 7, cy - 10, 8, 1);
  g.fillRect(cx - rx - 7, cy + 8, 8, 1);

  // Body outline.
  g.fillStyle = COLORS.black;
  for (let y = 0; y < BLIMP_H; y++) {
    for (let x = 0; x < BLIMP_W; x++) {
      if (inside(x, y, rx + 1, ry + 1) && !inside(x, y, rx, ry)) g.fillRect(x, y, 1, 1);
    }
  }

  // Body.
  for (let y = 0; y < BLIMP_H; y++) {
    for (let x = 0; x < BLIMP_W; x++) {
      if (!inside(x, y, rx, ry)) continue;
      let c = COLORS.brightWhite;
      if (y > cy + 3.2) c = COLORS.white;
      if (y >= cy - 1 && y <= cy + 1) c = COLORS.brightRed;
      g.fillStyle = c;
      g.fillRect(x, y, 1, 1);
    }
  }

  // Gondola and windows.
  g.fillStyle = COLORS.black;
  g.fillRect(cx - 7, cy + 7, 14, 6);
  g.fillStyle = COLORS.blue;
  g.fillRect(cx - 6, cy + 8, 12, 4);
  g.fillStyle = COLORS.brightYellow;
  g.fillRect(cx - 4, cy + 9, 2, 2);
  g.fillRect(cx - 1, cy + 9, 2, 2);
  g.fillRect(cx + 2, cy + 9, 2, 2);
  g.fillStyle = COLORS.black;
  g.fillRect(cx - 6, cy + 12, 12, 1);

  // Propeller: a side-view spinning disc. The silhouette is a steady dithered
  // ellipse; four white blades at 90° step 30° per frame (840°/s at 28 fps,
  // the same speed as the earlier 60°/14 fps pair without the 4-blade alias)
  // and reach 1 px past the rim. The block sits 2 px left of the nose, so a
  // black outline on its left keeps the blades off the white hull.
  const px = Math.round(cx + rx + 2);
  const discRx = 3;
  const discRy = 5;
  const insideDisc = (x, y) => {
    return Math.pow((x - px) / discRx, 2) + Math.pow((y - cy) / discRy, 2) <= 1;
  };
  const prop = document.createElement('canvas');
  prop.width = BLIMP_W;
  prop.height = BLIMP_H;
  const pg = prop.getContext('2d');
  for (let y = cy - discRy; y <= cy + discRy; y++) {
    for (let x = px - discRx; x <= px + discRx; x++) {
      if (!insideDisc(x, y)) continue;
      pg.fillStyle = PROP_GREY;
      pg.fillRect(x, y, 1, 1);
    }
  }
  const angle = (frame * Math.PI) / 6;
  pg.fillStyle = COLORS.brightWhite;
  for (const phase of [0, Math.PI / 2, Math.PI, (3 * Math.PI) / 2]) {
    const a = angle + phase;
    const bladeX = Math.sin(a);
    const bladeY = Math.cos(a);
    const bladeEnd = 1 + 1 / Math.hypot(discRx * bladeX, discRy * bladeY);
    for (let t = 0.2; t <= bladeEnd + 1e-6; t += 0.09) {
      const x = Math.round(px + discRx * bladeX * t);
      const y = Math.round(cy - discRy * bladeY * t);
      pg.fillRect(x, y, 1, 1);
    }
  }
  pg.fillRect(px - 1, cy - 1, 2, 2);

  // Black 2 px outline around the prop silhouette. It is only visible where
  // the prop overlaps the hull; on the open sky it disappears into the
  // background, and the second pass keeps a clear gap from the airship.
  const propData = pg.getImageData(0, 0, BLIMP_W, BLIMP_H).data;
  let mask = new Uint8Array(BLIMP_W * BLIMP_H);
  for (let i = 0; i < mask.length; i++) mask[i] = propData[i * 4 + 3] !== 0 ? 1 : 0;
  g.fillStyle = COLORS.black;
  for (let pass = 0; pass < 2; pass++) {
    const next = mask.slice();
    for (let y = 0; y < BLIMP_H; y++) {
      for (let x = 0; x < BLIMP_W; x++) {
        const i = y * BLIMP_W + x;
        if (mask[i]) continue;
        const touches = (x > 0 && mask[i - 1])
          || (x < BLIMP_W - 1 && mask[i + 1])
          || (y > 0 && mask[i - BLIMP_W])
          || (y < BLIMP_H - 1 && mask[i + BLIMP_W]);
        if (!touches) continue;
        next[i] = 1;
        g.fillRect(x, y, 1, 1);
      }
    }
    mask = next;
  }
  g.drawImage(prop, 0, 0);

  return cv;
}

const blimpFrames = Array.from({ length: PROP_FRAMES }, (_, frame) => makeBlimp(frame));

// ---------- static parallax skyline ----------
const SKYLINE = [];
(function buildSkyline() {
  let x = 0;
  let i = 0;
  while (x < 420) {
    const w = 12 + Math.floor(hash2(i, 3) * 18);
    const h = 18 + Math.floor(hash2(i, 5) * 48);
    SKYLINE.push({ x, w, h, ant: hash2(i, 9) > 0.6 });
    x += w + 3;
    i++;
  }
  SKYLINE.total = x;
})();

// ---------- game state ----------
const canvas = document.getElementById('c');
const ctx = canvas.getContext('2d', { alpha: false });
ctx.imageSmoothingEnabled = false;
const stage = document.getElementById('game-stage');
const diagEl = document.getElementById('diag');

const game = {
  mode: 'menu',
  prevMode: null,
  score: 0,
  best: parseInt(store.get('zr_best', '0'), 10) || 0,
  rankToday: null,
  rankAlltime: null,
  saveState: null,
  runTokenPromise: null,
  runToken: null,
  playerY: H / 2 - 6,
  vy: 0,
  buildings: [],
  particles: [],
  smoke: [],
  scoreSparks: [],
  shake: 0,
  worldScroll: 0,
  propFrame: 0,
  propClock: 0,
  hintT: 0,
  deathT: 0,
  deathCause: null,
  toast: null,
  frames: 0,
  elapsed: 0,
};

// Leaderboard state, owned by the API client loaded before this script.
const board = window.GameBoard.state;

window.__diag = {
  errors: [],
  frames: 0,
  state: () => game.mode,
  score: () => game.score,
  board: () => ({
    loaded: board.loaded,
    offline: board.offline,
    saving: board.saving,
    user: board.user ? board.user.name : null,
    tab: board.tab,
  }),
  // read-only: external checks need it, it never changes state
  snapshot: () => ({
    mode: game.mode,
    score: game.score,
    y: Math.round(game.playerY),
    vy: Math.round(game.vy),
    frames: game.frames,
    cause: game.deathCause,
    next: game.buildings[0]
      ? { x: Math.round(game.buildings[0].x), gapY: game.buildings[0].gapY, gap: game.buildings[0].gap }
      : null,
    buildings: game.buildings.slice(0, 4).map((b) => ({
      x: Math.round(b.x), gapY: b.gapY, gap: b.gap,
    })),
  }),
};

window.addEventListener('error', (e) => {
  window.__diag.errors.push(String(e.message || e.error || 'error'));
});
window.addEventListener('unhandledrejection', (e) => {
  window.__diag.errors.push('promise: ' + String(e.reason));
});

function syncDiag() {
  diagEl.textContent = JSON.stringify({
    state: game.mode,
    score: game.score,
    frames: game.frames,
    api: board.offline ? 'offline' : 'online',
    board: {
      loaded: board.loaded,
      offline: board.offline,
      saving: board.saving,
      user: board.user ? board.user.name : null,
      tab: board.tab,
    },
    errors: window.__diag.errors,
  });
}

function toast(msg) {
  game.toast = { text: msg, t: 2.6 };
}

// ---------- run transitions ----------
function currentStage() {
  if (game.score >= 50) return 3;
  if (game.score >= 25) return 2;
  if (game.score >= 10) return 1;
  return 0;
}

function currentSpeed() {
  return Math.min(SPEED_CAP, SPEED_BASE + SPEED_GAIN * game.score);
}

function currentSpacing() {
  return Math.max(78, 96 - Math.min(game.score, 40) * 0.45);
}

function resetRun() {
  game.score = 0;
  game.rankToday = null;
  game.rankAlltime = null;
  game.saveState = null;
  game.runTokenPromise = null;
  game.runToken = null;
  game.playerY = H / 2 - 8;
  game.vy = 0;
  game.buildings = [];
  game.particles = [];
  game.smoke = [];
  game.scoreSparks = [];
  game.shake = 0;
  game.deathT = 0;
  game.hintT = 3.2;
}

function startGame() {
  resetRun();
  if (window.GameBoard.isAuthed()) {
    game.runTokenPromise = window.GameBoard.start();
    game.runTokenPromise.then((token) => {
      game.runToken = token;
    });
  }
  game.mode = 'play';
  sfx.ui();
}

function maybeSubmit(score) {
  if (score <= 0) return;
  if (!board.saving) {
    return;
  }
  if (!window.GameBoard.isAuthed()) {
    return;
  }
  const tokenPromise = game.runTokenPromise || window.GameBoard.start();
  game.runTokenPromise = tokenPromise;
  game.saveState = 'pending';
  tokenPromise.then((token) => {
    if (!token) return null;
    return window.GameBoard.submit(score, token);
  }).then((result) => {
    if (!result) {
      game.saveState = 'error';
      return;
    }
    game.rankToday = result.today;
    game.rankAlltime = result.alltime;
    const improved = result.improvedToday || result.improvedAlltime;
    game.saveState = improved ? 'saved' : 'best';
    window.GameBoard.load();
  }).catch(() => {
    game.saveState = 'error';
  });
}

function die(cause) {
  if (game.mode !== 'play') return;
  game.mode = 'dead';
  game.deathCause = cause || 'unknown';
  game.deathT = 0;
  game.shake = 7;
  sfx.crash();
  burstAt(PLAYER_X, game.playerY, 18, true);
  if (game.score > game.best) {
    game.best = game.score;
    store.set('zr_best', game.best);
  }
  maybeSubmit(game.score);
}

function bumpScore() {
  game.score += 10;
  sfx.score();
  game.scoreSparks.push({ x: PLAYER_X + 10, y: game.playerY - 4, t: 0.6 });
}

// ---------- particles ----------
function burstAt(x, y, n, smoke) {
  for (let i = 0; i < n; i++) {
    game.particles.push({
      x, y,
      vx: rand(-60, 60),
      vy: rand(-70, 30),
      life: rand(0.35, 0.9),
      max: 0.9,
      size: smoke ? (Math.random() < 0.4 ? 2 : 1) : 1,
      color: smoke ? (Math.random() < 0.5 ? COLORS.brightYellow : COLORS.brightRed) : COLORS.brightYellow,
    });
  }
}

function puffSmoke() {
  for (let i = 0; i < 4; i++) {
    game.smoke.push({
      x: PLAYER_X - 18 + rand(-2, 2),
      y: game.playerY + rand(-3, 4),
      vx: rand(-44, -16),
      vy: rand(-16, 14),
      t: 0,
      life: rand(0.38, 0.62),
      seed: Math.random(),
    });
  }
}

// ---------- physics ----------
function flap() {
  if (game.mode === 'play') {
    game.vy = FLAP;
    puffSmoke();
    sfx.flap();
  }
}

function spawnBuildings() {
  const spacing = currentSpacing();
  const last = game.buildings[game.buildings.length - 1];
  if (!last) {
    addBuilding(W + 30);
    return;
  }
  if (last.x + spacing < W + 40) addBuilding(last.x + spacing);
}

function addBuilding(x) {
  const stage = currentStage();
  const gap = GAP_BY_STAGE[stage];
  const topLimit = Math.round(gap / 2) + 26;
  const botLimit = H - GROUND_H - Math.round(gap / 2) - 14;
  const prev = game.buildings[game.buildings.length - 1];
  let gapY;
  let guard = 0;
  do {
    gapY = Math.round(rand(topLimit, botLimit));
    guard++;
  } while (prev && Math.abs(gapY - prev.gapY) > 46 && guard < 20);
  game.buildings.push({
    x,
    gapY,
    gap,
    seed: Math.floor(Math.random() * 1e6),
    passed: false,
  });
}

function playerHitbox() {
  return {
    l: PLAYER_X - HIT_W / 2,
    r: PLAYER_X + HIT_W / 2,
    t: game.playerY - HIT_H / 2,
    b: game.playerY + HIT_H / 2,
  };
}

function updatePlay(dt) {
  const speed = currentSpeed();
  game.vy = Math.min(MAX_FALL, game.vy + GRAVITY * dt);
  game.playerY += game.vy * dt;
  game.worldScroll += speed * dt;

  const hb = playerHitbox();
  if (hb.t <= CEILING) {
    game.playerY = CEILING + HIT_H / 2;
    game.vy = 0;
    die('ceiling');
    return;
  }
  if (hb.b >= H - GROUND_H) {
    game.playerY = H - GROUND_H - HIT_H / 2;
    game.vy = 0;
    die('ground');
    return;
  }

  for (const b of game.buildings) {
    b.x -= speed * dt;
    const gapTop = b.gapY - b.gap / 2;
    const gapBot = b.gapY + b.gap / 2;
    const overlapsX = hb.r > b.x && hb.l < b.x + BUILDING_W;
    if (overlapsX && (hb.t < gapTop || hb.b > gapBot)) {
      die('building');
      return;
    }
    if (!b.passed && b.x + BUILDING_W < hb.l) {
      b.passed = true;
      bumpScore();
    }
  }

  game.buildings = game.buildings.filter((b) => b.x + BUILDING_W > -8);
  spawnBuildings();

  if (game.hintT > 0) game.hintT = Math.max(0, game.hintT - dt);
}

function updateDead(dt) {
  game.deathT += dt;
  game.vy = Math.min(MAX_FALL, game.vy + GRAVITY * 1.4 * dt);
  game.playerY = Math.min(H - GROUND_H - HIT_H / 2, game.playerY + game.vy * dt);
  if (game.playerY >= H - GROUND_H - HIT_H / 2 && game.deathT > 0.2) game.vy = 0;
}

function updateMenu(dt) {
  game.worldScroll += SPEED_BASE * 0.55 * dt;
  game.elapsed += dt;
  game.playerY = menuPromptTop() + 4 + Math.sin(game.elapsed * 1.7) * 6;
}

function updateParticles(dt) {
  for (const p of game.particles) {
    p.vy += 220 * dt;
    p.x += p.vx * dt;
    p.y += p.vy * dt;
    p.life -= dt;
  }
  game.particles = game.particles.filter((p) => p.life > 0);
  for (const s of game.smoke) {
    s.t += dt;
    s.x += s.vx * dt;
    s.y += s.vy * dt;
    s.vx *= 0.94;
    s.vy *= 0.94;
  }
  game.smoke = game.smoke.filter((s) => s.t < s.life);
  for (const s of game.scoreSparks) s.t -= dt;
  game.scoreSparks = game.scoreSparks.filter((s) => s.t > 0);
  if (game.shake > 0) game.shake = Math.max(0, game.shake - dt * 22);
  if (game.toast) {
    game.toast.t -= dt;
    if (game.toast.t <= 0) game.toast = null;
  }
}

// ---------- drawing ----------
function drawSky(g) {
  g.fillStyle = BG;
  g.fillRect(0, 0, W, H);
}

function drawSkyline(g) {
  const off = (game.worldScroll * 0.45) % SKYLINE.total;
  g.fillStyle = SILHOUETTE;
  for (let pass = 0; pass < 2; pass++) {
    for (const seg of SKYLINE) {
      const x = Math.round(seg.x - off + pass * SKYLINE.total);
      if (x > W || x + seg.w < 0) continue;
      const top = H - GROUND_H - seg.h;
      g.fillRect(x, top, seg.w, seg.h);
      if (seg.ant) g.fillRect(x + Math.floor(seg.w / 2), top - 5, 1, 5);
    }
  }
}

function drawBuilding(g, b) {
  const gapTop = Math.round(b.gapY - b.gap / 2);
  const gapBot = Math.round(b.gapY + b.gap / 2);
  const x = Math.round(b.x);

  const colTop = 0;
  const colBot = H - GROUND_H;

  // Obstacle buildings keep the previous bright Spectrum blue; the distant
  // skyline stays a dark silhouette.
  g.fillStyle = COLORS.brightBlue;
  g.fillRect(x, colTop, BUILDING_W, gapTop);
  g.fillRect(x, gapBot, BUILDING_W, colBot - gapBot);

  // Gap lips — wider than the body so the opening reads clearly.
  g.fillRect(x - 2, gapTop - 4, BUILDING_W + 4, 4);
  g.fillRect(x - 2, gapBot, BUILDING_W + 4, 4);

  // Windows — solid palette colours, no alpha.
  for (let wy = 8; wy < colBot - 8; wy += 9) {
    for (let wx = 0; wx < 3; wx++) {
      const px = x + 5 + wx * 7;
      const py = wy;
      if (py > gapTop - 10 && py < gapBot + 6) continue;
      if (py + 4 > colBot) continue;
      if (px + 4 > x + BUILDING_W - 3) continue;
      const lit = hash2(b.seed + wx, Math.floor(wy / 9)) > 0.55;
      g.fillStyle = lit ? COLORS.brightYellow : COLORS.black;
      g.fillRect(px, py, 4, 4);
    }
  }
}

function drawGround(g) {
  const y = H - GROUND_H;
  const tileW = 16;
  const tileH = 7;
  const off = game.worldScroll;
  const first = Math.floor(off / tileW) - 2;
  const last = first + Math.ceil(W / tileW) + 4;

  // Dark grout under the pavement tiles.
  g.fillStyle = PAVEMENT.grout;
  g.fillRect(0, y, W, GROUND_H);
  g.fillStyle = PAVEMENT.top;
  g.fillRect(0, y, W, 1);

  // Two offset rows of grey paving stones. Each tile's shade and missing
  // spots are keyed to its world index, so they scroll without blinking.
  for (let row = 0; row < 2; row++) {
    const rowY = y + 1 + row * tileH;
    const rowOff = row ? tileW / 2 : 0;
    for (let i = first; i <= last; i++) {
      const r = hash2(i + 31, row + 9);
      if (r < 0.1) {
        continue; // random missing stone: leave the dark grout showing
      }
      const shade = r < 0.45
        ? PAVEMENT.base
        : (r < 0.8 ? PAVEMENT.light : PAVEMENT.dark);
      const px = Math.round(i * tileW - off + rowOff);
      g.fillStyle = shade;
      g.fillRect(px + 1, rowY, tileW - 2, tileH - 1);
    }
  }
}

function drawParticles(g) {
  for (const p of game.particles) {
    const alive = p.life / 0.9;
    const size = alive > 0.55 ? Math.max(1, p.size) : 1;
    g.fillStyle = p.color;
    g.fillRect(Math.round(p.x), Math.round(p.y), size, size);
  }
  for (const s of game.scoreSparks) {
    const t = 1 - s.t / 0.6;
    const d = 3 + Math.round(t * 7);
    const x = Math.round(s.x);
    const y = Math.round(s.y);
    g.fillStyle = COLORS.brightYellow;
    g.fillRect(x - d, y, 2, 2);
    g.fillRect(x + d, y, 2, 2);
    g.fillRect(x - 1, y - d, 2, 2);
    g.fillRect(x - 1, y + d, 2, 2);
  }
}

function drawSmoke(g) {
  for (const s of game.smoke) {
    const age = s.t / s.life;
    const x = Math.round(s.x);
    const y = Math.round(s.y);
    const r = 1 + Math.round(age * 5);
    g.fillStyle = COLORS.brightWhite;
    g.fillRect(x - 1, y - 1, 4, 4);
    g.fillRect(x - r, y - 1, 3, 3);
    g.fillRect(x + r - 2, y, 3, 3);
    g.fillRect(x, y - r, 3, 3);
    g.fillStyle = COLORS.white;
    g.fillRect(x + r, y + 1, 2, 2);
    g.fillRect(x - r - 1, y, 2, 2);
  }
}

function drawPlayer(g) {
  const frame = Math.floor(game.propClock * PROP_FPS) % PROP_FRAMES;
  const sprite = blimpFrames[frame];
  // On the menu the wider 8x8 prompt text starts at x=88, so the blimp sits
  // 20 px further left to keep a small gap before the first letter.
  const menuShift = game.mode === 'menu' ? -20 : 0;
  g.drawImage(sprite, Math.round(PLAYER_X) - BLIMP_PX + menuShift, Math.round(game.playerY) - BLIMP_PY);
}

function drawHUD(g) {
  if (game.mode === 'menu' || game.mode === 'board') return;
  text(g, String(game.score), W / 2, 8, 3, COLORS.brightWhite, { align: 'center' });
  if (game.mode !== 'dead') {
    const best = board.user
      ? (board.me && board.me.alltime ? board.me.alltime.score : 0)
      : game.best;
    text(g, 'BEST ' + best, 6, 6, 1, COLORS.white);
  }
  if (game.hintT > 0 && game.mode === 'play') {
    if (Math.floor(game.elapsed * 4) % 2 === 0) {
      text(g, 'SPACE / CLICK TO FLAP', W / 2, H - GROUND_H - 26, 1, COLORS.brightYellow, { align: 'center' });
    }
  }
}

function dim(g, a) {
  g.fillStyle = 'rgba(6,6,16,' + a + ')';
  g.fillRect(0, 0, W, H);
}

function drawPanel(g, x, y, w, h) {
  g.fillStyle = COLORS.black;
  g.fillRect(x, y, w, h);
  g.fillStyle = BOARD_BORDER;
  g.fillRect(x, y, w, 1);
  g.fillRect(x, y + h - 1, w, 1);
  g.fillRect(x, y, 1, h);
  g.fillRect(x + w - 1, y, 1, h);
}

// The 8x8 ZX Spectrum font is ASCII-only; transliterate Cyrillic names/titles.
const TRANSLIT = {
  'А': 'A', 'Б': 'B', 'В': 'V', 'Г': 'G', 'Д': 'D', 'Е': 'E', 'Ё': 'YO',
  'Ж': 'ZH', 'З': 'Z', 'И': 'I', 'Й': 'Y', 'К': 'K', 'Л': 'L', 'М': 'M',
  'Н': 'N', 'О': 'O', 'П': 'P', 'Р': 'R', 'С': 'S', 'Т': 'T', 'У': 'U',
  'Ф': 'F', 'Х': 'KH', 'Ц': 'TS', 'Ч': 'CH', 'Ш': 'SH', 'Щ': 'SHCH',
  'Ъ': '', 'Ы': 'Y', 'Ь': '', 'Э': 'E', 'Ю': 'YU', 'Я': 'YA',
  'І': 'I', 'Ї': 'YI', 'Є': 'YE', 'Ґ': 'G',
};

function translit(value) {
  return String(value).toUpperCase()
    .replace(/…/g, '...')
    .replace(/[—–]/g, '-')
    .replace(/[А-ЯЁІЇЄҐ]/g, function (ch) {
      return Object.prototype.hasOwnProperty.call(TRANSLIT, ch) ? TRANSLIT[ch] : ch;
    });
}

function titleLayout() {
  const title = translit((window.gameConfig && window.gameConfig.title) || 'ZEPPELIN RUN');
  const limit = W - 24;
  if (textWidth(title, 3) <= limit) return { lines: [title], scale: 3, y: 20, lineHeight: 0 };
  if (textWidth(title, 2) <= limit) return { lines: [title], scale: 2, y: 26, lineHeight: 0 };
  const cut = title.lastIndexOf(' ');
  if (cut > 0) {
    const first = title.slice(0, cut).trim();
    const second = title.slice(cut + 1).trim();
    if (first && second && textWidth(first, 2) <= limit && textWidth(second, 2) <= limit) {
      return { lines: [first, second], scale: 2, y: 18, lineHeight: 24 };
    }
  }
  return { lines: [title], scale: 1, y: 32, lineHeight: 0 };
}

function drawGameTitle(g) {
  const layout = titleLayout();
  let y = layout.y;
  for (const line of layout.lines) {
    text(g, line, W / 2, y, layout.scale, COLORS.brightYellow, { align: 'center' });
    y += layout.lineHeight;
  }
}

const MENU_BOARD_TOP = 98;

// Vertical midpoint of the gap between the title and the TODAY panel, minus
// half an 8 px glyph so the blinking prompt sits exactly in the middle.
function menuPromptTop() {
  const layout = titleLayout();
  const titleBottom = layout.y + (layout.lines.length - 1) * layout.lineHeight + 8 * layout.scale;
  return Math.round((titleBottom + MENU_BOARD_TOP) / 2 - 4);
}

function boardRows() {
  return board.tab === 'alltime' ? board.alltime.scores : board.today.scores;
}

function drawMenu(g) {
  dim(g, 0.35);
  drawGameTitle(g);

  const blink = Math.floor(game.elapsed * 2) % 2 === 0;
  if (blink) text(g, 'PRESS SPACE TO FLY', W / 2, menuPromptTop(), 1, COLORS.brightWhite, { align: 'center' });

  const rows = board.today.scores;
  if (board.offline) {
    text(g, 'SCORES UNAVAILABLE', W / 2, 106, 1, COLORS.yellow, { align: 'center' });
  } else if (!board.loaded) {
    text(g, 'LOADING SCORES...', W / 2, 106, 1, COLORS.white, { align: 'center' });
  } else if (rows.length === 0) {
    text(g, 'NO SCORES YET', W / 2, 106, 1, COLORS.white, { align: 'center' });
  } else {
    drawPanel(g, 46, MENU_BOARD_TOP, W - 92, 62);
    text(g, 'TODAY TOP 5', W / 2, MENU_BOARD_TOP + 4, 1, COLORS.white, { align: 'center' });
    rows.slice(0, 5).forEach((row, i) => {
      const y = 114 + i * 9;
      text(g, '#' + (i + 1), 50, y, 1, COLORS.white);
      text(g, shorten(row.name, 14), 72, y, 1, COLORS.brightWhite);
      text(g, String(row.score), W - 50, y, 1, COLORS.brightYellow, { align: 'right' });
    });
  }

  drawMenuFooter(g);
}

function drawMenuFooter(g) {
  const state = muted ? 'OFF' : 'ON';
  const before = 'L LEADERBOARD   M SOUND ';
  const after = '   ESC PAUSE';
  let x = Math.round((W - textWidth(before + state + after, 1)) / 2);
  const y = H - 10;
  text(g, before, x, y, 1, COLORS.white);
  x += textWidth(before, 1) + 1;
  text(g, state, x, y, 1, COLORS.brightYellow);
  x += textWidth(state, 1) + 1;
  text(g, after, x, y, 1, COLORS.white);
}

function shorten(name, max) {
  // Transliterate first, then cut the visible Latin string.
  const s = translit(name);
  return s.length <= max ? s : s.slice(0, max - 1) + '.';
}

function drawDead(g) {
  dim(g, 0.55);
  text(g, String(game.score), W / 2, 8, 3, COLORS.brightWhite, { align: 'center' });
  text(g, 'CRASHED', W / 2, 46, 2, COLORS.brightRed, { align: 'center' });
  const ranks = [];
  if (game.rankToday != null) ranks.push('TODAY #' + game.rankToday);
  if (game.rankAlltime != null) ranks.push('ALL TIME #' + game.rankAlltime);
  if (ranks.length) {
    text(g, ranks.join(' / '), W / 2, 74, 1, COLORS.brightYellow, { align: 'center' });
  } else if (!board.saving) {
    text(g, 'SCORES ARE READ-ONLY', W / 2, 74, 1, COLORS.yellow, { align: 'center' });
  } else if (!window.GameBoard.isAuthed()) {
    text(g, 'LOG IN TO SAVE', W / 2, 74, 1, COLORS.yellow, { align: 'center' });
  } else if (game.saveState === 'pending') {
    text(g, 'SAVING...', W / 2, 74, 1, COLORS.white, { align: 'center' });
  } else if (game.saveState === 'saved') {
    text(g, 'SAVED - NOT IN TOP 10', W / 2, 74, 1, COLORS.white, { align: 'center' });
  } else if (game.saveState === 'best') {
    text(g, 'BEST - NOT IN TOP 10', W / 2, 74, 1, COLORS.white, { align: 'center' });
  } else if (game.saveState === 'error') {
    text(g, 'COULD NOT SAVE', W / 2, 74, 1, COLORS.white, { align: 'center' });
  }

  drawPanel(g, 46, 84, W - 92, 58);
  text(g, 'TODAY TOP 5', W / 2, 86, 1, COLORS.white, { align: 'center' });
  const rows = board.today.scores;
  if (board.offline) {
    text(g, 'SCORES UNAVAILABLE', W / 2, 110, 1, COLORS.yellow, { align: 'center' });
  } else if (!board.loaded) {
    text(g, 'LOADING SCORES...', W / 2, 110, 1, COLORS.white, { align: 'center' });
  } else if (rows.length === 0) {
    text(g, 'NO SCORES YET', W / 2, 110, 1, COLORS.white, { align: 'center' });
  } else {
    rows.slice(0, 5).forEach((row, i) => {
      const y = 96 + i * 9;
      text(g, '#' + (i + 1), 52, y, 1, COLORS.white);
      text(g, shorten(row.name, 12), 72, y, 1, COLORS.brightWhite);
      text(g, String(row.score), W - 52, y, 1, COLORS.brightYellow, { align: 'right' });
    });
  }

  if (game.deathT >= RESTART_DELAY) {
    const blink = Math.floor(game.elapsed * 2) % 2 === 0;
    if (blink) text(g, 'SPACE / CLICK - AGAIN', W / 2, 152, 1, COLORS.brightWhite, { align: 'center' });
  }
  text(g, 'L LEADERBOARD', W / 2, 168, 1, COLORS.white, { align: 'center' });
}

function drawTab(g, label, cx, active) {
  if (!active) {
    text(g, label, cx, 14, 1, COLORS.white, { align: 'center' });
    return;
  }
  const w = textWidth(label, 1);
  g.fillStyle = COLORS.brightYellow;
  g.fillRect(Math.round(cx - w / 2 - 3), 11, w + 6, 13);
  text(g, label, cx, 14, 1, COLORS.black, { align: 'center', shadow: false });
}

function drawBoard(g) {
  dim(g, 0.72);
  drawPanel(g, 4, 4, W - 8, H - 8);

  drawTab(g, 'TODAY', 88, board.tab === 'today');
  drawTab(g, 'ALL TIME', 220, board.tab === 'alltime');

  if (board.tab === 'today' && board.today.date) {
    text(g, board.today.date, W / 2, 30, 1, DATE_COLOR, { align: 'center' });
  }

  const rows = boardRows();
  const mine = board.me && board.me[board.tab] ? board.me[board.tab] : null;
  const myRank = mine && isFinite(Number(mine.rank)) ? Number(mine.rank) : null;
  if (board.offline) {
    text(g, 'SCORES UNAVAILABLE', W / 2, 88, 1, COLORS.yellow, { align: 'center' });
  } else if (!board.loaded) {
    text(g, 'LOADING SCORES...', W / 2, 88, 1, COLORS.white, { align: 'center' });
  } else if (rows.length === 0) {
    text(g, 'NO SCORES YET', W / 2, 88, 1, COLORS.white, { align: 'center' });
  } else {
    rows.slice(0, 10).forEach((row, i) => {
      const y = 48 + i * 12;
      const isMe = myRank !== null && myRank === i + 1;
      const color = isMe ? COLORS.brightYellow : COLORS.brightWhite;
      text(g, '#' + (i + 1), 16, y, 1, isMe ? COLORS.brightYellow : COLORS.white);
      text(g, shorten(row.name, 24), 44, y, 1, color);
      text(g, String(row.score), W - 24, y, 1, color, { align: 'right' });
    });
  }
  text(g, 'TAB - SWITCH   ESC - BACK', W / 2, H - 14, 1, COLORS.white, { align: 'center' });
}

function drawPaused(g) {
  dim(g, 0.55);
  text(g, 'PAUSED', W / 2, 76, 2, COLORS.brightYellow, { align: 'center' });
  text(g, 'ESC - CONTINUE', W / 2, 100, 1, COLORS.white, { align: 'center' });
}

function drawToast(g) {
  if (!game.toast) return;
  const blink = game.toast.t > 0.4 || Math.floor(game.elapsed * 8) % 2 === 0;
  if (blink) text(g, game.toast.text, W / 2, H - 36, 1, COLORS.brightYellow, { align: 'center' });
}

function render() {
  ctx.setTransform(1, 0, 0, 1, 0, 0);

  let sx = 0;
  let sy = 0;
  if (game.shake > 0) {
    sx = Math.round(rand(-game.shake, game.shake));
    sy = Math.round(rand(-game.shake, game.shake));
  }
  ctx.save();
  ctx.translate(sx, sy);

  drawSky(ctx);
  drawSkyline(ctx);

  if (game.mode !== 'menu') {
    for (const b of game.buildings) drawBuilding(ctx, b);
  }
  drawGround(ctx);
  drawParticles(ctx);
  drawSmoke(ctx);
  drawPlayer(ctx);
  drawHUD(ctx);

  if (game.mode === 'menu') drawMenu(ctx);
  else if (game.mode === 'dead') drawDead(ctx);
  else if (game.mode === 'paused') drawPaused(ctx);
  else if (game.mode === 'board') drawBoard(ctx);

  drawToast(ctx);
  ctx.restore();

  document.body.dataset.ready = '1';
}

// ---------- main loop ----------
let last = 0;

function step(now) {
  if (!last) last = now;
  let dt = (now - last) / 1000;
  last = now;
  dt = clamp(dt, 0, 0.05);

  game.elapsed += dt;
  if (game.mode === 'dead') {
    game.propClock += dt * Math.max(0, 1 - game.deathT / PROP_SPIN_DOWN);
  } else if (game.mode !== 'paused') {
    game.propClock += dt;
  }
  game.frames++;
  window.__diag.frames = game.frames;

  if (game.mode === 'play') updatePlay(dt);
  else if (game.mode === 'dead') updateDead(dt);
  else if (game.mode === 'menu') updateMenu(dt);

  updateParticles(dt);
  render();

  if (game.frames === 1 || game.frames % 30 === 0) syncDiag();
  requestAnimationFrame(step);
}

// ---------- input ----------
function onPrimary() {
  if (game.mode === 'menu') startGame();
  else if (game.mode === 'play') flap();
  else if (game.mode === 'dead') {
    if (game.deathT < RESTART_DELAY) return;
    startGame();
  }
  else if (game.mode === 'paused') game.mode = 'play';
}

function pauseGame() {
  if (game.mode === 'play') {
    game.mode = 'paused';
    sfx.ui();
  }
}

window.__gamePause = pauseGame;

window.addEventListener('message', (event) => {
  if (event.origin !== location.origin) return;
  const data = event.data;
  if (!data || data.type !== 'game-pause') return;
  pauseGame();
});

window.addEventListener('keydown', (e) => {
  if (e.code === 'Space' || e.key === ' ') {
    e.preventDefault();
    if (e.repeat) return;
    if (game.mode === 'board') {
      game.mode = game.prevMode || 'menu';
      sfx.ui();
      return;
    }
    onPrimary();
    return;
  }

  const key = e.key.toLowerCase();
  if (key === 'escape' || key === 'p') {
    e.preventDefault();
    if (game.mode === 'play') {
      game.mode = 'paused';
      sfx.ui();
    } else if (game.mode === 'paused') {
      game.mode = 'play';
      sfx.ui();
    } else if (game.mode === 'board') {
      game.mode = game.prevMode || 'menu';
      sfx.ui();
    }
    return;
  }

  if (key === 'tab' || key === 'arrowleft' || key === 'arrowright') {
    if (game.mode === 'board') {
      e.preventDefault();
      board.tab = board.tab === 'today' ? 'alltime' : 'today';
      sfx.ui();
    }
    return;
  }

  if (e.code === 'KeyL' || key === 'l') {
    if (game.mode === 'menu' || game.mode === 'dead') {
      game.prevMode = game.mode;
      game.mode = 'board';
      window.GameBoard.load();
      sfx.ui();
    } else if (game.mode === 'board') {
      game.mode = game.prevMode || 'menu';
      sfx.ui();
    }
    return;
  }

  if (e.code === 'KeyM' || key === 'm') {
    muted = !muted;
    store.set('zr_mute', muted ? '1' : '0');
  }
});

canvas.addEventListener('pointerdown', (e) => {
  e.preventDefault();
  // The page around the iframe (e.g. the chat composer) can hold the keyboard
  // focus; preventDefault above keeps the click from focusing this document on
  // its own, so take it back explicitly. Otherwise L/M/Esc stay dead until the
  // game is reopened.
  window.focus();
  if (game.mode === 'board') {
    const rect = canvas.getBoundingClientRect();
    if (rect.width > 0 && rect.height > 0) {
      const x = ((e.clientX - rect.left) * W) / rect.width;
      const y = ((e.clientY - rect.top) * H) / rect.height;
      if (y >= 0 && y <= 24) {
        board.tab = x < W / 2 ? 'today' : 'alltime';
        sfx.ui();
      }
    }
    return;
  }
  onPrimary();
});

window.addEventListener('blur', pauseGame);

document.addEventListener('visibilitychange', () => {
  if (document.hidden) pauseGame();
});

// First touch enables sound.
window.addEventListener('pointerdown', () => { audio(); }, { once: true });
window.addEventListener('keydown', () => { audio(); }, { once: true });

// ---------- scaling ----------
function fit() {
  const availW = window.innerWidth;
  const availH = Math.max(1, window.innerHeight);
  const ideal = Math.min(availW / W, availH / H);
  let scale = ideal;
  if (ideal >= 1) {
    const whole = Math.floor(ideal);
    // Keep an integer scale only when it does not lose more than 12% of the width.
    scale = (availW - W * whole) / availW > 0.12 ? ideal : whole;
  }
  const cw = Math.max(1, Math.round(W * scale));
  const ch = Math.max(1, Math.round(H * scale));
  canvas.style.width = cw + 'px';
  canvas.style.height = ch + 'px';
  stage.style.width = cw + 'px';
  stage.style.height = ch + 'px';
}

window.addEventListener('resize', fit);

// ---------- start ----------
window.GameBoard.load();
fit();
requestAnimationFrame(step);
