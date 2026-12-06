# Live Voting `current` Status — Confirmed Spec

**Date:** 2026-12-05
**Repos:** `events.retroscene.org`, `stream.retroscene.org`
**Branches:** `feature/live-voting` in both

## Goal

Add an explicit `current` work to events live voting. The stream popup shows only
that work, closes on its own close button or a vote, and reopens only when
`current` changes. Service plaques are shown only when there is no `current`.
Also fix offcanvas duplication, popup placement/contrast, mobile sizing and
external-vote synchronization.

## Domain Model

- `current` is one work per event, stored explicitly as `currentWorkID` in the
  APCu live-voting state. It is never derived from `startedAt` or list order.
- Only a work with open voting can be current. If `currentWorkID` is absent or
  does not match a work in `state['works']`, the public `current` is `null`.
- No legacy fallback: after deployment, `current` appears after the first admin
  action.
- Starting a work makes it current. Stopping the current work clears current.
- `current` and service plaques are mutually exclusive:
  - `COMING UP` clears current and clears works (current behavior);
  - `COMPO END` clears current and keeps works;
  - `Stop live voting` clears everything;
  - starting a work clears both plaques.
- The offcanvas and events public page use the same explicit current.

## Public API Contract

`POST /api/stream/live-voting` action `state` returns the existing public state
plus:

```json
{
  "current": 42,
  "category": "Demo compo"
}
```

- `current`: integer work id or `null`.
- `category`: always filled when a competition is known, including the
  `COMING UP` / `COMPO END` case where `works` is empty. It comes from the
  active announcement description when there are no works.
- `works[]` is unchanged. The current work is also present in `works[]`.

## Events Admin

- Each **open** work tile has a star in the top-right corner of its thumbnail.
  Filled gold = current; outline gold = open but not current.
- Clicking the star on an open non-current work sends `setCurrent`.
- Clicking the filled star sends `clearCurrent`; the work stays open.
- The current tile gets a gold border and the filled star with `title="Current"`.
  There is no black-on-yellow `CURRENT` caption on the tile (user override).
- No separate “Remove current” button.
- The help text explains the star and the normal pipeline.

## Events Public Page

`/<event>/live_voting` uses the explicit current:

- `currentAnnounce` shows `NOW: <position>. <title>` for the current work, or
  is absent when there is no current.
- The current work row gets a visible `CURRENT` badge/outline.
- `stateHash` includes the current id so the page updates when it changes.

## Stream Popup Behavior

- The popup shows only `current`.
- If `current` is `null` and a plaque is active, the popup shows the plaque.
- If `current` is `null`, no plaque is active, and works exist, the popup is
  hidden; the offcanvas still lists the works.
- On first load and on F5:
  - current is shown immediately;
  - an active plaque is also shown immediately.
- Closing:
  - the close button hides the popup until current changes;
  - a vote in the popup closes it optimistically on click;
  - a successful vote for the current work from the offcanvas also marks it
    dismissed; votes for other works do not;
  - any current change resets dismissal, including `A -> null -> A`;
  - while the popup is open and current changes, the card updates in place.
- If an optimistically closed vote fails, the popup does not reopen; a toast
  appears instead:
  - `401`: `Please log in to vote.`
  - otherwise: `Vote failed. Try again.`
  - toast is fixed bottom center, 4 seconds, one at a time, role `status`,
    `aria-live="polite"`; also used for offcanvas vote failures.
- Plaques:
  - 5-second auto-hide, paused on hover/focus and while the tab is hidden;
  - if a plaque disappears from state and later reappears, it shows again even
    with the same text;
  - current takes priority if a malformed state contains both.
- External vote on events does not close the popup. It only refreshes the
  selected scale value.
- `mine` refresh triggers:
  - user change;
  - first state;
  - current change;
  - window focus and `visibilitychange` to visible;
  - opening the Live voting panel;
  - every 15 seconds while the tab is visible and the user is authenticated.
- On mobile, a new current re-evaluates the initial full/compact type from the
  chat width. Manual expansion lasts until the next current change.

## Placement and Visuals

- Desktop: popup is `position: fixed`, horizontally centered over the video
  column (measured from `.live-video`), top 8 px over the masthead, width up
  to 440 px, no layout shift. The wrapper ignores pointer events outside the
  card; z-index above the header.
- Mobile/tablet (`max-width: 991.98px`): popup is absolutely positioned in the
  chat column at `top: 8px`, with side margins, over `.chat-head`, z-index above
  the chat. Works in portrait and landscape.
- Mobile type:
  - chat panel width `>= 360px`: full card immediately;
  - `< 360px`: compact pill;
  - width watched with `ResizeObserver` on `.chat-panel`;
  - the pill expands on tap/Enter.
- Desktop scale: one flex row, buttons share the width; horizontal scroll when
  a custom option set overflows. Offcanvas and mobile keep a 5-column grid.
- The `+N more works` link sits inline at the end of the work title.
- Pointerdown/click inside the popup must not reach page gesture handlers:
  expanding the compact pill must not resume or unmute the video.
- Card contrast: opaque `#141414` background, 1 px gold border, deep shadow,
  no `backdrop-filter`. Current work gets a thin gold left stripe. The compact
  pill uses the same background and border.
- Offcanvas:
  - first small line is always `state.category`;
  - `COMING UP`: below it one fixed `COMING UP` label, no `title`/`description`;
  - `COMPO END`: works (if any), then a fixed `COMPO END` label at the bottom,
    no `title`/`description`;
  - current work gets a gold `CURRENT` badge; order stays by `position`.
- Popup plaques: small `category` line, then the fixed
  `COMING UP` / `COMPO END` label; compact pill shows only the fixed label.

## Unchanged

- Popup visibility conditions: stream online, live mode (not a recording), no
  open offcanvas, no fullscreen element, offline panel hidden. Opening an
  offcanvas suspends the popup; closing it restores current unless dismissed.
- State cache: 2 s TTL, 30 s stale grace, signed requests, 5 s state polling,
  `mine` never cached, vote origin/XHR checks.
- Invalid or missing `current` is `null`.
- Untrusted events strings are rendered with `textContent`; screenshots only
  from absolute `http(s)` URLs.
- No new frontend dependencies, no nginx changes, no database migration.

## Verification

- events: `php tests/live_voting_stream_test.php`,
  `bash tests/live_voting_stream_api_test.sh` (may skip without DB),
  `php -l` on changed PHP.
- stream: `php tests/voting_http_test.php`,
  `php tests/voting_store_test.php`, `bash tests/voting_markup_test.sh`,
  `bash tests/voting_ui_test.sh`, `bash tests/voting_api_test.sh`,
  `node --check public_html/assets/js/voting.js`.
- Manual: admin star pipeline, mid-list current, clear current, plaques,
  desktop/mobile placement, offcanvas dedupe, external vote refresh, failed
  vote toast.
