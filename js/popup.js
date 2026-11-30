// Every popup shares one template: badge + name + region header, then a kind-specific body, then a
// status footer. The same meter/state blocks are reused by the alert panel.

import { KINDS, SOURCES, SPARK_H, GRAPH_H, NO_INFO, ALERT_TITLE, RIVER_COLOR, RAIN_COLOR,
         GAUGE_COLOR, RAIN_STOPS, NEAR_MAX_KM, camSrc, WEATHER, MET_NAME,
         ACC_ROWS } from './config.js';
import { PREFS } from './state.js';
import { siteName, noSec, distKm, hasInfo, hasWx, isStale, color, statusColor, scalePos,
         levelStops, gaugeStops, gaugeColor, isFav, titleCase, doubted, faultWhy } from './util.js';
import { nearestOf, nearestCam, nearestLevel, nearestWx, camAlert } from './stations.js';

/* The leading slot of every sensor row: the kind's glyph, in the kind's own colour.
   M3's list item gives that slot 24px of glyph in a 48px box, and `.sensorhead .glyph` in
   `css/map.css` states both. One helper, so six call sites cannot drift on a size or a tone.
   **It wore a tinted disc for one revision and a reader cut it on 2026-08-25.** The Notices pane
   keeps its own, `.avat` in `css/chrome.css`, and that pane is the only caller again. A bulletin
   has a sender and an avatar names one. A sensor kind is not a sender, and six discs down a card
   read as six senders. */
export const kindGlyph = (icon, tone) => `<i class="glyph i i-${icon}" style="color:${tone}"></i>`;

/* The warning that rides a camera picture, in the lightbox and nowhere else. Empty string when
   nothing near the lens is on alert, so it costs nothing to interpolate unconditionally.
 *
 * What is wrong, and its number. Not where — the place name is the one thing a camera picture does
 * not need told, because the dialog around it is already headed with it. The distance is gone for
 * the same reason: nothing within 2 km of this lens is far enough away for the figure to change what
 * the picture means.
 *
 * The words come from `ALERT_TITLE`, the same table the alert panel groups its rows under, so a
 * reader who scans the panel and then opens the picture beside that river reads one claim twice
 * rather than two claims. That is also what puts the tier *in the words* — `Water level at danger`
 * against `Forecast to reach danger`. The pill used to state the reading and leave red against amber
 * to carry the difference, and colour alone is not a message, least of all on a photograph where
 * nothing else is holding a scale. The figure trails the phrase and only where there is one.
 *
 * The alert is a parameter, defaulting to the live one. A camera in the lightbox is scrubbed through
 * its archive, and a pill saying what is wrong *now* over a picture from last Tuesday is a wrong
 * claim about that picture. timeline.js passes the alert that frame was taken under, including its
 * own `level` — which is null on a frame older than the levels we keep, and then the pill states the
 * phrase and no figure. `'level' in a` rather than `??`: on those frames the live number is the one
 * thing it must not fall back to. A siren has no reading either, and never had one.
 *
 * Every kind keeps its own field and its own unit. A river reads `level` in metres, a flood gauge
 * `depth` in metres, a rain gauge `hourly` in mm/h. The pill printed ` m` on whatever it was handed,
 * which was safe only while the river was the one kind that reached it with a number.
 *
 * A wrapper around the glyph, the same shape `.pin` uses: the mask is a background on the `<i>`, so
 * anything painting a background on the same element wins and the mask cuts that instead of the
 * colour. Keep them as two elements. */
const CAM_READ = {
  river:    ['level',  ' m'],
  gauge:    ['depth',  ' m'],
  rainfall: ['hourly', ' mm/h'],
};

/* The words, with no markup around them. Two surfaces want them and they draw differently: the
   lightbox pill sits on the photograph, and a camera tile on the wall carries them under it. The
   phrase itself must stay one string in one place, or one river makes two claims. */
export const camPhrase = (cam, a = camAlert(cam)) => {
  if (!a) return '';
  const s = a.station;
  const [field, unit] = CAM_READ[s.kind] || [];
  // Gated on the kind having a reading at all, not on what was handed in: a siren's samples are 0
  // and 1, so an archive frame passes `level: 1` and a phrase that trusted it would print "1".
  const lv = !field ? null : 'level' in a ? a.level : s[field];
  const what = ALERT_TITLE[`${s.kind}|${a.tier}`]?.[0] || KINDS[s.kind].label;
  return `${what}${lv == null ? '' : `, ${lv}${unit}`}`;
};

/* **Below 600px the pill names the kind alone**, `Flood gauge` for `Flood gauge at danger, 0.64 m`,
   on the repository owner's instruction of 2026-10-14. The glyph's colour still carries the tier.
   Both spellings ride the markup and CSS picks one, so a turn across the breakpoint needs no
   repaint. */
export const camWarn = (cam, a = camAlert(cam)) => {
  const words = camPhrase(cam, a);
  const k = words && KINDS[a.station.kind];
  return words
    ? `<span class="camwarn t-${a.tier}"><i class="i i-warning"></i><b class="cwlong">${words}</b
       ><b class="cwshort">${k.one || k.label}</b></span>` : '';
};

/* JPS publishes no feed for this camera. A muted line stood here, which left the card a line of text
   where every other camera card holds a picture. The wall already had the shape for it — its own
   failed tile — so this is that box, in flow, with the same words. One fact, one look: see
   `.camfail` in css/base.css. `camImg()` below ships the same box for a feed that fails to load. */
const camNone = '<div class="camfail shotnone"><i class="i i-videocam_off"></i><b>No picture</b></div>';

/* Spinner lives on the wrapper; the img clears it on load, or takes itself off the card on failure.
   `data-clip` is the hook js/clip.js looks for — it carries the numeric camera id the proxy uses,
   not the station id, because that is what ?sheet=, ?shots= and ?shot= all take.
   No warning pill here any more. This still is a 3-hour clip that plays itself (see js/clip.js), so
   the pill stated the live alert over a frame from hours ago — the same wrong claim the lightbox was
   just fixed for, and this one has no scrubber, no seek bar and no room to answer it per frame. The
   card around the picture already carries the alerting sensor as a section of its own, with the
   reading, the meter and the graph. The lightbox keeps its pill, where every frame is scored.
   A failed picture leaves the same `No picture` box a camera with no feed at all gets, rather than
   the `image unavailable` line it printed before — that line collapsed the still's box to one line
   of text, and named in a third way a fact the wall and the no-feed card already name. The box ships
   with every card and css/base.css hides it while the picture is there, so the handler stays one
   expression. The picture is **removed**, not hidden: `tick()` in js/clip.js reads `isConnected` on
   that element as its signal to stop a clip whose frames have started failing.
   **The two handlers are not on the `<img>`.** They were inline `onload` and `onerror` attributes, and
   the Content-Security-Policy in index.html refuses an inline handler. The spinner then never
   cleared and a failed picture never left the card. One delegated listener in js/map.js does the
   same two things now. It lives there and not here because this module must stay free of DOM
   work at load, so the sweeps that evaluate it in node can stub its imports and nothing else. */
export const camImg = (c, alt) => `<div class="shotwrap" data-clip="${c.id.split('-')[1]}">
  <img class="shot" src="${camSrc(c)}" alt="${alt}" data-name="${c.name}">
  ${camNone}
  <p class="clipcap"></p></div>`;

/* The favorite, as a menu row. `ids` is comma separated: ui.js's handler reads a full list as
   "remove every one" and anything short of full as "add every one", which is what lets one press on
   a mast act on all of its sensors. The glyph fills and turns `--fav` on the set state, the same two
   marks the heart wore in the card's corner, so the row still reports the state it is about to
   change. Never a `--s-*` colour: a favorite is not a status. */
const favItem = (ids, set) => `<button class="mi" data-fav="${ids}"
    ><i class="i i-favorite${set ? '' : '_outline'}"
       style="color:${set ? 'var(--fav)' : 'var(--muted)'}"></i>
    <span>${set ? 'Remove from favorites' : 'Add to favorites'}</span>
  </button>`;

/* The same favorite as a button, for the card HEADER alone. It stands beside the ⋮ in the app bar's
   trailing actions, and `openSide()` lifts it there out of `.pophead`.
   **This puts the heart back in a corner it was once taken out of, and the objection is answered
   rather than ignored.** It lived there with a webcam glyph beside it, and the pair owed the title
   108px of a 328px line — it stood 4.5px into the region line below. The header is an M3 top app bar
   now, so the actions have a 56px row of their own and take nothing from the headline under them.
   **`data-tip`, not `title` alone.** A `title` never opens on touch, and half the devices this runs
   on are phones. `js/sparktip.js` names anything carrying that attribute on hover and on tap alike.
   The heart still reports the state it is about to change: hollow and grey for no, solid and `--fav`
   for yes. Never a `--s-*` colour, because a favorite is not a status.
   `ids` is comma separated, and ui.js's one delegated handler reads a full list as "remove every
   one". That is what lets a mast's heart act on all of its sensors. */
const favBtn = (ids, set) => `<button class="icon fav" data-fav="${ids}"
    data-tip="${set ? 'Remove from favorites' : 'Add to favorites'}" aria-pressed="${set}"
    aria-label="${set ? 'Remove from favorites' : 'Add to favorites'}"
    ><i class="i i-favorite${set ? '' : '_outline'}"
       style="color:${set ? 'var(--fav)' : 'var(--muted)'}"></i></button>`;

/* The ⋮ on every sensor: where this reading came from, when, and everything you can do to it.
   The glyph has been round the loop. It was a ⋮ holding a single "ignore" item, which promised
   actions and held one, so it became an ⓘ — and the provenance moved into it from a footer line
   that printed three facts about *us* on every sensor of a six-sensor mast. The menu now carries
   the favorite, the nearest webcam or water level, the map link and the ignore, so it is four
   actions behind an information glyph. It is a ⋮ again, and the argument that took it away is what
   put it back: name the menu for what is in it. The first ⋮ was wrong for holding one action, not
   for being a ⋮.
   The provenance stays where it is. It is what you check when you doubt the number, so it lives one
   tap from the number, and the card is the reading again.
   `popover` + `popovertarget` gives toggle, light dismiss and Esc for nothing; the panel lands in
   the top layer, so the station panel's own scrolling box can't clip it. Placement is ui.js's — CSS
   anchor positioning is still Chromium-only. Ids are safe because the panel holds one card at a
   time, so only one copy of a given sensor's menu is ever in the document. */
/* `extra` is the nearest webcam or water level, and only the card *header* passes one. A mast lists
   its sensors with a menu on each, and that offer belongs to the place rather than to the rainfall
   gauge whose row happens to hold it.
   **It is a BUTTON now and it leads the trailing actions**, on the repository owner's instruction of
   2026-08-26. It was a row inside the menu below. So the row reads offer, favorite, ⋮ — see
   `nearBtn()` for why a glyph can carry a station name here and could not before. A caller that
   passes no `extra` emits nothing, which is the mast that already holds its own camera. */
/* `lift` marks the CARD HEADER's own menu, the one `openSide()` takes up into the app bar. There the
   favorite is a button beside the ⋮ rather than a row inside it, so the row would be the same action
   twice. Every other caller is a sensor's inline ⋮ inside `.sensorhead`, which stays as it was: a
   heart on each of a six-sensor mast's rows is six controls for what the header already offers, and
   the per-sensor favorite is what lets somebody star one gauge of six. */
export const dots = (s, extra = '', lift = false) => `${lift ? extra + favBtn(s.id, isFav(s)) : ''}
  <button class="icon dots" popovertarget="mnu-${s.id}"
    data-tip="Details" aria-label="Details and actions for ${s.name}"><i class="i i-more_vert"></i></button>
  <div id="mnu-${s.id}" class="menu surface" popover>
    ${sourceInfo(s)}
    ${lift ? '' : favItem(s.id, isFav(s))}
    ${mapLink(s)}
    <button class="mi" data-ignore="${s.id}"><i class="i i-visibility_off"></i>
      <span>Ignore this sensor</span>
    </button>
  </div>`;

/* A mast's own menu, in the corner where a single-sensor card carries the sensor's ⋮.
   It holds what belongs to the whole place and nothing else. No provenance, because six sensors have
   six answers. No ignore, because that is a request about one sensor and every sensor's own row
   already offers it. The favorite acts on all of them, which is the one thing this menu can say that
   none of the rows below it can. */
const siteDots = (lead, title, ids, all, extra) => `${extra}${favBtn(ids, all)}
  <button class="icon dots" popovertarget="mnu-site-${lead.id}"
    data-tip="Details" aria-label="Details and actions for ${title}"><i class="i i-more_vert"></i></button>
  <div id="mnu-site-${lead.id}" class="menu surface" popover>
    ${mapLink(lead)}
  </div>`;

/* Where this station is, on a map that knows about roads. This app answers "what is the water
   doing"; it holds no route, no street view and no satellite tile, and every one of those is the
   next question somebody asks about a place they can see is flooding.
   An `<a>`, not a button with a script behind it — the browser already knows how to open a link in a
   tab, and on a phone it hands the coordinate to the Maps app. `?api=1` is Google's documented
   cross-platform form, so it does the same thing on every device.
   It is a link and not a fetch, so the About pane's "loads no tracking script" claim is untouched:
   nothing reaches Google until the reader chooses to go there. The GitHub links in that same dialog
   are the same class of thing. A station with no coordinate simply has no item — the national portal
   publishes none, and those stations are only reachable from the table. */
const mapLink = s => !s.lat || !s.lng ? '' : `<a class="mi" target="_blank" rel="noopener"
      href="https://www.google.com/maps/search/?api=1&amp;query=${s.lat},${s.lng}"
    ><i class="i i-place"></i><span>Open in Google Maps</span></a>`;

const metric = (k, v, cls = '') => `<div class="k muted">${k}</div><div class="v ${cls}">${v}</div>`;

/* Rate of rise, drawn the same way everywhere it appears. The arrow animates — a river climbing is
   the one thing on this page that is *happening* rather than merely being the case, and a static
   triangle said it in the same voice as a station name. Nudged, not spun: it has to be noticeable
   from across a room and still be ignorable while you read the number beside it.
   A rate of exactly zero gets no arrow at all; "steady" is not a direction. */
export const rateHtml = s => s.rate == null ? '' : !s.rate
  ? '<b class="rate">steady</b>'
  : `<b class="rate num ${s.rate > 0 ? 'up' : 'down'}"><i class="i i-arrow_${
      s.rate > 0 ? 'upward' : 'downward'}"></i>${Math.abs(s.rate)} m/h</b>`;

/* Hours until this station hits its own danger mark at the rate it is climbing now. Deliberately
   coarse past a couple of hours: a straight-line projection off an hour of samples is a rough
   signal, and "in 7 h" would read as a forecast it has no right to imply. */
export const etaText = h => h <= 0 ? 'already at it'
  : h < 1 ? `in ~${Math.round(h * 60)} min`
  : h <= 6 ? `in ~${h.toFixed(1)} h`
  : 'over 6 h';

/* The "you are here" card, and only that card, shows the nearest camera's picture rather than a link
   to it. There the camera is one of the five things you asked for — "what is around me" is the whole
   question, and a picture of it is an answer in a way "there is one 3 km away" is not. On a station
   card it is an aside: you opened a river gauge to read a river gauge, and a 250 KB still of
   somewhere else, fetched whether you wanted it or not, is not what you asked for.
   Built as a `.sensor` section like every other kind on that card, because that is what it is there —
   glyph and label, the distance where the other sections put it, the place name, then the reading,
   which here is the picture. `from` is a bare latlng, so there is no same-mast case to handle: your
   own position shares a mast with nothing.
   No camera in range prints nothing at all — not a section, not a line. A camera is an aside
   everywhere it appears, and an aside that is absent has nothing to report. */
export function camNear(from, cam) {
  if (!cam) return '';
  const k = KINDS.camera;
  return sensorSec('@cam', `${kindGlyph(k.icon, k.color)}
      <b>Nearest camera</b>
      <span class="muted">${distKm(from, cam).toFixed(1)} km</span>`,
    /* ONE item of a `.sbody`, the shape every sensor on a station card draws. The name and the
       picture were two, and a group of two titles each item — which puts a heading over a line that
       is already a name. They belong together anyway: the name says whose view this is. */
    `<ul class="sbody"><li>
      <div class="place" data-cam="${cam.id}">${siteName([cam])}</div>
      ${camImg(cam, `Latest still from ${cam.name}`)}
    </li></ul>`, ' cam');
}

/* **Every section of the station panel is a `<details>`, and its head is the `<summary>`.** A reader
   asked for the alert panel's list style on 2026-10-14: a section folds, its head reacts to a
   pointer, and a divider opens every section after the first. The browser gives a keyboard and a
   screen reader the whole fold behavior.
   A ⋮ inside the summary does not fold the section. A press activates the nearest element that has
   an activation behavior, and that is the button, not the summary.
   `key` goes on `data-sensor`, which `openSide()` reads to keep a folded section folded across the
   in-place refresh on every poll. A section with no sensor behind it takes an `@` key. */
export const sensorSec = (key, head, body, cls = '') =>
  `<details class="sensor${cls}" data-sensor="${key}" open>
    <summary class="sensorhead">${head}<i class="i i-expand_more chev"></i></summary>
    ${body}
  </details>`;

/* Everywhere else — every station card, every mast card — the nearest thing is offered, not shown.
   The alert panel would be N proxied fetches at JPS for pictures of places you are scrolling past.
   A station card would be one picture you did not ask for.
   **IT IS A BUTTON IN THE CARD HEADER'S TRAILING ACTIONS, TO THE LEFT OF THE FAVORITE.** The
   repository owner asked for that on 2026-08-26. It has been round this loop three times: a
   full-width button under the header, then a bare glyph in the header corner, then a menu row.
   **The glyph lost the first time and the objection is answered rather than ignored.** That version
   carried the station name in a `title`, and a `title` never opens on touch. `data-tip` does. The
   button states the name, the distance and the reading there, and `js/sparktip.js` names anything
   carrying that attribute on hover and on tap alike. It is the same door the favorite beside it
   already uses.
   The old corner also owed the title 108px of a 328px line. The header is an M3 top app bar now, so
   the actions have a 56px row of their own and take nothing from the headline under them. That is
   the same answer the favorite's own comment above already states.
   **The reading is in the words and never in the ink.** This glyph names another station's kind, and
   an app bar action painted by a status is a status claim about a station the card is not about.
   With nothing inside the cap the button still draws, `aria-disabled`, saying so. A control that
   disappears leaves a reader unable to tell "there is none" from "the app forgot".
   **THE TIP TAKES TWO LINES, and the newline is the whole of it.** What the button IS leads, and
   what it found follows: `Nearest webcam` over `KG BARU · 2.1 km`. That is the split the menu row
   made with a `<small class="muted">` second line, and it is why the row read as well as it did.
   `js/sparktip.js` writes the label with `textContent`, so a newline is the only break available.
   `.sparktip` takes `white-space: pre` for it, which honours the break and still never wraps.
   **The `aria-label` keeps ONE line, joined with a stop.** A screen reader announces a newline as a
   pause with no punctuation, so the two halves run together as one phrase. */
const nearBtn = (icon, attr, what, note) => `<button class="icon near" ${attr}
    data-tip="${what}\n${note}" aria-label="${what}. ${note}"><i class="i i-${icon}"></i></button>`;

/* A camera on the *same mast* is not a nearest-anything. It is this station's own view, so it names
   no place and drops the distance, which would read "0.0 km". `from` may be a bare latlng from a map
   click, which has no `site` — hence the guard rather than a plain comparison.
   With nothing inside the cap the row is still drawn, `disabled`, saying so. It used to print
   nothing at all, so the menu on one station held five items and the menu on the next held four,
   and a reader who had seen the offer once had no way to tell "there is none" from "the app forgot".
   The empty row states no distance: the cap is ours, and a reader wants the verdict rather than our
   arithmetic. */
export const camLink = (from, cam) => !cam
  ? nearBtn('photo_camera', 'aria-disabled="true"', 'Nearest webcam', 'None nearby')
  : from.site && from.site === cam.site
    ? nearBtn('photo_camera', `data-cam="${cam.id}"`, 'Webcam', 'On this station')
    : nearBtn('photo_camera', `data-cam="${cam.id}"`, 'Nearest webcam',
        `${siteName([cam])} · ${distKm(from, cam).toFixed(1)} km`);

/* The reverse, for a camera standing on its own. Every other card offers the nearest picture. A
   camera card offered nothing, and a picture of water is a question about a number — "is that high?"
   — which the frame cannot answer. So it carries the nearest water level, named, with its reading.
   **The reading is a word in `data-tip` now, and it took `color()` before.** That paint answered a
   real point: 1.74 m is either a quiet river or a flood, and the mark it is measured against is not
   on the row. The button carries no reading a colour could paint. Painting the GLYPH instead makes
   a status claim about a station this card is not about, which is the rule the button's own comment
   above states. So the number goes to the station card, where the meter states it properly, and the
   button jumps there.
   Only on a camera that is not on a mast with a river. Where they share a mast the card already
   shows both, and this would point at the section under it. */
export const levelLink = (from, s) => !s
  ? nearBtn(KINDS.river.icon, 'aria-disabled="true"', 'Nearest water level', 'None nearby')
  : nearBtn(KINDS.river.icon, `data-go="${s.id}"`, 'Nearest water level',
      `${siteName([s])} · ${distKm(from, s).toFixed(1)} km · ${s.level} m`);

export function meter(s) {
  const max = s.danger || s.warning || s.alert;
  const stops = levelStops(s);   // shared with the heat weight — see util.js
  if (s.level == null || !stops) return '<div class="muted">No level reading</div>';

  // `color()` and not `statusColor()`: the figure states this river's level, and one function
  // answers that for every surface. The tier ladder has four rungs and a sensor has three.
  const col = color(s);
  const marks = stops.slice(1, -1).map(([v, p], i) =>
    `<i class="tick" style="left:${p}%" data-tip="${i ? 'warning' : 'alert'} ${v} m"></i>`).join('');
  const names = ['alert', 'warning', 'danger'].slice(-stops.length + 1);
  const labels = stops.slice(1).map(([v, p], i) =>
    `<span style="left:${p}%"><b class="num">${v}</b>${names[i]}</span>`).join('');

  return `<div class="meter">
    <div class="mtop">
      <b class="num" style="color:${col}">${s.level} m</b>
      ${/* No `(3.50 m)` after the percentage. `max` is the danger mark, and `.mscale` below draws
            that same number as `3.50 danger` about 20px lower — one number twice, and the lower one
            is the one standing on the scale it belongs to. */''}
      <span class="muted"><span class="num">${(s.level / max * 100).toFixed(0)}%</span> of danger</span>
    </div>
    <div class="track">
      <span class="fill" style="width:${scalePos(s.level, stops).toFixed(1)}%;background:${col}"></span>
      ${marks}
    </div>
    <div class="mscale muted">${labels}</div>
  </div>`;
}

/* The gauge's answer in words, in the same block the siren and the rainfall station use. A gauge
   carries a status like they do, and until now it was the one kind whose state you had to infer from
   a number and a bar — "0.22 m of water" is a fact you interpret, "WARNING" is the reading.
   Bands are the server's own thresholds (0.15 m / 0.3 m), so block and pin colour cannot disagree.
   Water below the warning mark used to get no tone at all, on the grounds that a couple of
   centimetres is neither dry ground nor a warning. It read as "no reading", which is worse: a gauge
   exists to say whether a flood-prone spot is wet, and grey is the colour this app uses for a sensor
   that cannot say. Every rung comes from `gaugeTone()` now — see util.js. */
/* Third element is the table's short form: a pill in a scannable column cannot carry "water on
   ground", but it must not disagree with the popup either, so both come out of here.
   **The first element moved onto the three-colour rule on 2026-08-26.** `warn` and `trace` are gone
   from `css/base.css` with the two ramp rungs they painted. The chip takes the same colour the pin
   takes: `kind` is the gauge's own taupe under the first published mark, `mid` is the alert amber at
   0.15 m, `on` is the danger red at 0.3 m.
   `off` keeps its green, and that is the one divergence. It is the all-clear chip every kind here
   shares — a siren's `IDLE` and a rain gauge's dry state both wear it — so changing it is a decision
   about the state chip's own language rather than about what a level is called. The pin draws dry
   ground taupe, and the chip says `DRY GROUND` in words directly above it. */
export const gaugeState = s => s.depth <= 0
  ? ['off', 'DRY GROUND', 'dry']
  : s.status >= 2 ? ['on', 'FLOODED', 'flooded']
  : s.status >= 1 ? ['mid', 'WATER RISING', 'rising']
  : ['kind', 'WATER ON GROUND', 'water'];

// A flood gauge measures water depth OVER a flood-prone spot: negative means the ground is dry.
// Several offline gauges are frozen on old flood readings, so staleness is stated, never implied.
function gaugeBlock(s) {
  if (s.depth == null) return '<div class="state">NO READING</div>';
  const wet = s.depth > 0;
  const stale = isStale(s);   // same rule the alert tiers use — see util.js
  const [tone, word] = gaugeState(s);   // shared with the table, so the two views cannot disagree
  const pct = scalePos(s.depth, gaugeStops(s));   // shared with the heat weight — see util.js
  const col = gaugeColor(s);   // same rung the pin and the table cell take

  // `--c` is what `.state.kind` reads: the rung under the first published mark takes the gauge's
  // own taupe, so the chip and the pin agree. Every other tone ignores it.
  // A stuck gauge keeps its word and loses the colour, the way a doubted siren does. The server
  // marks one only when its depth held one value for days, so the line shows under any depth.
  // The line stays when `Hide faulty signals` is off, because the finding still holds. Only the
  // colour follows the switch.
  const stuck = s.backed === false;
  return `<div class="state ${stale ? '' : stuck && doubted(s) ? 'off' : tone}" style="--c:${col}">${stale ? 'OFFLINE' : word}</div>
    ${stuck && !stale ? `<div class="muted">Faulty signal. ${faultWhy(s)}</div>` : ''}
    <div class="meter">
      ${wet ? `<div class="mtop">
          <b style="color:${stale ? 'var(--muted)' : col}"><span class="num">${s.depth} m</span> of water</b>
        </div>
        <div class="track">
          <span class="fill" style="width:${pct.toFixed(1)}%;background:${stale ? 'var(--muted)' : col}"></span>
          <i class="tick" style="left:68%"></i>
        </div>
        <div class="mscale muted">
          <span style="left:68%"><b class="num">${s.warning}</b>warning</span><span style="left:100%"
            ><b class="num">${s.danger}</b>danger</span>
        </div>`
        /* The block above already says DRY GROUND, and the section is headed Flood gauge, so
           "water is" and "the gauge marker" restated two things the reader had just read. The depth
           and what it is measured from are all that is left to say. A plain comment and not the
           `${...''}` form the templates above use — this sits between the two arms of a ternary,
           which is expression context and not a template. */
        : `<div class="muted">${s.depth < 0 ? `<span class="num">${Math.abs(s.depth)} m</span> below the marker`
                                            : 'Level with the marker'}</div>`}
    </div>`;
}

/* Same job as the siren's state block: answer the one question the pin is opened to answer, before
   the numbers. "3.4 mm" is a fact you have to interpret; "MODERATE RAIN" is the reading. Bands are
   the server's own rainStatus() cutoffs (>0 / >10 / >30 / >60 mm an hour), so the block, the pin
   colour and the status code can never disagree. */
const RAIN_STATE = ['NOT RAINING', 'LIGHT RAIN', 'MODERATE RAIN', 'HEAVY RAIN', 'VERY HEAVY RAIN'];
/* A gauge whose own total denies its reading keeps the word the station reports and loses the
   colour, which is exactly how the siren block below states a doubted alarm. The reading is what
   JPS publishes and this card is where you come to read what it publishes — but the map has already
   stopped painting it, so the card owes an explanation rather than a matching red.
   The sentence names the verdict and one fact behind it, and no more. `Faulty signal` is the
   siren's word for the same finding, and the second sentence is the same length as the siren's —
   five words that name what was checked. "No rain reached this gauge" is the reader's own model of
   the instrument and needs none of our vocabulary. It said "This gauge collected no rain this
   hour", which spends two words restating the subject and one naming a window the block above it
   has already named. */
/* Three parts under one `Rainfall` heading, so each says which question it answers. The section
   carried a status block, a 12 hour graph and five window totals with nothing between them, and a
   reader had to work out from the shapes that the three measured different spans of time.
   Sentence case and not the ALL-CAPS of `MODERATE RAIN` below. That register belongs to a reading,
   and a heading is furniture. */
const SUB = t => `<div class="subhead">${t}</div>`;
const rainState = s => {
  if (!hasInfo(s)) return SUB('Right now') + '<div class="state">NO READING</div>';
  const stuck = s.backed === false;
  /* The three-colour rule, on the chip this time. It read `>= 3 ? on : >= 1 ? mid : off`, so light
     rain wore the alert amber and heavy rain wore the danger red — two rungs above where the ladder
     crosses now. Amber starts at JPS's heavy class (over 30 mm an hour) and red at very heavy (over
     60), which is what the pin, the table pill and `isCritical()` all read. Everything under that is
     the kind's own violet, through `--c`. */
  return SUB('Right now')
    + `<div class="state ${doubted(s) ? 'off' : s.status >= 4 ? 'on' : s.status >= 3 ? 'mid'
        : s.status >= 1 ? 'kind' : 'off'}" style="--c:${color(s)}"
      >${RAIN_STATE[s.status] || 'NOT RAINING'}</div>
    ${stuck ? `<div class="muted">Faulty signal. ${faultWhy(s)}</div>` : ''}`;
};

/* Everything one sensor has to say, without its name or region — those belong to the place, and a
   site with five sensors on one mast would otherwise repeat them five times. */
/* A sensor's rows and its graph, as `[title, html]`. The station card makes it one segment and the
   table popover draws it under a subhead, so the two surfaces cannot state different numbers.
   **Every graph spans the last `GRAPH_H` hours on the clock**, on a reader's instruction of
   2026-10-14. The rows read that same window, so a `Max` and the graph under it state one span.
   A siren is titled `History`, because a log of 0 and 1 has no trend. Every other kind is `Trend`.
   A camera has no graph and returns two empty strings. */
export function trendBlock(s) {
  if (!['river', 'rainfall', 'gauge', 'siren'].includes(s.kind)) return ['', ''];
  const rows = [];
  const win = GRAPH_H;
  const now = Date.now() / 1000;

  /* `Rate`, and it was `Trend`. The segment around these rows is headed `Trend`, and a key repeating
     its own heading 20px above it is one fact twice. `Rate` is the field's own name in the payload. */
  if (s.kind === 'river' && s.rate != null) rows.push(metric('Rate', rateHtml(s)));
  /* A river shows min and max, rainfall and a flood gauge show max alone. No readings, no rows. */
  const wv = s.kind === 'siren' ? []
    : (s.history || []).filter(([t]) => t >= now - win * 3600).map(p => p[1]);
  const unit = v => s.kind === 'rainfall' ? `${v} mm/h` : `${v.toFixed(2)} m`;
  // One row for the pair, on a reader's instruction of 2026-10-14. The unit goes once, at the end.
  if (wv.length && s.kind === 'river') rows.push(metric('Min / Max',
    `${Math.min(...wv).toFixed(2)} / ${unit(Math.max(...wv))}`, 'num'));
  else if (wv.length) rows.push(metric('Max', unit(Math.max(...wv)), 'num'));
  // The number the "rising" flag is actually a cutoff on. Shown whenever it is climbing, flagged or
  // not, so "not rising" can be read as "still hours away" rather than taken on trust.
  if (s.kind === 'river' && s.eta != null) rows.push(metric('Reaches danger',
    etaText(s.eta), s.rising ? 'up' : ''));
  /* `lastOn` comes from `api.php`, out of 30 days of `.history.db`, because `history` holds 12 hours.
     A siren sounding on this poll is `Now`, whatever the database held when the payload was built.
     An out-of-contact siren still gets the row: when it last sounded is a fact about the place. */
  if (s.kind === 'siren') rows.push(metric('Last triggered',
    hasInfo(s) && s.status > 0 ? 'Now'
      : s.lastOn ? `<span class="num">${stamp(s.lastOn * 1000)}</span>` : 'None in 30 days'));

  /* No `Last hour` or `Today` row. The totals chart carries both. Two surfaces for one number is how
     the card and the chart came to disagree once already — see the test-mode note in FEATURES.md. */
  /* **No `history?.length` gate on any graph.** An offline gauge is never sampled, and a gate made
     the flood gauge the one kind whose timeline a station's state could take away. A gauge with no
     readings draws its own two marks against an empty plot. See `sparkline()`. */
  /* **Rainfall merges its totals into this segment and titles it `Trends & Totals`**, on a reader's
     instruction of 2026-10-14. The totals chart was a segment of its own under `Totals`.
     Not on a stale station: one gauge in the payload holds 27 mm in an hour and its stamp reads last
     October, and `hasInfo()` calls it online because `hourly` is not null. Drawing that as today's
     rain is the one thing this chart must never do. */
  const acc = s.kind === 'rainfall' && !isStale(s) ? rainAcc(s.acc, s.accFrom, false) : '';
  const graph = s.kind === 'rainfall' ? rainBars(s.history, win)
    : s.kind === 'siren' ? sirenBand(s.history, win)
    : sparkline(s.history, s.kind, s, win);
  return [s.kind === 'siren' ? 'History' : acc ? 'Trends & Totals' : 'Trend',
    // The graph first and the rows under it, on a reader's instruction of 2026-10-14.
    // Rainfall's totals lead, above the graph, on a reader's instruction of 2026-10-14.
    acc + graph + (rows.length ? `<div class="popbody">${rows.join('')}</div>` : '')];
}

function sensorBody(s) {
  const [trendTitle, trend] = trendBlock(s);
  const wet = s.kind === 'rainfall' ? rainState(s) : '';
  // A siren has exactly one thing to say, so it gets a centred state block instead of a metric row.
  // "No signal" is only half the story — a siren that fell off the network last March must not read
  // as one that is quietly working — but the *when* is sourceInfo()'s job now, inside the sensor's
  // own info menu, rather than a sentence here and the same moment again three lines down.
  /* A doubted one says both things. `TRIGGERED` stays, because that is what the station reports and
     this card is where you come to read what it reports — but the alert panel has dropped it, and a
     card that showed the same word as a real alarm would leave that looking like a fault in the
     panel. `off` tone, because the word is now a description of a stuck relay rather than a warning
     about water.
     The line under it is written for someone standing near this siren, not for someone reading the
     rule: the verdict first, then the one fact behind it. It said "no river within 5 km is at its
     warning mark, which is what makes a siren sound — read as a stuck relay and left out of the
     alert list", which is three clauses of plumbing and never answers "so is there a flood or not".
     `5 km`, `warning mark`, `stuck relay` and the alert list are all our vocabulary, and a reader
     who wants to check us has the rivers on the same map, one tap away.
     No hedge, by the writing standard and because a hedge would be dishonest twice over: we have
     already acted on this judgement — the station is out of the alert list, off the badge and off
     the ticker — so softening the words on the one screen that explains it would hide a decision
     rather than qualify it. Say it plainly and let it be checked. */
  /* The band is outside the state test, so an out-of-contact siren draws one too. It used to get the
     block alone, which left the one kind whose whole question is "and for how long" as the one kind
     with no timeline. It has no samples in the window — that is what being out of contact means
     here — so what it draws is the empty rail across the full twelve hours. See `sirenBand()`. */
  /* **The state and the band are two segments, and they were one.** They answer two questions and
     one title cannot head both: the state answers `is it sounding` and the band answers `for how
     long`. Every other kind already splits the two that way, so a siren carrying `Right now` over a
     12 hour timeline was the one card where a title named half of what sat under it. */
  const stuck = s.kind === 'siren' && s.backed === false;
  const siren = s.kind !== 'siren' ? '' : hasInfo(s)
    ? `<div class="state ${s.status > 0 && !doubted(s) ? 'on' : 'off'}">${s.status > 0 ? 'TRIGGERED' : 'IDLE'}</div>
       ${stuck ? `<div class="muted">Faulty signal. ${faultWhy(s)}</div>` : ''}`
    : '<div class="state">OUT OF CONTACT</div>';
  const gauge = s.kind !== 'gauge' ? '' : gaugeBlock(s);

  // A camera shows its own view. The offer of the nearest one, and a camera card's offer of the
  // nearest water level, are both in the card header now — see nearBtn() above.
  const still = s.kind !== 'camera' ? ''
    : s.image ? camImg(s, `Latest still from ${s.name}`) : camNone;

  /* One segment per block, as an M3 list at `appearance: segmented`. The blocks were a loose run
     inside one filled card, so a meter, a metric row and a graph all read as one wall. Each answers
     a different question, and a segment is what says so.

     **Every segment carries a title, and the pair is `[title, block]`.** Five words cover every kind
     this app draws: `Right now` for a reading at this moment, `Trend` for where it is going,
     `History` for a siren's log, `Totals` for the accumulation chart, and `Latest still` for a
     picture. `trendBlock()` names the middle two.

     **An empty title means the block writes its own.** `rainState()` states `Right now` and
     Everything else is titled here, where the kind is known. Rainfall's totals ride inside its
     `Trends & Totals` segment, so `rainAcc()` writes no title of its own there.

     **A block this kind does not draw makes no `<li>`.** The filter runs before the wrap, so
     `:first-child` and `:last-child` reach the blocks a reader can see and the group takes its
     outer corner on the real ends. A river draws three segments and a camera one.

     **A group of ONE item takes no title, because the section head already named it.** A title over
     the only thing under it states the section twice. The camera is the only kind that reaches it
     here, and the weather section and the nearest-camera section reach it for the same reason. */
  const segs = [
    ['Latest still', still],
    ['Right now', siren],
    ['Right now', gauge],
    ['', wet],
    ['Right now', s.kind === 'river' ? meter(s) : ''],
    [trendTitle, trend],
  ].filter(([, h]) => h && h.trim());

  return `<ul class="sbody">${segs.map(([t, h]) =>
    `<li>${segs.length > 1 && t ? SUB(t) : ''}${h}</li>`).join('')}</ul>`;
}

/* One clock, at the precision the fact needs.
   A reading taken today is answered by its time. The date is today on every live station, so
   `Updated 14/08/2026 15:45` spent ten characters saying so. A reading from any other day is
   answered by its date: `Last reported 19/09/2025 12:15 · 7892.0h ago` put a minute hand and an
   elapsed figure on a sensor eleven months dead, and neither says anything the date does not. Four
   stations in the payload are past 6,500 hours.
   `ago()` has no unit above hours, which is what printed `7892.0h`. It is not fixed, because this
   was its only caller that could overflow — a camera frame and the poll clock are the two that
   remain, and both stay inside the range it was written for.
   ponytail: a string compare, not a parse. JPS stamps `DD/MM/YYYY HH:MM:SS` in MYT and `en-GB`
   formats a date the same way, so the same-day test costs one `startsWith` on either shape. */
const MYT_DATE = new Intl.DateTimeFormat('en-GB',
  { timeZone: 'Asia/Kuala_Lumpur', day: '2-digit', month: '2-digit', year: 'numeric' });

export const stamp = t => {
  // A unix instant (MET's issue time) is rendered into the feed's own shape first, so one rule reads
  // both. `|| s` covers a stamp that carries a date and no clock.
  const s = typeof t === 'number' ? `${MYT_DATE.format(t)} ${MYT_CLOCK.format(t)}` : noSec(t);
  return s.startsWith(MYT_DATE.format(new Date())) ? s.slice(11) || s : s.slice(0, 10);
};

/* The one place a timestamp is printed, and it now sits inside `dots()` rather than under the card.
   Three facts, all about the plumbing: whether we are hearing from the station, the stamp on the
   last thing it sent, and which of the three feeds won the reading. The stamp is printed at the
   precision its age needs — see `stamp()` above. Elapsed time is gone: it was appended on a stale
   station, where the date already answers the question, and it is the half of the line that reached
   `7892.0h ago`.
   Not a button. It is the panel's first item because it is what the ignore action underneath it is
   read against: you silence a sensor after you decide you cannot trust it. */
function sourceInfo(s) {
  const t = s.updated || s.shot;
  const when = t
    ? `${s.online ? 'Updated ' : 'Last reported '}${stamp(t)}`
    : s.online ? '' : 'Never reported';
  /* The connection state is a badge, not a glyph and a word. It is the one thing in this panel that
     is a *state* rather than a fact, and the badge is what this app already uses to say so — the
     same pill the card's own header wears. Green when we are hearing from the station, grey when we
     are not, which is the grey `hasInfo()` paints everywhere else for the same reason. */
  return `<div class="mi info">
      <span><span class="badge" style="--c:${s.online ? 'var(--s-normal)' : NO_INFO}"
          ><i class="i i-${s.online ? 'wifi' : 'wifi_off'}"></i>${s.online ? 'Online' : 'Offline'}</span>${
        when ? `<br><small class="muted">${when}</small>` : ''}${
        SOURCES[s.source] ? `<br><small class="muted">Via ${SOURCES[s.source].name}</small>` : ''}
      </span>
    </div><hr>`;
}

/* Where the station is, and only what is known. `basin n/a` drew on 287 of 679 stations and
   `district n/a` on none — the first states a gap in the feed rather than a fact about the place,
   and the second is a branch nothing can reach. An absent part is dropped and its separator goes
   with it. */
const region = s => {
  const bits = [[s.district, s.state].filter(Boolean).join(', '), s.basin].filter(Boolean);
  return bits.length ? `<div class="subtitle">${bits.join(' · ')}</div>` : '';
};

/* The card's title is also the way back to its pin. The panel does not move when the map does, so a
   pan or a zoom leaves a reader holding a card with no idea which part of the screen it describes —
   and the card is often opened from a list, a search or the alert panel, where the map was never
   looked at. `data-go` is the jump every other list already uses (see ui.js), so this costs one
   attribute: it centres the pin and names it on the map for the length of the ripple.
   Emitted after the heart, because the CSS reserves that corner with an adjacent-sibling rule. */
const goName = (s, name) =>
  `<div class="popname" data-go="${s.id}">${titleCase(name)}</div>`;

/* This code reads the hour in Malaysia. It does not read the hour where the reader sits.
   Every time on this page is MYT, because JPS stamps its readings that way. A moon beside a
   reading stamped 14:00 is a contradiction. Night runs 19:00 to 06:59. Near the equator the sun
   moves by under half an hour across the year. A fixed pair of hours needs no almanac. */
const MYT_H = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Kuala_Lumpur', hour: '2-digit', hour12: false,
});
/* `clock` is "HH:MM" in Malaysian time, or absent for the hour in Malaysia now. A stack of cards
   reaches three hours out and can cross 19:00. So each card reads its own clock rather than one
   hour for all of them. Night runs 19:00 to 06:59. Near the equator the sun moves by under half an
   hour across the year. So a fixed pair of hours needs no almanac. */
const night = clock => {
  const h = clock ? +clock.slice(0, 2) : +MYT_H.format(new Date());
  return h >= 19 || h < 7;
};

/* One glyph name for a rung. Only a clear sky has a night form.
   `pin` picks the map's ladder — see WEATHER in config.js for why the two differ at rung 2. */
/* **It took a `sky` refinement for a while and it does not now.** A cloud glyph on rung 0 and a
   bolt on the wet rungs both came off the MET DAILY forecast, and the repository owner cut them on
   2026-08-25. See `WEATHER` in config.js. */
export const wxIcon = (r, { clock, pin } = {}) => {
  const w = WEATHER[r] || WEATHER[0];
  if (night(clock) && w.night) return w.night;
  return (pin && w.pin) || w.icon;
};

/* The `--wx-*` tone that belongs to a glyph, read off the glyph itself. So the mark and its colour
   cannot drift: a night form and a rung both answer here through `wxIcon()` alone, and this holds
   no ladder of its own to keep in step with that one.
   The moon is the one tone with no pin behind it. `--wx-clear` is a gold that says daylight, so a
   clear night wearing it states the wrong half of the sky. */
const WX_TONE = { sunny: 'clear', clear_night: 'moon',
  rainy_light: 'rain', rainy_heavy: 'heavy' };
export const wxTone = (r, o) => `var(--wx-${WX_TONE[wxIcon(r, o)] || 'clear'})`;

/* The weather section's ⋮, and it holds provenance alone. Every other ⋮ on a card carries actions
   under the same block — favorite, map link, ignore — and not one of them applies here. A favorite
   is a place, a map link is a coordinate, and `PREFS.ignored` silences a sensor. The weather is none
   of those, and an action that acts on nothing is worse than an absent one.
   Two facts, the same two `sourceInfo()` gives a sensor: when the reading was made, and who made it.
   `stamp` is MET's own issue time and never our poll time, so the clock is the one MET published.
   It goes through `stamp()`, the same rule a station's reading takes, which is what `· 25m ago`
   used to be for: `14:50` alone could not say whether MET had been quiet since yesterday, and a
   stamp that prints the date the moment it is not today can.
   The nearest point and its distance are NOT here. They spent a revision in this menu, on the
   reading that a claim from 14 km away is a different claim from one made next door, and the ⋮ is
   where this app puts that kind of doubt. The doubt turned out to be the reading itself. `MET_KM`
   The distance IS here, and the point is not. The point names the reading and belongs in the head,
   beside the word Weather, where every other sensor on the card names its own. The distance is a
   number, and a number in a head is a claim the other heads then have to answer: a camera would owe
   its metres, a river its own. This card holds one distance in one place and this is the place.
   Two facts, then, and both are about the plumbing: when MET issued this, and how far away. */
const wxDots = m => `<button class="icon dots" popovertarget="mnu-met"
    data-tip="Details" aria-label="Details about this weather"><i class="i i-more_vert"></i></button>
  <div id="mnu-met" class="menu surface" popover>
    <div class="mi info"><span>
      ${!m.stamp ? '' : `<small class="muted">Updated ${stamp(m.stamp * 1000)}</small><br>`}
      <small class="muted">Via ${MET_NAME}${m.km == null ? '' : ` · ${m.km} km`}</small>
    </span></div>
  </div>`;

/* The MET section. Two cells, `Now` and `Later`, each one glyph beside the words that belong to it.
   This section appears once per card and never once per sensor. Rain over a place is one fact, and
   sourceInfo() already taught this app what a per-place fact costs when it repeats down a mast.
   The point sits in the section head, in the `.muted` slot every other sensor head on this card
   uses for the same job. A camera section prints its own station name there, and this prints where
   the forecast was read. One slot, one meaning: what this reading is about, when the heading beside
   it does not say. `.sensorhead .muted` already right-aligns it and truncates it, so this costs one
   span and no rule. The distance stays in the ⋮ and the note on `wxDots()` says why.
   Two other placements came first. Beside the heading at the top of the card, where the place name
   competed with the station name. Then inside the ⋮ with the distance, which is a tap away and
   therefore unread. Both cost the same thing: without a visible name, a card states a local
   forecast from a point up to `MET_KM` away and gives a reader nothing to weigh it against. The
   point for ULU YAM is 11.7 km off over high ground, and `MET_KM` reaches 16.5 km. The gate above
   guarantees `at` is there, because MET fills it with `now`.
   `Later` reads rung, the worst rain in the three-hour window, so the glyph and the sentence beside
   it describe one window. It read hr1 once, which drew a clear sky next to the words `Rain 12:00`.
   hr1 stays in the payload to answer a different question: will it rain in one hour.
   The section is all or nothing. 53 of 677 stations sit inside a forecast district but outside
   MET_KM of any nowcast point, so they carry a temperature and no rain at all. That drew a heading,
   a glyph and two numbers under the word `Now`, which reads as a weather panel that failed to load
   rather than as the two facts MET published. A half-drawn section costs a reader more than the
   temperature is worth, so a station missing any part of the outlook shows no weather at all. The
   grid's first column stays `auto`, because a cell must still size to itself and not stretch. */
/* --- the weather list item, shared -------------------------------------------------------------
   **TWO surfaces draw a weather reading, and both draw M3's two-line list item.** They are this
   card's weather section, and every half hour in the weather panel's stack. `js/wx.js` imports
   these, so the markup is stated once and `.wxstep` in `css/map.css` states the numbers once.
   It lives HERE and not in `js/wx.js`, because `wx.js` already imports this module. The other
   direction is a cycle. */

/* The leading slot is M3's avatar, a 40px tinted disc under the weather glyph. `--c` is written on
   the element, off `wxTone()`, so the disc and the map pin agree about every rung.
   The `now` flag and its accent outline are gone since 2026-10-15. The panel's stack marks the now
   step with a subheader, in `js/wx.js`. */
export const wxItem = (icon, tone, head, sub, trail = '') =>
  `<li class="wxstep">
      <span class="avat" style="--c:${tone}"><i class="i i-${icon}" aria-hidden="true"></i></span>
      <div class="wxtext"><b>${head}</b>${sub}</div>
      ${trail}
    </li>`;

/* The supporting line: the clock in the panel's stack, and the span on this card. */
// A bare clock is a timestamp and takes the mono face. `Until 19:30` holds a word and stays Roboto.
export const wxWhen = t => `<span class="wxwhen${/^\d{1,2}:\d{2}$/.test(t) ? ' num' : ''}">${t}</span>`;

/* The supporting line for the reading happening NOW. A play arrow and the word, in the accent and
   in bold, standing where the clock stands. A supporting line answers which moment the row states,
   and `Now` answers it.
   A `<span>` and NOT a `<b>`. `.wxstep .wxtext b` is two classes and an element, so it beats a
   two-class rule on this box. As a `<b>` the marker drew at the headline's own 16/24 and stood the
   headline 2px higher than every other row's. The weight is in the stylesheet instead. */
export const WX_NOW =
  '<span class="wxnow"><i class="i i-play_arrow" aria-hidden="true"></i>Now</span>';

/* The trailing slot: the day's two ends, high over low on two lines. The arrow says which end each
   figure is and its colour says it a second time, so the pair needs no word. `aria-label` carries
   the words for a reader who hears the card.
   The order is the MARKUP's and never a `column-reverse`, so a screen reader hears what the eye
   reads. */
export const wxTemps = (tmax, tmin) => `<div class="wxtemps">
      <span class="wxt num hi" aria-label="High ${tmax} degrees">
        <i class="i i-arrow_upward" aria-hidden="true"></i>${tmax}°</span>
      <span class="wxt num lo" aria-label="Low ${tmin} degrees">
        <i class="i i-arrow_downward" aria-hidden="true"></i>${tmin}°</span>
    </div>`;

function metSection(s) {
  const m = s?.met;
  // ponytail: one gate for the whole section, shared with nearestWx(). Widen only if a partial shape
  // is worth drawing again.
  if (!hasWx(m)) return '';

  /* **THE HEADLINE IS THE LADDER'S OWN WORD, and never a phrase written here.** The repository
     owner asked for that on 2026-08-25. The dry case read `No rain`, which is a fifth name for a
     rung the app already calls `Clear` on the map, in the legend, in the weather panel and on the
     pin. One name for one thing is a rule this repo already states.
     The ladder is `Clear`, `Rain` and `Heavy rain`, and that is the whole of the nowcast's own
     vocabulary. Two more words, `Cloudy` and `Thunderstorm`, came off the MET daily forecast for a
     while and the repository owner cut both the same day. */
  const later = m.rung ?? 0;
  const w = r => WEATHER[r] || WEATHER[0];
  const word = r => w(r).line || w(r).word;

  /* Four shapes, and every one names both ends. `until` says the rain ends. `past` says the MET
     outlook ended, and never that the rain did. A fifth shape for the dry case: `metSpan()` returns
     null when no step in the window is wet, so there is no span to word. The window answers there.
     **The sentence SPLITS across the item's two lines now.** It was one string, and it opened with
     the same weather word the headline states. So the headline and the line under it said
     `Heavy rain` and then `Heavy rain until 19:30`, 20px apart. The headline keeps the weather and
     the supporting line keeps the span, which is the split every item in this component obeys. */
  const span = `${m.from ? `from ${m.from}${m.open ? ',' : ''} ` : ''}${m.open ? 'past' : 'until'} ${m.to}`;
  // Sentence case, the rule every rendered string here obeys. `cap()` in util.js works per word and
  // lowercases the rest, so it is the wrong tool and it is not exported either.
  const laterWhen = m.rung == null ? 'In the next 3 hours' : span[0].toUpperCase() + span.slice(1);

  /* Two M3 list items, one per question. `Now` states the sky at this moment and the day's two
     ends. The second states what happens next and when.
     **They were two cells of a `1fr 3fr` grid inside ONE segment**, each one a glyph over a title,
     with the whole state on `data-tip` and nothing written out. The repository owner asked for the
     component on 2026-08-25, one pane over, and this card stands in the same pane. A head over two
     cells here and a head over a list there is one component in two shapes. */
  return sensorSec('@met', `${kindGlyph('partly_cloudy_day', 'var(--k-weather)')}
        <b>Weather</b>
        <span class="muted">${m.at}</span>
        ${wxDots(m)}`,
      `<ul class="sbody">
        ${m.now == null ? '' : wxItem(wxIcon(m.now), wxTone(m.now), word(m.now), WX_NOW,
          m.tmax == null ? '' : wxTemps(m.tmax, m.tmin))}
        ${m.hr1 == null ? '' : wxItem(wxIcon(later), wxTone(later), word(later), wxWhen(laterWhen))}
      </ul>`);
}

export function popup(s) {
  const kind = KINDS[s.kind];
  const tone = hasInfo(s) ? kind.color : 'var(--muted)';
  /* Place first, sensor second: you look up a popup by where it is, and the kind answers the
     follow-up question ("what is this reading?") rather than the opening one.
     The kind is said twice, and the two say it to two readers. The badge in the header answers
     "what is this place" at a glance, which is what a Monitoring Station's row of badges answers on
     the other card. The section heading below answers "what am I looking at" over the reading
     itself, which is the section a Monitoring Station gives each of its sensors. A node card and a
     station card now draw the reading the same way.
     One control in the corner, on the close button's line, and it is the ⋮. A favorite heart held
     that slot, and then a webcam glyph beside the heart — two controls owing the title 108px of a
     328px line, and standing a hair above the district under them. Both are rows in this menu now,
     which is the same menu that has always carried the favorite for the sensors listed on a mast and
     on the "near this point" card. The corner costs the title 68px for one control rather than 108
     for two, and the rows state a station name, a distance and a reading in text that a glyph could
     only have put in a `title`.
     Emitted first, because the CSS reserves the room with a sibling rule. */
  const near = s.kind === 'camera' ? levelLink(s, nearestLevel(s)) : camLink(s, nearestCam(s));
  return `<div class="pophead">
      ${dots(s, near, true)}
      ${goName(s, siteName([s]))}
      ${region(s)}
      ${kindRow([s])}
    </div>
    ${metSection(s)}
    ${sensorSec(s.id, `${kindGlyph(kind.icon, tone)}<b>${kind.one || kind.label}</b>`, sensorBody(s))}`;
}

/* One mast, several sensors: a rainfall gauge, a river gauge, a siren and a camera are published as
   four stations at one coordinate, and drawing four pins on top of each other made a place look like
   four places. The site gets one pin and one popup — the place named once, then a section per
   sensor. Members arrive already sorted by how much each matters (see render.js). */
/* `leads` ranks the camera last — it is the least urgent *reading*. In a popup it is the opposite:
   the picture is what you opened the pin to look at, and scrolling past four sensors to reach it
   defeats the point. Stable sort, so everything else keeps the order render.js chose. */
const camFirst = members =>
  [...members].sort((a, b) => (b.kind === 'camera') - (a.kind === 'camera'));

/* One chip per KIND, never one per sensor. A place carrying two sirens drew `Siren` twice, which
   reads as a rendering fault rather than as two sirens — the chips answer `what is this place`, and
   `Siren Siren` answers it twice instead of counting. So a repeated kind takes a multiplier and the
   row states each kind once. A single sensor of its kind carries no `×1`: the count is only worth
   printing where it is not the obvious one.
   **A `Map` because it keeps insertion order**, which is the order `render.js` ranked the members
   in. Sorting the kinds here would put the lead sensor's chip somewhere other than first.
   **The colour folds with OR, not with the first member.** Grey is this app's "no reading", and a
   chip covering two sirens where one reports is a chip over a place that reports. It goes grey only
   where none of them does — a station with no reading must never look confident, and a station with
   one must not look dead. */
/* **A glyph per kind, not a chip, since 2026-11-27 (MIGRATION.md Phase 1.2).** The owner cut the
   chips and kept the glyphs: `<camera> <water level> <siren> ×2 <flood gauge>`. The row carries
   `.subtitle`, so the count is set in the subtitle face under the place line.
   **A glyph alone names nothing to a screen reader**, so each one is `role="img"` with the kind's
   name, and `data-tip` shows the same words on hover and on tap. `title` never opens on a phone. */
const kindRow = members => {
  const by = new Map();
  for (const m of members) {
    const g = by.get(m.kind);
    if (g) { g.n++; g.info ||= hasInfo(m); } else by.set(m.kind, { n: 1, info: hasInfo(m) });
  }
  return `<div class="kindrow subtitle">${[...by].map(([kind, g]) => {
    const k = KINDS[kind], name = (k.one || k.label) + (g.n > 1 ? ` ×${g.n}` : '');
    return `<span class="kg" role="img" aria-label="${name}" data-tip="${name}"
            style="--c:${g.info ? k.color : 'var(--muted)'}"><i class="i i-${k.icon}" aria-hidden="true"></i>${
            g.n > 1 ? `<span aria-hidden="true">×${g.n}</span>` : ''}</span>`;
  }).join('')}</div>`;
};

export function sitePopup(members) {
  if (members.length === 1) return popup(members[0]);
  const lead = members[0];
  const title = siteName(members);
  const hasCam = members.some(m => m.kind === 'camera');
  /* Set only when every sensor here is a favorite, because this row acts on all of them and has to
     state exactly what one press will undo. The pin on the map uses the opposite rule — any one
     favorite draws a heart — because that badge is an indication and not a control. */
  const favAll = members.every(isFav);
  const favIdList = members.map(m => m.id).join(',');

  /* The mast's menu holds the corner beside the close button, the same slot a single-sensor card
     gives its sensor's ⓘ. A sensor-count chip held it first, then the favorite heart, then the heart
     and a webcam glyph together — and by then the pair owed the title 108px of a 328px line. One
     control costs it 68. Emitted first, because the CSS reserves the room with a sibling rule. */
  return `<div class="pophead">
      ${siteDots(lead, title, favIdList, favAll, hasCam ? '' : camLink(lead, nearestCam(lead)))}
      ${goName(lead, title)}
      ${region(lead)}
      ${kindRow(members)}
    </div>
    ${metSection(lead)}
    ${camFirst(members).map(m => sensorSec(m.id, `
        ${kindGlyph(KINDS[m.kind].icon, hasInfo(m) ? KINDS[m.kind].color : 'var(--muted)')}
        <b>${KINDS[m.kind].one || KINDS[m.kind].label}</b>
        ${m.name !== title ? `<span class="muted">${m.name}</span>` : ''}
        ${dots(m)}`, sensorBody(m))).join('')}`;
}

/* "What is near where you are". The nearest camera's picture leads, then one section per kind with
   the full sensor body — meter, trend, sparkline, footer. A line of summary is enough to rank four
   stations and not enough to answer "is this bad?", which is the question anyone opens this card to
   ask.
   The one thing this card must say that a mast's need not is *where each sensor is*. On a station
   card the header names the place once and every sensor shares it. Here the four are four different
   places, so each section carries its own name, district and distance — and the name is the jump to
   it, because that station is somewhere else on the map.
   `NEAR_MAX_KM` bounds every kind but the camera. Past it the section says so rather than naming a
   sensor that shares no catchment with the point asked about. A siren 60 km from a reader was never
   a useful answer.
   This took a head and a cap as parameters while a searched place drew the same card with an accent
   badge. That card is gone — a place search now answers with the stations near it, listed in the
   search box itself (see `nearPlace` in ui.js) — and with one caller left the two parameters were
   two ways to build one card. Built fresh on every open, so it reflects the latest poll rather than
   the fix's own timestamp. */
/* The whole card for a reader standing outside the coverage area. It replaces `herePopup()` rather
   than adding a line to it, because every section that card draws is a claim about a sensor near the
   reader, and out here there is none to name. Four rows reading `No water level within 10 km` state
   a gap in the feed. This states a fact about the place.
   **The head is the one `herePopup()` draws**, so the pane's app bar is filled the same way on both
   cards — `openSide()` lifts `.popname` and the `.subtitle` line under it out of `.pophead`, and a card
   missing either empties that slot. The accuracy line stays: the fix is still a fix, and the radius
   is the one thing about it this app can still state.
   The glyph is `location_disabled`, which `#locate.fail` already wears. A control that cannot help
   and a place this map cannot answer for read as one refusal. `.outside` in css/base.css holds the
   size and the muted ink, and the hue does not move: the palette rule keeps amber and red for a
   station in trouble, and a reader outside Selangor is not one. */
export const outsidePopup = e => `<div class="pophead">
    <div class="popname"><i class="i i-my_location" style="color:var(--me)"></i> Your Location</div>
    <div class="subtitle">Accurate to ${Math.round(e.accuracy)} m</div>
  </div>
  <div class="outside">
    <i class="i"></i>
    <b>You are outside the coverage area</b>
    <span>This map covers Selangor, Kuala Lumpur and Putrajaya.</span>
  </div>`;

export function herePopup(e, loaded) {
  if (!loaded) return '<b>Your Location</b><br><span class="muted">Stations still loading…</span>';
  const at = e.latlng;
  /* Weather mode draws no station pin, so a card naming the four nearest sensors and the nearest
     camera points at five places the map does not draw. That is the same disagreement the layer
     switch closes a station card for. This card keeps the layer the reader is on instead.
     On that layer this function draws one line and nothing else. `hereCard()` in wx.js has already
     answered, with the full forecast a weather pin opens, and locate.js reaches this only where
     that answer was empty. So the line is the whole of what is left to say. The smaller weather
     summary below it is the station card's, over a point read through a station, and one fact does
     not get two looks. */
  const wxOnly = PREFS.mapLayer === 'weather';
  const rows = wxOnly ? '' : ['river', 'rainfall', 'siren', 'gauge'].map(k => {
    const kind = KINDS[k];
    let s = nearestOf(k, at);
    if (s && distKm(at, s) > NEAR_MAX_KM) s = null;
    /* `title`, not `head`: the card's own head is written below, and shadowing that name inside the
       callback would put a sensor's glyph where the card's badge belongs. */
    const title = `${kindGlyph(kind.icon, s ? kind.color : 'var(--muted)')
      }<b>${kind.one || kind.label}</b>`;
    // nearestOf() only ever returns a station that is reporting, so there is no "no reading" case
    // here — either the nearest one inside the cap has something to say or nothing does.
    if (!s) return sensorSec(`@none-${k}`, title,
      `<div class="muted">No ${kind.label.toLowerCase()} within ${NEAR_MAX_KM} km</div>`);
    return sensorSec(s.id, `${title}
        <span class="muted">${distKm(at, s).toFixed(1)} km</span>
        ${dots(s)}`,
      `<div class="place" data-go="${s.id}">${siteName([s])}</div>
      ${region(s)}
      ${sensorBody(s)}`);
  }).join('');

  /* The same weather section a station card draws, in the same slot — above the sensors, because
     rain over a place is one fact about the whole card rather than a reading belonging to one of the
     four sensors under it. The outlook hangs on a station, so this borrows the nearest one carrying a
     whole one, under `NEAR_MAX_KM`, the cap the rows above already state. Past it the card says
     nothing about the weather: the section names the MET point it was read at, and a point borrowed
     through a station further away than any sensor this card will list is a claim about somewhere
     else. */
  const wx = wxOnly ? null : nearestWx(at);

  /* The head is the one every station card draws: a `.popname` title, then a muted line under it.
     A badge said it before, which is the slot a station card gives its sensor kind, and this card
     names no kind. It also read `You are here`, where a title reads as a place. The glyph is the
     one `#locate.on` carries, which is the state that button is in whenever this card can open. So
     the title and the control that opened it agree.
     It goes nowhere on a press: `.popname` without `data-go` is the shape the alert panel's own
     head already uses. */
  return `<div class="pophead">
      <div class="popname"><i class="i i-my_location" style="color:var(--me)"></i> Your Location</div>
      ${/* Not `Accurate to about N m`. The figure is already a radius the browser is unsure of,
            so `about` hedges a number that is itself the hedge. */''}
      <div class="subtitle">Accurate to ${Math.round(e.accuracy)} m</div>
    </div>${wxOnly
      ? `<div class="sensor"><div class="muted">No weather within ${NEAR_MAX_KM} km</div></div>`
      : `${metSection(wx && distKm(at, wx) <= NEAR_MAX_KM ? wx : null)}${
          camNear(at, nearestCam(at))}${rows}`}`;
}


/* Hours are Malaysian, not the viewer's, so the axis agrees with every other timestamp on the page —
   JPS stamps its readings in MYT with no offset, and we print those verbatim. Reading the map from
   another timezone must not put "14:00" on the axis beside a reading stamped 06:00. */
const MYT_CLOCK = new Intl.DateTimeFormat('en-GB', {
  timeZone: 'Asia/Kuala_Lumpur', hour: '2-digit', minute: '2-digit', hour12: false,
});

// Tick spacings, coarsening until about five fit across the axis. All divide an hour evenly, so a
// tick always lands on a round clock time rather than an arbitrary offset from the first reading.
const TICK_STEPS = [900, 1800, 3600, 7200, 10800];   // 15m · 30m · 1h · 2h · 3h

/* Shared by all three graphs: the window (data extent, capped at SPARK_H), and ticks on round clock
   times inside it. MYT is a whole-hour offset, so rounding up to a multiple of the step in epoch
   seconds lands on :00, :15 or :30 as intended.
   `frame` overrides the window with an explicit `[t0, t1]`, and the siren band is the one caller
   that passes one — see `sirenBand()` for why a state timeline frames on the clock where a reading
   plot frames on its data. With a frame the points may be empty, so nothing here may index them.
   The `t <= last` half of the filter is a no-op for the other two callers, where `last` is already
   the newest sample. */
function timeAxis(points, frame) {
  const last = frame ? frame[1] : points.at(-1)[0];
  const t0 = frame ? frame[0] : Math.max(points[0][0], last - SPARK_H * 3600);
  const inWin = points.filter(([t]) => t >= t0 && t <= last);
  const t1 = last, secs = t1 - t0;
  const x = t => ((t - t0) / (secs || 1) * 100).toFixed(2);

  const step = TICK_STEPS.find(s => secs / s <= 5) ?? TICK_STEPS.at(-1);
  const ticks = [];
  for (let t = Math.ceil(t0 / step) * step; t <= t1; t += step) {
    ticks.push({ x: x(t), at: MYT_CLOCK.format(t * 1000) });
  }
  /* The right edge, named. Every other label is a clock time, so the end of the line was one more
     hour to read against the clock in the corner of the screen — and it is the end a reader looks at
     first. `now` says which end that is without a second reading of the axis.
     It is the *newest sample*, not the wall clock, and those are up to half an hour apart: JPS moves
     a value about every 25 minutes. Within the hour that is what "now" means for this station,
     because there is nothing more recent to have. Past an hour the graph has stopped being current
     and takes no label at all rather than a false one — the same rule the rest of the app follows
     for a reading it can no longer vouch for.
     `now: 1` keeps it off `rules()`: a vertical line on the border of the plot is not a gridline. */
  if (Date.now() / 1000 - t1 < 3600) {
    /* No room for both labels at that end. `now` hangs left of the edge, a clock label is centred on
       its tick, so the two need half of `17:30` plus all of `now`: about 40px. On a 280px plot that
       is 14%, and the 8% that stood here let `17:30now` print as one word. Every axis has a tick
       every 25% or wider at 6 hours, so this drops at most the one label nearest the edge. */
    if (100 - ticks.at(-1)?.x < 15) ticks.pop();
    ticks.push({ x: '100.00', at: 'now', now: 1 });
  }
  return { t0, t1, secs, inWin, x, ticks, step };
}

/* A label is centred on its tick, unless that would hang it over an edge of the panel — then it sits
   inside the edge instead. The shift is decided from where the tick is on the axis, which is the
   thing that actually decides whether it fits. CSS used to do it with `:first-child` and
   `:last-child`, which is a guess at the same question: it is right whenever the first tick is at 0
   and the last at 100, and wrong the rest of the time. With one tick on the graph it was both, the
   right-hand rule won, and the only label on a new station's graph was dragged off the left of the
   card.
   8% of a 300px panel is 24px, and a label is about 34px wide — so a tick inside that band cannot be
   centred without crossing the edge, and outside it always can. */
const axisHtml = ticks => `<div class="axis muted" aria-hidden="true">${ticks.map(t =>
  `<span${t.now ? '' : ' class="num"'} style="left:${t.x}%;transform:translateX(${
    t.x < 8 ? 0 : t.x > 92 ? -100 : -50}%)">${t.at}</span>`).join('')}</div>`;

const rules = ticks => ticks.filter(t => !t.now).map(t =>
  `<line x1="${t.x}" x2="${t.x}" y1="0" y2="28" vector-effect="non-scaling-stroke"/>`).join('');

/* What the hover readout says, baked here rather than shipped as bare numbers: each graph knows its
   own units and its own words for a value, and js/sparktip.js is deliberately one listener for all
   three. `[x%, label]` per sample, so the module needs no scale, no clock and no notion of what it
   is pointing at. Single-quoted attribute, because JSON quotes with double ones. */
/* How a sample's own status is dressed in the readout: the colour to print it in, and whether it
   earns a warning glyph. **A normal reading is printed plain** — the readout's own ink, black on
   white or white on black with the theme — because a colour on every sample is a colour that says
   nothing on the samples that matter. Only a sample past a published mark takes a hue, and every
   sample that takes one also takes the glyph: the colour and the triangle are one statement, so a
   tinted number can never be the only warning a reader has to notice.
   Keyed by kind because the ladders cross at different readings. A river takes the amber from its
   alert mark and the red at danger (`RIVER_COLOR`). Rainfall has no marks of its own, only JPS's
   four intensity classes, so it stays plain up to *heavy* — light and moderate rain is most of the
   rain there ever is, and a warning triangle on a drizzle is the cry-wolf failure the alert
   standard is about.
   **A flood gauge starts at rung 2 now, and it used to start at rung 1.** Rung 1 is real water
   under the first published mark, and it wore `--s-trace`. Under the three-colour rule that rung is
   the kind's own taupe, and a taupe number in a readout is a colour that says nothing. So the test
   is `c > 1`, which puts it back in step with the glyph beside it. Both start at the 0.15 m mark.
   This is not a new alert surface and does not widen `isCritical()`: it is a readout
   under a pointer, on a sample somebody went looking for, and it counts nothing, badges nothing and
   interrupts nobody. The alert standard is about what claims attention; this waits to be asked.
   The code itself is `api.php`'s — see `sparkPoints()`. Nothing here derives a status.
   A siren is the exception, and it needs no scorer anywhere: its samples *are* its status, 0 or 1,
   so it reads the value rather than a code. A sounding siren takes the danger red, the same answer
   `atDanger()` already gives for the pin beside it. Each scorer therefore takes both, and a kind
   that leaves a sample unscored hands its scorer `undefined` — every comparison below is false
   against that, which is the plain print. */
const TONE = {
  river:    c => [c > 0 ? RIVER_COLOR[c] : c < 0 ? NO_INFO : '', c >= 1],
  rainfall: c => [c > 2 ? RAIN_COLOR[c]  : c < 0 ? NO_INFO : '', c >= 3],
  gauge:    c => [c > 1 ? GAUGE_COLOR[c] : '', c >= 2],
  siren:    (c, v) => [v > 0 ? statusColor(3) : '', v > 0],
};

/* `[x%, text, colour, warn]` per sample. The last two are empty on a normal reading and on a kind
   with no status to give, and js/sparktip.js treats both as "print it plain" — so no reader needs a
   special case. */
const readout = (inWin, x, label, kind) => ` data-pts='${JSON.stringify(
  inWin.map(([t, v, c]) => {
    const [col, warn] = TONE[kind]?.(c, v) || [];
    return [+x(t), `${label(v)} · ${MYT_CLOCK.format(t * 1000)}`, col || '', warn ? 1 : 0];
  }))}'`;

/* Area fill under a line. Two stops rather than a fade to nothing: at the bottom the shape has to
   read as a mass, at the top it has to not compete with the line drawn on it. Ids are minted
   per call because several of these can be on the page at once — a duplicate id and every chart
   silently takes the first one's colour. */
let fillId = 0;
const areaFill = c => {
  const id = `af${++fillId}`;
  // `style`, not a `stop-color` attribute — the palette is `var()` tokens now (see config.js), and a
  // presentation attribute does not resolve one. Same rule as the siren band's bars below.
  return [id, `<defs><linearGradient id="${id}" x1="0" x2="0" y1="1" y2="0">
    <stop offset="0" style="stop-color:${c}" stop-opacity=".6"/>
    <stop offset="1" style="stop-color:${c}" stop-opacity=".1"/>
  </linearGradient></defs>`];
};

/* Whole hours. The decimal under ten hours claimed six-minute precision on a span nobody measures
   that finely, and three surfaces print it — a rainfall heading, a level graph's caption and a
   siren's quiet run. Rounded DOWN, not to nearest: every reader of this number reads it as ground
   covered, so a span stated short understates what was watched and a span stated long claims
   minutes that were never in the record. Minutes keep their rounding — under an hour the whole
   number is the fact. */
const spanText = secs => secs < 3600
  ? `${Math.round(secs / 60)} min` : `${Math.floor(secs / 3600)} h`;

/* Level over the last SPARK_H hours, plotted against the clock rather than against sample index.
   Sample index lied whenever polling was uneven — and it always is, because the cache only refreshes
   when someone loads the page. A flat stretch that was really a 6-hour gap looked identical to a
   flat stretch that was six hours of steady readings.

   The x axis spans the readings actually held, capped at SPARK_H hours. Times are 24-hour, like
   every other clock in this app and in the JPS data behind it. */
/* What colour each published mark line takes. Three marks and two colours: a sensor wears its kind,
   the alert amber or the danger red, and a mark line says which of those the reading is about to
   become. So the alert mark and the warning mark are one amber, exactly as the pin and the figure
   above them are. **The two lines are still told apart, by position and by the label on each.**
   A flood gauge publishes only the upper two marks and they land on the same two colours. */
const MARK_COLOR = { alert: 'var(--s-alert)', warning: 'var(--s-alert)', danger: 'var(--s-danger)' };

/* The max of a graph, marked at its column: a dashed rule down the plot and a glyph at the top. HTML
   over the plot and not SVG inside it, because the viewBox is stretched and a glyph would be too.
   It draws in the ink, and it was amber. See `.spark .peak` in css/base.css for why.
   The rule keeps the true column and the glyph moves off centre at the edges: a max at the newest
   sample is the ordinary case, and a centred glyph there hangs half its width off the plate.
   The words go in `data-tip`, never `title`, which never opens on a phone. */
const peakMark = (pk, x, label) => {
  const px = +x(pk[0]);
  return `<b class="peak${px > 94 ? ' er' : px < 6 ? ' el' : ''}" style="left:${px}%"
      data-tip="${label} · ${MYT_CLOCK.format(pk[0] * 1000)}"
    ><i class="i i-keyboard_double_arrow_up"></i></b>`;
};

/* `win` fixes the window to the last `win` hours on the clock, at any reading count, and drops the
   heading. The river card passes it and heads the graph `Trend` itself. See `sensorBody()`. */
export function sparkline(points, kind = 'river', st = null, win = 0) {
  points = points || [];
  /* The graph always draws, and no state of the station suppresses it. A window needs two readings
     to have a width, so with fewer than two the clock supplies one — the same frame the siren band
     takes, through the same `frame` parameter on `timeAxis()`. With two or more nothing changes: the
     axis still spans the readings held, capped at SPARK_H, so two hours of history draws as two
     labelled hours rather than a sliver at the edge of an empty 12-hour frame.
     The flood gauge is what needed this. All 36 of its stations were broken. 15 drew nothing behind
     a `history?.length` gate in `sensorBody()`, 18 hold a single sample, and even the 3 holding more
     have a data span of 0.0 h, because JPS stamps a batch of them to one time. Three rivers and
     eighteen rainfall stations sat in the same state.
     A graph with no readings is not an empty box. It draws the plate, the axis and the station's own
     marks, which is the scale with nothing on it — 0.15 m and 0.3 m on a flood gauge, the alert,
     warning and danger marks on a river. That is the question the card is opened with, and it is a
     true picture of a sensor this app holds no readings for. */
  const now = Math.floor(Date.now() / 1000);
  const { secs, inWin, x, ticks } = timeAxis(points, win ? [now - win * 3600, now]
    : points.length < 2 ? [now - SPARK_H * 3600, now] : undefined);

  const vals = inWin.map(([, v]) => v);
  const has = vals.length > 0;
  const lo0 = has ? Math.min(...vals) : 0, hi0 = has ? Math.max(...vals) : 0;

  /* The station's own marks, drawn across the graph.
     **A river draws every mark it publishes, always.** The question a reader brings to a river graph
     is "how far is this from trouble", and a graph that answers it only once the river is already
     close answers it exactly when it has stopped being the interesting question. The marks are the
     scale. Without them the shape is 8 cm of movement with nothing to measure it against, and the
     reader has to carry the numbers down from the meter by eye.
     The cost is real and is accepted: the y axis has to grow to hold a danger mark three metres up,
     so a calm river draws as a near-flat line along the foot of the graph. That is a true picture —
     the river *is* flat, three metres under its mark — and the trend figure beside the graph states
     the movement in m/h for anyone who needs the centimetres. This reverses the earlier rule, which
     drew a mark only within one *data span* of the readings to protect the shape, and left 89 of 105
     rivers with no mark at all on a quiet day.
     A flood gauge keeps the proximity rule. Its two marks sit at 0.15 m and 0.3 m of *depth over a
     spot*, so they are never far from the readings in the first place, and its axis crosses zero
     where a river's does not — there is no distant mark to reach for and nothing to gain. With no
     readings to be near, that filter has nothing to measure and every mark is drawn.
     No labels on them. Text in a stretched viewBox distorts, and the meter directly above names all
     three marks with their values, in these exact colours. */
  const named = kind === 'gauge' ? ['warning', 'danger'] : ['alert', 'warning', 'danger'];
  const top = st?.danger ?? st?.warning ?? st?.alert;
  const first = st?.alert ?? st?.warning ?? top;
  const reach = (hi0 - lo0) || (top > first ? top - first : 1);
  const marks = !st ? [] : named.map(n => [n, st[n]])
    .filter(([, v]) => v != null
      && (kind !== 'gauge' || !has || (v <= hi0 + reach && v >= lo0 - reach)));

  /* With no readings the marks are the only scale the station publishes, so the axis comes from
     them — padded, or a mark lands along the edge of the plot instead of inside it. A station with
     neither readings nor marks gets a bare 0 to 1, which draws an empty plate and divides by 1. */
  const mv = marks.map(m => m[1]);
  const pad = mv.length > 1 ? (Math.max(...mv) - Math.min(...mv)) * 0.25
    : Math.abs(mv[0] ?? 0) * 0.1 || 1;
  const lo = has ? Math.min(lo0, ...mv) : (mv.length ? Math.min(...mv) - pad : 0);
  const hi = has ? Math.max(hi0, ...mv) : (mv.length ? Math.max(...mv) + pad : 1);
  const span = hi - lo || 1;
  const y = v => (26 - (v - lo) / span * 24).toFixed(2);
  const marked = marks.map(([n, v]) =>
    `<line class="mk" x1="0" x2="100" y1="${y(v)}" y2="${y(v)}" vector-effect="non-scaling-stroke"
      style="stroke:${MARK_COLOR[n]}"/>`).join('');
  const pts = inWin.map(([t, v]) => `${x(t)},${y(v)}`).join(' ');
  // The station's own colour, not a red-for-rising / green-for-falling line. Direction is already
  // stated next to it as a rate with an arrow, and a traffic-light hue on a *type* is the one thing
  // the colour language here does not allow — green on a graph reads as "fine", which is not
  // something a shape over 12 hours is entitled to say.
  const col = KINDS[kind].color;
  const [id, defs] = areaFill(col);
  // The max, marked where it happened. `>=` takes the latest of equal readings, which on a flat river
  // is the right edge and not the left. See `peakMark()`.
  const pk = has ? inWin.reduce((a, b) => (b[1] >= a[1] ? b : a)) : null;
  const peak = pk ? peakMark(pk, x, `Max ${pk[1].toFixed(2)} m`) : '';

  /* One reading is a dash at its own level, not a line and not a point. A line needs two readings,
     and a `<circle>` comes out an ellipse: the viewBox is stretched, which is the same reason the
     rain peak mark sits in HTML over the plot rather than inside it. A `<rect>` is stretched too,
     and it is a dash either way. */
  const body = inWin.length > 1
    ? `<polygon points="${x(inWin[0][0])},28 ${pts} ${x(inWin.at(-1)[0])},28" fill="url(#${id})"/>
       ${marked}
       <polyline points="${pts}" fill="none" vector-effect="non-scaling-stroke"
         style="stroke:${col}" stroke-width="2" stroke-linejoin="round"/>`
    : `${marked}${!has ? '' : `<rect x="${Math.min(+x(inWin[0][0]), 98.4).toFixed(2)}"
         y="${(+y(inWin[0][1]) - 1).toFixed(2)}" width="1.6" height="2" rx="1"
         style="fill:${col}"/>`}`;

  /* **The caption states the readings, never the axis.** It read `lo` and `hi`, which are the axis
     — and the axis grows to hold every mark a river publishes, so T.T.D.I JAYA captioned itself
     `3.42–8.30 m` over readings of 3.42 to 5.32, naming its danger mark as water that arrived.
     102 of 104 river graphs stated a range no reading had reached. This is the same rule `rainBars()`
     below already carries for its peak mark, broken at a second site by the later change that let
     the axis grow. Anything stating a graph's range reads the data.
     Two readings or it is not a range, so one reading and none carry no caption at all. */
  /* **The span moved into the heading, and the caption states the range alone.** Every block of a
     sensor's body is one segment of a segmented list now, and every segment carries a title. This
     graph's title is the ground it covers, which is the same heading `rainBars()` below already
     draws. Left in both places, the card printed `Last 9 h` over `3.42–5.32 m over 9 h`, which is
     one fact twice, 40px apart. The heading is a measurement rather than the `SPARK_H` cap, so a
     station watched for two hours says two hours. */
  return (win ? '' : SUB(`Last ${spanText(secs)}`)) + `<div class="spark"${
      has ? readout(inWin, x, v => `${v} m`, kind) : ''}>
    <svg viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true">
      ${defs}
      ${rules(ticks)}
      ${body}
    </svg>
    ${peak}
    ${axisHtml(ticks)}
    ${inWin.length > 1 && !win   // the card states Min and Max as rows above the graph
      ? `<div class="muted num">${lo0.toFixed(2)}–${hi0.toFixed(2)} m</div>` : ''}
  </div>`;
}

/* A siren's last 12 hours, as a band rather than a graph. Its samples are status codes, not a
   quantity, so there is no shape to plot: a polyline between them would draw ramps up and down that
   never happened, and an axis of "0-2" is not a number anyone reads. What the pin is opened to ask
   is "has this thing gone off today", and a strip that is either quiet or red answers it at a
   glance. Quiet is drawn in the outline colour, not green — the state block above already carries
   the green, and a 12-hour reassurance is more than a log of samples is entitled to give.

   **The frame is the clock, not the samples.** Every other graph here spans the readings it holds,
   because a reading exists only where it was taken. A state exists at every instant, so this one
   spans the last SPARK_H hours ending now and lets the samples colour parts of it. Anchored to the
   newest sample the way a river graph is, 103 of 212 sirens drew a window of zero width: a siren
   heartbeats daily and `.history.db` keys on the reading's own stamp, so an unchanged siren stores
   one row and the median siren holds exactly one sample in twelve hours.

   **A reading holds until the next one.** This app polls an online siren every few minutes and only
   stores a row when the siren's own stamp moves, so a hole in the record is the value not changing.
   The old rule cut each bar 15 minutes after its sample and left the rest blank, on the argument
   that an unbroken quiet band across a hole says the siren was silent in the same shape as one that
   was measured silent. That argument assumed a hole meant lost contact. It does not, and the cost
   of assuming it did was 103 sirens drawn as one sliver on an empty plate.

   **What the samples do not cover is drawn, not left blank**, as a hairline rail in `--s-none` —
   the token this app already uses for no reading. A rail and not a bar, because it is the absence
   of a state rather than a third one. Two spans get it: the time before the first sample, and the
   whole width on a siren that is out of contact. That second case needs no test of its own and must
   not grow one. `SPARK_WIN` is 12 hours and `SIREN_STALE` is 48, so a siren's last sample leaves
   this window a day and a half before the station is called out of contact — measured on the live
   payload, all 65 out-of-contact sirens hold no history at all. The geometry says it, so no flag
   has to stay in step with `hasInfo()`.

   No caption under it. It read `Silent for 9 h`, `Last sounded 14:22` or `Sounding since 13:50`,
   and the band now states all three: a rail with no bar on it, a red bar and where it starts, a red
   bar still running at the right edge. The hover readout names the hour on any sample.

   An empty band ships **no `data-pts`**. `show()` in js/sparktip.js takes the last sample at or
   before the pointer and destructures it, so an empty array throws a TypeError on every pointermove
   across the plate. A graph with nothing to say ships no attribute, which is the same contract that
   module already states for a kind with no status. */
// `win` hours replaces the SPARK_H frame and drops the heading, as it does on `sparkline()`.
export function sirenBand(points, win = 0) {
  const now = Math.floor(Date.now() / 1000);
  const { inWin, x, ticks } = timeAxis(points || [], [now - (win || SPARK_H) * 3600, now]);

  const rail = '<rect x="0" y="13" width="100" height="2" rx="1" style="fill:var(--s-none)"/>';

  const on = statusColor(3);
  const bars = inWin.map(([t, v], i) => {
    const end = inWin[i + 1]?.[0] ?? now;
    // A lone sample at the right edge has no width of its own; give it enough to be visible — and
    // pull it back inside the plot, because the newest sample sits *on* x=100 and `.spark svg` is
    // `overflow: visible`, so the minimum width would hang off the plate as a stray sliver.
    const w = Math.max(+x(end) - +x(t), 0.8), x0 = Math.min(+x(t), 100 - w);
    // `style`, not a `fill` attribute: var() in a presentation attribute is not reliable everywhere.
    return `<rect x="${x0.toFixed(2)}" y="9" width="${w.toFixed(2)}" height="10" rx="1"
      style="fill:${v > 0 ? on : 'var(--outline)'}"/>`;
  }).join('');

  // `.band` keeps the shorter box. A siren log is a state over time, not a shape — there is nothing
  // in it that a quarter more height would draw better, and the difference in height is what says
  // this is not a reading. See base.css.
  // Capitalised, because the readout prints this word where every other graph prints a number, and
  // a lower-case word beside `1.74 m` reads as a fragment of a sentence rather than a reading.
  /* **The heading states `SPARK_H`, not a measured span, and this band is the one graph where that
     is right.** Every other block here reads its span off the readings it holds. This one frames on
     the clock, so the ground it covers is the constant and never the record. A measured span would
     print `Last 0 min` on the 103 sirens of 212 that hold one sample. */
  return (win ? '' : SUB(`Last ${spanText(SPARK_H * 3600)}`)) + `<div class="spark band"${
      inWin.length ? readout(inWin, x, v => v > 0 ? 'Sounding' : 'Quiet', 'siren') : ''}>
    <svg viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true">
      ${rules(ticks)}${rail}${bars}
    </svg>
    ${axisHtml(ticks)}
  </div>`;
}

/* Rain over the same window — as bars, not a line.

   A line between two readings claims the values in between, which is meaningful for a water level
   (it really was somewhere between 1.74 m and 1.82 m) and meaningless for rainfall: 5 mm at 13:00
   and 0 mm at 14:00 does not mean 2.5 mm fell at 13:30. Rain is an amount collected over a period,
   so each period gets its own bar and no claim is made between them.

   One bar per clock hour, because `hourly` is a rolling one-hour total — the server buckets to
   RAIN_BUCKET for the same reason, so two samples 15 minutes apart can't show the same rain twice. */
// `win` works as it does on `sparkline()`: a fixed clock window and no heading of its own.
export function rainBars(points, win = 0) {
  points = points || [];
  /* Always drawn, on the same rule `sparkline()` above states in full: a window needs two readings
     to have a width, and with fewer than two the clock supplies one. 18 of 231 rainfall stations
     hold no history, 16 of them because they are offline, and each printed a sentence where a
     timeline belongs. An empty plot still carries its axis and its intensity classes. */
  const now = Math.floor(Date.now() / 1000);
  const { secs, inWin, x, ticks } = timeAxis(points, win ? [now - win * 3600, now]
    : points.length < 2 ? [now - SPARK_H * 3600, now] : undefined);

  /* A dry station draws its measured zeros. It used to print `No rain in the last 11 h` instead, and
     a sentence cannot say the two things this graph says. **A measured zero and a gap in the record
     are different facts**, and the plot already tells them apart: a run of zeros is a line along the
     floor, and a station we could not reach is a break in that line, because the segment loop below
     cuts wherever two readings sit more than an hour and a half apart. The sentence collapsed both
     into one claim about the whole window, and it was the same claim either way.
     It is also the rule the five totals beside it already obey — see the accumulation chart, where
     five flat columns keep a measured zero and an unanswered window visibly apart. */
  // `Math.max()` of nothing is -Infinity, which would carry into the axis and the mark filter, so
  // a station with no readings floors at zero and draws the classes against an empty plot.
  const hi0 = inWin.length ? Math.max(...inWin.map(([, v]) => v)) : 0;

  /* JPS's intensity classes, drawn across the plot — moderate at 10 mm/h, heavy at 30, the top class
     at 60. `RAIN_STOPS` holds the same boundaries for the heat gradient, so the graph and the map
     cannot disagree about where heavy rain starts, and index i is the lower bound of code i+1.
     Same rule as the level graph: a class is drawn only when it is within one data span of the
     readings, and the axis grows only that far, so the readings keep at least half the height. The
     axis is zero-based here, so the span is the peak itself — 4 mm/h of drizzle does not get its
     graph flattened to draw a line at 60. */
  const marks = RAIN_STOPS.map(([v], i) => [v, i + 1]).slice(1).filter(([v]) => v <= hi0 * 2);
  /* `|| 1` is what lets a dry station draw at all. With every reading at zero there is no peak and
     no class in range, so both the peak and the mark list are zero, and `y()` below divides by this.
     Left at zero it returns `NaN` for every point and the polyline never renders. The number itself
     does not matter — any positive axis puts a zero on the floor — so it is the smallest one that
     reads as arbitrary rather than as a threshold somebody chose. */
  const hi = Math.max(hi0, ...marks.map(m => m[0])) || 1;

  /* An area, not bars — but cut into segments wherever an hour is missing, so a gap in the record
     still draws as a gap. That was the whole reason bars were used here: an unbroken line across a
     six-hour hole says it did not rain, and it says it in the same shape as six hours of measured
     zeroes. The area is what changed; the honesty is not. */
  const y = v => (28 - v / hi * 26).toFixed(2);
  const segs = [[]];
  for (const p of inWin) {
    const prev = segs.at(-1).at(-1);
    if (prev && p[0] - prev[0] > 5400) segs.push([]);   // more than an hour and a half apart
    segs.at(-1).push(p);
  }
  const [id, defs] = areaFill(KINDS.rainfall.color);

  /* The peak, marked where it happened rather than stated in a line under the graph.
     **It reads `hi0` and not `hi`.** The caption it replaces printed `hi`, which is the axis
     maximum — the taller of the peak and the highest class drawn across the plot. So a station
     peaking at 37.5 mm with the 60 mm class on screen captioned itself `Peak 60 mm in an hour`, a
     figure no gauge had reported. The `· last 11 h` half of that caption is the heading above the
     graph now, so nothing of it is lost.
     Placed in HTML rather than in the SVG, because the viewBox is stretched with
     `preserveAspectRatio="none"` and anything drawn inside it is stretched with it — a glyph would
     come out squashed and a 1-unit rule would come out wide. `.spark` is already `position:
     relative` for the axis, so a percentage from the same `x()` the polyline uses lands on the same
     column.
     The words go in `data-tip` and not in a `title`, which never opens on a phone. `show()` in
     js/sparktip.js tests `[data-tip]` before `.spark[data-pts]`, so this label wins over the
     per-sample readout while the pointer is on it, and the readout takes every other column. */
  // `reduce` with no initial value throws on an empty array, and an empty plot is now a real case.
  const pk = inWin.length ? inWin.reduce((a, b) => (b[1] > a[1] ? b : a)) : null;
  // `mm/h` and not `mm in an hour`: the per-sample readout on every other column of this same graph
  // prints `mm/h`, so three words spelled out what one unit says beside it.
  // No mark on a dry station. `Max 0 mm/h` names a peak that did not happen, and a mark on a graph
  // with nothing to point at is the cry-wolf failure in miniature. See `peakMark()`.
  const peak = !hi0 || !pk ? '' : peakMark(pk, x, `Max ${pk[1]} mm/h`);

  /* The heading carries the span the old caption ended with. It states the ground the graph covers,
     which is what the reader needs before reading a shape off it — and it is a measurement, not the
     `SPARK_H` cap, so a station watched for two hours says two hours. A station with no readings
     says `Last 12 h`, which is the window the clock frame gave it and the ground the empty plot
     covers. The two early returns that used to stand here are gone — a sentence about a window and
     an empty plot make the same claim, and only one of them keeps the axis and the classes. */
  return (win ? '' : SUB(`Last ${spanText(secs)}`)) + `<div class="spark"${
      inWin.length ? readout(inWin, x, v => `${v} mm/h`, 'rainfall') : ''}>
    <svg viewBox="0 0 100 28" preserveAspectRatio="none" aria-hidden="true">
      ${defs}
      ${rules(ticks)}
      ${marks.map(([v, code]) => `<line class="mk" x1="0" x2="100" y1="${y(v)}" y2="${y(v)}"
        vector-effect="non-scaling-stroke" style="stroke:${RAIN_COLOR[code]}"/>`).join('')}
      ${segs.filter(s => s.length).map(s => {
        const pts = s.map(([t, v]) => `${x(t)},${y(v)}`).join(' ');
        // A lone reading has no line to draw, so it gets a sliver wide enough to see.
        if (s.length === 1) return `<rect x="${Math.min(+x(s[0][0]), 99).toFixed(2)}" y="${y(s[0][1])}"
          width="1.6" height="${(28 - y(s[0][1])).toFixed(2)}" fill="url(#${id})"/>`;
        return `<polygon points="${x(s[0][0])},28 ${pts} ${x(s.at(-1)[0])},28" fill="url(#${id})"/>
          <polyline points="${pts}" fill="none" vector-effect="non-scaling-stroke"
            style="stroke:${KINDS.rainfall.color}" stroke-width="1.5" stroke-linejoin="round"/>`;
      }).join('')}
    </svg>
    ${peak}
    ${axisHtml(ticks)}
  </div>`;
}

/* Rain totalled over five nested windows, as five columns on one plate.

   A column chart rather than a row of meters, because the five are a series and the eye reads a
   series across, not down. It takes the plate, the height and the label row from `.spark` above it,
   so a card carrying a line graph, a rain area and this reads as one family rather than three.

   This answers how much rain fell. It never answers how dangerous that is. `rainBars()` directly
   above already draws the JPS intensity classes across its plot, and `rainState()` above that
   prints the word — so this card answers the severity question twice before these columns start.
   There is deliberately no threshold mark here. Three sources were tried for one and each failed a
   different way, which the spec records in full:
   docs/superpowers/specs/2026-08-12-cumulative-rainfall-chart-design.md
   Anything proposing a fourth has to answer that section first.

   A window with no honest answer keeps its column and prints an em dash over an empty one, so the
   five are always in the same place and nobody has to work out which went missing. An asterisk
   marks a total this app worked out rather than read off a feed, and a second one marks a window it
   worked out over less ground than the label names. Neither mark carries a clock time, and that is
   deliberate: the shortfall is the fact a reader needs, and the hour the records happen to start is
   plumbing. `from` is `accFrom`, the oldest odometer sample this station holds, and only its PRESENCE
   is read — a gauge that publishes no running total has none, which is the one distinction the chart
   cannot draw for itself. Do not print its value. */
export function rainAcc(acc, from, head = true) {
  if (!acc) return '';
  const rows = ACC_ROWS.map(([k, label]) => [k, label, acc[k]]);
  if (!rows.some(([, , r]) => r)) return '';
  /* The tallest total takes the full height, so the shape is the comparison between the five and
     nothing else. A dry station draws five flat columns rather than one sentence, which
     `rainBars()` above does say. That sentence has to name a window, and the two long ones are
     exactly the windows a young archive cannot answer — "No rain in the last 72 hours" on a station
     whose 72 hour total is unknown is the claim this whole design refuses to make. Five columns
     keep a measured zero and an unanswered window visibly apart, which is the point of them. */
  const hi    = Math.max(...rows.map(([, , r]) => r ? r[0] : 0)) || 1;
  const star  = rows.some(([, , r]) => r && r[1]);
  const short = rows.some(([, , r]) => r && r[1] > 1);

  /* Two grids of the same five columns, and they line up because they share a column count, a gap
     and a padding. Neither measures the other.
     The value rides inside its own column rather than on a row above the plate. A row above needed
     the reader to carry a number sideways to the bar it belonged to, and five numbers over five
     bars is the moment that goes wrong. `.acccol` reserves the strip it sits in, so a full-height
     bar cannot reach it — see the padding note in css/base.css. */
  /* The asterisk marks the axis label, not the value. It says how a window was answered, and a
     window is answered the same way on every station — so it belongs to `24 h` rather than to
     `140.2 mm`. On the value it also sat between the number and the next column's number, which is
     the one place on this chart where a mark can be read against the wrong bar. */
  /* All three odometer windows can answer now, not only the two long ones. A station's running
     total — a portal station's own, built from its midnight column, or a Selangor station's
     year-to-date odometer where the portal does not carry it — answers `h3` the same way it answers
     `h24` and `h72`, wherever the feed publishes no 3 hour figure of its own. `h1` and `day` still
     come straight off a feed, and "the feed published none" is all there is to say about them. */
  const ODO = { h3: 1, h24: 1, h72: 1 };

  /* An empty column carried no readout at all, so a reader hovering the em dash learned nothing.
     The permanent dash now marks the stations the portal does not carry — those hold no running
     total of any kind, so none of the three windows above can subtract one. That is what the clause
     names, and it is the only window that stays permanently blank: measured on the live payload, 3
     of the 204 gauges that draw this chart carry it and none carries a bare one.
     **There is no "waiting" state and the `!from` guard is not one.** A short window answers off two
     odometer samples, so a gauge stops being unanswerable on its second stored reading. The guard
     exists for the single poll after a fresh `.history.db`, when a station holds one sample and no
     difference: it publishes a running total, so the clause is false on it. Keep the guard, and do
     not build a message behind it. */
  /* One sentence, not two. `Not measured. This gauge reports no running total.` states the outcome
     and then the cause, and the cause already implies the outcome — so the permanent case is named
     rather than qualified, and the waiting case keeps the short line on its own. */
  const blank = (k, label) => ODO[k] && !from
    ? `${label} · This gauge keeps no running total.`
    : `${label} · Not measured.`;

  const col = ([k, label, r]) => {
    if (!r) return `<div class="acccol" data-tip="${blank(k, label)}"><b class="muted">—</b></div>`;
    const [, , span] = r, mm = r[0];
    /* The measured span rides in the readout rather than on the chart. It answers "why does this
       say 24 hours when the archive has a hole in it", which is a question you go looking for
       rather than something to read at a glance. The span is the whole of what a short window has
       to add — it already says the measurement fell short, and by how much. The clock time it
       started at answers nothing a reader asked. */
    const tip = `${label} · ${mm} mm${span ? ` · measured over ${span} h` : ''}`;
    return `<div class="acccol" data-tip="${tip}"><b class="num">${mm}<small> mm</small></b><i style="height:${
      (mm / hi * 100).toFixed(1)}%"></i></div>`;
  };

  // `Totals` and not `Rain totals`: the section is already headed `Rainfall` two lines up.
  // `head` is false inside `Trends & Totals`, which already names it. See `trendBlock()`.
  return (head ? SUB('Totals') : '') + `<div class="acc">
    <div class="accplot">${rows.map(col).join('')}</div>
    ${/* No `.muted` on an unanswered label. `.accx` already paints every one of them `--muted`, so
          the class added no colour — and it carries `font-size: 12px`, which beat the 10px the row
          passes down by inheritance and drew `24 h` and `72 h` larger than their three neighbours.
          The em dash over the column is what says the window has no answer. */''}
    <div class="accx">${rows.map(([, label, r]) =>
      `<span${/\d/.test(label) ? ' class="num"' : ''}>${label}${
        r && r[1] ? `<sup>${'*'.repeat(r[1])}</sup>` : ''}</span>`).join('')}</div>
    ${star ? '<div class="muted">* Derived from archived readings.</div>' : ''}
    ${/* One sentence, and no clock time. The shortfall is the claim the mark makes, and the hour the
          records start at is a fact about this server rather than about rain. Both long windows carry
          this mark together on a young archive: they anchor to the same earliest record, so they draw
          one number twice, and the remark is what says why. The per-column readout carries the span,
          which is where a reader who wants the size of the shortfall goes. */''}
    ${short ? '<div class="muted">** Measured over a shorter period.</div>' : ''}
  </div>`;
}

