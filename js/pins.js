/* The station marks, drawn on ONE canvas instead of on one DOM node each.
 *
 * **Why this file exists.** Every station pin used to be a Leaflet `divIcon`: an absolutely
 * positioned `<span>` holding an inline `<svg>`. Leaflet scales the whole marker pane through a zoom
 * animation, so 260 of those rasterize again on each frame of it. Measured over one scripted gesture
 * of six zoom steps and two pans, three runs of each condition taken alternately, medians:
 *
 *     DOM pins, clustered, 260 icons     103 frames in 4.2 s   95th pct frame 140 ms   967 ms of JS
 *     this layer, 460 marks, no cluster  230 frames            95th pct frame  25 ms   323 ms of JS
 *     no marks on the map at all         232 frames            95th pct frame  29 ms   351 ms of JS
 *
 * The canvas draws twice as many marks as the DOM did and costs what drawing nothing costs. That is
 * the whole argument. See docs/FEATURES.md for the four other repairs that were measured and left.
 *
 * **It takes no dependency.** No WebGL, no Pixi, no vector tiles. Leaflet gives a layer a pane and a
 * zoom transform, and the rest is `drawImage`.
 *
 * **The marker objects stay.** `render.js` still builds an `L.Marker` per site, and this layer draws
 * from that same array. A click here fires the marker's own `click` event, so `openSide()`,
 * `flashTo()`, `siteMark` and the mast hover ring all work with no change. Nothing about this file
 * knows what a station is.
 *
 * **What is NOT on the canvas.** The selected pin stays a DOM marker, so `markSel()` keeps the
 * teardrop it already draws in CSS and this file needs no selected state. "You are here", a searched
 * place and the weather pins are all DOM too — there are at most a handful of them, and each is a
 * different mark with its own rules.
 */

/* Every number here comes out of `css/map.css`, after the `scale(.85)` that rule applies to `.pin`.
   **Change a number there and change it here**, or the canvas mark and the DOM marks beside it
   (the legend, the glossary, "you are here") stop reading as one set.
   `.pin` is a 39px box with a 36px glyph. `.pinglyph.disc` draws in a 40-unit viewBox: a disc at
   r 17.5 with a 1.307 stroke, which is 1px on screen, the shadow circle 1.3 lower at r 17.6, and the
   kind glyph in a 24-unit box at x8 y8. The rings are pseudo-elements sized by `inset` off the 39px
   box. */
const SCALE = 0.85;
const GLYPH_BOX = 36 * SCALE;                       // 30.6 — what one `.pinglyph` covers on screen
const U = GLYPH_BOX / 40;                           // one viewBox unit, in screen pixels
export const R_DISC = 17.5 * U;                     // 13.39 — the disc a hit test aims at
const W_EDGE = 1;                                   // the plate-colored edge of a pin and of a dot
const R_SHADE = 17.6 * U, DY_SHADE = 1.3 * U;
const G_SIZE = 24 * U;                              // 18.36 — the glyph knocked out of the disc
const W_RING = 3 * SCALE;
const R_HALO = (51 / 2 - 3 / 2) * SCALE;
const FAV_SIZE = 17 * SCALE, FAV_OFF = 14 * SCALE;  // the heart, on the pin's lower trailing corner
const SHADOW = 'rgba(0, 0, 0, .45)';                // the one lift every mark on this map casts

/* Half the sprite, in screen pixels. The favorite heart and its 1px shadow reach furthest from the
   centre. The rise ring held that place until 2026-10-15. The danger halo is not in the sprite at
   all. It animates, so the second canvas draws it live. */
const HALF = Math.ceil(FAV_OFF + FAV_SIZE / 2 + 1) + 1;

/* Material's own icons carry a `0 -960 960 960` viewBox, so a path's y runs from -960 to 0. The
   sprite draws into a box of `G_SIZE` centred on the origin. */
const VIEW = 960;

/* One `Path2D` per icon name, built from the same `--i-<name>` rule in `css/icons.css` that
   `pinGlyph()` in `js/map.js` reads for the DOM marks. **There is still one home for the path data.**
   This does not go through `pinGlyph()`, because that would make this module import `map.js` and
   `map.js` import this one, and CLAUDE.md holds the import graph acyclic. */
const paths = new Map();
function glyph(name) {
  if (paths.has(name)) return paths.get(name);
  const url = getComputedStyle(document.documentElement).getPropertyValue('--i-' + name);
  const body = url.match(/<svg[^>]*>(.*)<\/svg>/s);
  let p = null;
  if (body) {
    p = new Path2D();
    for (const m of body[1].matchAll(/\sd=['"]([^'"]+)['"]/g)) p.addPath(new Path2D(m[1]));
  }
  paths.set(name, p);
  return p;
}

/* **A TOKEN IS RESOLVED AGAINST A `.pin`, NEVER AGAINST THE ROOT, AND THAT IS NOT A DETAIL.**
   `css/base.css` gives the map its own palette block: `:root[data-theme="dark"], .pin` hands the pin
   the dark set on both themes, and `.pin, #side` states the six kinds again at their own lightness.
   So `--k-river` has one value on the page and another on a pin. A DOM pin resolved `var(--c)` in
   its own context for free. A canvas cannot, so this probe stands in for that context.
   It is one hidden `<span class="pin">`, off screen, holding no size. Reading every token off it
   rather than off the root also means a token the pin block does not override still answers with the
   page value, through ordinary inheritance. */
let probe;
function token(v) {
  if (!probe) {
    probe = document.createElement('span');
    probe.className = 'pin';
    probe.setAttribute('aria-hidden', 'true');
    probe.style.cssText = 'position:absolute;left:-9999px;top:0;width:0;height:0;overflow:hidden';
    document.body.appendChild(probe);
  }
  v = (v || '').trim();
  if (!v.startsWith('var(')) return v;
  const name = v.slice(4, -1).split(',')[0].trim();
  return getComputedStyle(probe).getPropertyValue(name).trim();
}

/* The sprite cache: one small canvas per distinct pin appearance, drawn once and blitted after that.
   The live payload produces 18 of them. The key names every input the drawing depends on, so a
   station that changes status gets a different sprite rather than a stale one.
   **Cleared on a theme swap.** `--surface`, `--fav` and the kind colours all move with the theme,
   and a sprite is a picture rather than a token. `map.js` calls `resetSprites()` from
   `applyTheme()`. */
let sprites = new Map(), spriteDpr = 0;
export function resetSprites() { sprites = new Map(); dots.clear(); }

/* The heart, centred `off` pixels down and across from the mark's middle, over its own 1px shadow. */
function drawHeart(x, path, off, size, color) {
  for (const [dy, fill] of [[1, SHADOW], [0, color]]) {
    x.save();
    x.translate(off - size / 2, off - size / 2 + dy);
    x.scale(size / VIEW, size / VIEW);
    x.translate(0, VIEW);
    x.fillStyle = fill;
    x.fill(path);
    x.restore();
  }
}

function sprite(p, dpr) {
  const key = `${p.icon}|${p.c}|${p.ink}|${p.off ? 1 : 0}|${p.fav ? 1 : 0}`;
  const hit = sprites.get(key);
  if (hit) return hit;

  const surface = token('var(--surface)') || '#fff';
  const favCol = token('var(--fav)') || '#cc1f7a';
  const fill = token(p.c) || '#4a86e8';

  const cv = document.createElement('canvas');
  cv.width = cv.height = Math.round(HALF * 2 * dpr);
  const x = cv.getContext('2d');
  x.setTransform(dpr, 0, 0, dpr, 0, 0);
  x.translate(HALF, HALF);
  /* `.pin.off` is `opacity: .6` on the whole mark, so it goes on the sprite rather than on the blit.
     A per-blit alpha would cost a state change for every offline pin on screen. */
  if (p.off) x.globalAlpha = 0.6;

  // The shadow, as a circle. `css/map.css` states why this is not a `filter: drop-shadow`.
  x.beginPath(); x.arc(0, DY_SHADE, R_SHADE, 0, 7); x.fillStyle = 'rgba(0, 0, 0, .38)'; x.fill();

  // The disc, in the station's own colour, with the page's plate colour as its edge.
  x.beginPath(); x.arc(0, 0, R_DISC, 0, 7);
  x.fillStyle = fill; x.fill();
  x.lineWidth = W_EDGE; x.strokeStyle = surface; x.stroke();

  // The kind glyph, knocked out of the disc.
  const g = glyph(p.icon);
  if (g) {
    x.save();
    x.translate(-G_SIZE / 2, -G_SIZE / 2);
    x.scale(G_SIZE / VIEW, G_SIZE / VIEW);
    x.translate(0, VIEW);
    x.fillStyle = p.ink;
    x.fill(g);
    x.restore();
  }

  /* The favorite heart, on the lower trailing corner. It carries its own lift in the DOM, and here
     that is one offset copy in the shadow colour under it. */
  const heart = p.fav && glyph('favorite');
  if (heart) drawHeart(x, heart, FAV_OFF, FAV_SIZE, favCol);

  sprites.set(key, cv);
  return cv;
}

/* **A CROWDED STATION DRAWS AS A DOT, AND NOTHING ON THE MAP HIDES A STATION ANY MORE.** A count chip
   stood here until 2026-11-18. The dot takes the pin's own fill, so its color still states the kind
   or the status. `.pin.dot` in `css/chrome.css` draws the zoom-12 size of it for the Help legend.
   **The dot grows with the zoom**: 5px at zoom 9 and under, 7px at 10 and 11, 9px from 12. Each is
   the radius here plus the 1px edge. At the state overview 9px dots covered the ground under them.
   `DOT_HIT` is wider than the dot, because a 9px target is too small for a finger. `DOT_HALF` is half
   the sprite, and it holds the favorite's heart. */
const dotR = z => (z >= 12 ? 4 : z >= 10 ? 3 : 2);
const DOT_HIT = 12, DOT_HALF = 12, DOT_FAV = 9;
const dots = new Map();
function dotSprite(p, dpr, r) {
  const key = `${p.c}|${p.off ? 1 : 0}|${p.fav ? 1 : 0}|${r}`;
  const hit = dots.get(key);
  if (hit) return hit;
  const cv = document.createElement('canvas');
  cv.width = cv.height = Math.round(DOT_HALF * 2 * dpr);
  const x = cv.getContext('2d');
  x.setTransform(dpr, 0, 0, dpr, 0, 0);
  x.translate(DOT_HALF, DOT_HALF);
  if (p.off) x.globalAlpha = 0.6;
  x.beginPath(); x.arc(0, 0.8, r + 1, 0, 7); x.fillStyle = 'rgba(0, 0, 0, .38)'; x.fill();
  x.beginPath(); x.arc(0, 0, r, 0, 7);
  x.fillStyle = token(p.c) || '#4a86e8'; x.fill();
  x.lineWidth = W_EDGE; x.strokeStyle = token('var(--surface)') || '#fff'; x.stroke();
  // A favorite that gave up its full pin keeps its heart, on the same lower trailing corner.
  const heart = p.fav && glyph('favorite');
  if (heart) drawHeart(x, heart, r + 1, DOT_FAV, token('var(--fav)') || '#cc1f7a');
  dots.set(key, cv);
  return cv;
}

/* **Pins are placed in order of what they say, and the order is the whole rule.** Red, then amber,
   then a river forecast to rise, then a favorite, then a quiet station.
   - A red, amber or rising station always takes its full pin. It never shrinks.
   - A favorite takes a dot with its heart only where its full pin would cover one of those.
   - A quiet station takes a dot where its full pin would cover any pin already placed.
   Two full pins cover each other when their middles are closer than one disc. Every station is drawn
   as one or the other, so none disappears. From `off` upward no station takes a dot.
   Amber is read off the pin's color, so a river at its alert mark counts, although it is not on the
   alert list. */
const RED = 0, AMBER = 1, RISING = 2, FAV = 3, QUIET = 4;
const rankOf = p => p.danger || p.c === 'var(--s-danger)' ? RED
  : p.c === 'var(--s-alert)' || p.c === 'var(--s-warning)' || (p.hot && !p.rise) ? AMBER
  : p.rise ? RISING
  : p.fav ? FAV : QUIET;
const D_COVER = 2 * R_DISC;

/* **It runs in PROJECTED pixels at a whole zoom, never in container pixels.** A container point
   moves with every pan, so placing on one would change the marks under the reader's finger.
   `cells` is a grid of side `D_COVER`, so only the nine cells round a pin can hold one it covers. */
function place(items, project, noDots) {
  const out = items.map(it => ({ items: [it], rank: rankOf(it.pin), dot: false }));
  out.sort((a, b) => a.rank - b.rank);
  if (noDots) return out;
  const cells = new Map();
  for (const g of out) {
    const p = project(g.items[0].marker.getLatLng());
    const cx = Math.floor(p.x / D_COVER), cy = Math.floor(p.y / D_COVER);
    if (g.rank >= FAV) {
      for (let a = cx - 1; a <= cx + 1 && !g.dot; a++)
        for (let b = cy - 1; b <= cy + 1 && !g.dot; b++)
          for (const q of cells.get(a + ':' + b) || []) {
            if (g.rank === FAV && q.rank >= FAV) continue;   // a favorite yields to an alert alone
            if (Math.hypot(q.x - p.x, q.y - p.y) < D_COVER) { g.dot = true; break; }
          }
    }
    if (g.dot) continue;
    const k = cx + ':' + cy, made = { x: p.x, y: p.y, rank: g.rank };
    cells.has(k) ? cells.get(k).push(made) : cells.set(k, [made]);
  }
  return out;
}

/* Paint order, low first: quiet dots, favorite dots, then quiet, favorite, rising, amber and red
   pins. So no dot covers a pin, and red paints over amber. */
const layerOf = g => (g.dot ? (g.rank === FAV ? 1 : 0) : 10 - g.rank);

export const PinLayer = L.Layer.extend({
  /* `off` is the first zoom that draws no dot. It comes from `map.js`, beside the zoom ceiling. */
  initialize(opts) {
    L.setOptions(this, opts);
    this._items = [];
    this._drawn = [];
    this._zoom = null;
  },

  /* The marker pane, so the pins draw over the heat wash and over the coverage mask, exactly where
     the DOM markers drew. **It takes no pointer events.** A canvas the size of the map that answered
     a press would swallow every drag. The map's own handlers below do the hit testing instead, which
     is what every canvas marker layer does. */
  onAdd(map) {
    const c = this._canvas = L.DomUtil.create('canvas', 'leaflet-zoom-animated pincanvas');
    const h = this._halo = L.DomUtil.create('canvas', 'leaflet-zoom-animated pincanvas');
    for (const el of [c, h]) {
      el.style.pointerEvents = 'none';
      map.getPanes().markerPane.appendChild(el);
    }
    map.on('moveend zoomend resize', this._reset, this);
    map.on('click', this._click, this);
    map.on('mousemove', this._hover, this);
    if (map.options.zoomAnimation && L.Browser.any3d) map.on('zoomanim', this._anim, this);
    this._reset();
  },

  onRemove(map) {
    map.off('moveend zoomend resize', this._reset, this);
    map.off('click', this._click, this);
    map.off('mousemove', this._hover, this);
    map.off('zoomanim', this._anim, this);
    cancelAnimationFrame(this._pulse); this._pulse = 0;
    L.DomUtil.remove(this._canvas); L.DomUtil.remove(this._halo);
    this._canvas = this._halo = null;
    this._map = null;
  },

  /* What this layer draws. Each item is `{ marker, pin }` — the Leaflet marker for its position and
     its events, and the appearance descriptor `render.js` wrote. */
  setItems(items) {
    this._items = items;
    this._zoom = null;                // the placement is per zoom, so a new set invalidates it
    if (this._map) this._reset();
    return this;
  },

  // Draw again with what it already holds. `applyTheme()` in `js/map.js` calls it after clearing the
  // sprite cache, because every colour in a sprite is a token that moved.
  redraw() { if (this._map) this._reset(); return this; },

  /* Leaflet scales the pane through a zoom, so the canvas rides along under one transform and the
     real redraw waits for `zoomend`. That is the same contract the vendored heat layer keeps. */
  _anim(e) {
    const m = this._map, s = m.getZoomScale(e.zoom);
    const o = m._latLngToNewLayerPoint(m.getBounds().getNorthWest(), e.zoom, e.center);
    for (const el of [this._canvas, this._halo]) L.DomUtil.setTransform(el, o, s);
  },

  _reset() {
    const m = this._map;
    if (!m || !this._canvas) return;
    const size = m.getSize();
    const dpr = Math.min(3, devicePixelRatio || 1);
    /* A sprite is rasterized for one device ratio. A window dragged to a second monitor changes it,
       and a sprite drawn for the old one then blits soft. */
    if (dpr !== spriteDpr) { spriteDpr = dpr; resetSprites(); }
    const tl = m.containerPointToLayerPoint([0, 0]);
    for (const el of [this._canvas, this._halo]) {
      L.DomUtil.setTransform(el, tl, 1);
      el.width = Math.round(size.x * dpr);
      el.height = Math.round(size.y * dpr);
      el.style.width = size.x + 'px';
      el.style.height = size.y + 'px';
    }
    this._draw(size, dpr);
  },

  _draw(size, dpr) {
    const m = this._map, z = Math.round(m.getZoom());
    const ctx = this._canvas.getContext('2d');
    ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    ctx.clearRect(0, 0, size.x, size.y);

    /* The placement is projected at a whole zoom and cached, so a pan reuses it and only the blit
       runs again. `_zoom` holds the zoom the cache was built at. */
    if (this._zoom !== z) {
      this._groups = place(this._items, ll => m.project(ll, z), z >= this.options.off);
      this._zoom = z;
    }
    const r = dotR(z);
    const drawn = this._drawn = [];
    const hot = this._hot = [];
    const pad = HALF;
    const seen = [];
    for (const g of this._groups) {
      const p = m.latLngToContainerPoint(g.items[0].marker.getLatLng());
      if (p.x < -pad || p.y < -pad || p.x > size.x + pad || p.y > size.y + pad) continue;
      seen.push([layerOf(g), p, g]);
    }
    seen.sort((a, b) => a[0] - b[0]);
    for (const [, p, g] of seen) {
      const it = g.items[0];
      if (g.dot) {
        ctx.drawImage(dotSprite(it.pin, dpr, r), p.x - DOT_HALF, p.y - DOT_HALF, DOT_HALF * 2, DOT_HALF * 2);
        drawn.push({ x: p.x, y: p.y, r: DOT_HIT, g });
        continue;
      }
      const img = sprite(it.pin, dpr);
      ctx.drawImage(img, p.x - HALF, p.y - HALF, HALF * 2, HALF * 2);
      drawn.push({ x: p.x, y: p.y, r: R_DISC, g });
      if (it.pin.danger) hot.push(p);
    }

    /* The danger halo pulses, so it cannot be a sprite. It is drawn on a second canvas by a frame
       loop that runs only while a pin at its danger mark is on screen. A calm map starts no loop at
       all, and a flooded one animates a handful of rings rather than repainting 460 marks. */
    const hctx = this._halo.getContext('2d');
    hctx.setTransform(dpr, 0, 0, dpr, 0, 0);
    hctx.clearRect(0, 0, size.x, size.y);
    cancelAnimationFrame(this._pulse); this._pulse = 0;
    if (!hot.length) return;
    const reduce = matchMedia('(prefers-reduced-motion: reduce)').matches;
    const danger = token('var(--s-danger)') || '#f33';
    /* The frame clears the box the rings can reach, never the whole canvas. A whole-canvas clear
       marks every pixel as changed, 60 times a second, for as long as a river stays at its danger
       mark. That can be hours. The widest ring is `R_HALO` at scale 2 plus half its stroke, and the
       extra pixel covers the antialiased edge. */
    const reach = R_HALO * 2 + W_RING + 1;
    let x0 = Infinity, y0 = Infinity, x1 = -Infinity, y1 = -Infinity;
    for (const p of hot) {
      x0 = Math.min(x0, p.x); y0 = Math.min(y0, p.y); x1 = Math.max(x1, p.x); y1 = Math.max(y1, p.y);
    }
    const box = [x0 - reach, y0 - reach, x1 - x0 + 2 * reach, y1 - y0 + 2 * reach];
    /* `@keyframes halo` in `css/base.css`: scale .85 to 2 and opacity .9 to 0 over 1.8 s, ease out.
       Reduced motion holds it still at opacity .8, which is what that media query already does. */
    const frame = (t) => {
      hctx.clearRect(...box);
      const u = reduce ? 0 : ((t % 1800) / 1800);
      const ease = 1 - Math.pow(1 - u, 3);
      const scale = reduce ? 1 : 0.85 + ease * 1.15;
      hctx.globalAlpha = reduce ? 0.8 : 0.9 * (1 - ease);
      hctx.lineWidth = W_RING;
      hctx.strokeStyle = danger;
      for (const p of hot) {
        hctx.beginPath();
        hctx.arc(p.x, p.y, R_HALO * scale, 0, 7);
        hctx.stroke();
      }
      hctx.globalAlpha = 1;
      if (!reduce) this._pulse = requestAnimationFrame(frame);
    };
    this._pulse = requestAnimationFrame(frame);
  },

  /* What the last frame drew, as `{ x, y, r, g }` in container pixels. `js/keys.js` walks these with
     the arrow keys, so the cursor and the pointer both read the one list that hit testing reads. */
  marks() { return this._drawn || []; },

  // What the reader pressed, or null. Nearest first, so two overlapping marks answer with the one
  // whose middle is closer rather than with whichever drew last.
  _at(p) {
    let best = null, bestD = Infinity;
    for (const d of this._drawn) {
      const dx = d.x - p.x, dy = d.y - p.y, dd = dx * dx + dy * dy;
      if (dd <= d.r * d.r && dd < bestD) { best = d; bestD = dd; }
    }
    return best;
  },

  /* A press on a pin or a dot fires that marker's own `click`, so every handler `render.js` already
     bound runs unchanged. */
  _click(e) {
    this._at(e.containerPoint)?.g.items[0].marker.fire('click');
  },

  /* The pointer, for the cursor and for the mast ring. A marker with no `mouseover` handler costs
     nothing here, so this needs no test for which pins are masts. */
  _hover(e) {
    const d = this._at(e.containerPoint);
    const now = d ? d.g : null;
    this._map._container.style.cursor = d ? 'pointer' : '';
    if (now === this._over) return;
    this._over?.items[0].marker.fire('mouseout');
    this._over = now;
    now?.items[0].marker.fire('mouseover');
  },
});
