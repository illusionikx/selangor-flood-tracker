// DOM wiring: theme, layer chips, panels, lightbox and the delegated jumps.

import { KINDS, MAST, camSrc, FEED, FEED_WX, STATIC, NEAR_MAX_KM, NOTICE, NOTICE_KIND, NARROW_PX
       } from './config.js';
import { state, PREFS, PREFS_KEY, save, visitLayer } from './state.js';
import { siteName, el, distKm, ignoredIds, leads, favIds, isFav, squash, termsOf, matches, esc,
         warnWhen, snack, pushState } from './util.js';
import { setTheme, applyTheme, flashTo, fitMarks, closeSide, showPlace, side, railSync } from './map.js';
import { showHere, findMe } from './locate.js';
import { view, sync, navigate, rewrite } from './route.js';
import { syncHeat, heatOpacity, heatStyle, heat, rainHeat, minDefault, HEAT_OPACITY_TOP, HEAT_OPACITY,
         HEAT_OPACITY_MAX } from './heat.js';
import { byId } from './stations.js';
import { camWarn } from './popup.js';
import { render } from './render.js';
import { alerts, toggleAlerts, setAlertTab } from './alerts.js';
import { ticker } from './ticker.js';
import { load, feedRows, sourceRows, byKindRows, bySourceRows, lastPayload } from './net.js';
import { askJson } from './ask.js';
import { lazy } from './lazy.js';
import './sparktip.js';   // side effect only: one delegated readout for every graph on the page

/* One promise per deferred module, the same shape js/map.js uses for the clip and for the same two
   reasons. Callbacks registered on one promise run in registration order, so an open and a close
   registered before the module lands keep their order and a reader cannot leave the opener running
   behind a dialog they already shut.
   Clearing the entry on a failure is the second reason. A dynamic import caches its rejection per
   specifier for the life of the page, so without this the retry the failure message offers could
   never succeed. */
let tableMod, wallMod;
/* `err.importFail` marks a rejection that came from the import itself, not from `fn`. The opener at
   each dialog (below) still wants any rejection — that is how it knows to show `loadfail` — so
   these keep rethrowing. A caller with nowhere to report a failure wants the opposite: ignore the
   import failing (already logged by clearing the module map above), and let a real bug inside `fn`
   surface. `ignoreImportFail` reads the tag to tell the two cases apart. */
const withTable = fn => (tableMod ??= import('./table.js')).then(fn, err => {
  tableMod = null; err.importFail = true; throw err;
});
const withWall  = fn => (wallMod  ??= import('./wall.js')).then(fn, err => {
  wallMod  = null; err.importFail = true; throw err;
});
const ignoreImportFail = err => { if (!err.importFail) throw err; };

/* The third of these, the same shape for the same two reasons. Registration order survives a
   deferred import, and a failed import clears the entry so a later open can retry.
   `.then(fn, onImportFailed)` rather than a trailing `.catch`: a rejection handler passed as the
   second argument sees only the import failing, so a real bug inside the player still surfaces. */
let tlMod;
const withTimeline = fn => (tlMod ??= import('./timeline.js')).then(fn, err => {
  tlMod = null;
  console.warn('timeline.js did not load', err);
});

// --- theme ---------------------------------------------------------------------------------------

/* **Three choices in Settings, and one switch on the rail.** The picker is three radio rows in
   `#settingsBox`, and the repository owner asked for both on 2026-08-25. The rail keeps a button
   because a theme is one press away on a desktop and four presses away through a settings pane.
   **The rail glyph names the SHADE ON SCREEN, and that reverses what stood here.** It named the
   next press, on the argument that a reader can already see the shade they are looking at. Under
   Auto that argument fails: the pick is a word, and the one thing a reader cannot read off the page
   is which shade that word resolved to. So the glyph is the state and the words carry the act.
   **The words name the pick as well, and only where the pick is Auto.** `Light theme.` on its own
   is a reader's own choice reported back. `Automatic. Light now.` is the extra fact.
   **One press sets an explicit shade, which leaves Auto.** A button cannot cycle three values
   without becoming a control that has to be pressed twice to be read, and Settings is where Auto
   comes back.
   `applyTheme()` runs here, once, at module evaluation. It paints the stored theme before the map
   draws, and `js/map.js` states why the call lives on this side. The theme on screen is read back
   from the root element, which is the one place this app keeps it. */
/* **Two buttons since 2026-10-14**: the rail's above 600px and the app bar's below it. Only one
   draws at a time, and this one function writes both. */
const themeBtns = document.querySelectorAll('#railApps, #navTheme'),
  themeNow = () => document.documentElement.dataset.theme;
function syncThemeBtn() {
  const now = themeNow(), other = now === 'dark' ? 'light' : 'dark';
  const said = PREFS.theme === 'auto'
    ? `Automatic. ${now === 'dark' ? 'Dark' : 'Light'} now.`
    : `${now === 'dark' ? 'Dark' : 'Light'} theme.`;
  for (const b of themeBtns) {
    b.querySelector('.i').className = 'i i-' + now + '_mode';
    b.dataset.tip = b.ariaLabel = `${said} Switch to ${other}.`;
  }
  for (const b of document.querySelectorAll('#themeList input'))
    b.checked = b.value === PREFS.theme;
}
applyTheme();
syncThemeBtn();
for (const b of themeBtns)
  b.onclick = () => { setTheme(themeNow() === 'dark' ? 'light' : 'dark'); syncThemeBtn(); };
/* **The picker writes the preference and `syncThemeBtn()` writes every control back from it**, which
   is the rule this app states for every preference-owned control. So the rows and the rail button
   cannot report two answers, whichever of the two a reader pressed. */
el('themeList').onchange = e => {
  if (e.target.name !== 'theme') return;
  setTheme(e.target.value);
  syncThemeBtn();
};
/* **A second listener on the same query, and js/map.js holds the first.** That one re-paints the
   app when the device crosses into its dark hours under Auto. This one re-draws the button that
   reports the shade. Registration order runs the paint first, because this module imports that one,
   so the glyph is read off a root element already carrying the new value. */
matchMedia('(prefers-color-scheme: dark)').addEventListener('change', syncThemeBtn);
// The two returns js/map.js also reads, for an iOS app that missed the event. Its listeners run first.
document.addEventListener('visibilitychange', syncThemeBtn);
addEventListener('pageshow', syncThemeBtn);

// --- about and help dialogs ----------------------------------------------------------------------
// <dialog> handles the backdrop, Esc and focus; the only wiring needed is opening it and treating a
// click on the backdrop as a close, which the element does not do on its own.

const aboutBox = el('aboutBox'), helpBox = el('helpBox');

// The station card closes when a dialog takes the screen — you have gone somewhere else, and coming
// back to a card you had forgotten was open is a surprise. That, and its own ×, are the only ways it
// shuts: nothing on the map dismisses it, and a poll never does. See map.js.
// Each menu entry opens its own dialog. Both scroll, so both are parked at the top on open: a
// reopened dialog that keeps the last reader's scroll position starts mid-sentence.
/* **Two controls per entry, one handler.** Settings, Help and About are rail items above 600px and
   rows in the navigation bar's overflow menu below it, because a navigation bar caps at five items.
   Only one of the two ever draws. Two copies of a handler is two things to change, and this app has
   paid for that shape before — see the two repairs `syncHeat()` records.
   **Nothing here closes the menu.** `showModal()` closes every open popover itself, which is what
   the HTML spec states, so the row that opened a dialog leaves nothing behind it. */
const openAbout = () => { closeSide(); aboutBox.scrollTop = 0; loadEgg(); aboutBox.showModal(); sync(); };
/* The screenshots load on the first open, never on landing. A failed import or fetch leaves every
   figure `hidden`, so Help shows its text alone, which is the whole of what it was before. */
const openHelp  = () => {
  closeSide(); helpBox.scrollTop  = 0; helpBox.showModal(); sync();
  import('./help.js').then(m => m.paintHelp(helpBox)).catch(() => {});
};
/* **Settings has a main page and three subpages**, on the repository owner's instruction of
   2026-10-15. One `.spage` shows at a time and the header takes its `data-title`. On a subpage the
   back arrow and Escape return to the main page. On the main page both close the pane, as before.
   The pane always opens on the main page. */
const setTitle = el('settingsTitle');
let setPage = 'setMain';
function showSetPage(id) {
  setPage = id;
  for (const p of settingsBox.querySelectorAll('.spage')) p.hidden = p.id !== id;
  setTitle.textContent = el(id).dataset.title || 'Settings';
  settingsBox.scrollTop = 0;
  settingsBox.querySelector('.docbody').scrollTop = 0;
  sync();   // a subpage has its own address, so a press on a row or on the back arrow moves it
}
settingsBox.addEventListener('click', e => {
  const go = e.target.closest('[data-page]');
  if (go) showSetPage(go.dataset.page);
  if (go?.dataset.page === 'setReadings') askWx();
});
const backToMain = e => {
  if (setPage === 'setMain') return;
  e.preventDefault();
  showSetPage('setMain');
};
el('settingsBack').onclick = backToMain;
settingsBox.addEventListener('cancel', backToMain);
const openSettings = () => {
  closeSide(); showSetPage('setMain'); settingsBox.showModal(); paintDev();
};
for (const [fn, ids] of [[openAbout, ['railAbout', 'menuAbout']], [openHelp, ['railHelp', 'menuHelp']],
                         [openSettings, ['railSettings', 'menuSettings']]])
  for (const id of ids) el(id).onclick = fn;
aboutBox.onclick = e => { if (e.target === aboutBox) aboutBox.close(); };
helpBox.onclick  = e => { if (e.target === helpBox)  helpBox.close(); };
settingsBox.onclick = e => { if (e.target === settingsBox) settingsBox.close(); };

/* **The snackbar moved to js/util.js**, because js/locate.js raises one too and that module is
   imported BY this one. Its whole design note travelled with it. */
/* Half a second, so the switch's own travel finishes before the pane leaves. Shorter reads as the
   pane closing INSTEAD of the control answering. Longer reads as a pane that closed by itself. */
const TEST_CLOSE_MS = 500;
// A message belongs to the dialog session that produced it. Closing the pane takes it with it, so a
// result nobody has seen cannot outlive the control that asked for it.
/* **Closing the pane does NOT take the snackbar down, and this line used to.** The rule came across
   from `#devMsg`, which was a line INSIDE the pane: a message belongs to the session that produced
   it. A snackbar is not inside the pane. It has its own four-second clock, and M3 ties its life to
   that clock rather than to the surface that raised it.
   **It also made one thing impossible.** Switching test mode on closes this pane and then says so,
   and a snackbar that died with the pane could never carry that message. Measured: the text was
   written, the popover opened, and the queued `close` event hid it in the same task.
   The two in-flight guards on the force button still stop a late result speaking after the reader
   has gone. */

/* The same numbers the status dot shows, plus the ones it has no room for. Painted when the dialog
   opens, and again on every poll while it stays open. There is nothing to tear down, so re-painting
   is the whole update. */
/* The weather points for the Readings page. The station payload does not carry them, so the page
   asks `?wx=1` itself, each time it opens. That answer is a stored row and an ETag, so a repeat
   costs a 304. A failure leaves the last answer, or the `…` row, and says nothing louder: this is a
   developer table. */
let wxPts = null;
async function askWx() {
  try { wxPts = (await askJson(FEED_WX, { ms: 15000 })).points || []; } catch { return; }
  if (settingsBox.open) paintDev();
}

const devTable = (head, rows) => `<thead><tr>${head.map(h => `<th>${h}</th>`).join('')}</tr></thead>`
  + `<tbody>${rows.map(r => `<tr>${r.map(c => `<td>${esc(String(c))}</td>`).join('')}</tr>`).join('')}</tbody>`;

function paintDev() {
  const j = lastPayload();
  el('devKinds').innerHTML = j ? devTable(['Kind', 'Online', 'Recent'], byKindRows(j, wxPts)) : '';
  el('devSources').innerHTML = j ? devTable(['Source', 'Online', 'Recent', 'Newest'], bySourceRows(j)) : '';
  // net.js sets `last` to null on any fetch error, so a missing payload here can mean two different
  // things: nothing has ever arrived, or a poll ran and failed after an earlier one succeeded.
  // #netstats already tells these apart (it reports `status: offline` with the problem), so this
  // row must too, or a reader watching Developer sees "no payload yet" during a live outage.
  el('devstats').innerHTML = !j
    ? `<tr><td class="muted" colspan="2">${state.data.length ? 'last poll failed' : 'no payload yet'
        }</td></tr>`
    : [...feedRows(j), ...sourceRows(j)]
        .map(([k, v]) => `<tr><td>${k}</td><td>${v}</td></tr>`).join('');
}
// A poll can land while the dialog sits open on the Developer section — #netstats re-renders every
// 30 seconds for the same reason: a frozen "last checked" reads as a page that has stopped. `poll`
// only fires once a payload actually exists, and only from a real fetch, never from a re-render the
// filters trigger — see the dispatch in net.js. Repainting only while the dialog is open matches
// openSide()'s own rule for the station panel: nothing redraws what nobody can see.
document.addEventListener('poll', () => { if (settingsBox.open) paintDev(); });

/* Refresh now exists only where there is something to refresh. The Pages build serves a baked
   api.json written by a cron job, so a force there is a 404 against a file that has no opinion.
   **The row hides, never the button.** These are segmented list items, so a hidden button leaves an
   empty container in the middle of the group, which draws as a gap rather than as nothing. Brand
   R1.1 made it a `.btn` for one day, and Phase 1.2 put the row back. */
if (STATIC) el('devForce').closest('li').hidden = true;

el('devRaw').href = FEED;

/* The server owns the rate limit — a guard in here guards nothing. This only reports what the
   server decided, and reloads the map either way so the button never leaves a stale number on
   screen next to the word "refreshed". */
el('devForce').onclick = async () => {
  const b = el('devForce');
  b.disabled = true;
  snack('Refreshing…');
  try {
    /* `no-store` stays here. This button exists to defeat the cache, and that is the one place
       where doing so is right. One try: a reader who pressed a button watches the result, and the
       rate limit behind ?force=1 counts every arrival. `ms: 45000` matches the budget js/net.js
       gives the first load for the same rebuild, measured at 36.5 s cold. The default 20000 aborted
       client-side before a slow rebuild finished on the server. It then printed a failure for a
       refresh that had already succeeded. */
    const j = await askJson(FEED + (FEED.includes('?') ? '&' : '?') + 'force=1',
                            { cache: 'no-store', tries: 1, ms: 45000 });
    // The pane can close while the fetch is in flight. The snackbar outlives the pane now, so this
    // guard is the only thing that stops a result speaking to a reader who has gone back to the map.
    if (settingsBox.open) snack(j.forced
      ? `Refreshed in ${j.tookMs} ms`
      : `Not refreshed. ${j.forceWhy || 'Served from cache'}`);
    await load();
  } catch (e) {
    if (settingsBox.open) snack('Failed. ' + e.message);
  }
  b.disabled = false;
  // Not redundant with the `poll` listener above: on the catch path load() never ran, so no `poll`
  // event fired, and this is the only repaint that follows a failed force at all.
  paintDev();
};

/* **The wash opacity.** It reads the preference and writes the control, never the reverse. That is
   the rule every preference-owned control here obeys, and the reason each one carries
   `autocomplete="off"`: a browser restores form state across a reload and fires no `change`, so a
   control this app never wrote holds a state the preference denies.
   `oninput` rather than `onchange`, because the wash is what a reader is watching while they drag.
   `heatOpacity()` is one style write per layer, so there is nothing here to throttle. */
const wash = el('washOpacity'), washPct = el('washPct');
const sayWash = () => { washPct.textContent = `${wash.value}%`; };
// A stored value above the cap, from before the cap, shows as the cap.
wash.value = Math.round(Math.min(PREFS.heatOpacity ?? HEAT_OPACITY, HEAT_OPACITY_MAX) * 100);
sayWash();
wash.oninput = () => {
  PREFS.heatOpacity = +wash.value / 100;
  save();
  sayWash();
  heatOpacity();
};

/* **Stepped wash.** Off is flat: every band at `PREFS.heatOpacity`. On is stepped: the highest band
   at `PREFS.heatOpacityTop` and the lowest at `PREFS.heatOpacityMin`. Each mode keeps its own values,
   so a flip back finds the old ones. The lowest band never shows above the highest: heat.js clamps
   it, and its row shows the clamp. The preference writes every control, never the reverse. */
const stepBox = el('washStepped');
const washTop = el('washTop'), washTopPct = el('washTopPct'), washMin = el('washMin'), washMinPct = el('washMinPct');
const sayBands = () => {
  const top = Math.min(PREFS.heatOpacityTop ?? HEAT_OPACITY_TOP, HEAT_OPACITY_MAX);
  washTop.value = Math.round(top * 100);
  washTopPct.textContent = `${washTop.value}%`;
  // The two layers ship different lowest-band defaults. Until a reader moves this slider, it shows
  // the default of the layer the heat chip names, rain or water.
  const dflt = minDefault(PREFS.heatLayer === 'rain' ? rainHeat : heat);
  washMin.value = Math.round(Math.min(PREFS.heatOpacityMin ?? dflt, top) * 100);
  washMinPct.textContent = `${washMin.value}%`;
};
const sayStep = () => {
  const on = stepBox.checked;
  stepBox.closest('.msw').classList.toggle('on', on);
  // A folded row must not take the focus, so it goes inert with the fold.
  for (const [id, show] of [['washRow', !on], ['washTopRow', on], ['washMinRow', on]]) {
    el(id).classList.toggle('shut', !show);
    el(id).inert = !show;
  }
  sayBands();
};
// Stepped is the default since 2026-11-23, so only a stored 'flat' turns it off.
stepBox.checked = PREFS.heatStyle !== 'flat';
sayStep();
stepBox.onchange = () => {
  PREFS.heatStyle = stepBox.checked ? 'stepped' : 'flat';
  sayStep();
  save();
  heatOpacity();
  heatStyle();
};
washTop.oninput = () => {
  PREFS.heatOpacityTop = +washTop.value / 100;
  save();
  sayBands();
  heatOpacity();
  heatStyle();
};
washMin.oninput = () => {
  PREFS.heatOpacityMin = +washMin.value / 100;
  save();
  sayBands();
  heatStyle();
};

/* **Hide faulty signals.** The preference writes the box, never the reverse, for the reason the wash
   above states. Unset reads as on. A change moves alerts, so it repaints everything an ignored
   sensor repaints, the ticker included. */
const faulty = el('hideFaulty');
const sayFaulty = () => faulty.closest('.msw').classList.toggle('on', faulty.checked);
faulty.checked = PREFS.hideFaulty !== false;
sayFaulty();
faulty.onchange = () => {
  PREFS.hideFaulty = faulty.checked;
  sayFaulty();
  save();
  render(); alerts(); ticker();
};

/* **Notifications**, on the repository owner's instruction of 2026-11-04. The preference writes every
   box and never the reverse, for the reason the wash above states. js/push.js is deferred: it loads
   when a reader turns the master on, and on landing when they already have (js/app.js).
   **A row names a threshold, not a level.** "At warning" means warning or worse, so a warning row
   turns its danger row on and locks it. The server applies the same rule in pushDoc().
   **The master can be on and do nothing**, because every row defaults to off. The master's
   supporting line says so rather than leave a reader with a switch that is on and silent. */
const PUSH_KEYS = ['favWarn', 'favDanger', 'anyWarn', 'anyDanger'];
const pushBox = k => el('push' + k[0].toUpperCase() + k.slice(1));
PREFS.push = { on: false, favWarn: false, favDanger: false, anyWarn: false, anyDanger: false, ...PREFS.push };

function syncPush() {
  const p = PREFS.push, st = pushState(), master = el('pushOn');
  master.checked = p.on && st === 'ok';
  master.disabled = st !== 'ok';
  el('pushOnNote').textContent =
      st === 'denied'      ? 'Blocked in the browser’s site settings.'
    : st === 'unsupported' && /iP(hone|ad|od)/.test(navigator.userAgent) ? 'Needs the installed app.'
    : st !== 'ok'          ? 'Not available in this browser.'
    : master.checked && !PUSH_KEYS.some(k => p[k]) ? 'Turn on a row below to choose what wakes this phone.'
    : 'Reaches this phone while the app is closed.';
  master.closest('.msw').classList.toggle('on', master.checked);
  for (const k of PUSH_KEYS) {
    const b = pushBox(k), locked = (k === 'favDanger' && p.favWarn) || (k === 'anyDanger' && p.anyWarn);
    b.checked = p[k] || locked;
    b.disabled = !master.checked || locked;
    b.closest('.msw').classList.toggle('on', b.checked);
  }
  el('pushTest').disabled = !master.checked;
  el('pushN').textContent = master.checked ? 'On' : 'Off';   // the main page row, the way #favN states a count
}
syncPush();
// The Pages build has no server to send from. Hiding the row is enough: the subpage has no other door.
if (STATIC) el('pushRow').closest('li').hidden = true;

el('pushOn').onchange = async () => {
  const box = el('pushOn'), want = box.checked;
  box.disabled = true;
  try {
    const m = await lazy(() => import('./push.js'), box.closest('label'));
    if (want) {
      PREFS.push.on = await m.pushOn();
      if (!PREFS.push.on) snack('Notifications stay off.');
    } else {
      await m.pushOff();
      PREFS.push.on = false;
    }
    save();
  } catch (e) {
    if (!want) { PREFS.push.on = false; save(); }   // the browser unsubscribed even if the server was out of reach
    snack(want ? (e.status === 503 ? 'Notifications are not set up on the server.'
                                   : 'Could not turn on notifications. Try again.')
               : 'Notifications are off on this phone.');
  }
  syncPush();
};
for (const k of PUSH_KEYS) pushBox(k).onchange = () => {
  PREFS.push[k] = pushBox(k).checked;
  if (PREFS.push.favWarn) PREFS.push.favDanger = true;
  if (PREFS.push.anyWarn) PREFS.push.anyDanger = true;
  save();
  syncPush();
};
el('pushTest').onclick = async () => {
  const b = el('pushTest');
  b.disabled = true;
  snack('Sending…');
  try {
    await (await import('./push.js')).pushTest();
    snack('Sent. Watch for it.');
  } catch (e) {
    snack(e.status === 429 ? 'Wait a minute, then try again.' : 'The test did not send.');
  }
  syncPush();
};

/* **Three presses in Settings destroy a list a reader built by hand, and one dialog asks about all
   three.** They are Reset settings, Remove all favorites and Stop ignoring all. A reader asked for
   the two list controls to confirm on 2026-08-25.
   **Every one of the three is undoable only by doing the work again.** The favorites are a list
   somebody starred one sensor at a time. The ignored sensors are the same, and that one fails in the
   safe direction — clearing it un-silences sensors, so it can only add alerts, never hide one — but
   "safe" is not "expected".
   **It is an M3 basic dialog, and it was a native `confirm()`.** A reader asked for the M3 dialog on
   2026-08-25. The native one takes the browser's own chrome and cannot be written in this app's
   voice. It also blocks the main thread, which a poll landing under it does not enjoy.
   **It opens over `#settingsBox`, which is allowed here.** Below 600px that pane is a full-screen
   dialog, and M3 states that as the one variant another dialog may open over. Both are in the top
   layer, so neither needs a `z-index`.
   **Cancel is the default answer.** Escape and the backdrop both reach `close()` with nothing done,
   which is what a destructive confirmation owes a reader.
   **The confirming button names the ACT and never "OK".** That is M3's own rule for a dialog action,
   and here it is the last word a reader who mis-tapped has left to read. */
const confirmBox = el('confirmBox');
let confirmDo = null;
function ask(title, body, verb, done) {
  el('confirmTitle').textContent = title;
  el('confirmBody').textContent = body;
  el('confirmYes').textContent = verb;
  confirmDo = done;
  confirmBox.showModal();
}
el('confirmNo').onclick = () => confirmBox.close();
confirmBox.onclick = e => { if (e.target === confirmBox) confirmBox.close(); };
/* **The action is taken in hand BEFORE the close, never read back after it.** A dialog fires `close`
   asynchronously, so a handler that clears the armed action runs after this one returns. Reading it
   back would work today and break the day anything else clears it. Clearing it here also means one
   press does one thing: a second click on a closing dialog finds nothing armed.
   `onclose` covers the two answers that never reach this button, Escape and the backdrop. */
el('confirmYes').onclick = () => {
  const go = confirmDo;
  confirmDo = null;
  confirmBox.close();
  go?.();
};
confirmBox.onclose = () => { confirmDo = null; };

el('devReset').onclick = () => ask(
  'Reset every setting?',
  'This clears the theme, the district filter, the map layers, the heatmap, the favorites and the '
  + 'ignored sensors. It cannot be undone.',
  'Reset',
  /* A reset that left the push subscription behind would keep waking the phone with switches the
     reader just cleared. So the server forgets this phone first. A failure still resets. */
  () => (PREFS.push?.on ? import('./push.js').then(m => m.pushOff()).catch(() => {}) : Promise.resolve())
          .finally(() => { localStorage.removeItem(PREFS_KEY); location.reload(); }));

/* Seven taps on the About logo inside five seconds. A rolling window of the last seven timestamps
   rather than a counter and a timer: there is no interval to arm, clear or leak, and the gesture
   stays open-ended — tap slowly for a minute and the oldest taps simply fall out of the window, so
   it never has to decide when to "give up" and reset. `slice(-7)` is the whole state machine.
   Deliberately not reachable any other way and deliberately undocumented in the UI. It sits inside
   the About dialog, which is the one surface here that carries no warning, no reading and no alarm —
   nothing a person could be relying on. An easter egg anywhere near the alert path would be a
   surprise on a screen whose entire job is that nothing on it is a surprise. */
const eggBox = el('eggBox');
const EGG_HOLD = 1500;   // ms the picture is click-proof after opening — see below
let taps = [], eggAt = 0;
const eggImg = eggBox.querySelector('img');
/* **The picture loads when About opens, and it loaded with the page until 2026-09-15.** It is 221 KB,
   which was a third of every cold load, for a dialog almost nobody opens. Seven taps take long
   enough for it to land.
   The gesture fires only on a picture that DECODED, so a missing file opens nothing, and so does a
   picture still on its way. An empty box holding a broken-image glyph is a worse reward than no egg
   at all, and this can still ship before the picture does.
   `el()` rather than `eggImg`, because `openAbout()` above calls this and a module-level `const`
   cannot be read before its line runs. */
function loadEgg() {
  const img = el('eggBox').querySelector('img');
  if (!img.getAttribute('src')) img.src = img.dataset.src;
}
aboutBox.querySelector('.logo').onclick = () => {
  taps = [...taps, Date.now()].slice(-7);
  if (eggImg.complete && eggImg.naturalWidth && taps.length === 7 && taps[6] - taps[0] < 5000) {
    taps = [];
    eggAt = Date.now();
    eggBox.showModal();
  }
};
/* Clicks are ignored for EGG_HOLD after it opens. The gesture that opens this is seven fast clicks,
   so an eighth is usually already on its way when the dialog appears — without this, finding the
   secret is rewarded with one frame of it. The hold outlasts the .45s pop on purpose: it is not
   waiting for the animation, it is holding the picture still long enough to have been looked at,
   which is the only reason it is on screen.
   Esc is deliberately left alone. <dialog> closes on it natively and that stays true from the first
   millisecond — a modal you cannot leave when you want to is a trap, and this one is a joke. */
eggBox.onclick = () => {
  if (Date.now() - eggAt > EGG_HOLD) eggBox.close();
};

// --- test mode ------------------------------------------------------------------------------
// Toggling refetches rather than mutating what is on screen: turning it *off* has to undo a payload
// that was edited in place, and the only honest undo is the real payload again.

el('testMode').checked = state.test;      // always false on load — the flag is session-only
el('testMode').onchange = async () => {
  state.test = el('testMode').checked;
  /* Loaded here and nowhere else. test.js is 5.6 KB for a mode a reader enters deliberately, and
     `state.test` is false on every landing, so nothing on the landing path needs this module.
     The box is disabled while the module arrives, which is the honest state: the toggle has been
     pressed and has not taken effect yet. */
  const b = el('testMode');
  b.disabled = true;
  try {
    const m = await lazy(() => import('./test.js'), b.closest('label') || b);
    m.paintTestChrome();
  } catch {
    /* The module never arrived, so nothing can show a drill. Put the flag back rather than leave a
       toggle claiming a state the screen does not show. */
    state.test = false;
    b.checked = false;
  } finally {
    b.disabled = false;
  }
  load();
  /* **Switching the mode ON leaves this pane, and a snackbar says what happened.** A reader asked
     for that on 2026-08-25. The whole point of the mode is the map, and a settings pane over it is
     the one thing that cannot show a fake flood.
     **The delay is what makes the switch readable.** Half a second is long enough for the thumb to
     finish its travel, so the pane leaves after the control answers rather than instead of it.
     **The snackbar follows the close, never precedes it.** A `<dialog>` fires `close`
     asynchronously, so a message shown first would be on screen while the pane is still open, and
     the reader would watch it slide out of the way. `settingsBox.close()` is a no-op when the mode
     was switched off from the map chip, so one path serves both.
     **A failed import lands in the `catch` above with `state.test` back to false**, so this branch
     reports what is on screen rather than what was pressed. */
  if (state.test) setTimeout(() => {
    settingsBox.close();
    snack('Test mode on. Every alert on this map is fake.');
  }, TEST_CLOSE_MS);
  else snack('Test mode off.');
};
/* **`--top-chips` is MEASURED, never assumed.** Two literals held it, one row on a desktop and two
   on a phone, and every box in the top strip clears the row by reading it. The row wraps, and how
   many lines it takes depends on the LIVE payload: `On alert · 63` is three digits wider than
   `On alert · 1`, and at 360px that alone pushes the chips onto a third line. The strip below then
   sat on the chips, which is the exact fault `#mapfoot` already fixed at the other end of the map.
   **The literals stay as the pre-script value.** This module runs before the first paint but not
   before the stylesheet, and a failed import must not leave every box docked at 0.
   `+ 8` is the row's own gap to whatever docks under it. The row's height already carries the gaps
   between its lines, so one term answers any number of them. */
{
  const row = el('mapchips'), root = document.documentElement;
  /* `more` draws the trailing fade below 600px, where the row scrolls sideways. It holds while chips
     are still past that edge. */
  const fade = () => row.classList.toggle('more',
    row.scrollLeft + row.clientWidth < row.scrollWidth - 1);
  const syncChipRow = () => {
    // The padding is room for the shadows on the phone row, so it is not part of the row's height.
    const s = getComputedStyle(row);
    const h = row.getBoundingClientRect().height - parseFloat(s.paddingTop) - parseFloat(s.paddingBottom);
    root.style.setProperty('--top-chips', `calc(var(--top-free) + ${Math.round(h) + 8}px)`);
    fade();
  };
  // The chips too: a longer count widens one chip and leaves the row's own box alone.
  const watch = new ResizeObserver(syncChipRow);
  for (const box of [row, ...row.querySelectorAll('.chip')]) watch.observe(box);
  row.addEventListener('scroll', fade, { passive: true });
  syncChipRow();
}
/* **Below 600px the zoom control stands on the scale's own line, and that edge is MEASURED too.** A
   reader asked for one line under both on 2026-09-15. The scale sits on the credit, and the credit
   takes one, two or three lines with the window width. So no literal holds that edge: 40px matched
   a two-line credit and stood 14px above a one-line one.
   `--foot-lift` is the distance from the map's bottom edge to the foot of the scale, or to the foot
   of the credit where no scale draws. css/map.css reads it below 600px alone. Above that width the
   scale and the credit share one line, and the credit runs on under the zoom column there.
   **`#mapfoot` is the box to observe.** A wrap in the credit and a scale that appears or leaves
   both change its height. The map's bottom edge and the column's bottom edge move together. */
{
  const foot = el('mapfoot'), root = document.documentElement;
  const syncFoot = () => {
    const lg = el('legend').getBoundingClientRect();
    const base = lg.height ? lg : el('credit').getBoundingClientRect();
    root.style.setProperty('--foot-lift',
      `${Math.round(el('map').getBoundingClientRect().bottom - base.bottom)}px`);
  };
  new ResizeObserver(syncFoot).observe(foot);
  syncFoot();
}

/* The chip's own escape hatch: whoever is looking at a fake flood may not be whoever switched it on,
   and hunting through a pane to stop it is a poor way to find that out.
   **Bound directly, because `#testChip` is static markup now.** It was `#testOff` inside a badge
   `js/test.js` inserted, so the handler had to be delegated from `#pills`: binding a button that
   does not exist on landing threw at module scope and stopped `js/ui.js`, which `js/app.js` imports
   statically, so the whole app failed to start. The chip is in `index.html`, so that trap is gone. */
el('testChip').onclick = () => {
  el('testMode').checked = false;
  el('testMode').onchange();
};

// --- all-stations table ------------------------------------------------------------------------

const dataBox = el('dataBox');
/* The dialog opens first and the module follows. A reader who pressed a button gets a response at
   once, and the skeleton stands in the box until the rows arrive. */
const openTable = async () => {
  closeSide();
  // A retry after a failed open must not still carry the last failure's banner over the fresh rows.
  dataBox.classList.remove('loadfail');
  dataBox.showModal();
  sync();
  /* railSync() reads which dialog is open, so it must run after showModal() opens this one.
     Nothing else needs to race it any more. Whichever writer runs last reads the same live DOM. */
  railSync();
  // Not below 600px: focus opens the phone keyboard over half the table the reader asked to see.
  if (matchMedia('(min-width: 601px)').matches) el('dataFind').focus();
  try {
    await lazy(() => withTable(m => m.dataTable()), dataBox);
  } catch {
    el('dataFind').blur();
    dataBox.classList.add('loadfail');
  }
};
dataBox.addEventListener('close', railSync);
dataBox.onclick = e => { if (e.target === dataBox) dataBox.close(); };
/* A wrapper, not the function itself. `dataTable` is no longer a static binding, so there is
   nothing to assign here. The dialog cannot be open unless its opener already imported the module,
   so this resolves from the module map with no request on every keystroke after the first.
   `ignoreImportFail`, not a blanket `.catch(() => {})`: a keystroke has no surface to report a
   failure on, but a real bug inside `dataTable()` still has to surface rather than vanish. */
el('dataFind').oninput = () => withTable(m => m.dataTable()).catch(ignoreImportFail);

// --- all cameras ---------------------------------------------------------------------------

const camBox = el('camBox');
/* Same shape as the table opener above: the dialog opens first and js/wall.js follows. */
const openWall = async () => {
  closeSide();
  el('camFind').value = '';
  // Same reset as the table opener above: a retry must not carry the last failure's banner forward.
  camBox.classList.remove('loadfail');
  camBox.showModal();
  sync();
  // Same as the table opener above: railSync() must run after showModal() opens this dialog.
  railSync();
  try {
    await lazy(() => withWall(m => m.open()), camBox);
  } catch {
    camBox.classList.add('loadfail');
  }
};
camBox.addEventListener('close', railSync);
camBox.onclick = e => { if (e.target === camBox) camBox.close(); };
/* Nothing ticks behind a closed dialog, and nothing holds 91 decoded frames after the reader has
   gone. `onclose` catches Esc, the ×, and the backdrop click above, which is every way out.
   Routed through the same `withWall` promise the opener uses, so an open and a close registered
   before the module lands keep their order — a bare `import().then()` here raced the opener and
   could run close() before open(), leaving a stray timer and observer behind a shut dialog.
   `ignoreImportFail`, not a blanket `.catch(() => {})`: the dialog is already gone by the time this
   runs, so an import failing has nowhere to report — but a real bug thrown inside `m.close()` is a
   bug in the clip teardown, not a network hiccup, and must not vanish with it. */
camBox.onclose = () => withWall(m => m.close()).catch(ignoreImportFail);
/* One delegated listener. 91 listeners for one behavior is the thing delegation exists to stop.
   Read the id before closing, though not because close() empties the grid before the next line
   runs: HTMLDialogElement.close() clears `open` synchronously but only queues a task to fire the
   `close` event, so wall.close() — bound to that event in camBox.onclose — has not run yet, and
   this handler has no await for that queued task to land ahead of anyway. The order costs nothing,
   and it means this handler never has to reason about whether some later change ties the grid's
   teardown to something less deferred than an event a queued task fires. */
/* **A tile opens the lightbox straight away, over the wall**, on the repository owner's instruction
   of 2026-10-14. It jumped to the camera on the map before. The lightbox's back arrow returns to the
   wall. `data-lap` rides every tile, so a camera with no coordinate opens too: the jump to the Gulf
   of Guinea was the only reason that tile refused a press. */
el('camGrid').onclick = e => {
  const t = e.target.closest('[data-lap]');
  const s = t && byId(`camera-${t.dataset.lap}`);
  if (s) openLightbox(camSrc(s), s.name, s.name);
};

/* The matcher is the go-to box's, which reads `I.K.B.N.`, `IKBN` and `I K B N` as one word and
   ignores word order. The plain substring test in js/table.js does neither, and this costs nothing
   extra because both live in js/util.js now.
 *
 * A filtered tile takes `hidden` and stays in the grid. It keeps its lap, its frame list and its
 * warmed images, so clearing the box brings it back where it was. The observer needs no code for
 * it either: the browser reports a `display: none` element as not intersecting, so the tile stops
 * ticking by itself and starts again when it returns.
 *
 * The kind label is deliberately not in the haystack. Every tile is a camera, so `camera` would
 * match all 91 and answer nothing. */
function camFilter() {
  const terms = termsOf(el('camFind').value);
  let shown = 0;
  // The tiles alone. The grid also holds the crossed places that fill its last row.
  for (const t of el('camGrid').querySelectorAll('.camtile')) {
    const ok = matches(t.dataset.hay, terms);
    t.hidden = !ok;
    if (ok) shown++;
  }
  /* Same reasoning as `dataFind`'s wrapper above: the grid can only hold tiles to filter because
     js/wall.js already ran, so this resolves from the module map with no request. `ignoreImportFail`
     for the same reason as `camBox.onclose` above — a keystroke has no surface to report a failure
     on, but a real bug inside `m.count()` must still surface. */
  withWall(m => m.count(shown)).catch(ignoreImportFail);
}
el('camFind').oninput = camFilter;

/* One delegated handler for both search bars. It dispatches `input` rather than calling either
   filter directly: `dataFind` and `camFind` already have their own `oninput`, and a second caller
   is a second copy of the one that matters.
   **The button's own visibility is written from the field, never from the click.** A reader can
   also empty the field by hand, and a handler on the button alone never runs on that path. That is
   the rule this repo already states for every preference-owned control. */
const syncClear = f => {
  const b = document.querySelector(`[data-clear="${f.id}"]`);
  if (b) b.hidden = !f.value;
};
document.addEventListener('input', e => {
  if (e.target.matches('#dataFind, #camFind')) syncClear(e.target);
});
document.addEventListener('click', e => {
  const b = e.target.closest('[data-clear]');
  if (!b) return;
  const f = el(b.dataset.clear);
  f.value = '';
  f.dispatchEvent(new Event('input', { bubbles: true }));
  f.focus();
});

const phone = matchMedia('(max-width: 600px)');

// --- the ways out of the pane -------------------------------------------------------------------

/* **Escape needs no handler here any more, and the element is the reason.** `#pane` is a `<dialog>`.
   Below 600px it opens with `showModal()`, so Escape and the Android back gesture reach it natively
   as `cancel` and the element closes itself. `syncPane()` in map.js clears the body classes from the
   `close` event that follows.
   Above 600px it opens with `show()`, and a non-modal dialog does not answer Escape at all. That is
   the behaviour this app wants and used to enforce with a width test: a stray Escape must not take
   a card somebody is reading beside a live map.
   `#scrim` and the swipe went with the bottom sheet. A full-screen dialog has no outside to tap and
   no drag, and its own backdrop paints nothing. */

// --- layer chips -------------------------------------------------------------------------------

/* **Menu ROWS now, and they were chips in the drawer.** A reader moved the sensor kinds onto the map
   on 2026-08-25, and five more chips on that row would be nine chips over a map. So they are the
   rows of a menu chip, in the shape `.mi` already draws for the layer and heatmap menus.
   **A checkbox, because kinds are the one MULTI-select group here.** Every other group in the row is
   one string holding one answer. This one is a set, so `PREFS.layers` stays a map of booleans and
   the `checked` attribute is written from it at build time. That is safe where a radio's is not: the
   markup is generated from the preference on every load, so a browser has no form state to restore.
   The kind's own hue rides `--c`, which is what paints the row's leading glyph. */
for (const [k, v] of Object.entries(KINDS)) {
  el('layers').insertAdjacentHTML('beforeend',
    `<label class="mi kindrow" style="--c:${v.color}">
       <input type="checkbox" data-kind="${k}"${PREFS.layers[k] !== false ? ' checked' : ''}>
       <i class="i i-check mcheck" aria-hidden="true"></i>
       <i class="glyph i i-${v.icon}"></i><span>${v.label}</span><b data-n="${k}"></b></label>`);
}
// A full re-render, not just syncCluster: pins are built per *site* from the sensors currently
// showing on it, so switching a layer changes which sensor leads a shared mast and what its popup
// holds. Rebuilding ~430 markers is the same work the poll does every five minutes.
document.querySelectorAll('#layers input').forEach(cb => cb.onchange = () => {
  PREFS.layers[cb.dataset.kind] = cb.checked;
  cb.closest('.mi').classList.toggle('on', cb.checked);
  save();
  render();
});

/* One press for the whole set. It hides all when every kind draws, and shows all when one does not.
   `counts()` in render.js writes the boxes and the words back from the preference. */
el('kindAll').onclick = () => {
  const on = Object.keys(KINDS).some(k => PREFS.layers[k] === false);
  for (const k of Object.keys(KINDS)) PREFS.layers[k] = on;
  save();
  render();
};

// --- filters & heatmap controls ------------------------------------------------------------------

/* The two heatmaps are **one** choice, so they are stored as one preference: `'water'`, `'rain'` or
   `''` for neither. A pair of booleans can hold a state the UI can no longer represent — both on —
   and a pref saved before this change is exactly that, which is what the `??` branch migrates.
   Water is the default because it is what this page is for; rain is what you switch to in order to
   ask where the water is coming from. */
PREFS.heatLayer ??= PREFS.rainHeat ? 'rain' : PREFS.heat === false ? '' : 'water';
delete PREFS.heat; delete PREFS.rainHeat;   // dropped from the blob on the next save()

/* The two pin filters are one choice too, and for the same reason: `'fav'`, `'alert'` or `''`. A
   blob saved before this change can hold both booleans true, which is a state the panel cannot
   draw. Favorites wins that migration because it is the narrower set and the one a reader picks
   deliberately, station by station. Nothing writes these boxes here — syncPins() in render.js does
   it, off the preference, on every render. */
PREFS.pinFilter ??= PREFS.favOnly ? 'fav' : PREFS.risingOnly ? 'alert' : '';
delete PREFS.favOnly; delete PREFS.risingOnly;

/* The two map layers are one choice, and **exactly one of them is on at every moment**. Weather
   emptied the map of stations long before the panel said so, and a pair of booleans could hold both
   on — a state neither the map nor the panel can draw.
   `''` is not a value. A map with neither layer is a basemap with no answer on it, and nothing is
   worth reaching that state by accident. The chips are radios for the same reason: clicking a
   member of a radio group cannot clear it.
   So an old blob resolves to weather only if it was inside weather mode, and to stations otherwise
   — including the `stations: false` case, which was the reachable empty map. **Stations is also the
   landing default**, through the same expression, because it is what this page is for. */
PREFS.mapLayer = PREFS.mapLayer === 'weather' || PREFS.wx ? 'weather' : 'stations';
delete PREFS.wx; delete PREFS.stations;
// Before the first payload, not after it: render() is a whole poll away, and until it ran the map
// carried the water layer and the legend carried both ramps whatever the pref said. This is also
// what puts the two chips and the section summary on the pref — see syncHeat() in heat.js.
syncHeat();

/* The ON ALERT pill that stood here left on 2026-10-14. The chip row is the standing indication: the
   chip lights while the filter holds and a second press clears it. */

/* **A selected filter chip clears itself on a second press, which is M3's own behaviour.** The pin
   filter has two chips and no `All`, so `''` is the state with neither on. A radio cannot be
   unchecked by pressing it, and it fires no `change` when it is already the checked one. So the
   press is caught before the browser acts on it: a `click` on a chip already holding the preference
   clears the pair, writes the preference and repaints.
   **The test reads the PREFERENCE, never `e.target.checked`.** A browser sets `checked` as part of
   the click's own activation behaviour, BEFORE the event is dispatched. So a radio reads `true`
   inside this handler on a first press as well as a second, and a `checked` test cleared the filter
   the moment a reader turned it on. `PREFS.pinFilter` still holds the old value here, because
   `change` runs after this, so the two presses are told apart with no flag and no second listener.
   **`click` and not `change`.** The event the browser sends for an already-checked radio is a click
   and nothing else. A `change` handler never runs, which is why this cannot live in the one below.
   The heatmap group keeps its `Off` chip, so nothing there needs this. */
for (const id of ['favOnly', 'risingOnly']) el(id).addEventListener('click', e => {
  if (PREFS.pinFilter !== e.target.value) return;
  /* **No `preventDefault()` here, and that is the whole of the repair.** A browser sets the radio's
     checkedness as PRE-click activation, dispatches the click, and on a cancelled click restores the
     value it had BEFORE. That value is checked, so cancelling the event put the chip straight back
     on and undid the line under it. Nothing needs cancelling: the radio was already the checked one,
     so the browser's own activation changes nothing and fires no `change`. */
  e.target.checked = false;
  PREFS.pinFilter = '';
  save();
  applyFilter();
});

el('heatOff').onchange = el('heat').onchange = el('rainHeat').onchange =
  el('favOnly').onchange = el('risingOnly').onchange =
  el('stations').onchange = e => {
  /* One heatmap at a time, and one pin filter at a time. Stacked, two heat layers are two answers
     to two questions in one picture — and worse, leaflet.heat accumulates alpha across layers, so
     overlapping blobs blend into a colour that belongs to neither scale.
     **Each group is one M3 single-select segmented button now, so both-on is unrepresentable.** The
     pairs were checkboxes, because a radio group cannot be cleared and "neither" had to stay
     reachable. A segmented button states "neither" as a segment — `Off` and `All` — so the group
     holds the same three values the preference always held, and the browser keeps it exclusive.
     Two repairs were tried inside this handler before that and both failed, because the handler is
     not the only writer of a control and never was. There is nothing left here to get wrong: the
     radio carries its preference value in `value`, so this reads the string off the box that fired
     and compares no ids. syncHeat() and syncPins() write the boxes back from the preference. */
  if (e.target.name === 'heatlayer') PREFS.heatLayer = e.target.value;
  if (e.target.name === 'pinfilter') PREFS.pinFilter = e.target.value;

  /* The station layer. A radio only fires `change` when it becomes the checked one, so there is no
     "unchecked" case to write here and no way for a reader to reach a map with no layer at all.
     Nothing under Stations is cleared with it — those chips leave the map with the layer and every
     preference in it stands, so coming back to Stations restores the view that was there before.
     Weather is NOT handled here. It has its own handler below, because turning it on has to await a
     deferred module and roll back when that import fails. */
  if (e.target === el('stations')) PREFS.mapLayer = 'stations';
  syncHeat();
  save();
  /* Nothing on this handler closes the drawer any more. Every control here is a chip on the map,
     where there is no drawer over the result of the press. The argument for closing it was that at
     phone width the drawer IS the screen, so a filter whose effect you cannot see is one you have
     to close the drawer to judge. These are not behind it now. */
  applyFilter();
  // A filter turning on frames what it kept, so the reader sees every favorite or alert at once.
  if (e.target.name === 'pinfilter' && PREFS.pinFilter) fitMarks();
};

/* The weather mode toggle. The pref is written first and the module reads it, so the box can never
   be the source of truth. This is the rule syncHeat() and syncWx() both state.
   A failed import puts the pref back and writes the hint on the chip. It is the same shape the
   test toggle and the two dialogs already use. lazy() rethrows on purpose, because it does not
   know which surface a caller owns, and this one owns #wxHint. */
el('wxLayer').onchange = async e => {
  /* One choice with the station layer, so picking weather takes the map from the stations by writing
     the same string. A radio fires only on the way in, so this handler never has to answer "off".
     The way out is the Stations radio, and the rollback below. */
  PREFS.mapLayer = 'weather';
  save();
  el('wxHint').textContent = '';
  try {
    const m = await lazy(() => import('./wx.js'), e.target.closest('label'));
    await m.tick();
  } catch {
    PREFS.mapLayer = 'stations';
    save();
    e.target.checked = false;
    el('wxHint').textContent = 'could not load';
  }
  syncHeat();
  render();
  // The open card follows the layer. See carry() below for why it runs here and not in a listener.
  // Guarded on the preference, because the catch above rolls it back and a card must not be closed
  // by a switch that did not take.
  if (PREFS.mapLayer === 'weather') await carry();
};

/* **Changing the layer carries the card across, and this reverses the rule that stood here.**
   That rule closed the card, on the argument that a switch takes the thing the card describes off
   the map. The premise held and the conclusion did not. Both layers answer about one place. So a
   reader looking at Kajang who presses Weather is asking for the weather at Kajang, and closing the
   card answers by taking the place away too.
   Three occupants and three answers. A station card hands over to the nowcast point it already
   named, and a weather card hands back to the nearest station. `carry()` in wx.js holds both
   directions, because it is the module that holds the points. The location card is `showHere()`'s
   own, which already builds one form per layer. The alert list is the one that still closes: it is
   a directory of stations, and a weather map has no answer to carry it to.
   With no answer at all the card closes, which is the old rule kept for the case it was right
   about. That covers a station with no `met`, a point with no station in the payload, and a failed
   import.
   **One function, two call sites, and the reason is `pts`.** The weather direction cannot answer
   until `?wx=1` has landed, so it runs at the tail of `wxLayer`'s own handler, after the `tick()`
   that handler already awaits. The Stations direction is reached from weather mode, where the
   points are already in hand, so a listener beside the radio is enough. */
async function carry() {
  const key = side.key;
  if (!key) return;
  if (key === '@here') return showHere();
  if (key === '@alerts') return closeSide();
  try { if (!(await import('./wx.js')).carry(key)) closeSide(); }
  catch { closeSide(); }
}
el('stations').addEventListener('change', carry);

// Every chip on the map calls this: drop the jump override, then redraw.
function applyFilter() {
  state.pinned = null;      // touching the filters means you meant them — drop any jump override
  render(); alerts();
}

// --- ignored sensors -------------------------------------------------------------------------------
// The Details button in a station card adds one; this panel is the only way back. render.js draws the list.

function setIgnored(ids) {
  PREFS.ignored = [...ids];
  /* A starred sensor cannot also be a silenced one. Ignoring drops it from the favorites, and
     favoriting drops it from the ignored, so neither control can be left pointing at a sensor the
     other one owns. */
  PREFS.favs = (PREFS.favs || []).filter(id => !ids.has(id));
  save();
  // A jump-pinned station outranks every filter, including this one — so drop the pin, or ignoring
  // the very station you just jumped to would leave it on the map.
  state.pinned = null;
  render(); alerts(); ticker();
}

/* The mirror. It does **not** call `ticker()`, and that is the whole difference between the two:
   ignoring changes what alerts you, and starring changes only the order things are listed in. If a
   later change makes this line need `ticker()`, that is an alert-design decision and it goes through
   the standard in docs/FEATURES.md first. */
function setFavs(ids) {
  PREFS.favs = [...ids];
  PREFS.ignored = (PREFS.ignored || []).filter(id => !ids.has(id));
  save();
  state.pinned = null;
  render(); alerts();
}

// Delegated: the Details menu is rebuilt with its station card on every poll, so there is nothing stable to bind.
document.addEventListener('click', e => {
  const id = e.target.closest('[data-ignore]')?.dataset.ignore;
  if (!id) return;
  setIgnored(ignoredIds().add(id));
  // Close the card, not just the menu: the sensor it was describing has just been taken off the map.
  closeSide();
});

/* One handler for both controls. A mast's star sends every id it stands for, comma separated; a
   sensor's menu item sends one. The rule is the same either way: full means remove, anything less
   than full means add. That is what makes the mast star read filled only when every sensor there is
   starred, and what makes one press act on all of them.
   Delegated, because both controls are rebuilt with the station card on every poll. */
document.addEventListener('click', e => {
  const b = e.target.closest('[data-fav]');
  if (!b) return;
  const list = b.dataset.fav.split(',');
  const ids = favIds();
  const full = list.every(id => ids.has(id));
  for (const id of list) full ? ids.delete(id) : ids.add(id);
  /* The sensor's star lives inside its own ⋮ menu — a `popover` — and `setFavs()` calls `render()`,
     which rebuilds the open card by replacing #sideBody wholesale (see openSide() in map.js). That
     destroys the open popover along with everything else on the card and mints a fresh, closed one
     with the same id. Left alone, the reader never sees the label flip to "Remove from favorites" —
     the confirmation the copy promises, and the reason this is a menu item rather than a bare icon —
     and focus falls back to <body> because the element it was on no longer exists.
     So the menu's id is captured before the rebuild, since the node itself will not survive it, and
     reopened by id afterward. The mast star has no popover ancestor: `closest('[popover]')` is null
     there, `menuId` stays undefined, and everything past the early return is skipped — the mast case
     was already fine, because that button lives directly on the card and needs no menu to reopen.
     Two guards past that. The element `menuId` names may not exist — render() only rebuilds a card
     that is actually open, and a poll landing in between could have moved the reader elsewhere — so
     this reads it back with getElementById() and does nothing on a miss rather than assume it is
     still there. And `showPopover()` throws on an already-open popover, so `:popover-open` is checked
     first; nothing here expects that to be true, since a fresh element parses as closed, but it costs
     one comparison to not have to find out by triggering an exception.
     The card itself is deliberately left alone by this whole handler — starring changes nothing on
     screen, so there is nothing to close. That is the opposite of the ignore handler just above,
     which deliberately calls closeSide(): ignoring removes the very sensor the card is describing, so
     the card is closed because what it was showing is gone.
     `showPopover()` called from script does not move focus by itself — only a popover opened by its
     own declarative invoker does that (and then only onto an `autofocus` descendant, which this menu
     has none of) — so the button just pressed is refocused by hand too, queried out of the reopened
     `menu` rather than the detached one this handler started with.
     Two paths past setFavs(), not one. render() rebuilds #sideBody wholesale for an ordinary station
     card, which destroys the open popover and mints a fresh, closed one with the same id — that is
     the reopen branch below. But render() deliberately skips every `@`-keyed card (`@here`; see
     openSide() in map.js), so there the menu this click is inside is never destroyed: it is still
     open, `:popover-open` is still true, and nothing above has touched its label or its heart. Left
     alone, a reader who favorites a sensor from "You are here" sees no confirmation at all — the menu
     item still reads "Add to favorites" beside a hollow grey heart after the press. So the still-open
     case gets its own branch: patch the glyph and the label in place, since no rebuild is coming to
     do it for us.
     The glyph swaps class as well as colour, because the heart carries the state in its fill: hollow
     for no, solid for yes. Colour alone would leave a solid heart sitting there through both. */
  const menuId = b.closest('[popover]')?.id;
  setFavs(ids);
  if (!menuId) return;
  const menu = document.getElementById(menuId);
  if (!menu) return;
  if (menu.matches(':popover-open')) {
    const item = menu.querySelector('[data-fav]');
    // The same rule the press itself used: a mast's row carries every sensor's id, and it reads as
    // set only when all of them are. `ids.has()` on the raw attribute asks whether one station is
    // called "a,b,c" and answers no forever.
    const on = item && item.dataset.fav.split(',').every(id => ids.has(id));
    const heart = item?.querySelector('.i-favorite, .i-favorite_outline');
    if (heart) {
      heart.className = `i i-favorite${on ? '' : '_outline'}`;
      heart.style.color = on ? 'var(--fav)' : 'var(--muted)';
    }
    const label = item?.querySelector('span');
    if (label) label.textContent = on ? 'Remove from favorites' : 'Add to favorites';
  } else {
    menu.showPopover();
    menu.querySelector('[data-fav]')?.focus();
  }
});

/* A faulty-signal row takes the reader to the sensor. The pane closes first, the way the table does
   before it flies the map: Settings is a modal dialog, and the station card behind it cannot be
   seen or reached while it holds the top layer. */
el('faultyList').onclick = e => {
  const s = byId(e.target.closest('[data-fgo]')?.dataset.fgo);
  if (!s) return;
  settingsBox.close();
  flashTo(s);
};

el('ignoredList').onclick = e => {
  const id = e.target.closest('[data-unignore]')?.dataset.unignore;
  if (!id) return;
  const ids = ignoredIds();
  ids.delete(id);
  setIgnored(ids);
};
/* **Clearing the whole list confirms. Removing one row does not.** A row states one sensor's name
   and its own control sits beside it, so a mis-tap costs one star and the row says which. This
   button empties a list a reader built one sensor at a time, and nothing on screen names what it
   took. See `ask()` further up this file. */
el('ignoredClear').onclick = () => ask(
  'Stop ignoring every sensor?',
  'Every sensor on this list will alert again. The list cannot be restored.',
  'Stop ignoring',
  () => setIgnored(new Set()));

el('favList').onclick = e => {
  const id = e.target.closest('[data-unfav]')?.dataset.unfav;
  if (!id) return;
  const ids = favIds();
  ids.delete(id);
  setFavs(ids);
};
// The same rule the ignored list states above: the whole list confirms, one row does not.
el('favClear').onclick = () => ask(
  'Remove every favorite?',
  'This empties the list. The starred sensors stay on the map as ordinary pins.',
  'Remove',
  () => setFavs(new Set()));

/* Placement for the Details menu, by hand — CSS anchor positioning is Chromium-only, exactly as in the
   table's hover panels. `toggle` does not bubble, hence the capture phase. */
document.addEventListener('toggle', e => {
  const box = e.target;
  if (e.newState !== 'open' || !box.classList?.contains('menu')) return;
  /* **Take the invoker that has a BOX, never the first in document order.** A hidden box measures
     zero, and a menu placed against a rectangle of zeros lands in the top-left corner of the window.
     That happened while the layers control had two invokers, one per breakpoint. Every menu here has
     one invoker today, so this answers the same element it always did. */
  const btn = [...document.querySelectorAll(`[popovertarget="${box.id}"]`)]
    .find(b => b.getClientRects().length);
  if (!btn) return;
  const r = btn.getBoundingClientRect();
  /* Away from the nearest edge, which is what every menu does. A button in the left half aligns its
     menu's LEFT edge to its own, and one in the right half aligns the right edges. Right was the
     only rule here, because every caller was the ⋮ on a station card and `#side` is on the right.
     The layer chips sit on the map's leading edge, and a right-aligned menu there grows leftward
     off the map. The clamps below still keep the whole box on screen either way. */
  const wantLeft = r.left < innerWidth / 2 ? r.left : r.right - box.offsetWidth;
  box.style.left = `${Math.max(8,
    Math.min(wantLeft, innerWidth - box.offsetWidth - 8))}px`;
  /* Away from the nearest edge again, on the other axis. A button in the top half opens downward
     and one in the bottom half opens upward, then the clamp keeps the whole box on screen.
     **This is a position test, never a space test, and that distinction is the whole entry.** It
     used to flip above the button when the space BELOW ran short, and a phone has short space below
     almost everywhere. The ⋮ on a station card sits near the top of `#side`, so that flip put the
     menu above the top edge of the screen, where a reader could not reach it. A button in the
     bottom half always has more than half a viewport above it, so this rule cannot repeat that.
     A control near the bottom edge is what needs it, and a menu opened downward from there is
     clamped up over the button it came from.

     **The edge it opens FROM is the edge it is anchored BY, and that is not tidiness.** A menu whose
     contents can change height while it is open drifts away from its button if the far edge is the
     fixed one. A menu that changes height on a press, pinned by `top`, leaves its bottom edge
     sliding up the screen away from the button that opened it. Pinned by `bottom` it grows and shrinks upward instead, and the two stay together
     with no observer and no second placement pass.
     Both are cleared each time, because the same box can be placed either way over its life. */
  const up = r.top > innerHeight / 2;
  const h = box.offsetHeight;
  box.style.top = box.style.bottom = '';
  if (up) {
    box.style.bottom = `${Math.max(8,
      Math.min(innerHeight - r.top + 4, innerHeight - h - 8))}px`;
  } else {
    box.style.top = `${Math.max(8, Math.min(r.bottom + 4, innerHeight - h - 8))}px`;
  }
}, true);

// --- alert list ------------------------------------------------------------------------------
// Nothing more than a disclosure now — the list lives in #side and alerts.js owns both ends of it.
// No open/closed preference either: the panel is not permanent furniture any more, so there is no
// state to remember between visits, and nothing covers a third of a phone screen until asked.

// --- tap-to-open popovers (touch has no hover) -----------------------------------------------------

/* The room between the chip row and the map's foot, which holds the legend, less the panel's own 8px
   gap and 8px of air. It is measured on each open, because both boxes change height. */
function fitTip(info) {
  const room = el('mapfoot').getBoundingClientRect().top - el('mapchips').getBoundingClientRect().bottom - 16;
  info.querySelector('.tip').style.maxHeight = `${Math.max(0, room)}px`;
}
document.querySelectorAll('.info').forEach(info => {
  for (const type of ['pointerenter', 'focusin']) info.addEventListener(type, () => fitTip(info));
  info.onclick = e => {
    e.stopPropagation();
    // A press inside the panel must not shut it.
    if (e.target.closest('.tip')) {
      const to = e.target.closest('[data-heat]')?.dataset.heat;
      if (!to) return;
      info.classList.remove('open');
      /* The heat chip's own radio, so one handler writes the preference, saves and repaints. */
      el(to).click();
      // A keyboard press loses its place when this legend section leaves, so it moves to the other.
      if (e.detail === 0) el(to === 'heat' ? 'lgWater' : 'lgRain').querySelector('.info').focus();
      return;
    }
    fitTip(info);
    info.classList.toggle('open');
  };
});
addEventListener('resize', () => document.querySelectorAll('.info.open').forEach(fitTip));
// There is no separate dot any more — see index.html. The mark itself now carries `tabindex="0"`.
// It is the same 24px target that opens the diagnostics on a tap, the same shape `.info` uses.
const netMark = document.querySelector('#brand .mark');
netMark.onclick = e => { e.stopPropagation(); netMark.classList.toggle('open'); };
// The popover is no longer inside the thing that opens it (see index.html), so it has to keep its
// own clicks off the close-everything handler below.
el('netstats').onclick = e => e.stopPropagation();
document.addEventListener('click', () => {
  netMark.classList.remove('open');
  document.querySelectorAll('.info.open').forEach(i => i.classList.remove('open'));
});

/* --- the navigation rail ------------------------------------------------------------------------
   **One heading, two homes.** `#brand` is written into `<header>`, which is where a phone keeps it:
   there is no rail under 600px to put it in. Above that width the rail runs the full height on the
   leading edge and the bar is the ticker's strip, so the brand belongs in the rail.
   A second copy in the markup is a second `<h1>` for a screen reader to read, and a CSS move is not
   a thing CSS can do. So one node moves, on the breakpoint.
   `#netstats` does NOT move. It is positioned against the window at both widths, and chrome.css
   carries the two placements. Moving it would put a 236px popover inside a 96px box that clips. */
{
  const wide = matchMedia('(min-width: 601px)');
  const brand = el('brand'), slot = document.querySelector('#rail .railbrand'),
        bar = document.querySelector('header'), find = el('findpane'), paneEl = el('pane'),
        railFindBtn = el('railFind');
  /* Before the ticker, or the brand lands after it in the bar. `prepend` states that rather than
     leaving it to whatever the last mover did.
     **The search moves the other way.** It is written outside the pane, because a closed `<dialog>`
     is `display: none` and the docked card above 600px cannot draw inside one. So the phone is the
     case that needs the move, and `#pane` is where it goes.
     **Moving a node blurs its focused descendant, in every engine.** `#brand` holds nothing
     focusable, so only `find`'s move needs the guard `syncPane()` already states for the pane
     itself: capture `document.activeElement` before the move, and restore it after. Without this a
     reader typing in `#goto`, or arrowing through `#gotoHits`, loses the field on a tablet rotate or
     a window dragged across 600px.
     **`aria-controls` follows the box too.** `#railFind` names `#pane` in the markup, which is right
     below 600px: pressing it opens that dialog, and `#findpane` sits inside it. Above 600px the
     search never opens `#pane` at all — it floats as its own card — so the button has to name
     `#findpane` there instead, or a screen reader is told it expands a dialog that never moves. */
  const place = () => {
    const focused = document.activeElement, keepFocus = focused && find.contains(focused);
    (wide.matches ? slot : bar).prepend(brand);
    (wide.matches ? document.body : paneEl).append(find);
    /* **The theme switch does NOT move any more.** It travelled into the app bar's trailing group
       below 600px, because the rail is `display: none` there and a phone otherwise carried no theme
       control at all. The picker is three rows in Settings from 2026-08-25, so a phone has one, and
       the switch stays in the rail. `#brand` and `#findpane` are the two nodes left with two homes. */
    if (keepFocus) focused.focus({ preventScroll: true });
    railFindBtn.setAttribute('aria-controls', wide.matches ? 'findpane' : 'pane');
  };
  place();
  wide.addEventListener('change', place);
  /* **This runs after js/map.js's `narrow` listener on the same crossing — see that file's own note
     beside `narrow.addEventListener`.** Losing that order would move `#findpane` out of `#pane`
     while `showModal()` still held the dialog open. */

  /* **The width is a preference, because it is a setting and not a state of the data.** It rides
     the same blob every other setting does, and `syncRail()` writes the control from it rather than
     the reverse — the rule `syncHeat()` states for every preference-owned control in this app.
     The class goes on the BODY and the width is read off `:root:has(body.railopen)`. See the
     comment on that rule for why the token cannot be declared on the body itself.
     No `??=` default here: `syncRail()` already reads it through `!!PREFS.railOpen`, so an unset
     value already coerces to shut. A default assigned above that read changes nothing it sees. */
  const toggle = el('railToggle');
  const syncRail = () => {
    const open = !!PREFS.railOpen;
    document.body.classList.toggle('railopen', open);
    toggle.setAttribute('aria-expanded', String(open));
    toggle.setAttribute('aria-label', open ? 'Collapse the navigation rail'
                                           : 'Expand the navigation rail');
  };
  syncRail();
  toggle.onclick = () => { PREFS.railOpen = !PREFS.railOpen; save(); syncRail(); };

  /* **The ticker has to re-measure once the bar it sits in changes width, and neither a poll nor a
     `window.resize` covers this.** The rail toggle changes `header`'s own `left`, not the viewport,
     so no resize event fires. `js/ticker.js` sizes its strip off `box.clientWidth` once, when
     `ticker()` last ran, and otherwise waits for the next poll. Collapsing the rail widens the bar
     by up to 124px between polls, past the copy count the strip was built for, and shows the seam
     that module exists to hide.
     A `ResizeObserver`, not a call at this one site — the rule `js/map.js` already states for
     `#map`'s own observer. It catches every cause of the bar changing width: this toggle, and the
     600px breakpoint crossing that moves `--rail-w` between 0 and its rail value, with reduced
     motion honoured or not — a `prefers-reduced-motion` reader gets no `transitionend` to wait on
     at all, since there is no transition, and the observer does not care either way.
     **Debounced, because the observer fires roughly once a frame across the whole 300ms travel.**
     Rebuilding the ticker eighteen times over one toggle is wasted work at best and a flickering
     strip at worst. 80ms is short enough that a reader waiting on the toggle sees the strip settle
     right after the rail does, and long enough that consecutive frames of one transition collapse
     into the single call fired after the last of them.
     Guarded on `state.data.length`, the same guard `js/app.js`'s own resize handler uses: nothing
     has loaded to draw a strip from before the first poll lands. */
  let tickResize;
  new ResizeObserver(() => {
    clearTimeout(tickResize);
    tickResize = setTimeout(() => state.data.length && ticker(), 80);
  }).observe(bar);
}

// --- go to -----------------------------------------------------------------------------------
// A searchable select (select2-shaped): closed it reads as a plain select; focused it filters a
// grouped, scrollable list. Hand-rolled in ~50 lines rather than pulling in select2 — which needs
// jQuery — and rather than <datalist>, which ignores <optgroup> so it can't show the state/district
// headings and can't carry a synthetic "nearest to me" row. Matching is a plain substring over
// "name district state kind", so typing a district or a state lists it whole.

// One spelling, read twice: the row's own label, and the haystack the query is matched against
// below. `squash()` lowercases, so the matcher needs no second copy in lower case.
const NEAREST = 'Nearest station to me';
const gotoIn = el('goto'), gotoHits = el('gotoHits'), findBtn = el('railFind');
let hits = [], sel = -1;

/* The place the list is currently answering about, once the reader has picked one. Set by `pick()`,
   cleared by any edit to the box and by closing the control — a list of what is near somewhere the
   reader has typed away from is furniture with nothing under it, the same rule `expanded` follows.
   Declared here with `hits` and `sel`, above `setFind()`, rather than beside the place-lookup state
   it belongs with further down. `setFind()` clears it, and a `let` read before its own declaration
   throws rather than reading undefined — safe only while nothing calls `setFind()` during module
   evaluation, which is a promise about load order this file should not be making.
   There was a card here first: a copy of "You are here", pointed at the searched point and opened in
   `#side` under the key `@place`. It answered a question nobody asked. A reader who searches for a
   place wants the station that covers it, and the card made them read four sensor sections to reach
   the one line in each that was a jump. The stations belong in the list they were already looking
   at, where every other row already opens a station card with one press. */
let nearPlace = null;

/* The button opens the search as a pane occupant, not as a box beside it. `#findpane` is one of
   `#pane`'s two occupants — see `syncPane()` in map.js. The back arrow, Escape, picking a
   station, and a blur on the field all close it. */
function setFind(open) {
  document.body.classList.toggle('find', open);
  sync();   // below 600px the search is a view with its own address
  /* **Below 600px the search is a pane occupant, so opening it replaces the station card.**
     **Above 600px the search floats over the map instead**, on the leading edge under the app bar.
     It is not a pane occupant there, so it clears nothing and nothing clears it. A station card
     stays exactly where it was — sharing the screen with a floating box is the whole point of
     drawing one. */
  if (open && phone.matches) closeSide();
  /* `railSync()` in map.js writes the FAB's `aria-expanded`, from the body class this line just
     set. */
  /* The box is `visibility: hidden` while shut — that is what keeps it out of the tab order — and
     you cannot focus a hidden element. Reading offsetWidth forces the style flush that applies the
     class, so by the next line the box is visible and the button that had focus is `display: none`
     with focus already returned to <body>. Both have to have happened before focus(), and neither
     has when this handler is entered. Not requestAnimationFrame: its callbacks run *before* the
     frame's style recalc, so the box is still hidden there and the focus is silently dropped. */
  if (open) {
    /* Drawn here and not left to `onfocus`. Below 600px the pane opens from a `MutationObserver`, so
       the field is not on screen yet and the focus can fail. */
    search();
    gotoIn.offsetWidth;
    return gotoIn.focus();
  }
  gotoIn.value = '';
  sel = -1;
  /* The search is over, so the place question is over with it. Without this the next open would come
     back to a list of what is near a place the reader picked minutes ago, under a heading naming it,
     with an empty box above — `onfocus` calls search() and the `nearPlace` branch answers before the
     query is ever read. The pin stays on the map: it marks somewhere they asked about, and it lives
     until another place replaces it, exactly as the "you are here" pin does. */
  nearPlace = null;
  draw(false);
}
/* One back arrow, because there is one bar. The pane's own `#findHead` and its `#findClose` are
   gone: M3 gives a search view no title bar, and the search bar is its header at both widths. */
el('findBack').onclick = () => setFind(false);

/* --- one handler, two components -----------------------------------------------------------------
   The rail draws above 600px and the navigation bar below it, and only one of the two is ever on
   screen. So every destination binds one function to both controls.
   **`el(p + name)` builds `railFilters` and `navFilters` out of one string**, which is why the ids
   share a suffix. `railActive()` in js/map.js matches on that same suffix, so the two components
   cannot drift apart.
   **The guard is what lets one loop serve a document holding one component or both.** The rail is
   always in the markup and the bar is too, but a test page carrying neither still evaluates this
   module.
   **Search opens rather than toggles**, at both widths. It closes on blur, on Escape and on its own
   back arrow, which is three ways out already. A fourth on the control that opened it dismisses the
   field the moment a reader reaches back for it. */
/* **There is no `Locate` entry since 2026-09-15.** The map's zoom control carries `#locate` at every
   width, so the navigation bar lost its location item. */
/* **There is no `Filters` entry, and the panel it opened is gone.** A reader deleted `#bar` and the
   district picker inside it on 2026-08-26. */
const NAV = {
  Alerts:  toggleAlerts,
  Find:    () => setFind(true),
  Table:   openTable,
  Cams:    openWall,
};
for (const [name, fn] of Object.entries(NAV))
  for (const prefix of ['rail', 'nav']) {
    const b = el(prefix + name);
    if (b) b.onclick = fn;
  }

const nearest = () => state.hereAt && state.data.reduce((best, s) =>
  s.lat && (!best || distKm(s, state.hereAt) < distKm(best, state.hereAt)) ? s : best, null);

/* Matching ignores punctuation and word order. JPS writes the same place as `I.K.B.N.`, `IKBN` and
   `Ikbn` across its three feeds, and someone typing one of them means all three — a plain
   `includes()` found none of the others. Both sides have their punctuation stripped, so `ikbn`
   reaches `I.K.B.N.`; terms match in any order, so `lui sg` finds `KG. SG. LUI`, which the old
   substring test missed entirely.
   Squashing the haystack rather than spacing it is what makes one test enough: a term with no
   spaces that appears in the spaced text always appears in the squashed text too, so the squashed
   form is a superset and the spaced one need not be checked at all.
   Still substrings, not edit distance: `klang` must never quietly surface `Hulu Kelang`, because on
   this map those are different places — and it doesn't, since squashing removes spaces but never
   letters. No scoring either; the list is grouped under district headings, and a relevance order
   would fight the grouping rather than help it. */
const hay = s => squash(`${s.name} ${s.siteName || ''} ${s.district || ''} ${s.state || ''} ${KINDS[s.kind].label}`);

/* One row per site, the same grouping `render()` draws pins from. The list used to show one row per
   sensor, so a six-sensor mast filled six rows and one pin, and a reader comparing the two had no
   way to tell that was one place. `leads()` picks the sensor that stands for the row, and
   `siteName()` in util.js gives the row its title, the same one the card and the pin use. */
const sitesOf = list => {
  const m = new Map();
  for (const s of list) {
    const k = s.site || s.id;
    m.has(k) ? m.get(k).push(s) : m.set(k, [s]);
  }
  for (const ms of m.values()) ms.sort(leads);
  return m;
};

// A site matches when any sensor on it matches. The squashed haystacks join, so one test covers the
// whole mast — typing `camera` still finds every place that has one.
const siteHay = ms => ms.map(hay).join(' ');
const where = s => [s.district, s.state].filter(Boolean).join(', ') || 'district n/a';

// Grouped by state *and* district, because the district names alone are ambiguous: Kuala Lumpur and
// Selangor both have a Gombak.
const group = s => `${s.state || '—'} · ${s.district || 'district n/a'}`;

/* Which mast rows are open. Cleared whenever the query changes: a tree left half-open under a list
   that has been replaced is furniture with nothing under it.
   Keyed by group *and* site — not by site alone. A favorites row and a district row for one mast are
   still two rows: they occupy two different places in the list, and a reader who opens the one they
   can see has no way to know a second copy, somewhere else in the box, just opened with it. A shared
   key did exactly that: toggling the district copy spliced sensor rows into the favorites copy sitting
   above it too, growing a list the reader was not looking at and shifting every row below the one they
   actually clicked — which is the bug the chevron's index-stability fix (see rowHtml below) exists to
   avoid. Composing `g` and `key` into one string gives the favorites occurrence and the district
   occurrence independent state, so opening one never silently opens the other. */
const expanded = new Set();

/* The place lookup. Nothing leaves the browser until the reader picks the row at the foot of the
   list — Nominatim's usage policy names per-keystroke autocomplete, and an explicit row respects it
   outright.
   `gen` does not count how many lookups have started — it names *which query the list currently
   belongs to*. The first cut only bumped it inside `lookup()`, on the theory that a fetch is the
   only thing that needs invalidating. It missed the case where the reader edits the box while a
   fetch from an earlier query is still in flight: the `ask` row deliberately leaves the box open
   (see `pick()`), so there is nothing stopping a second edit before the first answer lands, and
   `oninput` cleared the *rendered* results but never touched `gen` — so a stale answer for query A
   could still pass `my === gen` and render under a box that now reads query B. Every edit has to
   invalidate an in-flight lookup as surely as starting a new one does, so `oninput` bumps `gen` too
   (see below). */
let places = [], pstate = '', gen = 0;

// Mirrors placeQuery()'s own limit in api.php. A client-side bound is a courtesy — it keeps the
// common case (a long paste) from ever leaving the browser — never the guard: the server enforces
// its own 80-character limit independently and answers a longer query with its own 400 regardless
// of what this constant says. Change one without the other and the two sides disagree about where
// the line is, which is exactly the 400-reported-as-an-outage bug this constant exists to avoid.
const PLACE_MAX = 80;

/* `p.name`, `p.detail`, the "Near …" heading a picked place sets and the echoed query below are the
   only interpolations in this file that come from outside JPS: OpenStreetMap via Nominatim is
   editable by anyone on earth, unlike the government feeds every neighboring row draws from, and a
   place named with a script payload would run in the reader's page the moment it hit `innerHTML`.
   The name survives a pick — it becomes the heading over the nearby stations — so escaping it once
   in the result row is not enough on its own. The echoed query rides along for
   the same reason — it lands in the identical `innerHTML` call — even though it is the reader's own
   typed text and the risk there is only ever self-inflicted. Scoped to these three call sites on
   purpose: sweeping every interpolation in this file is a separate change with its own review. */
const escHtml = s => String(s).replace(/[&<>"']/g,
  c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

async function lookup(q) {
  const my = ++gen;
  places = [];
  pstate = 'Searching…';
  search();
  try {
    /* One try only. Nominatim allows one request a second, and this proxy is the only thing holding
       that line. A retry would spend a second lookup on a reader who asked once. */
    const j = await askJson(`api.php?place=${encodeURIComponent(q)}`,
                            { cache: 'no-store', tries: 1, ms: 15000 });
    if (my !== gen) return;
    places = j.places || [];
    pstate = places.length ? '' : 'No place by that name in Selangor, Kuala Lumpur or Putrajaya';
  } catch (e) {
    if (my !== gen) return;
    places = [];
    /* askJson() throws on any status outside 200 to 299, so the two messages that used to read
       `r.status` read `e.status` here instead. Both name something the reader can act on. 400 is
       placeQuery() rejecting the query outright, which is a problem with what the reader typed and
       not with reaching Nominatim. Calling that "unavailable" blames this site for their input. */
    pstate = e.status === 429 ? 'Too many searches just now — try again in a moment'
      : e.status === 400 ? 'That search is too long — try a shorter place name.'
      : 'Place search is unavailable';
  }
  /* search() unshifts one row per place onto the very front of `hits` — "Results lead the list" in
     the comment above that call — which moves every row already in the list back by places.length,
     `sel` included. Left alone, `sel` still names the old numeric position, so after the shift it
     names whatever row now happens to sit there: an ordinary district row several rows past where
     the reader actually was, highlighted for no reason of their doing. The chevron handler
     (gotoHits.onmousedown) hits the same problem in the opposite direction — rowsFor() splices new
     rows in below the toggled one — and fixes it the same way: recompute the index the row of
     interest will occupy, rather than trust a number that predates the splice. Here the shift is
     uniform and known in advance, so a plain offset does the job. Guarded on `places.length` because
     an empty or failed answer pushes its message row onto the *foot* of the list instead (no shift
     at all — see rowHtml()'s note on that case), and guarded on `sel >= 0` because nothing is
     selected. */
  if (sel >= 0 && places.length) sel += places.length;
  search();
}

/* A site row, and its sensors under it when the row is open. One function, so the favorites group
   and the district groups cannot grow two different ideas of what an expanded mast looks like.
   A sensor row carries `lead`, the mast's own name, because a sensor named the same as its mast has
   nothing to add by repeating it.
   `xkey` — the composite `expanded` is keyed by — is computed once here and carried on the row object,
   so `rowHtml()` and the keyboard/mouse handlers all read the same string rather than three places
   rebuilding `${g}|${key}` and risking one of them drifting out of step with the others. */
function rowsFor(key, ms, g, sub) {
  const xkey = `${g}|${key}`;
  const out = [{ t: 'site', key, xkey, ms, g, sub }];
  if (ms.length > 1 && expanded.has(xkey))
    for (const s of ms) out.push({ t: 'sensor', s, key, g, lead: siteName(ms) });
  return out;
}

/* **What the box shows before the reader types (brand audit M6).** Favorites, then the five nearest
   stations while a fix is held, then the last five stations opened from this box. A section with
   nothing in it is left out. One station can stand in two sections, and each row carries its own
   `xkey`, so one opens without the other.
   A site is a favorite when **any** sensor on it is starred, the rule the pin badge and the map
   filter use. */
const NEAREST_N = 5, RECENT_N = 5;
function startRows(sites) {
  const all = [...sites.entries()];
  const rows = all.filter(([, ms]) => ms.some(isFav))
    .flatMap(([key, ms]) => rowsFor(key, ms, 'Favorites', where(ms[0])));

  const here = state.hereAt;
  if (here)
    rows.push(...all.map(([key, ms]) => ({ key, ms, km: distKm(here, ms[0]) }))
      .sort((a, b) => a.km - b.km).slice(0, NEAREST_N)
      .flatMap(r => rowsFor(r.key, r.ms, 'Nearest stations',
                            `${r.km.toFixed(1)} km · ${where(r.ms[0])}`)));

  // A stored key can name a site the feeds dropped. It waits, and it draws again when the site does.
  for (const key of (PREFS.recent || []).slice(0, RECENT_N)) {
    const found = all.find(([k]) => String(k) === key);
    if (found) rows.push(...rowsFor(found[0], found[1], 'Recent', where(found[1][0])));
  }

  return rows.length ? rows
    : [{ t: 'msg', text: 'Type a station, a district or a place', g: 'Search' }];
}

/* Newest first, no repeats. "Reset settings" removes the whole preference blob, this list with it. */
function remember(s) {
  const key = String(s.site || s.id);
  PREFS.recent = [key, ...(PREFS.recent || []).filter(k => k !== key)].slice(0, RECENT_N);
  save();
}

function search() {
  const terms = termsOf(gotoIn.value);
  const sites = sitesOf(state.data.filter(s => s.name && s.lat));

  /* A place has been picked, so the question has changed: not "what matches what I typed" any more
     but "what is near where I picked". Nearest first — the whole point of the group is the order —
     and bounded by `NEAR_MAX_KM`, past which a station shares no catchment with the point asked
     about and naming it would be a worse answer than naming none.
     Rows are ordinary site rows, so a mast still opens its sensors and a press still flies the map:
     one row shape, one `pick()` branch, and nothing here to keep in step with the rest of the box.
     `nearPlace.name` is the one string in this list that came from Nominatim rather than JPS, so it
     is escaped on the way into the heading — see `escHtml` above. */
  if (nearPlace) {
    const at = L.latLng(nearPlace.lat, nearPlace.lon);
    const g = `Near ${escHtml(nearPlace.name)}`;
    hits = [...sites.entries()]
      .map(([key, ms]) => ({ key, ms, km: distKm(at, ms[0]) }))
      .filter(r => r.km <= NEAR_MAX_KM)
      .sort((a, b) => a.km - b.km)
      .flatMap(r => rowsFor(r.key, r.ms, g, `${r.km.toFixed(1)} km · ${where(r.ms[0])}`));
    if (!hits.length)
      hits = [{ t: 'msg', text: `No station within ${NEAR_MAX_KM} km of that place`, g }];
    return draw(true);
  }

  if (!terms.length) { hits = startRows(sites); return draw(true); }

  // No cap: a query lists every site that matches. Rendering them is a few milliseconds per
  // keystroke, and virtualising a list nobody scrolls to the end of is not worth it.
  hits = [...sites.entries()]
    .filter(([, ms]) => matches(siteHay(ms), terms))
    // Heading first: a group is only a group if its rows are adjacent.
    .sort(([, a], [, b]) =>
      group(a[0]).localeCompare(group(b[0])) || siteName(a).localeCompare(siteName(b)))
    .flatMap(([key, ms]) => rowsFor(key, ms, group(ms[0]), ''));

  if (state.hereAt && matches(squash(NEAREST), terms))
    hits.unshift({ t: 'near', g: 'Your location' });

  /* Results lead the list, the trigger row sits at its foot. A place is what the reader asked for
     when nothing local matched, so it belongs above; the offer to go and look is the last resort and
     belongs below.
     Nothing here on the GitHub Pages build: that build serves a baked api.json and `?place=` is a
     404 against a file with no opinion, exactly as "Refresh now" is. */
  if (!STATIC) {
    if (places.length)
      hits.unshift(...places.map(p => ({ t: 'place', p, g: 'PLACES', sub: p.detail })));
    else if (pstate)
      hits.push({ t: 'msg', text: pstate, g: 'PLACES' });
    // The common case of the 80-character limit, caught here so it never reaches the server: a
    // long paste gets the same plain message the server's own 400 produces, without a round trip.
    // This is the courtesy half of the bound described on PLACE_MAX above — the server's own check
    // is what actually enforces it, including on the UTF-8 case this one does not catch.
    else if (gotoIn.value.trim().length > PLACE_MAX)
      hits.push({ t: 'msg', text: 'That search is too long — try a shorter place name.', g: 'PLACES' });
    else
      hits.push({ t: 'ask', g: 'PLACES' });
  }
  draw(true);
}

function draw(open = !gotoHits.hidden) {
  let last = null;
  gotoHits.innerHTML = hits.map((r, i) => {
    const head = r.g !== last ? `<li class="head" role="presentation">${r.g}</li>` : '';
    last = r.g;
    return head + rowHtml(r, i);
  }).join('') || '<li class="none">No station matches that</li>';
  gotoHits.hidden = !open;
  gotoIn.setAttribute('aria-expanded', open);
}

/* One row, whatever it stands for. The glyph is the mast's `layers` on a site of several sensors and
   the lead sensor's own glyph on a site of one — the same rule the pin follows, so a row and the pin
   it opens carry the same mark. */
function rowHtml(r, i) {
  const cls = i === sel ? ' class="sel" aria-selected="true"' : '';

  if (r.t === 'ask') return `<li role="option" data-i="${i}"${cls}
      ><i class="glyph i i-search" style="color:var(--accent)"></i
      ><span class="nm">Search the map for “${escHtml(gotoIn.value.trim())}”</span></li>`;

  /* Not an option and not selectable — pick() returns immediately on r.t === 'msg' — but it can
     still be the row `sel` is sitting on: the arrow keys walk every index in `hits` including this
     one, and Enter on the trigger row calls lookup(), which rebuilds `hits` with a "Searching…" row
     at the very index the trigger row just occupied, without sel ever moving off it. Dropping the
     `.sel` class here (the original bug) made the highlight vanish in both cases with no row on
     screen marked current. Showing it instead — without `role="option"`/`aria-selected`, since this
     is still not a real option — costs one class and keeps "where the keyboard is" visible even on a
     row that answers nothing back to Enter. */
  if (r.t === 'msg') return `<li class="none${i === sel ? ' sel' : ''}">${r.text}</li>`;

  if (r.t === 'place') return `<li role="option" data-i="${i}"${cls}
      ><i class="glyph i i-place" style="color:var(--accent)"></i
      ><span class="nm">${escHtml(r.p.name)}${
        r.sub ? `<br><small class="muted">${escHtml(r.sub)}</small>` : ''}</span></li>`;

  if (r.t === 'near') return `<li role="option" data-i="${i}"${cls}
      ><i class="glyph i i-my_location" style="color:var(--accent)"></i
      ><span class="nm">${NEAREST}</span></li>`;

  /* A sensor inside an open mast. Its own glyph and its own kind, because "which of the six" is the
     only question this row exists to answer. */
  if (r.t === 'sensor') {
    const k = KINDS[r.s.kind];
    return `<li role="option" data-i="${i}" class="sub${i === sel ? ' sel' : ''}"${
        i === sel ? ' aria-selected="true"' : ''}
      ><i class="glyph i i-${k.icon}" style="color:${k.color}"></i
      ><span class="nm">${k.one || k.label}${
        r.s.name !== r.lead ? `<br><small class="muted">${r.s.name}</small>` : ''
      }</span>${isFav(r.s) ? '<i class="i i-favorite fvm" role="img" aria-label="Favorite"></i>' : ''}</li>`;
  }

  const lead = r.ms[0], n = r.ms.length;
  const icon = n > 1 ? MAST.icon : KINDS[lead.kind].icon;
  const tint = n > 1 ? MAST.color : KINDS[lead.kind].color;
  const open = expanded.has(r.xkey);
  return `<li role="option" data-i="${i}"${cls}
      ><i class="glyph i i-${icon}" style="color:${tint}"></i
      ><span class="nm">${siteName(r.ms)}${
        r.sub ? `<small class="subtitle">${r.sub}</small>` : ''}</span>${
      r.ms.some(isFav) ? '<i class="i i-favorite fvm" role="img" aria-label="Favorite"></i>' : ''}${
      /* No sensor count on the row. The mast glyph on the left already says this is a stack, the
         chevron on the right says it opens, and opening it lists the sensors themselves — which is
         the number, named. The station card dropped its own count for the same reason. */
      n > 1 ? `<button class="xp${open ? ' on' : ''}" data-x="${r.xkey}" tabindex="-1"
                aria-label="${open ? 'Hide' : 'Show'} the sensors at ${siteName(r.ms)}"
          ><i class="i i-expand_more"></i></button>` : ''}</li>`;
}

function pick(i) {
  const r = hits[i];
  if (!r) return;
  /* The trigger row is the only thing here that does not close the box: the reader is still in the
     middle of the same search, and the answer arrives into the list they are looking at. */
  if (r.t === 'ask') {
    const q = gotoIn.value.trim();
    if (q.length >= 2) lookup(q);
    return;
  }
  if (r.t === 'msg') return;
  /* A searched place is not a destination — it is a second question. So this row is the one row in
     the box that opens no card and closes nothing: it drops the accent pin, moves the map, and hands
     the list back to the reader holding the stations near that point. The station they pick next is
     what actually flies the map, through the ordinary site branch below.
     The box keeps the place name so it is plain what the list is answering. Setting `.value` from
     script fires no `input` event, so the `nearPlace` set on the line above survives the assignment
     — the very thing `oninput` exists to clear.
     `gen++` for the same reason `oninput` bumps it: the reader may have picked one result while a
     lookup for a query they were still editing was in flight, and that answer must not paint its
     rows over the list this row just built. */
  if (r.t === 'place') {
    nearPlace = { name: r.p.name, lat: r.p.lat, lon: r.p.lon };
    gotoIn.value = r.p.name;
    places = [];
    pstate = '';
    gen++;
    sel = -1;
    showPlace(L.latLng(r.p.lat, r.p.lon));
    return search();
  }
  const t = r.t === 'near' ? nearest() : r.t === 'sensor' ? r.s : r.ms[0];
  if (!t) return;
  gotoIn.blur();
  setFind(false);   // the search is over — collapse it back to the button and give the bar its room
  remember(t);
  flashTo(t);
  /* A sensor row and its mast row open the same card, because there is one card per site. So the
     sensor row says *which* sensor, by taking its block into view and marking it. flashTo() fires
     the marker's own click, which fills the panel synchronously, so the block is in the document by
     the time this line runs. */
  if (r.t !== 'sensor') return;
  const block = el('sideBody').querySelector(`[data-sensor="${t.id}"]`);
  if (!block) return;
  block.open = true;                 // a folded section cannot show the sensor the reader asked for
  block.scrollIntoView({ block: 'nearest' });
  block.classList.remove('flash');
  block.offsetWidth;                 // restart the animation if the same block is picked twice
  block.classList.add('flash');
}

/* A place result belongs to the query that fetched it. Leaving stale hits under a changed query is
   the same lie a stale reading would be — and clearing `places`/`pstate` alone is not enough: a
   fetch from the query being edited away from can still be in flight (the `ask` row leaves the box
   open on purpose), and without bumping `gen` here too, that fetch's answer would still pass
   `my === gen` in lookup() and render under a box that has since moved on to a different query. See
   the comment on `gen`'s declaration above. */
gotoIn.oninput = () => {
  sel = -1;
  expanded.clear();
  places = [];
  pstate = '';
  nearPlace = null;
  gen++;
  search();
};
gotoIn.onfocus = search;
// Clicking away closes the whole thing, not just the list. The delay lets a click on a result land
// first — that fires `mousedown` → pick(), which closes it anyway; without the wait the field would
// be gone before the click completed.
gotoIn.onblur = () => setTimeout(() => setFind(false), 150);
gotoIn.onkeydown = e => {
  const step = { ArrowDown: 1, ArrowUp: -1 }[e.key];
  if (step) sel = Math.max(0, Math.min(hits.length - 1, sel + step));
  else if (e.key === 'Enter') return pick(sel < 0 ? 0 : sel);
  else if (e.key === 'Escape') return setFind(false);
  // The standard tree keys. The up and down arrows already walk visible rows only, because the
  // sub-rows are spliced into `hits` itself and not hidden with CSS.
  else if (e.key === 'ArrowRight' || e.key === 'ArrowLeft') {
    const r = hits[sel];
    if (!r || r.t !== 'site' || r.ms.length < 2) return;
    // `r.xkey`, not `r.key` — the row on screen is one occurrence of the mast, and only that
    // occurrence's chevron may open. See the comment on `expanded` above.
    e.key === 'ArrowRight' ? expanded.add(r.xkey) : expanded.delete(r.xkey);
    e.preventDefault();
    return search();
  }
  else return;
  e.preventDefault();
  draw();
  gotoHits.querySelector('.sel')?.scrollIntoView({ block: 'nearest' });
};
gotoHits.onmousedown = e => {
  /* Keep focus in the field. `gotoIn.onblur` closes the whole control after 150 ms, so a click that
     is meant to leave the list open has to stop the blur before it starts. pick() closes the box
     itself when it means to. */
  e.preventDefault();
  const x = e.target.closest('[data-x]');
  if (x) {
    const k = x.dataset.x;
    expanded.has(k) ? expanded.delete(k) : expanded.add(k);
    /* Re-point sel at the row the reader just clicked. Its sub-rows splice in *below* it, so
       expanding a row above the selected one shifts every index below by however many sensors it
       has — the old sel number would now land on a different row. The keyboard path (ArrowRight /
       ArrowLeft) never needs this: it always toggles the row at sel itself, and that row keeps its
       own index because its children are inserted after it, not before. */
    sel = +x.closest('[data-i]').dataset.i;
    return search();
  }
  const li = e.target.closest('[data-i]');
  if (li) pick(+li.dataset.i);
};

// --- delegated jumps -------------------------------------------------------------------------------

// Popups are rebuilt on every render, so the "nearest webcam" jump is delegated rather than bound.
document.addEventListener('click', e => {
  const btn = e.target.closest('[data-cam]');
  const cam = btn && byId(btn.dataset.cam);
  if (cam) flashTo(cam);   // unhides the camera layer if it is switched off
});
// Same jump from anywhere, the alert list included — it is inside #side now, and the card it opens
// takes the panel over, which is what a phone needed the old per-row handler to arrange by hand.
document.addEventListener('click', e => {
  const node = e.target.closest('[data-go]');
  if (!node) return;
  const t = byId(node.dataset.go);
  if (t) flashTo(t);
});

// The alert list's two tabs. Delegated, because that list is rebuilt on every poll. The pane it
// switches is rebuilt by alerts.js, which owns the choice — see setAlertTab().
document.addEventListener('click', e => {
  const t = e.target.closest('.atab[data-tab]');
  if (t) setAlertTab(t.dataset.tab);
});

// --- MET warnings ------------------------------------------------------------------------------

const warnBox = el('warnBox');

// "Kuala Lumpur and Putrajaya", not "Kuala Lumpur, Putrajaya". One region reads as one region.
// Not called `list`: this file already binds that name at lines 507 and 702.
const andList = a => a.length < 2 ? (a[0] || '') : `${a.slice(0, -1).join(', ')} and ${a.at(-1)}`;

/* A MET bulletin arrives as one paragraph: a list of 20 states joined by `•`, districts in
   brackets, numbered marine items with a capitals heading, and a 12-hour clock. `warnHtml()` lays
   that out as a reader scans it. Each sentence of the shape "... over the states of A • B until T"
   becomes its lead line, one list row per area, and its end time. The areas this map covers go
   first. A sentence of any other shape prints as it came, so a new wording loses its layout and
   never its words. */
// Land names only. "Southern Straits Of Melaka" is off Johor, so a straits name is not ours.
const OURS = /selangor|kuala lumpur|putrajaya/i;
const capsCase = s => s === s.toUpperCase() ? s.charAt(0) + s.slice(1).toLowerCase() : s;
// MET writes "7:00 PM". This app prints 24-hour time.
const h24 = s => s.replace(/\b(\d{1,2}):(\d\d)\s*([AP])M\b/gi,
  (_, h, m, p) => `${String(h % 12 + (/p/i.test(p) ? 12 : 0)).padStart(2, '0')}:${m}`);
function warnHtml(text) {
  const out = [];
  // The marine banner, "SECTION A: FOR MALAYSIAN WATERS [...]", says nothing the title does not.
  const body = h24(text).replace(/^SECTION [A-Z]:[^\]]*\]\s*/i, '');
  for (const item of body.split(/\s*\b\d+\)\s+/).filter(Boolean)) {
    // A marine item opens with its own heading in capitals: "THUNDERSTORMS WARNING Thunderstorms ...".
    const head = item.match(/^((?:[A-Z][A-Z&]*\s+)+)(?=[A-Z][a-z])/);
    if (head) out.push(`<h4>${esc(capsCase(head[1].trim()))}</h4>`);
    const rest = head ? item.slice(head[0].length) : item;
    // A period after one capital is "N. Sembilan" or "W.P.", not a sentence end.
    for (const s of rest.split(/(?<=\.)(?<!\b[A-Z]\.)\s+/)) {
      const m = s.match(/^(.*?\bover the (?:states|waters) of)\s+(.+?)(?:\s+until\s+(.+?))?\.?$/i);
      if (!m) { out.push(`<p>${esc(s)}</p>`); continue; }
      const rows = m[2].split(/\s*•\s*/).map(a => {
        const [, name, colon, paren] = a.match(/^([^:(]+?)\s*(?::\s*(.+)|\((.+)\))?$/) || [, a];
        return { name, more: colon || paren, ours: OURS.test(name) };
      }).sort((a, b) => b.ours - a.ours);
      out.push(`<p>${esc(m[1])}:</p><ul class="warnareas">${rows.map(r =>
        `<li${r.ours ? ' class="here"' : ''}><b>${esc(r.name)}</b>${
          r.more ? ` <span class="muted">${esc(r.more)}</span>` : ''}</li>`).join('')}</ul>`);
      if (m[3]) out.push(`<p>Until ${esc(m[3].replace(';', ','))}.</p>`);
    }
  }
  return out.join('');
}

// One click handler for both surfaces and both kinds. A panel row and a ticker tile both carry
// data-banner, which is the kind and the index into the matching list. Neither carries data-go: a
// regional notice is not a station, and opens no card.
document.addEventListener('click', e => {
  const w = e.target.closest('[data-banner]');
  if (!w) return;
  const [kind, i] = w.dataset.banner.split(':');
  const it = (kind === 'notice' ? state.notices : state.warnings)[+i];
  if (!it) return;
  const icon = el('warnBoxIcon');
  if (kind === 'notice') {
    const t = NOTICE[it.id];
    if (!t) return;
    icon.className = 'i i-public_off';
    icon.style.color = 'var(--k-source)';
    el('warnBoxTitle').textContent = 'Service Notice';
    /* The scope sentence names what the outage actually hit, so it never claims a region that is
       still reporting. The link names the source and nothing else — see NOTICE in config.js for why
       the list of channels went. It is outbound, so the browser fetches nothing new. */
    const where = it.regions && it.regions.length
      ? `<p>The outage affects ${esc(andList(it.regions))}.</p><p>${esc(t.effect)}</p>`
      : '';
    // `late` carries no link, because its cause can be the feed or this server.
    const [label, url] = t.link || [];
    el('warnBody').innerHTML = `<h3>${esc(t.title)}</h3><p>${esc(t.text)}</p>${where}`;
    el('warnFoot').innerHTML = url
      ? `<p>Source: <a href="${esc(url)}" target="_blank" rel="noopener">${esc(label)}</a></p>` : '';
  } else {
    const b = NOTICE_KIND[it.kind] || NOTICE_KIND.weather;
    icon.className = `i i-${b.icon}`;
    icon.style.color = b.c;
    el('warnBoxTitle').textContent = b.head;
    /* The page that published this bulletin, stamped per row by `warnLink()` in sources.php. The
       label names the host, the shape the Service Notice link above uses. Test mode's fake row
       carries no link, so it prints no Source line. */
    const src = it.link
      ? `<p>Source: <a href="${esc(it.link)}" target="_blank" rel="noopener">${
          esc(new URL(it.link).hostname.replace(/^www\./, ''))}</a></p>`
      : '';
    el('warnBody').innerHTML = `<h3>${esc(capsCase(it.title))}</h3>${warnHtml(it.text)}`;
    el('warnFoot').innerHTML =
      `<p>Valid ${esc(warnWhen(it.from))} to ${esc(warnWhen(it.to))}</p>${src}`;
  }
  warnBox.showModal();
});
// Backdrop closes it, like every other dialog here. The back arrow and Esc do the rest.
warnBox.onclick = e => { if (e.target === warnBox) warnBox.close(); };

// --- lightbox --------------------------------------------------------------------------------------

// Two ways in: the still inside a popup, and the table's "show image" button, which has no <img>
// to click — it names the camera id and builds the same proxied URL.
const lightbox = el('lightbox');   // its route is registered further down, with the others
document.addEventListener('click', async e => {
  /* Resolve any click inside a `.shotwrap` to that wrapper's still. The warning glyph is a sibling
     of the img and takes its own pointer events, so a tap on it used to hit nothing at all — and on
     a phone it covered a corner of the picture it was warning about. It also needs a touch
     equivalent: the only explanation of the warning is a `title`, which no phone shows. Opening the
     lightbox is that equivalent, because the same warning is drawn there at full size.
     The table's `[data-shot]` button sits in no wrapper and keeps its own path. */
  const img = e.target.closest('img.shot')
           || e.target.closest('.shotwrap')?.querySelector('img.shot') || null;
  const btn = e.target.closest('[data-shot]');
  if (!img && !btn) return;
  e.stopPropagation();
  /* A clip frame's `src` names an archived shot, not the live picture, and the lightbox always
     opens on live. The wrapper carries `data-clip` with the camera's proxy id for exactly this:
     look the camera up and rebuild its live URL, rather than reading the clicked <img>'s current
     `src`. Only the table's "show image" button has no such wrapper, and keeps the old path. */
  const clipId = img?.closest('[data-clip]')?.dataset.clip;
  const clipCam = clipId ? byId(`camera-${clipId}`) : null;
  // The place, as the dialog's title. Both openers carry it as `data-name` rather than having this
  // strip a prefix off the alt text — "Latest still from X" is a caption, and parsing a caption back
  // into a name is a rule that breaks the day the caption is reworded.
  const alt = (img ? img.alt : btn.dataset.cap) || '';
  openLightbox(clipCam ? camSrc(clipCam) : img ? img.src : btn.dataset.shot,
    (img || btn).dataset.name || alt, alt);
});

/* Every way into the lightbox comes through here: the document listener above, and a camera wall
   tile. */
async function openLightbox(src, name, alt) {
  const full = lightbox.querySelector('.stage > img');
  // Spin until it lands. `complete` covers the popup's already-cached still, which fires no load
  // event — without that check the spinner would sit there for ever over a picture that is ready.
  lightbox.classList.add('loading');
  lightbox.classList.remove('nopic');   // never inherit the last camera's dead feed
  full.src = src;
  // `complete` is true for a cached still *and* for a cached failure, and neither fires an event —
  // so run the same handler rather than only clearing the spinner, or a dead camera would open on
  // the last camera's `.nopic` state.
  if (full.complete) full.onload();
  full.alt = alt;
  /* The camera behind this still. Read back out of the proxied URL — `?cam=<n>` is the proxy's own
     shape, and the table's "show image" button builds the same URL, so both openers are covered by
     one rule. The static build hotlinks upstream and matches nothing here, which is correct: it has
     no archive and no payload behind it either. */
  const n = /[?&]cam=(\d+)/.exec(src || '')?.[1];
  const c = n ? byId('camera-' + n) : null;
  /* Place on the first line, district and state under it — the same order and the same words the
     station card puts in its `.pophead`, because it is the same question. A JPS camera is named for
     the road or the bridge it points at ("JAMBATAN SUNGAI DAMANSARA"), which places it only for
     somebody who already knows the area. The basin is left off: the card carries it, and it answers
     a question about the river rather than about where you are looking.
     `textContent` on both, not one interpolated string. These are upstream names. */
  const head = el('lbTitle');
  head.textContent = name;
  const where = c && [c.district, c.state].filter(Boolean).join(', ');
  if (where) head.append(Object.assign(document.createElement('span'),
    { className: 'lbwhere subtitle', textContent: where }));
  lightbox.querySelector('.camwarn')?.remove();
  // `.player`, not `.stage`: on a phone the pill sits above the frame rather than in a corner of it,
  // and `.stage` is exactly the frame.
  if (c) lightbox.querySelector('.player').insertAdjacentHTML('beforeend', camWarn(c));
  /* The route names the camera by its number. The server build carries it in `?cam=`. The static
     build hotlinks the picture, so `src` holds no number, and the camera is found by its picture. A
     viewer with no camera at all still gets the bare path `/camera`, see its view below. */
  const rc = c || state.data.find(s => s.kind === 'camera' && s.image && camSrc(s) === src);   // `image` is null for a camera with no feed
  lbCam = rc ? rc.id.split('-')[1] : null;
  lightbox.showModal();
  sync();
  /* The picture opens first and the player follows. The frame is already on screen, so the reader
     sees the camera at once and the controls arrive under it.
     Two steps on purpose. The first registers the open on the shared promise, which is what keeps
     it ahead of a close registered while the module is still loading. The second gives `lazy()` the
     module promise and nothing else: openTimeline() then awaits api.php?shots= for up to 30 s, and
     holding the skeleton across that would draw it on every open instead of only the first. */
  withTimeline(m => m.openTimeline(src));
  /* `lazy()` rethrows on purpose — it does not know which surface a caller owns. This one owns
     `#tlfail`, the same line timeline.js prints when it cannot reach the archive, because the
     reader is in the same position either way: no scrubber, no compare, and a live picture that
     still works. Without this the await raised one unhandled rejection per open and said nothing.
     Cleared before every attempt, because `reset()` clears it on the path where the module loads
     and that path is exactly the one that did not run. */
  el('tlfail').hidden = true;
  try { await lazy(() => tlMod, el('lightbox')); }
  catch { el('tlfail').hidden = false; }
}
/* A dead camera stops the spinner too — a spinner that never ends reads as "still trying".
   `naturalWidth`, not which event fired: a frame that failed leaves the image at 0×0, and `.stage`
   and `.player` are shrink-to-fit around it, so the whole player folded up and took the control bar
   with it. `.nopic` states the box instead and uncovers the wall's "No picture" panel. One test both
   ways, so the panel lifts again the moment a later frame loads. */
const lbShot = lightbox.querySelector('.stage > img');
lbShot.onload = lbShot.onerror = () => {
  lightbox.classList.remove('loading');
  lightbox.classList.toggle('nopic', !lbShot.naturalWidth);
};

/* **The back arrow and Esc close the lightbox alone**, on the repository owner's instruction of
   2026-10-14, so the reader lands on the camera wall or the station panel that opened it.
   **A press on the backdrop does the same at every width.** Below 600px it used to close the opener
   too and land the reader on the map. The owner reversed that on 2026-10-15: a tap outside the
   lightbox closes the lightbox alone.
   Nothing inside needs an exemption: the old tap-anywhere overlay could not tell a dismissal from a
   scrub, and this dialog has no such overlay. */
lightbox.onclick = e => {
  if (e.target === lightbox) lightbox.close();
};
/* A wrapper, because `reset` is no longer a binding. It shares `withTimeline` with the opener, so a
   close registered while the module is still loading still runs after the open. */
lightbox.addEventListener('close', () => withTimeline(m => m.reset()));

/* --- routes --------------------------------------------------------------------------------------
   Every view that has an address, and how to open and close it. js/route.js holds the rules. The
   three that never get one are the confirm dialog, the warning dialog and the menus. Each of them
   is an answer to a question, and not a place a reader goes.
   `z` ranks the views that can be open together. The camera viewer sits over the camera wall or a
   station card, so its address is the one that shows, and `overlay` stops `apply()` from closing
   what is under it.
   Each `open` ends in a call that reaches `sync()` through the opener, and `apply()` holds `sync()`
   off while it runs. So an address that a Back press brought is never pushed a second time. */
/* A path is text that anybody can type, and `decodeURIComponent` throws on a bad escape such as
   `%E0%A4%A`. The server answers that with status 400 today, so a landing never reaches here. A
   `popstate` can, because a page script can push any path. A null is a path that names nothing. */
const dec = s => { try { return decodeURIComponent(s); } catch { return null; } };
const dialogView = (z, box, p, title, open) => view({
  z, title: () => title,
  path: () => (box.open ? p : null),
  match: q => q === p,
  open: () => { if (!box.open) open(); },
  close: () => { if (box.open) box.close(); },
});
dialogView(60, aboutBox, '/about', 'About', openAbout);
dialogView(60, helpBox, '/help', 'Help', openHelp);
dialogView(50, dataBox, '/table', 'All stations', openTable);
dialogView(50, camBox, '/cameras', 'Cameras', openWall);

/* Settings has a main page and five subpages. The slug is the address, and the page id is the
   markup's own name for the same page. */
const SET_SLUG = { setFav: 'favorites', setIgnored: 'ignored', setFaulty: 'faulty',
                   setPush: 'notifications', setReadings: 'readings' };
const setPath = () => '/settings' + (setPage in SET_SLUG ? '/' + SET_SLUG[setPage] : '');
view({
  z: 60, title: () => setTitle.textContent,
  path: () => (settingsBox.open ? setPath() : null),
  match: q => q === '/settings' || q.startsWith('/settings/'),
  open: q => {
    const page = Object.keys(SET_SLUG).find(k => '/settings/' + SET_SLUG[k] === q) || 'setMain';
    if (!settingsBox.open) openSettings();
    if (page !== setPage) showSetPage(page);
    if (page === 'setReadings') askWx();
  },
  close: () => { if (settingsBox.open) settingsBox.close(); },
});

let lbCam = null;   // the camera number in the viewer, or null when the picture has none
view({
  z: 70, overlay: true, title: () => el('lbTitle').firstChild?.textContent || 'Camera',
  /* **A viewer with no camera number still has an address.** The page showed one view and the
     address named none. A Back press then closed the wall under the viewer and left the viewer
     open over the map. That is how the GitHub Pages build behaved until 2026-11-17, because its
     picture URLs hold no number. `/camera` opens nothing on a landing and falls back to the map. */
  path: () => (lightbox.open ? (lbCam ? '/camera/' + lbCam : '/camera') : null),
  match: q => q.startsWith('/camera/'),
  open: q => {
    const s = byId('camera-' + dec(q.slice(8)));
    s ? openLightbox(camSrc(s), s.name, s.name) : navigate('/', true);
  },
  close: () => { if (lightbox.open) lightbox.close(); },
});

/* The search is a destination below 600px. Above it the search is a docked box over the map, and a
   box is not a place. */
view({
  z: 40, title: () => 'Search',
  path: () => (document.body.classList.contains('find') && phone.matches ? '/search' : null),
  match: q => q === '/search',
  open: () => setFind(true),
  close: () => setFind(false),
});

/* The pane. One view for its four occupants, and the key says which. A station key is a site key,
   and a path may name either a site key or a station id, because a notification names the station. */
const sidePath = k => k === '@alerts' ? '/alerts' : k === '@here' ? '/here'
  : k.startsWith('@wx-') ? '/weather/' + encodeURIComponent(k.slice(4))
  : '/station/' + encodeURIComponent(k);
async function openWeather(id) {
  // For this visit only. A link must not change a stored setting. See `visitLayer()` in state.js.
  if (PREFS.mapLayer !== 'weather') visitLayer('weather');
  try {
    const m = await import('./wx.js');
    /* **The points first, and the redraw after.** `tick()` numbers each call and drops the answer of
       any call that a later one has replaced. `state.rerender()` calls `tick()` too, so with the
       redraw first, this call was sometimes the replaced one. It returned with no points, and
       `openPoint()` found none and sent the reader back to the map. Run alone, this call is the
       last one and the points are in hand. The redraw then supersedes it harmlessly. */
    await m.tick();
    state.rerender();
    if (!m.openPoint(id)) navigate('/', true);
  } catch { navigate('/', true); }
}
view({
  z: 10,
  title: () => side.key === '@alerts' ? 'On alert' : el('sideTitle').textContent.trim(),
  path: () => (side.key ? sidePath(side.key) : null),
  match: q => /^\/(station|weather)\/./.test(q) || q === '/alerts' || q === '/here',
  close: closeSide,
  open: q => {
    const [, kind, raw] = q.split('/'), id = raw && dec(raw);
    if (kind === 'alerts') return toggleAlerts();
    if (id === null) return navigate('/', true);
    if (kind === 'weather') return openWeather(id);
    if (kind === 'here') {
      if (state.hereAt) return showHere();
      navigate('/', true);   // no fix to show yet, so ask for one. A fix opens the card by itself.
      return findMe(true);
    }
    const s = state.data.find(x => (x.site || x.id) === id) || byId(id);
    if (!s) return navigate('/', true);
    const key = s.site || s.id;
    if (key !== id) rewrite('/station/' + encodeURIComponent(key));   // a notification names the id
    flashTo(s);
  },
});

// --- splash ------------------------------------------------------------------------------------------

// Reconnecting retries by itself; the button is for "I fixed it, try now".
el('splashRetry').onclick = () => {
  el('splash').classList.remove('offline');
  el('splashWarn').hidden = true;
  el('splashMsg').textContent = 'Retrying…';
  load();
};
addEventListener('online', () => {
  if (!el('splash').classList.contains('gone')) el('splashRetry').onclick();
});

// --- too narrow to draw a map -------------------------------------------------------------------

/* Under NARROW_PX the reader gets a sentence instead of a keyhole. `showModal()` rather than a sheet
   with a large z-index, because a modal dialog is in the top layer and therefore covers an open
   About box, the all-stations table and the camera wall — see the popover gotcha in CLAUDE.md. It
   also makes the rest of the page inert, so nothing behind it takes a tap or a Tab.

   Nothing dismisses it except width. `cancel` fires on Escape and on the phone back gesture, and
   refusing it is what makes the block a block. The media query is live, so the box opens and closes
   itself and no resize listener has to run. */
const narrow = matchMedia(`(max-width: ${NARROW_PX - 1}px)`);
const narrowBox = el('narrowBox');
const syncNarrow = () => narrow.matches
  ? !narrowBox.open && narrowBox.showModal()
  : narrowBox.open && narrowBox.close();
narrowBox.addEventListener('cancel', e => e.preventDefault());
narrow.addEventListener('change', syncNarrow);
syncNarrow();
