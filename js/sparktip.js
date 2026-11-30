// The value under the pointer, on any graph in the app.
//
// The three graphs are 100-unit SVGs stretched to whatever width they land in, so not one number on
// them is written down: the axis names the hours, the caption names the range, and everything
// between is shape. "About two thirds of the way up, somewhere around noon" was as close as the eye
// could get to a reading it can get exactly.
//
// One delegated listener serves every graph there is — the station card, the alert list, the
// table's hover panels — because they are all the same markup wherever they are drawn. Each graph
// ships its own samples in `data-pts`: `[x%, label]` per sample, worded by the function that drew
// it (see `readout()` in popup.js). So nothing here knows a unit, a clock or a kind of sensor.
//
// The same box also names anything carrying `data-tip`, as a plain label with no crosshair. That is
// what the weather glyph on a station card uses. A `title` is the obvious way to do it and is wrong
// here: it never opens on touch, so the meaning would be missing on half the devices this runs on.
// This module already had to solve the touch half for the graphs.

const FINE = matchMedia('(hover: hover) and (pointer: fine)');   // a mouse, and so a keyboard
let tip;                 // the readout itself, made on first use and then moved around
let last, pts;           // the graph it is currently reading, and that graph's parsed samples
let xh;                  // the crosshair, which lives inside whichever graph is being read
/* True while the last input was a key that MOVES focus. A label on focus is for a reader walking the
   controls. A view that opens and focuses its Back button is not that reader, however it was
   opened, and `:focus-visible` matches there too. */
let walking = false;
const CONTROL = 'a, button, input, label, summary, [role="button"]';

/* A popover rather than a plain fixed div, for one reason: the table draws its graphs inside
   `.tipbox`, which is a popover itself and therefore in the top layer, where no z-index reaches.
   The only thing that paints over a top-layer element is another one. `manual`, so opening this
   cannot light-dismiss the panel it is sitting on. */
const box = () => tip || (tip = document.body.appendChild(Object.assign(
  document.createElement('div'), { className: 'sparktip', popover: 'manual' })));

const hide = () => {
  xh?.remove(); xh = null;
  if (tip?.matches(':popover-open')) tip.hidePopover();
};

/* The line down the graph at the sample being read. It goes *inside* the graph's own SVG rather
   than being a second floating element: the readout has to float because it is a box of text over a
   scrolling card, but the crosshair is 1px of the picture and belongs in it. That also settles the
   top-layer question for free — a table graph draws inside a popover, and anything painted over it
   from outside would need to be a popover too.
   `non-scaling-stroke` in the CSS is what keeps it a hairline: the viewBox is stretched, so a
   stroke-width of 1 comes out as wide as the graph is stretched — three pixels in a 300px card. */
function crosshair(svg, x) {
  if (!xh?.isConnected || xh.ownerSVGElement !== svg) {
    xh?.remove();
    xh = svg.appendChild(document.createElementNS('http://www.w3.org/2000/svg', 'line'));
    xh.setAttribute('class', 'xhair');
    xh.setAttribute('y1', 0);
    xh.setAttribute('y2', svg.viewBox.baseVal.height);
  }
  xh.setAttribute('x1', x);
  xh.setAttribute('x2', x);
}

/* Over the thing it names, clamped to the viewport: a graph runs to the edge of a phone. Measured
   after the box is shown, because a closed popover has no width to clamp against, and flipped under
   its anchor when there is no room above — the table's panels open near the top of the screen. */
function place(t, r, cx) {
  const above = r.top > t.offsetHeight + 10;
  t.classList.toggle('below', !above);
  t.style.top = `${above ? r.top - 6 : r.bottom + 6}px`;
  const half = t.offsetWidth / 2;
  t.style.left = `${Math.min(Math.max(cx, half + 4), innerWidth - half - 4)}px`;
}

function show(e) {
  /* A plain label on anything carrying `data-tip`. It rides here rather than on a `title` because
     `title` never opens on touch, and half this app's readers are on a phone — the same reason the
     graphs needed this module. The listeners below already do the touch half. */
  const lab = e.target.closest?.('[data-tip], [data-key]');
  if (lab) {
    /* A finger on a control presses it, so a label there covers what the press opens. A glyph that is
       not a control keeps its label on a tap, because a phone has no other way to read it. */
    if ((e.pointerType === 'touch' || e.pointerType === 'pen') && lab.matches(CONTROL)) return hide();
    /* In keyboard mode an open rail row already prints its label and its key in the row itself, so a
       label over it says nothing new and covers the row above. Outside keyboard mode the row shows
       no cap, so a mouse reader gets the label, and it is the one place they learn the key. */
    if (lab.matches('body.railopen.kbmode #rail .railitem')) return hide();
    xh?.remove(); xh = null;
    const t = box();
    /* A control with a key says so, for a mouse and for a keyboard. A touch press gets the plain
       label, because a phone has no keyboard to press it with. A rail item draws its words in its
       own box and carries no `data-tip`, so those words are the label. */
    const name = lab.dataset.tip || lab.querySelector('.raillabel')?.textContent
      || lab.getAttribute('aria-label') || '';
    t.textContent = lab.dataset.key && FINE.matches ? `${name} (${lab.dataset.key})` : name;
    t.style.color = '';
    t.classList.remove('warn', 'num');   // a label is words, so it stays in the UI face
    if (!t.matches(':popover-open')) t.showPopover();
    const r = lab.getBoundingClientRect();
    return place(t, r, r.left + r.width / 2);
  }

  const spark = e.target.closest?.('.spark[data-pts]');
  const svg = spark?.querySelector('svg');
  if (!svg) return hide();

  if (spark !== last) { last = spark; pts = JSON.parse(spark.dataset.pts); }
  const r = svg.getBoundingClientRect();
  const at = Math.max(0, Math.min(100, (e.clientX - r.left) / (r.width || 1) * 100));
  /* The crosshair goes where the pointer is. It used to jump to the nearest sample, which made the
     line a set of 48 positions on a graph you drag a pointer across — you could move a centimetre
     and see nothing move, then have it snap past where you were aiming.

     The *reading* is still a sample, because the graph holds nothing else: the last one at or before
     the line. Not the nearest one, which is what the readout did while it was also the crosshair's
     position. Nearest means the reading changes half a step before the line reaches the sample it
     belongs to, so a level appeared to arrive early. Last-before is what a level does between two
     readings anyway — it holds the last thing the station said. */
  let hit = pts[0];
  for (const p of pts) { if (p[0] > at) break; hit = p; }
  const [, label, tone, warn] = hit;

  crosshair(svg, at);

  /* The sample's own status, dressed by the graph that drew it: a colour to print the reading in
     once it is past a published mark, and the warning glyph that travels with that colour. A normal
     reading arrives with neither and prints in the readout's own ink. Both arrive in `data-pts` as a CSS colour
     and a flag — this module still knows no units, no clock, no kinds and no palette, and a graph
     with nothing to say about status simply ships neither. The status behind them is `api.php`'s,
     scored where the reading was stored. See `sparkPoints()` and `TONE` in popup.js.
     `textContent`, still: the glyph is a `::before` in CSS, so nothing here builds markup. */
  const t = box();
  t.textContent = label;
  t.style.color = tone || '';
  t.classList.toggle('warn', !!warn);
  // A reading and its stamp take the mono face. A siren's `Sounding · 14:20` leads with a word.
  t.classList.toggle('num', /^-?\d/.test(label));
  if (!t.matches(':popover-open')) t.showPopover();
  place(t, r, r.left + at / 100 * r.width);   // over the crosshair
}

addEventListener('pointermove', show);
// Touch has no hover, and a graph is exactly the kind of thing a thumb wants to drag along: a tap
// reads one sample, a drag scrubs, letting go puts the readout away.
addEventListener('pointerdown', show);
addEventListener('pointerdown', () => { walking = false; }, true);
addEventListener('keydown', e => { walking = /^(Tab|Arrow|Home|End)/.test(e.key); }, true);
/* A label is the opposite case: a tap on it is a request to read it, so letting go must not take it
   away again. It stays until the next press lands somewhere else, which reaches `show()` and finds
   nothing to name. */
addEventListener('pointerup', e => {
  if (e.pointerType !== 'mouse' && !e.target.closest?.('[data-tip]')) hide();
});
addEventListener('pointercancel', hide);
/* A keyboard reader gets the same label a pointer reader gets, from a control they Tab to. A
   collapsed rail item is a glyph alone, and its words open on hover. WCAG 1.4.13 asks for hover and
   focus both, and for a way to dismiss the label without moving focus, which is Escape. `:focus-visible`
   keeps a pointer press from opening it twice, because `pointerdown` already did. */
addEventListener('focusin', e => {
  if (walking && e.target.matches?.(':is([data-tip], [data-key]):focus-visible')) show(e);
});
addEventListener('focusout', hide);
addEventListener('keydown', e => { if (e.key === 'Escape') hide(); });
// The card and the table both scroll under a pointer that has not moved, which would leave the
// readout naming a sample that is no longer under it.
addEventListener('scroll', hide, true);
