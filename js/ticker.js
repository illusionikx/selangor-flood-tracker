/* The header ticker: everything on alert, scrolling continuously, centred in the app bar.
 *
 * Why a ticker at all, when the alert panel already lists these: the panel is on the map, and the
 * map is the thing you cover with a popup, a table, a drawer or a lightbox. The header is the one
 * strip that is never covered, so this is the layer that keeps saying "two rivers are at danger"
 * while you are reading something else.
 *
 * It carries no information the panel does not. That is deliberate — it is a reminder, not a
 * source, and anything only available here would be information hidden inside an animation.
 *
 * Direction is the stock-ticker convention: the strip translates left, so items enter at the right
 * edge and leave at the left, and a name is read in the same direction it is written.
 */

import { KINDS, HOTLINES, NOTICE, NOTICE_KIND } from './config.js';
import { state } from './state.js';
import { siteName, el, isHot, dkey, tier, isIgnored, esc } from './util.js';
import { flashTo } from './map.js';
import { byId } from './stations.js';
import { openAlerts } from './alerts.js';

const PX_PER_SEC = 45;   // reading pace: slow enough to finish a station name, fast enough to cycle
const FAST_FROM = 5;     // above this many alerts, wind it up — see pace()
const BY_DISTRICT = 10;  // above this many alerts, one tile per district — see the `rows` block below
const MIN_TILES = 3;     // fewest items on the strip before it is padded out by repetition
const ADVISE_EVERY = 25; // alert items between hotline reminders; under this, once per set

/* One lap has to show everything, so with a lot of alerts a fixed pace means waiting a minute to see
   whether your river is on the list. Speed scales with the count from `FAST_FROM` up.
   **Station tiles climb to 3x, and they reach it exactly at `BY_DISTRICT`.** That is 135 px/s, about
   225 words per minute at this type size, inside the 250 to 300 that studies of scrolling text call
   readable. Above `BY_DISTRICT` the strip stops listing stations, so this ramp never runs past
   its own end.
   Reaching 3x at 10 is the reason the slope is steeper than the old `n / FAST_FROM`, which gave 2x
   at 10 and had nothing left to spend. */
const pace = n => PX_PER_SEC * (1 + 2 * Math.min(1, Math.max(0, (n - FAST_FROM) / (BY_DISTRICT - FAST_FROM))));

/* District tiles each carry several numbers, so they are slower to read than a station name and
   they keep the old, gentler ramp: `n / FAST_FROM`, capped at 2x. The count is tiles on the strip. */
const paceDistricts = n => PX_PER_SEC * Math.min(2, Math.max(1, n / FAST_FROM));

// The words each tier prints on a district tile. The panel's own tags, so the two never disagree.
const TIER_WORD = { now: 'happening now', heavy: 'heavy rain', soon: 'forecast', stale: 'not current' };

/* Unfiltered by the district picker, like the toast and unlike the panel. The panel is a list you
   went looking at; this is ambient. A filter set to tidy the map is not a request to be told less
   about rivers reaching their danger mark.
   An ignored sensor is the exception, and for the same reason: that one *is* a request, made about
   that named sensor. See isIgnored() in util.js. */
export function ticker() {
  const box = el('ticker');
  const run = box.querySelector('.tk-run');
  /* Ordered by place, then by severity within a place. The panel is sorted worst-first because you
     read it deliberately, top down; the ticker is read a glance at a time, so what matters is that
     two alerts in the same district arrive together instead of forty minutes apart. Sorted, not
     grouped — no headers, no merging. Every item stays a station you can click, and the ordering
     does the work silently. */
  const hot = state.data.filter(s => isHot(s) && !isIgnored(s)).sort((a, b) =>
    (a.district || '').localeCompare(b.district || '')
    || dkey(a).localeCompare(dkey(b))
    || (b.kind === 'siren') - (a.kind === 'siren')
    || (b.ratio || 0) - (a.ratio || 0));

  /* Regional notices lead the strip, an outage ahead of a weather warning. Each tile carries the
     full sentence, not a clipped one: the strip has one line and nothing under it to crowd, unlike
     the panel row in alerts.js.
     A tile carries data-banner and no data-go. Neither kind is a station, so neither opens a card.
     The same [data-banner] click in js/ui.js serves this tile and the panel row alike.

     A warning rides here only while `fresh` — the first WARN_FRESH hours of its own validity,
     scored in sources.php because MET stamps Malaysian wall clock with no offset. The panel keeps
     listing it for the whole window. A warning valid for three days would otherwise repeat here for
     three days, which is the standing banner the alert design standard exists to prevent.

     An outage carries no such filter and needs none. The server remembers the notice between the
     polls that refetch nothing, so it rides here for as long as the source serves it, and it leaves
     the poll the tables parse again. See noticeRow() in api.php. A timer would take it off the one
     surface that is never covered, while the map is still degraded.

     Each index is captured before its filter, so it stays the index into the list the click handler
     reads. Renumbering after would open the wrong item, or none. */
  const tile = (kind, icon, c, title, why, i) =>
    `<button class="tk-i tk-warn" data-banner="${kind}:${i}" tabindex="-1">
      <i class="i i-${icon}" style="--c:${c}"></i>
      <b>${esc(title)}</b><span class="tk-why">${esc(why)}</span>
      <span class="tk-dot">•</span>
    </button>`;

  const notes = state.notices
    .map((n, i) => [NOTICE[n.id], i])
    .filter(([t]) => t)                   // an id this build has no words for says nothing
    // `source` is the bare name of the feed, and `line` already states that it is down. `title` is
    // the whole of that sentence, so the tile printed it twice over.
    .map(([t, i]) => tile('notice', 'public_off', 'var(--k-source)', t.title, t.line, i));

  const warns = state.warnings
    .map((w, i) => [w, i])
    .filter(([w]) => w.fresh)
    // `data-banner` indexes state.warnings, so the index comes from the map above and never from the
    // filtered position. The glyph and the colour come from the row's own kind.
    .map(([w, i]) => {
      const b = NOTICE_KIND[w.kind] || NOTICE_KIND.weather;
      return tile('warn', b.icon, b.c, w.title, w.text, i);
    });

  const banners = notes.concat(warns);

  /* Quiet is a state, not an absence: a ticker that empties itself looks broken, and on a flood map
     "broken" and "nothing is happening" must never look the same. All-clear gets its own card —
     centred, grey and perfectly still. Stillness is the message: the strip moves when, and only
     when, there is something to report. A warning counts as something to report too. */
  if (!hot.length && !banners.length) {
    belt = null;
    box.classList.add('quiet');
    run.style.removeProperty('--dur');
    run.innerHTML = `<span class="tk-i tk-none"><i class="i i-check_circle"></i>No alerts</span>`;
    return;
  }
  box.classList.remove('quiet');

  /* The reason carries the tier, in colour and in wording. The kind icon cannot: the colour language
     reserves the traffic-light ramp for status, and a river's blue is what makes it a river. So the
     icon stays blue and the *reason* goes red for what is happening, amber for what is forecast,
     grey for what we can no longer vouch for. */
  /* **Above `BY_DISTRICT` alerts the strip lists districts and not stations.** At 40 alerts one lap
     of station tiles is about 16,000 px and three minutes, and a reader waits that long to learn
     whether their own river is on it. Speed cannot fix that, because the type stops being readable
     past about 3x. So the list gets shorter instead: one tile per district, with one count for each
     tier, in that tier's colour. The stations stay in the alert panel, one press away.
     This reverses "sorted, not grouped" for a long list only. A short list keeps every station as a
     tile, and that is the case the old rule was written for.
     It counts `hot` and never `items`, the rule the advisory below already states. A banner fills
     the strip and must not flip it into district mode.
     A district tile carries `data-open` and no `data-go` and no `data-banner`. It names no station,
     so it opens the panel, which lists them. Counts never leave out a tier: the stale tier is on the
     tile in grey, because a river at its mark with dead telemetry is the last thing to drop. */
  const byDistrict = hot.length > BY_DISTRICT;
  const districtTiles = () => {
    const groups = new Map();
    for (const s of hot) {
      const k = dkey(s);
      groups.has(k) ? groups.get(k).push(s) : groups.set(k, [s]);
    }
    return [...groups.values()].map(list => {
      const n = {};
      for (const s of list) n[tier(s)] = (n[tier(s)] || 0) + 1;
      const parts = Object.keys(TIER_WORD).filter(t => n[t])
        .map(t => `<span class="tk-why t-${t}">${n[t]} ${TIER_WORD[t]}</span>`);
      return `<button class="tk-i tk-dist" data-open="alerts" tabindex="-1">
        <i class="i i-place"></i>
        <b>${esc(list[0].district || 'Unknown district')}</b>${parts.join('<span class="tk-sep">·</span>')}
        <span class="tk-dot">•</span>
      </button>`;
    });
  };

  const items = banners.concat(byDistrict ? districtTiles() : hot.map(s => {
    const t = tier(s);
    const why = t === 'stale'      ? 'last known · not current'
      : s.kind === 'siren'         ? 'siren sounding'
      /* Rain before the shared `status >= 3` rung. A rain gauge has no level, so that rung read
         `at danger` with no number, over a sensor that is not at a danger mark of any kind.
         JPS's own two words, the same split ALERT_TITLE draws in the panel. The tier colour beside
         this carries the rest: `t-heavy` is amber and `t-now` is red. */
      // A reading takes the mono face and its words stay in the UI face (brand R1.1, Phase 6).
      : s.kind === 'rainfall'      ? `${s.status >= 4 ? 'very heavy' : 'heavy'} rain · <span class="num">${
                                       s.hourly} mm/h</span>`
      : s.kind === 'gauge'         ? `flooded · <span class="num">${s.depth} m</span>`
      : s.status >= 3              ? `at danger${s.level != null
                                       ? ` · <span class="num">${s.level.toFixed(2)} m</span>` : ''}`
      : `reaches danger ${s.eta != null && s.eta < 1 ? 'within the hour' : `in ~${s.eta} h`}`;
    return `<button class="tk-i" data-go="${s.id}" tabindex="-1">
      <i class="i i-${KINDS[s.kind].icon}" style="--c:${KINDS[s.kind].color}"></i>
      <b>${siteName([s])}</b><span class="tk-why t-${t}">${s.district ? `${s.district} · ` : ''}${why}</span>
      <span class="tk-dot">•</span>
    </button>`;
  }));

  /* What to do, on the strip that is never covered. The threshold is not arbitrary: below it the
     strip is calm, and a standing hotline banner would be the sort of permanent warning nobody
     reads by the second day. Above it the list is long enough that "which of these is about me"
     stops being obvious, and a phone number starts being the useful thing on screen.
     It counts `hot`, and `pace()` counts `items`, so the two no longer move together — they did
     once, and the comment here said so. A MET warning fills the strip and earns the faster lap,
     but it is not a flood: this line tells somebody to call the flood emergency number, and rough
     seas in the straits are no reason to say that to anybody. A response instruction belongs to
     the thing that needs the response. Do not re-couple these two by counting `items` here. */
  const advise = hot.length > FAST_FROM
    ? `<span class="tk-i tk-say"><i class="i i-campaign"></i>
         <b>In danger? Call 999</b><span class="tk-why">flood emergency lines:
         <a href="${HOTLINES}" target="_blank" rel="noopener">civildefence.gov.my</a>
         — this is not an official warning channel</span>
         <span class="tk-dot">•</span></span>`
    : '';

  /* The loop works by rendering the strip twice and translating exactly -50%: the second copy lands
     where the first began, so the wrap has no seam. That only holds if one copy is at least as wide
     as the box — with a single short alert it is nowhere near, and the strip would scroll off and
     leave the bar empty for most of every lap. So the copy is padded out by repetition first, and
     *then* doubled. Measured, not guessed: one alert needs several repeats, ten need none.

     Two conditions, because width alone was not enough: a single alert wide enough to cover the box
     still popped, since one tile leaving the left edge is the whole strip leaving. `MIN_TILES` keeps
     at least three on the belt so there is always a neighbour following the one going out. */
  /* The advisory rides inside the repeated set, not outside it: the -50% loop only works if every
     copy is identical, so anything appended once would jump on the wrap.
     One at the head of the set, then one every ADVISE_EVERY alert items after that. With a short
     list that is just the single leading copy; with sixty alerts a lap would otherwise carry the
     phone number past once and then bury it under a minute of station names — which is the wrong
     way round, because the longer the list the more likely the reader is someone who needs the
     number rather than the telemetry. */
  /* The app's own name closes every set, and it is a divider rather than an item. With one alert the
     strip had nothing but that alert on it, wrapping into itself several times a lap — which reads
     as a stuck ticker rather than as one river in trouble. A second tile gives the eye the seam.

     It sits after the map rather than inside `items`, so the advisory's `i % ADVISE_EVERY` cannot
     land on it, and it is a `<span>` with no `data-go` and no `data-banner`, so nothing opens.

     Same lockup as the rail: the mark, then `Flood Watch` in the wordmark face. The name is one
     `<span>` and not two flex items, because `.tk-i` is a flex row with a 6px gap and a bare text
     node would take that gap instead of an ordinary word space. */
  const brand = `<span class="tk-i tk-brand"><i class="i i-flood"></i>
      <span class="lk-word">Flood Watch</span><span class="tk-dot">•</span></span>`;

  const set = items.map((tile, i) => i % ADVISE_EVERY === 0 ? advise + tile : tile).join('') + brand;
  run.style.removeProperty('--dur');
  run.innerHTML = set;   // one copy first, so the strip has words even where nothing can be measured
  // items.length, not hot.length: a banner with no hot station still fills the strip and needs
  // a real pace. hot.length alone divides by zero on a banner-only poll.
  belt = { set, copies: 1, items: items.length,
           speed: (byDistrict ? paceDistricts : pace)(items.length) };
  fit();
}

/* **The measure is its own step, and it runs again whenever the numbers can change.** It ran once per
   poll. A phone launches the app before the webfont lands, and returns it from the background with
   the strip at no size, so the strip stood empty until the next poll. It reads the width of one copy
   off what is drawn, and it rewrites the strip only when the number of copies changes. So a call
   that changes nothing does not restart the loop. */
let belt = null;   // null on the quiet strip, which does not loop
function fit() {
  if (!belt) return;
  const box = el('ticker');
  const run = box.querySelector('.tk-run');
  const one = run.scrollWidth / belt.copies;
  if (!box.clientWidth || !one) return;   // not drawn. The observer below calls again when it is.
  // The `+ 1` is the brand tile. MIN_TILES counts what is on the belt, and the brand is on it.
  const reps = Math.max(Math.ceil(box.clientWidth / one), Math.ceil(MIN_TILES / (belt.items + 1)));
  if (reps * 2 !== belt.copies) {
    belt.copies = reps * 2;
    run.innerHTML = belt.set.repeat(belt.copies);
  }
  // Floored: a near-zero duration is a strip that flickers rather than scrolls.
  const dur = `${Math.max(8, Math.round(one * reps / belt.speed))}s`;
  if (run.style.getPropertyValue('--dur') !== dur) run.style.setProperty('--dur', dur);
}

/* A return from the background can leave the animated strip blank in iOS, with the words still in the
   page. So the animation starts again after the measure. */
function wake() {
  if (document.hidden) return;
  fit();
  const run = el('ticker').querySelector('.tk-run');
  run.style.animation = 'none';
  void run.offsetWidth;
  run.style.animation = '';
}

document.fonts.ready.then(fit);
document.fonts.addEventListener('loadingdone', fit);   // a face first used by the strip loads late
new ResizeObserver(fit).observe(el('ticker'));
document.addEventListener('visibilitychange', wake);
addEventListener('pageshow', wake);

// Delegated once: the strip is rebuilt on every poll and holds several copies of every station, so
// per-item listeners would be rebound in bulk for the life of the page.
/* **Nothing on this strip may keep focus, and the blur is what enforces it.** `#ticker` carries
   `aria-hidden`, because the same stations are in the alert panel as a real list. A pointer press
   focuses a `<button>` all the same, `tabindex="-1"` or not. A browser then refuses the
   `aria-hidden` on the whole strip and says so in the console.
   It also costs a reader more than a console line. A dialog returns focus to whatever held it when
   `showModal()` ran, so closing the warning put focus back inside the hidden strip. Blurring here
   runs before the `[data-banner]` handler in js/ui.js, which is bound on `document`, so the dialog
   opens with the body focused and hands the focus back there.
   The blur, not `inert`: `inert` blocks the press as well as the focus, and these tiles are how a
   reader reaches a station from the one strip nothing covers. */
el('ticker').onclick = e => {
  e.target.closest('button')?.blur();
  // A district tile names no station. It opens the panel, which lists them. Open, never toggle: a
  // press on a tile is a request to see the list, and a second press must not close it.
  if (e.target.closest('[data-open="alerts"]')) return openAlerts();
  const t = byId(e.target.closest('[data-go]')?.dataset.go);
  if (t) flashTo(t);
};
