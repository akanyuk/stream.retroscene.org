# Live Voting `current` Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Add an explicit `current` work to events live voting and make the stream popup show only that work, plus the agreed offcanvas, placement, contrast and vote-sync fixes.

**Architecture:** events keeps owning live-voting state in APCu and gains `currentWorkID` plus `setCurrent`/`clearCurrent` admin actions. Its public state API adds `current: int|null` and fills `category` for plaques. The stream validates that field, renders it through the existing 5-second state poll, refreshes `mine` on focus/visibility/current change/15 s, and moves the popup out of the video into the page header (desktop) or chat column (mobile).

**Tech Stack:** events: PHP 7.4 + MySQL/NFW, APCu, jQuery admin template, plain-PHP TAP tests. stream: PHP 8.5, vanilla JS, Bootstrap 5.3.9, plain-PHP and bash tests with headless Chromium.

**Spec:** `docs/superpowers/specs/2026-12-05-live-voting-current.md` (this plan implements it; read both).

## Global Constraints

- Work in both repos on `feature/live-voting`; events commits run in `../events.retroscene.org`.
- events code stays PHP 7.4-compatible; stream code stays PHP 8.5 but old-style, no framework, no namespaces.
- No database migration, no new PHP extensions, no new frontend dependencies, no nginx changes.
- `current` is one integer work id or `null`; only a work present in `state['works']` may be current.
- No legacy fallback from `startedAt`; missing `current` is `null`.
- Public state cache TTL 2 s, stale grace 30 s, state poll 5 s; `mine` is never cached.
- Chat-width breakpoint 360 px; state poll 5 s; `mine` interval 15 s; plaque 5 s; toast 4 s.
- Popup width up to 440 px; card background `#141414`; accent `#ffd166`.
- Untrusted events text renders with `textContent`; screenshots only absolute `http(s)` URLs.
- The HMAC secret is never printed, copied into `$const`, or returned.
- Keep existing public behavior unless the spec explicitly changes it.

## Review Focus

- **Stale current after a work stops:** `currentWorkID` points to a work that is no longer in `works`; the public API and stream must return/hide `null`, never a stale card.
- **Initial load state:** F5 with current must show the card; F5 with only a plaque must show the plaque; F5 with neither must keep the popup hidden even when works exist.
- **Dismissal across changes:** close/vote hides only the same current; `A -> null -> A` and `A -> B -> A` must show again.
- **Optimistic vote failure:** the popup stays closed, the toast appears, and no vote is shown as saved.
- **External vote sync:** an events vote is reflected after focus/visibility/15 s without leaking one user's votes into another user's page.

---

## File Structure

### events.retroscene.org

| Path | Responsibility |
|---|---|
| `src/helpers/live_voting_stream.inc.php` | Public projection, current-work helper, category fallback |
| `src/modules/live_voting.php` | `currentWorkID` transitions and `setCurrent`/`clearCurrent` actions |
| `src/templates/live_voting/admin/admin.tpl` | Star toggle, `CURRENT` caption, help text, admin JS state |
| `src/controlers/internal_api.php` | `current`, `currentAnnounce`, position sort |
| `src/templates/live_voting/main/live_voting.tpl` | `NOW` block and current badge on the public page |
| `tests/live_voting_stream_test.php` | Current helper and public projection tests |
| `tests/live_voting_admin_markup_test.sh` | Admin star/current markup smoke |
| `tests/live_voting_current_markup_test.sh` | Public page current markup smoke |

### stream.retroscene.org

| Path | Responsibility |
|---|---|
| `includes/voting_http.php` | Validate `current`, null it when not in `works` |
| `includes/pages/live.php` | Popup in the chat column, category line, toast element |
| `public_html/assets/js/voting.js` | Current state machine, dismissal, plaques, mine sync, optimistic vote, panel |
| `public_html/assets/css/cover.css` | Placement, contrast, mobile type, one-row scale, toast, panel badge |
| `tests/voting_http_test.php` | Current validation tests |
| `tests/voting_markup_test.sh` | New elements and popup location |
| `tests/voting_ui_test.sh` | Initial show, dismissal, plaques, panel, toast, computed styles |
| `tests/voting_api_test.sh` | `current` in the public API response |

---

## Task E1: Explicit current in events state and public projection

**Files:**
- Modify: `../events.retroscene.org/src/modules/live_voting.php:110-186`
- Modify: `../events.retroscene.org/src/helpers/live_voting_stream.inc.php:69-120`
- Test: `../events.retroscene.org/tests/live_voting_stream_test.php`

**Interfaces:**
- Produces: `live_voting_stream_current_work(array $works, $currentWorkID): ?array`
- Produces: `live_voting_stream_public_state(array $state): array` with `current => int|null`
- Produces: admin `update_state` POST keys `setCurrent` (int) and `clearCurrent` (truthy)

- [ ] **Step 1: Add failing projection tests**

Append to `tests/live_voting_stream_test.php`:

```php
$withCurrent = [
    'works' => [
        2 => ['id'=>2,'position'=>2,'title'=>'B','competition_title'=>'Demo','competitionTitle'=>'Demo','voting_options'=>[1,10],'started_at'=>200],
        1 => ['id'=>1,'position'=>1,'title'=>'A','competition_title'=>'Demo','competitionTitle'=>'Demo','voting_options'=>[1,10],'started_at'=>100],
    ],
    'currentWorkID' => 2,
];
$public = live_voting_stream_public_state($withCurrent);
assert_same('current is explicit', 2, $public['current']);
assert_same('current work helper', 'B', live_voting_stream_current_work($withCurrent['works'], 2)['title']);

$comingOnly = ['works'=>[], 'comingAnnounce'=>['title'=>'Coming Up','description'=>'Demo']];
assert_same('category from coming', 'Demo', live_voting_stream_public_state($comingOnly)['category']);
assert_same('current null without works', null, live_voting_stream_public_state($comingOnly)['current']);

$endOnly = ['works'=>[], 'endAnnounce'=>['title'=>'Compo End','description'=>'Demo']];
assert_same('category from end', 'Demo', live_voting_stream_public_state($endOnly)['category']);

$stale = ['works'=>[1=>['id'=>1,'position'=>1,'title'=>'A','competition_title'=>'Demo','competitionTitle'=>'Demo','voting_options'=>[1]]], 'currentWorkID'=>99];
assert_same('current not in works is null', null, live_voting_stream_public_state($stale)['current']);
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd ../events.retroscene.org && php tests/live_voting_stream_test.php`
Expected: FAIL because `live_voting_stream_current_work` is undefined and the projection has no `current`.

- [ ] **Step 3: Implement the helper and projection**

In `src/helpers/live_voting_stream.inc.php`, add before `live_voting_stream_public_state()`:

```php
function live_voting_stream_current_work(array $works, $currentWorkID): ?array {
    $id = (int) $currentWorkID;
    if ($id <= 0) {
        return null;
    }
    foreach ($works as $work) {
        if (is_array($work) && isset($work['id']) && (int) $work['id'] === $id) {
            return $work;
        }
    }
    return null;
}
```

In `live_voting_stream_public_state()`, after `$coming`/`$end` are loaded, compute
`$category` as the first work's `competitionTitle`; if there are no works, use the
active announcement's non-empty `description`; otherwise `null`. Compute
`$currentWork = live_voting_stream_current_work($source, $state['currentWorkID'] ?? 0)`.
Add to the returned array:

```php
'current' => $currentWork ? (int) $currentWork['id'] : null,
'category' => $category,
```

- [ ] **Step 4: Implement admin transitions**

In `src/modules/live_voting.php`:

- On `comingAnnounce`: `unset($state['currentWorkID']);`
- On `endAnnounce`: `unset($state['currentWorkID']);`
- After `$state['works']` is normalized, add:

```php
if (isset($_POST['clearCurrent']) && $_POST['clearCurrent']) {
    unset($state['currentWorkID']);
    apcu_store(storageKeyPrefix . $_GET['event_id'], $state, memoryStorageTtlSec);
    NFWX::i()->jsonSuccess($state);
}

if (isset($_POST['setCurrent'])) {
    $currentID = intval($_POST['setCurrent']);
    if ($currentID <= 0 || !isset($state['works'][$currentID])) {
        NFWX::i()->jsonError(400, 'Current work must have open voting');
    }
    $state['currentWorkID'] = $currentID;
    apcu_store(storageKeyPrefix . $_GET['event_id'], $state, memoryStorageTtlSec);
    NFWX::i()->jsonSuccess($state);
}
```

- On `start`: after adding the work, `$state['currentWorkID'] = (int) $CWorks->record['id'];`
- On `stop`: `$stopID = intval($_POST['stop']); unset($state['works'][$stopID]); if ((int) ($state['currentWorkID'] ?? 0) === $stopID) { unset($state['currentWorkID']); }`

- [ ] **Step 5: Run tests and lint**

Run: `cd ../events.retroscene.org && php tests/live_voting_stream_test.php && php -l src/modules/live_voting.php && php -l src/helpers/live_voting_stream.inc.php`
Expected: all `ok`, no PHP syntax errors.

- [ ] **Step 6: Commit events state changes**

```bash
cd ../events.retroscene.org
git add src/modules/live_voting.php src/helpers/live_voting_stream.inc.php tests/live_voting_stream_test.php
git commit -m "Add explicit current work to live voting state"
```

---

## Task E2: Events admin star toggle

> **User override (2026-12-05):** the black-on-yellow `CURRENT` caption was
> removed after review. The current tile keeps the gold border and the star's
> `title="Current"`; there is no `CURRENT` text on the tile. The steps below
> describe the original brief; the committed implementation follows the
> override.

**Files:**
- Modify: `../events.retroscene.org/src/templates/live_voting/admin/admin.tpl:56-250`
- Test: `../events.retroscene.org/tests/live_voting_admin_markup_test.sh` (create)

**Interfaces:**
- Consumes: `update_state` POST keys from E1.
- Produces: `[data-role="set-current"]` with `data-work-id`, class `is-current`.

- [ ] **Step 1: Write the failing markup test**

Create `tests/live_voting_admin_markup_test.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
TPL="$ROOT/src/templates/live_voting/admin/admin.tpl"
grep -q 'data-role="set-current"' "$TPL" || { echo 'not ok - star markup missing'; exit 1; }
grep -q 'currentWorkID' "$TPL" || { echo 'not ok - current state missing'; exit 1; }
grep -q 'CURRENT' "$TPL" || { echo 'not ok - CURRENT caption missing'; exit 1; }
grep -q 'clearCurrent' "$TPL" || { echo 'not ok - clear action missing'; exit 1; }
php -l "$TPL" >/dev/null
echo 'ok - admin current controls present'
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd ../events.retroscene.org && bash tests/live_voting_admin_markup_test.sh`
Expected: FAIL on the first missing star marker.

- [ ] **Step 3: Add the star and caption markup**

Wrap each work column in `class="col-lg-2 col-md-3 col-sm-4 col-xs-6 live-voting-work"`.
Inside the column, after the work `<a>`, add:

```php
<button type="button" class="live-voting-current-toggle"
        data-role="set-current" data-work-id="<?php echo $r['id'] ?>"
        aria-label="Make current"><span aria-hidden="true">★</span></button>
```

Inside the caption, after the author line, add:

```php
<p class="live-voting-current-label" hidden>CURRENT</p>
```

Add CSS: `.live-voting-work { position: relative; }`,
`.live-voting-current-toggle { position: absolute; top: 24px; right: 8px; z-index: 2; display: none; ... }`,
`.live-voting-opened + .live-voting-current-toggle { display: inline-flex; }`,
`.live-voting-thumbnail.live-voting-current { border: 2px solid #ffd166; }`,
`.live-voting-current-toggle.is-current { color: #ffd166; background: #000; }`.

- [ ] **Step 4: Wire the admin JS**

Add a click handler before the work-tile handler:

```js
$('[data-role="set-current"]').click(function (e) {
    e.preventDefault();
    e.stopPropagation();
    if ($(this).hasClass('is-current')) {
        sendState({'clearCurrent': true});
    } else {
        sendState({'setCurrent': $(this).data('work-id')});
    }
});
```

Extend `updateByState()` to clear `is-current`, `live-voting-current` and the
`CURRENT` captions, then apply them when `state['currentWorkID']` matches a
rendered work. Update the help text with the star and the pipeline.

- [ ] **Step 5: Run the markup test and lint**

Run: `cd ../events.retroscene.org && bash tests/live_voting_admin_markup_test.sh && php -l src/templates/live_voting/admin/admin.tpl`
Expected: `ok - admin current controls present`.

- [ ] **Step 6: Manual browser check**

Open `http://localhost/admin/live_voting?event_id=70`, start two works, click the
star on the first, confirm the filled star, gold tile and `CURRENT`; click the
filled star and confirm current is removed while both works stay open.

- [ ] **Step 7: Commit admin UI**

```bash
cd ../events.retroscene.org
git add src/templates/live_voting/admin/admin.tpl tests/live_voting_admin_markup_test.sh
git commit -m "Add current star controls to live voting admin"
```

---

## Task E3: Events public live-voting page uses current

**Files:**
- Modify: `../events.retroscene.org/src/controlers/internal_api.php:50-90`
- Modify: `../events.retroscene.org/src/templates/live_voting/main/live_voting.tpl:35-226`
- Test: `../events.retroscene.org/tests/live_voting_current_markup_test.sh` (create)

**Interfaces:**
- Consumes: `live_voting_stream_current_work()` from E1.
- Produces: public state `current` and `currentAnnounce` for the events page.

- [ ] **Step 1: Write the failing public-page markup test**

Create `tests/live_voting_current_markup_test.sh`:

```bash
#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
API="$ROOT/src/controlers/internal_api.php"
TPL="$ROOT/src/templates/live_voting/main/live_voting.tpl"
grep -q 'live_voting_stream_current_work' "$API" || { echo 'not ok - API does not use current helper'; exit 1; }
grep -q "state\['current'\]" "$TPL" || { echo 'not ok - template does not read current'; exit 1; }
grep -q 'live-voting-current' "$TPL" || { echo 'not ok - current badge missing'; exit 1; }
php -l "$API" >/dev/null
php -l "$TPL" >/dev/null
echo 'ok - events public page current markup present'
```

- [ ] **Step 2: Run it to verify it fails**

Run: `cd ../events.retroscene.org && bash tests/live_voting_current_markup_test.sh`
Expected: FAIL on the first missing marker.

- [ ] **Step 3: Update `liveVoting()`**

After sorting `$state['works']` by `position` (use `<=>`), add:

```php
$current = live_voting_stream_current_work($state['works'], $state['currentWorkID'] ?? 0);
$state['current'] = $current ? (int) $current['id'] : null;
$state['currentAnnounce'] = $current
    ? 'NOW: ' . $current['position'] . '. ' . $current['title']
    : null;
```

- [ ] **Step 4: Update the public template**

- `stateHash()` adds `"current": state['current'] ? 1 : 0`.
- When rendering each work, compare `String(state['current']) === String(work['id'])`;
  add `live-voting-current` to the wrapper and append a `span` with text `CURRENT`.
- Add CSS for `.live-voting-current` (gold border) and `.live-voting-current-badge`
  (gold background, black text).

- [ ] **Step 5: Run tests and lint**

Run: `cd ../events.retroscene.org && bash tests/live_voting_current_markup_test.sh && php tests/live_voting_stream_test.php && php -l src/controlers/internal_api.php && php -l src/templates/live_voting/main/live_voting.tpl`
Expected: all `ok`, no syntax errors.

- [ ] **Step 6: Manual page check**

Open the public `/<event>/live_voting` page; confirm `NOW: N. Title` matches the
admin current, the badge appears on that work, and clearing current removes both.

- [ ] **Step 7: Commit public page**

```bash
cd ../events.retroscene.org
git add src/controlers/internal_api.php src/templates/live_voting/main/live_voting.tpl tests/live_voting_current_markup_test.sh
git commit -m "Show explicit current on events live voting page"
```

---

## Task S1: Validate current in the stream state

**Files:**
- Modify: `includes/voting_http.php:100-190`
- Test: `tests/voting_http_test.php`

**Interfaces:**
- Produces: `votingStatePayload()` returns `current => int|null`, null when missing,
  malformed or not present in `works`.

- [ ] **Step 1: Add failing validator tests**

Append to `tests/voting_http_test.php`:

```php
$withCurrent = votingStatePayload([
    'open'=>true, 'category'=>'Demo', 'current'=>2, 'coming'=>null, 'end'=>null,
    'works'=>[
        ['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]],
        ['id'=>2,'title'=>'B','competitionTitle'=>'Demo','position'=>2,'startedAt'=>2,'screenshot'=>'','options'=>[1]],
    ],
]);
assert_same('current accepted', 2, $withCurrent['current']);
assert_same('current missing is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'coming'=>null, 'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]]],
])['current']);
assert_same('current malformed is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'current'=>'x', 'coming'=>null, 'end'=>null, 'works'=>[],
]));
assert_same('current outside works is null', null, votingStatePayload([
    'open'=>true, 'category'=>null, 'current'=>99, 'coming'=>null, 'end'=>null,
    'works'=>[['id'=>1,'title'=>'A','competitionTitle'=>'Demo','position'=>1,'startedAt'=>1,'screenshot'=>'','options'=>[1]]],
])['current']);
```

- [ ] **Step 2: Run it to verify it fails**

Run: `php tests/voting_http_test.php`
Expected: FAIL on `current accepted`.

- [ ] **Step 3: Implement validation**

In `votingStatePayload()`, initialize `$state['current'] = null`. Before returning,
when the payload has `current` and it is not `null`, accept only a positive int or
digit string; otherwise return `null`. After `$works` is built, set `current` to
`null` unless its id appears in `$works`.

- [ ] **Step 4: Run test**

Run: `php tests/voting_http_test.php`
Expected: all `ok`, `failures: 0`.

- [ ] **Step 5: Commit**

```bash
git add includes/voting_http.php tests/voting_http_test.php
git commit -m "Validate current in stream voting state"
```

---

## Task S2: Popup markup, category line and toast element

**Files:**
- Modify: `includes/pages/live.php:79-91,166-172`
- Test: `tests/voting_markup_test.sh`

**Interfaces:**
- Produces: `#voting-popup-category`, `#voting-toast`; `#voting-popup` inside `.live-chat`.

- [ ] **Step 1: Extend the failing markup test**

In `tests/voting_markup_test.sh`, after the existing child-id loop, add:

```bash
printf '%s' "$PAGE" | grep -q 'id="voting-popup-category"' || fail 'category line is missing'
printf '%s' "$PAGE" | grep -q 'id="voting-toast"' || fail 'vote toast is missing'
printf '%s' "$PAGE" | awk '/class="live-chat"/{chat=NR} /id="voting-popup"/{popup=NR} END{exit !(chat && popup && chat < popup)}' \
    || fail 'popup must live in the chat column'
```

- [ ] **Step 2: Run it to verify it fails**

Run: `bash tests/voting_markup_test.sh`
Expected: FAIL on the missing category line.

- [ ] **Step 3: Move the popup and add elements**

Move the whole `#voting-popup` block out of `.video-frame` and insert it inside
`.live-chat`, after the closing `</section>` of `#chat-panel`. Add as the first
child of `#voting-popup-card`:

```php
<div id="voting-popup-category" class="voting-popup-category" hidden></div>
```

Add before the closing `</div>` of `.cover-container`:

```php
<div id="voting-toast" class="voting-toast" role="status" aria-live="polite" hidden></div>
```

- [ ] **Step 4: Run markup test**

Run: `bash tests/voting_markup_test.sh`
Expected: `ok` for enabled/disabled cases.

- [ ] **Step 5: Commit**

```bash
git add includes/pages/live.php tests/voting_markup_test.sh
git commit -m "Move voting popup into the chat column and add toast"
```

---

## Task S3: Current state machine and offcanvas rendering

**Files:**
- Modify: `public_html/assets/js/voting.js`
- Modify: `tests/voting_ui_test.sh`
- Modify: `tests/voting_api_test.sh`

**Interfaces:**
- Consumes: `state.current` from S1.
- Produces: `currentWork()` by id; popup priority/current-change/dismissal; panel category/plaques/current badge.

- [ ] **Step 1: Update failing API/UI scenarios**

In `tests/voting_api_test.sh`, add `"current":2` to the stub `state` response and
assert `printf '%s' "$STATE" | grep -q '"current":2'`.

In `tests/voting_ui_test.sh`:

- Add `"current":1` to scenario 1 and replace the “popup must stay hidden on page
  load” assertion with a visible assertion and `Pilot` title check.
- Add a scenario with `"current":null` and works but no plaques; assert hidden.
- Add a scenario with `"current":null` and `coming`; assert visible on load with
  `COMING UP` and the category text.
- Extend the iframe harness to click the close button, assert hidden, write
  `scenario2.json` with `"current":2`, wait for the poll, and assert the new title.

- [ ] **Step 2: Run to verify failures**

Run: `bash tests/voting_api_test.sh && bash tests/voting_ui_test.sh`
Expected: API assertion fails / UI first-current assertion fails.

- [ ] **Step 3: Implement the state machine**

In `voting.js`:

- Replace `currentWork()` with a lookup by `votingState.current`; return `null`
  when the id is absent or no work matches.
- Add `lastCurrentId`; in `applyState()`, when the current id changes, set
  `lastCurrentId`, clear `dismissedWork`, and re-evaluate `compact` from chat width.
- Remove `stateInitialized` and the initial “mark current/announcement as seen”
  block.
- `renderPopup()`: if `currentWork()` exists, cancel any announcement and show the
  work card; else if a plaque exists, use the plaque; else hide.
- `showWorkCard()`: hide when `dismissedWork` equals the current id; otherwise
  render and show.
- `startAnnouncement()`: set `#voting-popup-category` to `votingState.category`,
  `#voting-popup-title` to fixed `COMING UP`/`COMPO END`, hide the author, set the
  pill to the fixed label.
- `showWorkCard()`: hide the category line for a work card.
- When a plaque disappears from state, delete its `seenAnnouncements` keys so a
  later reappearance shows again.
- `renderPanel()`: first line `category`; `COMING UP` label below it; works sorted
  by position; `COMPO END` label last. Remove `appendAnnouncementBlock` and the
  `title`/`description` rendering.
- `appendWorkBlock()`: add `voting-panel-work-current` and a `CURRENT` badge when
  the work id equals `state.current`.
- `renderMore()`: count `works.length - 1` only when a current work is shown.

- [ ] **Step 4: Run JS check and tests**

Run: `node --check public_html/assets/js/voting.js && bash tests/voting_api_test.sh && bash tests/voting_ui_test.sh`
Expected: API `ok`; UI initial-current, hidden-no-current, plaque and close/reopen
cases `ok`.

- [ ] **Step 5: Commit**

```bash
git add public_html/assets/js/voting.js tests/voting_api_test.sh tests/voting_ui_test.sh
git commit -m "Drive voting popup from explicit current"
```

---

## Task S4: Mine synchronization, optimistic vote and toast

**Files:**
- Modify: `public_html/assets/js/voting.js`
- Modify: `tests/voting_ui_test.sh`

**Interfaces:**
- Consumes: `state.current`, `#voting-toast` from S2.
- Produces: `maybeRefreshMine(force)`, `showToast(text)`, `castVote(work, value, source)`.

- [ ] **Step 1: Extend the UI harness with a failing vote/sync scenario**

Add a harness page that sets `window.streamVoting.stateUrl` to a test endpoint
returning `{enabled:true, open:true, stale:false, user:{name:"Pilot"}, state:{open:true, category:"Demo", current:1, coming:null, end:null, works:[...options...]}}`.
The endpoint answers `?action=mine` with a vote map and counts calls; `POST` with
`action=vote` answers `503` (or a delayed `200` for the success case).

Assert:

```text
data-popup-after-click="hidden"     # optimistic close
data-toast-visible="yes"            # after 503
data-toast-text="Vote failed. Try again."
data-mine-calls increases after window.focus()
```

Run: `bash tests/voting_ui_test.sh`
Expected: FAIL because the popup does not close optimistically and the toast is missing.

- [ ] **Step 2: Implement mine refresh**

Add `lastMineAt`, `mineInFlight` and `maybeRefreshMine(force)`:

- no-op for guests or while a fetch is in flight;
- skip when `force` is false and less than 15 s have passed;
- call `fetchMyVotes(lastUserKey)`.

Call it on: first state with a user, current-id change, `window.focus`,
`visibilitychange` to visible, `show.bs.offcanvas` for the voting panel, and from
`poll()` after `applyState()`.

- [ ] **Step 3: Implement optimistic vote and toast**

Add `showToast(text)` using `#voting-toast` with a 4-second timer and one message
at a time.

Change `renderScale(container, work, source)` and `castVote(work, value, source)`:

- always set `pendingWorkID` and disable buttons;
- when `source === 'popup'`, set `dismissedWork = work.id`, cancel the announcement
  and hide the popup immediately;
- when `source === 'panel'` and the work is current, set `dismissedWork = work.id`;
- on success, update `myVotes` and re-render;
- on `401`, `clearUser()` and `showToast('Please log in to vote.')`;
- on any other failure, `showToast('Vote failed. Try again.')`;
- always clear `pendingWorkID`.

- [ ] **Step 4: Run JS check and UI test**

Run: `node --check public_html/assets/js/voting.js && bash tests/voting_ui_test.sh`
Expected: optimistic close, toast text, `mine` focus refresh and panel vote cases `ok`.

- [ ] **Step 5: Commit**

```bash
git add public_html/assets/js/voting.js tests/voting_ui_test.sh
git commit -m "Sync votes and close the popup optimistically"
```

---

## Task S5: Popup placement, contrast and responsive scale

> **User refinement (2026-12-06):** desktop popup is horizontally centered over
> `.live-video` (not the viewport); mobile popup sits 8px below the chat top;
> `+N more works` is inline in the work title; popup pointerdown/click are
> isolated from page gesture handlers so expanding the pill cannot resume the
> video.

**Files:**
- Modify: `public_html/assets/css/cover.css:515-780,1249-1400`
- Modify: `tests/voting_ui_test.sh`

**Interfaces:**
- Consumes: `.live-chat` placement and `.is-compact` class from S2/S3.
- Produces: fixed desktop popup, absolute mobile popup, 360 px chat breakpoint,
  one-row desktop scale, opaque gold-bordered card, toast style.

- [ ] **Step 1: Add failing computed-style assertions**

Extend the iframe harness (desktop 1280×720 and mobile 390×844) to record:

```text
data-popup-position       -> fixed on desktop, absolute on mobile
data-popup-top            -> .5rem on desktop, 0 on mobile
data-card-bg              -> rgb(20, 20, 20)
data-card-border          -> rgb(255, 209, 102)
data-scale-display        -> flex on desktop, grid on mobile
data-compact              -> absent at 390 px chat width, present when chat < 360 px
```

Run: `bash tests/voting_ui_test.sh`
Expected: FAIL on the old absolute/translucent values.

- [ ] **Step 2: Implement desktop and mobile placement**

- Base `.voting-popup`: `position: fixed`, `top: .5rem`, `left: 50%`,
  `width: min(440px, calc(100% - 2rem))`, `transform: translateX(-50%)`,
  `z-index: 1035`, `pointer-events: none`; `.voting-popup-card { pointer-events: auto; }`.
- `@media (max-width: 991.98px)`: `.voting-popup` becomes `position: absolute`,
  `top: 0`, `left/right: .4rem`, `width: auto`, `transform: none`, `z-index: 4`.
- Move the compact `.is-compact` rules out of the 575.98 px block; apply them
  whenever the class is present. Keep the pill expandable.

- [ ] **Step 3: Implement contrast and scale**

- `.voting-popup-card`: `background-color: #141414`, `border: 1px solid #ffd166`,
  `box-shadow: 0 .5rem 1.5rem rgba(0,0,0,.75)`, no `backdrop-filter`.
- `.voting-popup.is-current .voting-popup-card` or a dedicated class: 3 px gold
  left border/stripe.
- `.voting-popup-scale`: flex row, `gap`, `overflow-x: auto`; buttons `flex: 1 1 0`.
- `@media (max-width: 991.98px)`: `.voting-popup-scale` becomes
  `display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); overflow: visible`.
- `.voting-panel-scale` stays a 5-column grid.
- Add `.voting-popup-category`, `.voting-toast`, `.voting-panel-plaque`,
  `.voting-panel-current` styles. Remove/ignore the old announcement title styles.

- [ ] **Step 4: Implement the responsive type**

In `voting.js`, add `chatPanel` and `isWideChat()` (`clientWidth >= 360`).
`applyCompact()` toggles `is-compact` only when `isMobile()` and the current
desired state is compact. A `ResizeObserver` on the chat panel recomputes when the
360 px threshold is crossed; a new current re-evaluates the initial type.

- [ ] **Step 5: Run tests and visual check**

Run: `node --check public_html/assets/js/voting.js && bash tests/voting_ui_test.sh`
Expected: computed-style assertions pass. Manually check desktop 1280 px and
mobile 390×844 / 320×568: no layout shift, popup over header/chat header, card
readable, 10 options in one row on desktop and 5×2 on mobile.

- [ ] **Step 6: Commit**

```bash
git add public_html/assets/css/cover.css public_html/assets/js/voting.js tests/voting_ui_test.sh
git commit -m "Position and style the live voting popup"
```

---

## Task S6: Documentation and full verification

**Files:**
- Modify: `AGENTS.md` (stream voting section)
- Modify: `../events.retroscene.org/AGENTS.md` (live voting section)
- Modify: `PRODUCTION.md` (live voting section, if it describes popup behavior)

- [ ] **Step 1: Update stream docs**

In `AGENTS.md`:

- State API adds `current: int|null`; `category` is filled for plaques.
- Popup shows only current; initial show; close/vote; current-change reset;
  plaques only without current; 5 s timer and reappearance.
- `mine` triggers and 15 s interval; optimistic close + toast.
- Placement: desktop fixed top center over masthead; mobile absolute over chat
  head; 360 px chat breakpoint; one-row desktop scale; opaque gold-bordered card.
- Offcanvas: category first, fixed plaque labels, `CURRENT` badge.
- Tests: add the new markups and UI cases.

- [ ] **Step 2: Update events docs**

In `../events.retroscene.org/AGENTS.md`, document `currentWorkID`, the
`setCurrent`/`clearCurrent` admin actions, the star UX, the public `current` field,
the category fallback, and the events public page `NOW`/`CURRENT` badge.

- [ ] **Step 3: Update PRODUCTION.md**

In the live voting section, note that the stream reads `current` from the same
state, no new files/permissions/nginx changes, and deploy events before stream.

- [ ] **Step 4: Run all focused tests**

```bash
cd ../events.retroscene.org
php tests/live_voting_stream_test.php
bash tests/live_voting_stream_api_test.sh   # may print skip without DB
bash tests/live_voting_admin_markup_test.sh
bash tests/live_voting_current_markup_test.sh
php -l src/modules/live_voting.php
php -l src/helpers/live_voting_stream.inc.php
php -l src/controlers/internal_api.php
php -l src/templates/live_voting/admin/admin.tpl
php -l src/templates/live_voting/main/live_voting.tpl

cd ../stream.retroscene.org
php tests/voting_http_test.php
php tests/voting_store_test.php
bash tests/voting_markup_test.sh
bash tests/voting_ui_test.sh
bash tests/voting_api_test.sh
node --check public_html/assets/js/voting.js
```

Expected: every suite prints `ok`; the events API shell test may print `skip`
when the local database/event is unavailable, exit code 0.

- [ ] **Step 5: Commit docs**

```bash
git add AGENTS.md PRODUCTION.md
git commit -m "Document explicit current live voting"

cd ../events.retroscene.org
git add AGENTS.md
git commit -m "Document explicit current live voting"
```

---

## Self-Review Notes

- Spec coverage: E1 state/API, E2 admin, E3 events page; S1 validator, S2 markup,
  S3 state machine/offcanvas, S4 sync/vote/toast, S5 placement/visual, S6 docs.
- Type consistency: `current` is `int|null` in events state and stream validation;
  `currentWorkID` is the internal events key; `state.current` is the public key.
- Review Focus tests live in E1 (stale current), S3 (initial load/dismissal),
  S4 (optimistic failure/sync), S5 (layout).
