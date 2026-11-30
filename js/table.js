// The whole station set as a table — every mast, under its district, with a badge per sensor.
//
// The map answers "what is happening near here". This answers "what is there", which is a different
// question and a bad fit for pins: you cannot scan 435 pins, and a mast holding six sensors shows
// one. Same grouping as the map (a mast is a mast in both), so switching between them doesn't
// re-teach you the shape of the data.

import { KINDS, KIND_RANK, NO_INFO, camSrc } from './config.js';
import { state } from './state.js';
import { siteName, el, dkey, distKm, hasInfo, color, statusColor, scalePos, levelStops, leads, gaugeTone,
         gaugeColor, titleCase } from './util.js';
import { nearestOf, nearestCam } from './stations.js';
import { trendBlock, gaugeState } from './popup.js';
import { flashTo } from './map.js';


const rank = s => KIND_RANK.indexOf(s.kind);

/* Deliberately unfiltered by the drawer: this is "show me everything", and a table that quietly
   omitted the districts you switched off on the map would be the same trap as the empty map. The
   search box is the only filter here, and what it hides it hides in front of you.

   That used to make this the only place the cameras JPS publishes with no coordinate appeared at
   all, and it is not any more — the camera wall now draws a tile for every camera with a picture,
   these included. They are not unmappable either: `CAM_FIX` in `api.php` supplies a coordinate for
   eleven of them, so each gets a pin like any other camera. What a missing coordinate still costs is
   the jump, not the row — a station this app has no usable coordinate for gets no `data-mast` here
   and no equivalent on the wall, because a jump to it would fly the map into the Atlantic. `CAM_FIX`
   only covers the eleven JPS publishes at zero today; the next camera it publishes that way arrives
   with no entry, and needs the same guard. */
/* Sorting happens *within* each district, not across them. The district grouping is the point of
   this table — a flat 450-row list sorted by water level would answer a question the alert panel
   already answers better, and lose the one this view exists for ("what is there, and where"). */
let sortCol = 'nm', sortDir = 1;

/* The sort mark is a glyph now, not a class pair and a CSS triangle. `arrow_upward` means the
   smallest value sits at the top, which is what an ascending sort puts there. */
/* Two controls, one sort: the column heads above 600px, and a chip with a menu below it. Both are
   drawn from the same list, so neither can name a column the other lacks. */
const arrow = () => `<i class="i i-arrow_${sortDir > 0 ? 'upward' : 'downward'}"></i>`;

function drawHead() {
  const cols = [['nm', 'Location', ''], ...KIND_RANK.map(k =>
    [k, KINDS[k].one || KINDS[k].label,
     `<i class="i i-${KINDS[k].icon}" style="color:${KINDS[k].color}"></i>`])];
  el('dataHead').innerHTML = `<tr class="chead">${cols
    .map(([key, label, icon]) => `<th data-sort="${key}" tabindex="0"${
      sortCol === key ? ' class="on" aria-sort="' + (sortDir > 0 ? 'ascending' : 'descending') + '"'
                      : ' aria-sort="none"'}>${
      icon}${label}${sortCol === key ? arrow() : ''}</th>`).join('')}</tr>`;
  el('dataSort').innerHTML =
    `Sort: ${cols.find(c => c[0] === sortCol)[1]}${arrow()}`;
  el('dataSort').setAttribute('aria-label', `Sort by ${cols.find(c => c[0] === sortCol)[1]}, ${
    sortDir > 0 ? 'ascending' : 'descending'}`);
  el('dataSortMenu').innerHTML = cols.map(([key, label, icon]) =>
    `<button type="button" class="mi" data-sort="${key}"${sortCol === key ? ' aria-current="true"' : ''}>${
      icon || '<i class="i i-place"></i>'}<span class="mtext">${label}</span>${
      sortCol === key ? arrow() : ''}</button>`).join('');
}
drawHead();

function setSort(key) {
  if (!key) return;
  // Names read forwards, readings read worst-first — the default nobody has to think about.
  sortDir = key === sortCol ? -sortDir : (key === 'nm' ? 1 : -1);
  sortCol = key;
  drawHead();
  dataTable();
}
el('dataHead').onclick = e => setSort(e.target.closest('[data-sort]')?.dataset.sort);
el('dataSortMenu').onclick = e => {
  const key = e.target.closest('[data-sort]')?.dataset.sort;
  if (!key) return;
  el('dataSortMenu').hidePopover();
  setSort(key);
};
// The menu opens under its chip. A popover draws in the top layer, so only the place needs a script.
el('dataSortMenu').addEventListener('toggle', e => {
  if (e.newState !== 'open') return;
  const r = el('dataSort').getBoundingClientRect(), menu = el('dataSortMenu');
  menu.style.left = `${r.left}px`;
  menu.style.top = `${r.bottom + 4}px`;
});

/* **Below 600px this view is a list and not a grid (brand audit M4, 2026-11-30).** A seven column
   grid on a phone showed one column of readings at a time. */
const phone = matchMedia('(max-width: 600px)');
phone.addEventListener('change', () => { if (el('dataBox').open) dataTable(); });

/* How much a sensor "is" for sorting: `[severity, size]`, in that order, for every kind.
   Severity first because that is the question a sorted column is asked — "show me the worst" — and
   the size alone answered it wrongly on any column whose stations do not share one scale. Two rivers
   at 90% of their own danger marks are equally close to trouble whether one reads 2 m and the other
   20 m, and a river with no published mark at all was ranked on bare metres against neighbours
   ranked on a fraction. So the published status decides the band, and the reading orders the band.
   A mast without that kind sinks to the bottom whichever way the arrow points — an absent sensor is
   not a low reading. */
/* -1 is upstream's "no status", and the Selangor list publishes it on stations that are online and
   reporting a real number — 144 rain gauges and 15 rivers before `api.php` started deriving the
   missing code from the reading itself. That derivation is the fix, and it is server-side because
   this app has exactly one definition of a status. This clamp is the guard behind it: -1 is an
   unknown band and not a band below normal, and the cells already draw it as normal
   (`RAIN[Math.max(0, m.status)]`, and a siren at -1 renders IDLE). Without it a river reading 3 m
   would sort under one reading 0.1 m the day a feed goes quiet in a new way. */
const band = m => Math.max(0, m.status ?? 0);

const sortKey = m => !m || !hasInfo(m) ? null : ({
  /* The bar, and only the bar. The published band used to lead this key, on the grounds that a
     sorted column is asked "show me the worst" — but `scalePos()` already carries the band: 38 is
     the alert mark, 68 the warning mark, 100 the danger mark, on every river's own scale. Two terms
     for one fact can only disagree, and when they did the column put a bar with nothing in it above
     a bar two thirds full. A station with no mark at all draws no bar and sorts as an empty one. */
  river:    [levelStops(m) ? scalePos(m.level, levelStops(m)) : 0, 0],
  rainfall: [band(m), m.hourly],
  siren:    [band(m), 0],           // hasInfo() has already dropped the ones that are out of contact
  gauge:    [gaugeTone(m), m.depth],
  camera:   [m.image ? 1 : 0, 0],
}[m.kind] ?? null);

const byCol = (a, b) => {
  if (sortCol === 'nm') return sortDir * a.title.localeCompare(b.title);
  const ka = sortKey(merge(a.members.filter(m => m.kind === sortCol)));
  const kb = sortKey(merge(b.members.filter(m => m.kind === sortCol)));
  if (!ka) return kb ? 1 : a.title.localeCompare(b.title);   // missing sinks either way
  if (!kb) return -1;
  const d = (ka[0] - kb[0]) || (ka[1] - kb[1]);
  return d ? sortDir * d : a.title.localeCompare(b.title);
};

/* Widening a site to 200 m means it can now hold two of the same kind — two rainfall gauges either
   end of a township. One cell, one answer: numbers average, states OR together. A camera cell offers
   the first feed there actually is.

   *Status* does not average, it takes the worst. A status code is a category, not a quantity — the
   mean of "normal" and "danger" is not "warning", it is nonsense — and a merged cell that rendered
   calmer than its worst member would be the one failure this app cannot have. So the number is the
   average and the colour is the worst, which is also how you would read it aloud. */
const avg = xs => xs.reduce((a, b) => a + b, 0) / xs.length;

function merge(own) {
  if (own.length <= 1) return own[0];
  const live = own.filter(hasInfo);
  if (!live.length) return { ...own[0], n: own.length };
  const mean = f => {
    const v = live.map(m => m[f]).filter(x => x != null);
    return v.length ? +avg(v).toFixed(2) : null;
  };
  const withImage = own.find(m => m.image);
  return {
    ...live[0], n: own.length,
    online: own.some(m => m.online),
    status: Math.max(...live.map(m => m.status ?? 0)),
    level: mean('level'), danger: mean('danger'),
    hourly: mean('hourly'), daily: mean('daily'), depth: mean('depth'),
    ...(withImage ? { image: withImage.image, id: withImage.id } : {}),
  };
}

/* Masts, but looser than the map's. The map groups sensors that share a coordinate exactly, because
   a pin is a point. Here a "location" is a place you would name, and JPS scatters the sensors of one
   site over a couple of hundred metres — a river gauge on the bridge, the rainfall mast at the depot.
   Merging within SITE_KM makes one row of what is really one place.
   ponytail: greedy O(n²) over ~450 exact-coordinate groups, and only while this dialog is open. A
   spatial index would be more code than the loop it replaces. */
const SITE_KM = 0.2;

function siteGroups() {
  const exact = new Map();
  for (const s of state.data) {
    const k = s.site || s.id;
    exact.has(k) ? exact.get(k).push(s) : exact.set(k, [s]);
  }
  const groups = [];
  for (const members of exact.values()) {
    const head = members[0];
    // Same district too: two masts 200 m apart across a district line are still two places to a
    // reader scanning by district, and merging them would file one of them under the wrong heading.
    const near = head.lat && groups.find(g =>
      g.lead.lat && dkey(g.lead) === dkey(head) && distKm(g.lead, head) < SITE_KM);
    if (near) near.members.push(...members);
    else groups.push({ key: head.site || head.id, lead: head, members: [...members] });
  }
  return groups;
}

/* A kind this place does not have. CSS draws a cross over the cell. The dash stays for a screen
   reader, and it draws in no color. */
const EMPTY = '<td class="k empty"><span class="dash">—</span></td>';

export function dataTable() {
  const q = el('dataFind').value.trim().toLowerCase();

  const districts = new Map();
  let shownMasts = 0, shownStations = 0;
  for (const site of siteGroups()) {
    const { key, members } = site;
    members.sort((a, b) => leads(a, b) || rank(a) - rank(b));
    const lead = site.lead = members[0];
    const title = siteName(members);
    const hay = `${title} ${members.map(m => m.name).join(' ')} ${lead.district} ${lead.state} ${
      lead.basin || ''}`.toLowerCase();
    if (q && !hay.includes(q)) continue;

    shownMasts++;
    shownStations += members.length;
    const dk = dkey(lead);
    const row = districts.get(dk)
      || { state: lead.state || '—', district: lead.district || 'Unknown', masts: [] };
    row.masts.push({ key, members, lead, title });
    districts.set(dk, row);
  }

  el('dataCount').textContent = shownMasts
    ? `${shownStations} sensors at ${shownMasts} locations · ${districts.size} districts`
    : '';

  /* Sorted by a reading, the district headings go: they would slice the ranking into 24 separate
     little rankings, so the deepest river in Klang would sit above a deeper one in Petaling and the
     order would be a lie. The district moves into the location cell instead, because you still have
     to know where a row is — it just stops being the thing the table is organised by. */
  const flat = sortCol !== 'nm';
  /* A row with a coordinate takes `tabindex="0"` and no role. `role="button"` on a `<tr>` would
     remove its row and cell structure, and a screen reader reads this as a table with seven
     columns. `js/keys.js` presses the row on Enter and Space. A row with no coordinate opens
     nothing, so it takes neither. */
  /* The line under the name. Under its district head a row states its basin, and a row with no basin
     states its district. A sorted table has no heads, so there the row states both. One line, cut
     with an ellipsis, so a row has one of two heights. */
  const under = lead => {
    const place = [lead.district, lead.state].filter(Boolean).join(', ');
    return flat ? [place, lead.basin].filter(Boolean).join(' · ') : lead.basin || place;
  };
  const row = ({ key, members, lead, title }) => `<tr${lead.lat && lead.lng
    ? ` data-mast="${key}" tabindex="0"` : ''}>
    <td class="nm">
      <div class="popname">${title}</div>
      ${lead.lat && lead.lng ? `<div class="muted dline">${under(lead)}</div>`
        : '<div class="muted dline nomap">Not on the map · no coordinates</div>'}
    </td>
    ${KIND_RANK.map(k => {
      const own = members.filter(m => m.kind === k);
      // The hover panel takes the row's own title, and not the lead sensor's name.
      return own.length ? `<td class="k">${cell(own, { ...lead, name: title })}</td>` : EMPTY;
    }).join('')}
  </tr>`;

  /* A pinned first row: the nearest *reporting* station of each kind to wherever you are. It only
     exists while the table is sorted by location — under a sorted reading it would be a row claiming
     a rank it does not have, sitting above stations that beat it. Hidden while searching too: it is
     not a search result, and the count line underneath would contradict it.
     Each cell names its own station and distance in the hover panel, because "nearest" is a
     different station per kind — one location cell could not honestly carry one distance. */
  const here = state.hereAt;
  const hereRow = !flat && !q && here
    ? `<tr class="here">
        <td class="nm">
          <div class="popname">My location</div>
          <div class="muted dline">Nearest station per sensor</div>
        </td>
        ${KIND_RANK.map(k => {
          const s = k === 'camera' ? nearestCam(here) : nearestOf(k, here);
          if (!s) return EMPTY;
          // Cloned with the distance in the name, so the panel that opens on the badge says which
          // station this is and how far — the one thing this row must not leave implicit.
          return `<td class="k">${cell([{ ...s, name: `${siteName([s])} · ${distKm(here, s).toFixed(1)} km` }],
            { name: 'My location' }, 'here-')}</td>`;
        }).join('')}
      </tr>`
    : '';

  const groups = [...districts.values()]
    .sort((a, b) => a.state.localeCompare(b.state) || a.district.localeCompare(b.district));

  el('dataList').innerHTML = phone.matches ? listRows(groups, flat) : '';
  if (phone.matches) { el('dataBody').innerHTML = ''; return; }

  /* **An empty row that gives the body its column widths.** The head and the body are two fixed
     layout tables, and each takes its widths from its own first row. A district head spans every
     column, so without this row the body split into equal columns and left the head behind. */
  const sizer = `<tr class="sizer" aria-hidden="true"><td class="nm"></td>${
    '<td class="k"></td>'.repeat(KIND_RANK.length)}</tr>`;

  el('dataBody').innerHTML = sizer + hereRow + (flat
    ? groups.flatMap(d => d.masts).sort(byCol).map(row).join('')
    : groups.map(d => `<tr class="dhead"><th colspan="${KIND_RANK.length + 1}"><span class="dname subtitle">${
        d.district} · ${d.state} · ${d.masts.length} location${d.masts.length > 1 ? 's' : ''}</span>
      </th></tr>` + d.masts.sort(byCol).map(row).join('')).join(''))
    || `<tr><td class="none muted" colspan="${KIND_RANK.length + 1}">Nothing matches that.</td></tr>`;
}

/* --- the phone list ------------------------------------------------------------------------------
   One row for each location: the name, the place line, the worst reading, and one glyph for each
   other sensor. `color()` paints the reading, so a row and its pin cannot disagree. */
const TIE = ['river', 'gauge', 'rainfall', 'siren', 'camera'];
const severity = m => !hasInfo(m) ? 0 : color(m) === 'var(--s-danger)' ? 3
  : ['var(--s-alert)', 'var(--s-warning)'].includes(color(m)) ? 2 : 1;
/* A camera is not a reading, so it comes last whatever its state. Then the color rung, then the
   order of `TIE`. */
const worstFirst = (a, b) => (a.kind === 'camera') - (b.kind === 'camera') ||
  severity(b) - severity(a) || TIE.indexOf(a.kind) - TIE.indexOf(b.kind);
const paint = m => m.kind === 'camera' && !m.image ? NO_INFO : color(m);
const reading = m =>
  m.kind === 'camera' ? (m.image ? 'Camera' : 'Offline')
  : !hasInfo(m) || (m.kind === 'siren' && !m.online) ? 'Offline'
  : m.kind === 'siren' ? (m.status > 0 ? 'Triggered' : 'Idle')
  : m.kind === 'river' ? `${m.level} m`
  : m.kind === 'rainfall' ? `${m.hourly} mm/h`
  : m.depth > 0 ? `${m.depth} m deep` : 'Dry';
const kindName = k => KINDS[k].one || KINDS[k].label;

function listRow({ key, members, lead, title }, flat) {
  const ranked = [...members].sort(worstFirst);
  // Sorted by a kind, the row shows that kind, or the order on screen would have no visible reason.
  const shown = (flat && ranked.find(m => m.kind === sortCol)) || ranked[0];
  const others = new Map();
  for (const m of ranked) if (m !== shown && !others.has(m.kind)) others.set(m.kind, m);
  const placed = lead.lat && lead.lng;
  // The station card's own place line, in the same order. An absent part is left out.
  const line = [[lead.district, lead.state].filter(Boolean).join(', '), lead.basin]
    .filter(Boolean).join(' · ');
  const tag = placed ? 'button' : 'div';
  return `<li><${tag} class="drow"${placed ? ` type="button" data-mast="${key}"` : ''}>
    <span class="dmain">
      <span class="dnm">${titleCase(title)}</span>
      ${line ? `<span class="subtitle">${line}</span>` : ''}
      ${placed ? '' : '<span class="muted nomap">Not on the map · no coordinates</span>'}
      ${others.size ? `<span class="dkinds" role="img" aria-label="Also: ${
        [...others.keys()].map(kindName).join(', ')}">${[...others.values()].map(m =>
        `<i class="i i-${KINDS[m.kind].icon}" style="color:${paint(m)}"></i>`).join('')}</span>` : ''}
    </span>
    <span class="dread" style="color:${paint(shown)}">
      <i class="i i-${KINDS[shown.kind].icon}" role="img" aria-label="${kindName(shown.kind)}"></i>
      <span>${reading(shown)}</span>
    </span>
  </${tag}></li>`;
}

function listRows(groups, flat) {
  const html = flat
    ? groups.flatMap(d => d.masts).sort(byCol).map(m => listRow(m, true)).join('')
    : groups.map(d => `<li class="dhead"><span class="dname">${d.district}</span>
        <span class="muted">${d.state} · ${d.masts.length} location${d.masts.length > 1 ? 's' : ''}</span>
      </li>` + d.masts.sort(byCol).map(m => listRow(m, false)).join('')).join('');
  return html || '<li class="none muted">Nothing matches that.</li>';
}

/* A row of either shape opens the station card. */
function openStation(key) {
  const s = state.data.find(x => String(x.site || x.id) === key);
  if (!s) return;
  el('dataBox').close();
  flashTo(s);
}
el('dataList').onclick = e => {
  const row = e.target.closest('[data-mast]');
  if (row) openStation(row.dataset.mast);
};

/* One cell per sensor kind, so a column reads as one measurement all the way down and a mast that
   has no siren shows a dash rather than a gap you have to interpret. The cells are built here rather
   than shared with the panel: a card has 300px to spend on one sensor, and "1.68 m · 34% of danger"
   in a 150px column wraps to three lines.

   Where the reading *is* a state — a siren, a flood gauge, rainfall intensity — the cell leads with
   a badge rather than a number, because that is the answer; the number is the evidence. Water level
   is the other way round: the level is the answer, and the status is carried in its colour.

   The repository owner reversed the chip on 2026-08-26, after seeing it on screen. */
const LOUD = ['var(--s-alert)', 'var(--s-warning)', 'var(--s-danger)'];
/* A state in words. Only one that needs attention takes a filled pill, in the amber or the red that
   `color()` answered. A quiet state is plain muted text, and no state takes its kind color. */
const stateWord = (text, c, hook = '') => LOUD.includes(c)
  ? `<span class="badge" style="--c:${c}"${hook}>${text}</span>`
  : `<span class="quiet"${hook}>${text}</span>`;
const sentence = t => t.charAt(0).toUpperCase() + t.slice(1).toLowerCase();

/* Rain intensity on the server's own rainStatus() cutoffs (>0 / >10 / >30 / >60 mm an hour), short
   enough for a column. **The word is here and the colour is not.** The colour comes from `color()`,
   the one function that says what a sensor's colour is.
   It carried its own tone column until 2026-08-26, and that column had drifted: it scored *heavy*
   and *very heavy* the same red while the pin drew violet and red. Two answers to one question, in
   two files. The column also skipped `raining()`, so a gauge whose own odometer denied its reading
   still drew a red pill beside a violet pin. */
const RAIN = ['Dry', 'Light', 'Moderate', 'Heavy', 'Very heavy'];

/* What a cell is hiding: the sensors behind a merged reading, or a sensor whose own name differs from
   the place it sits at. Both used to cost a line under the badge; both are now one marker.

   A native popover, not `title`: a title tooltip can't be styled or laid out, and the app's own
   `.tip` popover can't be used here because the table is a scroll container that would clip it.
   `popover` puts the panel in the top layer — no clipping, no z-index — and brings click-to-open
   (so touch works), light dismiss and Esc with it. Only the placement needs JS, because CSS anchor
   positioning is still Chromium-only. Browsers without popover support leave `:popover-open`
   unmatched, so the panel stays `display: none` rather than dumping its contents into the cell. */
// Rows in the panel read like the cells they explain — a badge where the answer is a state, a
// coloured number where it is a measurement. Anything else and you would be translating between two
// languages to check one figure against another.
const tipVal = m => {
  if (!hasInfo(m)) return stateWord('Offline', NO_INFO);
  const val = text => `<b style="color:${color(m)}">${text}</b>`;
  if (m.kind === 'siren') {
    return !m.online ? stateWord('Offline', NO_INFO)
      : stateWord(m.status > 0 ? 'Triggered' : 'Idle', color(m));
  }
  if (m.kind === 'camera') return stateWord(m.image ? 'Has a feed' : 'Offline', NO_INFO);
  if (m.kind === 'river') return val(`${m.level} m`);
  if (m.kind === 'rainfall')
    return stateWord(RAIN[Math.max(0, m.status)] || RAIN[0], color(m)) + val(`${m.hourly} mm/h`);
  const [, , label] = gaugeState(m);
  return stateWord(sentence(label), gaugeColor(m)) + val(`${Math.abs(m.depth)} m`);
};

/* Returns [hook, panel]: an attribute to hang on whatever the cell already draws, and the panel
   itself. No info icon — the badge, the gauge and the Show image button are the things the eye is
   already on, so they are the things that answer when you point at them. An extra glyph per cell
   bought nothing except six more marks to look past in a table that is meant to be scanned. */
/* The two kinds that have a shape over time get their trend line and their graph here, which is the
   only place in this view with room for one. Per sensor, not per cell: a merged cell averages its
   members, and an average has no history — two rainfall masts either end of a township can be rising
   and falling at once, and one line drawn through the mean of them would be a reading that never
   happened. So the cell keeps the average and the panel breaks it back apart. */
/* `trendBlock()` is the station card's own Trend or History segment: the same rows (rate, min, max,
   time to danger, last triggered) over the same 6-hour graph. One function, so the popover and the
   card cannot state two numbers for one sensor. A camera returns nothing and draws nothing. */
const trend = m => {
  const [title, html] = trendBlock(m);
  // A rainfall block carries its totals inside, under `Trends & Totals`, the same as the card.
  // The label is a plain section label here.
  return html ? `<div class="subhead">${title}</div>${html}` : '';
};

function summary(own, lead, scope) {
  const named = own.length === 1 && own[0].name !== lead.name;
  const graphs = own.map(trend);
  if (own.length < 2 && !named && !graphs[0]) return ['', ''];
  // Scoped, because the "my location" row shows stations that also appear in their own row further
  // down — two panels with one id and getElementById would only ever find the first.
  const id = `sum-${scope}${own[0].id}`;
  return [` data-pop="${id}"`,
    `<div id="${id}" class="tipbox" popover>
      <div class="tiphead">${own.length > 1 ? lead.name : own[0].name}</div>
      ${own.length > 1 ? `<div class="muted">${own.length} sensors here, summarized</div>` : ''}
      ${own.length > 1
        ? own.map((m, i) => `<div class="tiprow"><span>${m.name}</span>
            <span class="tv">${tipVal(m)}</span></div>${graphs[i]}`).join('')
        : graphs[0]}
    </div>`];
}

/* A bar under the level, on the same piecewise scale as the popup's meter — the thresholds bunch
   above 88% of a linear bar, so a linear one would show "safe" and "at alert" as the same picture.
   `color()` and not `statusColor()`, so the bar and the reading over it state one answer. */
function bar(m) {
  const stops = levelStops(m);   // the meter's scale, not a copy of it — see util.js
  if (!stops) return '';
  return `<div class="minibar">
      <span style="width:${scalePos(m.level, stops).toFixed(1)}%;background:${color(m)}"></span>
      ${stops.slice(1, -1).map(([, p]) => `<i style="left:${p}%"></i>`).join('')}
    </div>
    <div class="cvs">${(m.level / (m.danger || m.warning || m.alert) * 100).toFixed(0)}% of danger</div>`;
}

/* **The reading leads every cell, and the words under it say what it means.** The reading is large,
   in the mono face and in `color()`. A siren has no reading, so its state is the whole cell. */
function cell(own, lead, scope = '') {
  const m = merge(own);
  const [hook, panel] = summary(own, lead, scope);
  const wrap = (inner, h = hook) => `<div class="cv"${h}>${inner}</div>${panel}`;
  const read = text => `<div class="rdg" style="color:${color(m)}">${text}</div>`;

  if (m.kind === 'camera') {
    // The button carries the hook itself, so a tap on it opens the picture and not the panel.
    return wrap(m.image
      ? `<button class="textbtn shotbtn" data-shot="${camSrc(m)}"${hook}
           data-cap="Latest still from ${m.name}" data-name="${m.name}"
           ><i class="i i-photo_camera"></i>Show image</button>`
      : stateWord('Offline', NO_INFO), m.image ? '' : hook);
  }
  if (m.kind === 'siren') {
    return wrap(!hasInfo(m) || !m.online ? stateWord('Offline', NO_INFO)
      : stateWord(m.status > 0 ? 'Triggered' : 'Idle', color(m)));
  }
  if (!hasInfo(m)) return wrap(stateWord('Offline', NO_INFO));

  if (m.kind === 'river')
    return wrap(read(`${m.level} m`) + (bar(m) || '<div class="cvs">No danger mark</div>'));
  if (m.kind === 'rainfall')
    // `color()` carries `raining()`: a gauge whose own odometer denies its reading stays quiet.
    return wrap(read(`${m.hourly} mm/h`)
      + stateWord(RAIN[Math.max(0, m.status)] || RAIN[0], color(m)));
  // Gauge: depth over a flood-prone spot, so negative is dry ground, not a missing reading.
  const [, , label] = gaugeState(m);
  const where = m.depth > 0 ? 'above the marker' : 'below the marker';
  return wrap(read(`${Math.abs(m.depth)} m`) + (LOUD.includes(gaugeColor(m))
    ? stateWord(sentence(label), gaugeColor(m)) : `<div class="cvs">${where}</div>`));
}

/* CSS anchor positioning would do this, but it is Chromium-only — so the panel is placed by hand on
   open. `toggle` does not bubble, hence the capture phase. */
el('dataBody').addEventListener('toggle', e => {
  const box = e.target;
  if (e.newState !== 'open' || !box.matches('.tipbox')) return;
  const hook = document.querySelector(`[data-pop="${box.id}"]`);
  const r = hook.getBoundingClientRect(), row = hook.closest('tr').getBoundingClientRect();
  /* **Never over the row it describes.** Below the row, or above it near the bottom edge. Where
     neither side holds the whole panel, the larger side takes it and the panel scrolls. */
  box.style.maxHeight = '';
  const below = innerHeight - row.bottom - 12, above = row.top - 12;
  const under = box.offsetHeight <= below || (box.offsetHeight > above && below >= above);
  box.style.maxHeight = `${Math.max(0, under ? below : above)}px`;
  box.style.top = under ? `${row.bottom + 4}px` : `${row.top - 4 - box.offsetHeight}px`;
  box.style.left = `${Math.max(8, Math.min(r.left, innerWidth - box.offsetWidth - 8))}px`;
}, true);

/* Hover opens it too, for mice. No `title` anywhere near this: a native tooltip would sit on top of
   the panel saying something vaguer than what is already on screen. The panel lives in the top layer,
   so it is not a descendant of the button and moving onto it counts as leaving — which is fine for
   something you only read. Click still works, and is the only way in on touch. */
const popFor = node => document.getElementById(node.dataset.pop);
// Only where hover is real. Touch fires a synthetic mouseover *before* the click, so on a phone this
// would open the panel and the click that followed would immediately toggle it shut again.
if (matchMedia('(hover: hover)').matches) {
  el('dataBody').addEventListener('mouseover', e => {
    const box = e.target.closest('[data-pop]') && popFor(e.target.closest('[data-pop]'));
    if (box && !box.matches(':popover-open')) box.showPopover();
  });
  el('dataBody').addEventListener('mouseout', e => {
    const b = e.target.closest('[data-pop]');
    if (!b || b.contains(e.relatedTarget)) return;   // moving inside it is not leaving
    const box = popFor(b);
    if (box?.matches(':popover-open')) box.hidePopover();
  });
}

el('dataBody').onclick = e => {
  if (e.target.closest('.tipbox')) return;
  // Touch has no hover, so a tap on the same target opens the panel instead of flying the map —
  // except on the camera button, whose tap already means "show me the picture".
  const hook = e.target.closest('[data-pop]');
  if (hook && !e.target.closest('[data-shot]') && !matchMedia('(hover: hover)').matches) {
    popFor(hook)?.togglePopover();
    return;
  }
  if (e.target.closest('[data-shot]')) return;   // ui.js opens the lightbox; the row stays put
  const tr = e.target.closest('[data-mast]');
  if (tr) openStation(tr.dataset.mast);
};
