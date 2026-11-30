// Entry point. Importing a module runs its wiring; this file only decides what happens on landing.
// Load order matters in one place: ./ui.js builds the layer chips that render() reads back, so it
// must be imported before the first load().

import './oops.js';   // first, and it must stay first — see the file for why
import { POLL_MS } from './config.js';
import './ui.js';
import { findMe } from './locate.js';
import { load } from './net.js';
import { PREFS } from './state.js';
import { start } from './route.js';
import './keys.js';    // last: nothing imports it, and it reads `#locate`, which locate.js builds

requestAnimationFrame(() => document.body.classList.add('ready')); // no drawer slide on first paint

/* Register the worker that makes this installable (see sw.js). Resolved against this module's own
   URL rather than passing a bare 'sw.js', so it is the root worker on both hosts — the file sits
   beside index.html, one level up from here. Failures are ignored on purpose: no worker means no
   install button and nothing else, so there is nothing to tell anyone about. */
if ('serviceWorker' in navigator) {
  const sw = navigator.serviceWorker;
  /* **A new worker that takes control reloads the page once, so a home-screen app that stays open
     picks up a deploy.** A page with no worker at load gets its first one without a reload. The
     router brings the open view back from the path. */
  let controlled = !!sw.controller, reloading = false;
  sw.addEventListener('controllerchange', () => {
    if (controlled && !reloading) { reloading = true; location.reload(); }
    controlled = true;
  });
  sw.register(new URL('../sw.js', import.meta.url)).then(reg => {
    // An app that stays open never navigates, so the browser never looks for a new worker. Ask on
    // each return to the app.
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) reg.update().catch(() => {});
    });
  }).catch(() => {});
}

findMe(false);   // locate on landing for the proximity sort, but leave the view where they left it

/* **A hidden tab polls too, since 2026-10-14, on the repository owner's request.** The rule before
   this one polled only while the tab was visible, to spare JPS. That argument did not hold. A poll
   reaches this server's 5-minute cache, never JPS, and an unchanged payload costs one 304 of about
   200 bytes. So a reader who switches back sees current readings and a current weather layer at
   once. The weather layer rides render(), so this one timer refreshes both.
   A browser can still freeze a hidden tab, and a phone always does. The listener below catches up
   on return, the moment the tab is visible again.
   **`polled` is the time of the last poll that LANDED, and it was the time of the last poll that
   STARTED.** A frozen tab runs its pending timer first on return, and that poll often fails, because
   the server cache is cold and a rebuild outlasts the 20 s budget. Stamped at the start, it made the
   catch-up below see a fresh stamp and skip, so a reader came back to old readings and an old title
   count for up to five more minutes. The catch-up also asks for 45 s, the first-load budget, so the
   rebuild finishes. Reported 2026-11-04. */
let polled = 0;
const poll = ms => load(ms).then(ok => { if (ok) polled = Date.now(); });

poll();
setInterval(() => poll(), POLL_MS);
document.addEventListener('visibilitychange', () => {
  if (!document.hidden && Date.now() - polled > POLL_MS) poll(45000);
});

/* **Each view has an address, and the router in js/route.js owns it.** A landing on `/station/wl-1`
   opens that card after the first poll, because the stations are not there before it. A reload on a
   view opens the same view again. The notification links are still `#station=<id>` and `#alerts`,
   which the server sends (pushBody() in push.php) and sw.js opens. The router turns both into
   paths, on a cold start and on `hashchange`, which a window that is already open fires. */
start();

/* A phone that has notifications on tells the server about itself once per landing, so a browser that
   lost the subscription gets a new one and the server's copy of the lists is current. */
if (PREFS.push?.on)
  document.addEventListener('poll', () => import('./push.js').then(m => m.pushSync()).catch(() => {}), { once: true });

/* **No `resize` handler, and there was one until 2026-09-15.** It ran a whole `render()` after every
   resize, because the map popup baked its width in at render time. The popup is gone, and nothing
   `render()` draws reads a width. On a phone the address bar fires `resize` as it hides, so the
   handler rebuilt every pin on a scroll. The pins, the heat layers and the ticker each follow their
   own box already. */
