<?php
// Proxy + cache for infobanjirjps.selangor.gov.my (no CORS headers upstream, so we fetch server-side).
// ponytail: sqlite for level history, flat file for the payload cache (one blob, nothing to query).

/* Where a session auto-starts, the file session handler takes an exclusive lock on the session file
   for the whole request. Every request that carries the PHPSESSID of one browser therefore runs one
   at a time. Six concurrent stills measured 1.9, 3.0, 4.3, 5.4, 6.1 and 6.9
   seconds, which is a clean staircase. The same six with no shared cookie finished in 3.4 seconds
   together. Four cheap requests finish in 347 ms, so the worker pool is not the reason.
   Ninety camera tiles queue that way, and the five minute poll queues behind them.
   Nothing in this repository reads `$_SESSION`, so the lock protects nothing and costs the whole
   camera wall. Release it before any work starts.
   `.user.ini` now sets `session.auto_start=0` for this directory, so on most requests there is no
   session to close and this line does nothing. Keep the line. A server that ignores `.user.ini`
   still needs it, and this file has to be correct on a machine it does not own. */
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

/* **Where this app keeps its state: the locks, the caches, the stamps, the database, the camera
   archive and the error log.** It is this file's own directory, except in one case.
   **The build output inside a checkout keeps its state in the checkout.** The four render checks
   that take `?base=/site/` load `site/index.html`, and the app then calls `site/api.php`. That copy
   wrote `.history.db`, `.cache.json` and `shots/` into `site/`, and the next build refused to run.
   `build.mjs` in the parent directory marks a checkout. A deployed root such as `/srv/www/flood` has
   none, so a deploy keeps its state beside itself as before. shots.php and log.php apply the same
   test. */
define('STATE', is_file(dirname(__DIR__) . '/build.mjs') ? dirname(__DIR__) : __DIR__);

/* Send this app's errors to a file of its own. Without this, `error_log()` below writes to stderr,
   which a FastCGI server folds into its own error log next to every unrelated line it writes. The
   log on the machine this was added on held about 28,000 lines, and an uncaught exception from here
   was one of them.
   This is `ini_set()` rather than an ini file because `STATE` finds the right path on both deploy
   targets. A committed absolute path is correct on one of them at most. */
ini_set('error_log', STATE . '/.php-error.log');

/* A fatal after the first header() sends an HTML error page under a JSON content type, so a client
   that asked for JSON gets a parse error rather than something it can act on. The ?place= handler
   already carries this guard for its own route. This covers every route, including the payload,
   which is every poll this page makes.
   Both handlers refuse to write once the body has started. A payload already on the wire must not
   gain a JSON object glued to its end, and captureShots() runs after that point on every sixth
   poll. A truncated payload the client can report is better than a corrupted one it cannot.
   These register above the two require_once lines on purpose. Composer's autoloader raises
   E_USER_ERROR when a platform check fails, and that happens inside a require. Registering after
   the requires leaves the one failure most likely to greet a fresh checkout uncovered. */
$fatalJson = function (): void {
    if (headers_sent()) return;
    /* Discard whatever is buffered first. This host serves with `display_errors=1` and
       `html_errors=1`, so PHP writes an HTML "Fatal error" fragment into the buffer the moment a
       non-exception fatal fires, which is before this runs. Left in place, the body is that
       fragment with a JSON object glued to its end, and a client can parse neither.
       Nothing buffered at this point is worth keeping. Either it is that fragment, or it is a
       payload this request will never finish writing. `headers_sent()` above is what protects a
       response that already went out: a payload is about 340 KB against a 4096 byte buffer, so it
       has long since flushed and this returns before reaching here.
       A catchable Error takes a different path. `set_exception_handler` intercepts it before PHP's
       display path runs, so that case was already clean and stays clean. */
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json');
    http_response_code(500);
    echo json_encode(['error' => 'server error']);
};
set_exception_handler(function (Throwable $e) use ($fatalJson) {
    // PHP stops logging on its own once a handler is set, so an uncaught exception would otherwise
    // be a silent 500 with no record of what threw.
    error_log('api.php uncaught: ' . $e);
    $fatalJson();
    /* A handler that returns ends the script with status 0. So `php api.php --selftest` once
       crashed a third of the way in and still reported success, found 2026-09-15. A check that
       crashes has to fail. */
    if (PHP_SAPI === 'cli') exit(1);
});
register_shutdown_function(function () use ($fatalJson) {
    $e = error_get_last();
    if ($e && in_array($e['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) $fatalJson();
});

require_once __DIR__ . '/sources.php';   // the two scraped upstreams (national portal + KL)
require_once __DIR__ . '/shots.php';     // the camera archive: capture, retention, lookup
require_once __DIR__ . '/push.php';      // push notifications: match rule, diff rule, sender

const API   = 'https://infobanjirjps.selangor.gov.my/JPSAPI/api/';
const TTL   = 300;   // upstream updates hourly; 5 min is plenty
const SCRAPE_TTL = 900;  // scraped HTML pages: slow to render, and updated no faster than this
// The sparkline draws on a clock axis, so history windows by time, not by count. One point per
// bucket: 12h of 5-minute polls is 144 points on each of 106 rivers, for a graph 300px wide.
const SPARK_WIN    = 12 * 3600;
const SPARK_BUCKET = 900;    // 15 min — 48 points across the window at most
// Rainfall buckets by the clock hour. `hourlyRainfall` is a rolling one-hour total, so samples 15
// minutes apart overlap. Drawn as separate periods they show the same rain four times over.
const RAIN_BUCKET  = 3600;
// Trend is a rate of rise in m/hour. JPS publishes none, so we derive it: the MEDIAN OF EVERY
// PAIRWISE SLOPE in the window (Theil-Sen), not a chord. A chord breaks on one bad reading — the
// two-point version reported 9.61 m/h on Sg. Kerayong, and the archive holds 846 steps of 0.5 m,
// 63 of which reverted on the next sample. A median takes 29% bad points for ~200 divisions.
const TREND_MIN = 600;    // 10 min — the closest two samples may be and still form a usable pair
const TREND_MAX = 10800;  // 3 h  — older than this says nothing about now
// "Rising" is a forecast, not a rate: at this climb, the station reaches its OWN danger mark within
// RISE_ETA hours. A fixed m/h cannot do that. 0.2 m/h is a quiet afternoon on a river 4 m below
// danger and an emergency on a drain 30 cm below it. The floor exists because levels come to the
// centimetre: over the shortest pair we accept, one 1 cm tick is 0.06 m/h, so under 0.1 is rounding.
// Measured in calm weather, 0.05 m/h sat on the p90 of normal movement and flagged 1 hour in 10.
const RISE_FLOOR = 0.10;  // m/hour — below this the rate is sensor rounding, not a climb
const RISE_ETA   = 3;     // hours to its own danger mark
// A tide is a rise. It climbs 0.5-0.7 m/h twice a day at the gates and jetties (PINTU AIR IJOK,
// BANDAR KLANG, TELUK PENYAMUN) and never reaches danger, so extrapolating one is a daily false
// alarm. So the level must beat its own 24-hour high: a tide stays inside yesterday's envelope and
// a flood breaks it. It must also hold two polls — ISA-18.2's on-delay. One poll gave 48 flips.
const RISE_DAY = 86400;
// Sirens report a daily heartbeat (most stamp 08:00). Two missed days is out of contact, not idle.
const SIREN_STALE = 48 * 3600;
/* How often every siren refreshes `statusLastUpdate`. The list carries the status, so a quiet
   siren needs its detail only to keep that timestamp current. Two things read it: the SIREN_STALE
   check above, and the stamp on every siren sample in `.history.db`.
   One hour, not six. The siren history pass stamps each sample from this field, and the
   `(station, ts)` primary key drops a repeated stamp. A six hour value therefore folds six hours of
   samples into one row. It also spends 12.5% of the 48 hour budget before the check above runs. */
const SIREN_TTL   = 3600;
const SIREN_STAMP = STATE . '/.siren.stamp';
/* Range from a siren to the river that siren watches. JPS sounds a siren at the Amaran mark, so the
   alarm is a claim about a level we already hold. A 1 with no high river behind it is a stuck relay.
   2 km since 2026-11-10, on the repository owner's instruction. It was 5 km, and a river 3 or 4 km
   off is often on another stream. BANDAR BARU KUNDANG (F2) was called faulty off a river 2.82 km
   away on SG. KUANG, and the card said "No river nearby is high." A siren with no river inside 2 km
   gets null, which keeps its alarm. So a narrower radius can only restore an alarm, never mute one.
   The cost: a stuck relay with only a far river behind it alerts again. SIREN PEKAN BANTING, 4.26 km
   from its river, is that case. Measured 2026-11-10: 136 of 213 sirens have a river inside 2 km,
   195 inside 5 km. 2 km is CAM_ALERT_KM, the radius at which this app already says "this picture
   shows the trouble". */
const SIREN_KM = 2.0;
/* The faulty-signal checks on a rain gauge and a flood gauge. See rainBacked() and frozen().
   RAIN_ASK is the lowest hourly reading the rain checks judge. It is the top of JPS's light class.
   Below it a reading changes no pin colour and raises no alert, so a faulty verdict there could only
   be wrong. FROZEN_RAIN and FROZEN_GAUGE are how long a nonzero reading must hold one exact value
   before this app calls it stuck. A rolling hourly total moves within minutes in real rain. Real
   standing water moves by a centimetre in a day. GAUGE_READ is the gauge history load, because READ
   is 24 hours and a gauge reports once a day. Seven days and not four: gauge-117 missed whole days
   in September, and a four day load then holds two readings, too few for frozen(). The load is about
   250 rows. */
const RAIN_ASK     = 10.0;
const FROZEN_RAIN  = 6 * 3600;
const FROZEN_GAUGE = 72 * 3600;
const GAUGE_READ   = 7 * 86400;
const SITE_M = 50;   // metres — stations this close are sensors on one mast, not separate places
/* JPS shuffled the coordinates inside one batch of cameras. The feed puts Kayu Ara's position under
   1285 and Tanjung Karang's under 1287, so 1279 drew in Sepang and 1288 in Bangi, 34 km and 83 km
   from their own names. List and detail carry the same wrong value, so there is nothing upstream to
   prefer. Five ways in, weakest first. Never a bare guess.

   1. Geocode AND district median, both required — two checks that fail in different ways. A name
      alone is not enough: "Bukit Serdang" (1285) geocodes to Seri Kembangan, 30 km outside its own
      district, because a second place carries that name.
   2. A same-named station of another kind beats both, because it is upstream stating where the
      place is. 1277 took the TAMAN DESA KEMUNING mast. Its geocode was 200 m off, outside SITE_M,
      so the camera drew as a place of its own beside a mast it belongs on. 1280 ranks the two
      routes: the geocode for "Sungai Lui" lands 2.3 km from the KG. SG. LUI mast, next to another
      station on the same river. A gazetteer answers about a river. The mast states the place.
      1283 moved off a geocode the same way, onto the JENDERAM HILIR mast 1.9 km from it.
   3. A near name never gets in on its own. 1282 reads "Kg Simpang Balak" and the siren reads
      "KG. SG. BALAK" — Sungai, not Simpang. The district carries it: the published point was not in
      Hulu Langat and the siren is. Marked SOMEWHAT CONFIRMED, and the next reader can overrule it.
   4. The swap read from the other end. Correcting 1279 orphans its published point, and the five
      stations nearest that point are all in Kuala Langat — the district of 1285, the only Kuala
      Langat camera in the batch. Both halves must hold: the neighbours agree on a district, and one
      uncorrected camera is filed under it.
   5. Strongest: that swap solved for the whole batch at once. The shuffle is one closed
      permutation, not a scatter. Name the station nearest each suspect point, and thirteen of the
      fourteen name another camera in the batch inside 550 m. The cycle runs
      1276→1280→1287→1288→1284→1278→1282→1277→1281→1286→1289→1283→1276, with 1279 and 1285 swapped
      as a pair. One camera and one point are left over and can only be each other, so 1281 takes
      the point published for 1277 with no gazetteer hit and no same-named mast. Rebuild the whole
      map before you argue about one pin.

   The cycle also names the cameras NOT in the shuffle. 1271, 1272, 1273, 1274, 1275, 1315 and 1316
   sit near a station of their own name, and the cycle closes without them. They are correct. 1272
   and 1315 were called wrong here for months on a failed gazetteer lookup alone. 1289 says it from
   the other side: no gazetteer holds Rimba KDR, and JPS publishes a RIMBA KDR mast in the district
   it files the camera under. Search the payload first.
   CAM_FIX_KM retires the table by itself. An override applies only while the feed still disagrees,
   so the day JPS corrects a station we follow the feed again. */
const CAM_FIX_KM = 2.0;
/* Eleven more cameras carry a second and unrelated fault: 239, 240, 241, 242, 244, 245, 246, 247,
   1249, 1250 and 1261 are published at lat 0, lng 0 rather than at a wrong point. Nothing to swap
   and no cycle to solve — the shuffle misfiles real points, and this batch has no point at all.
   Seven (239, 240, 242, 245, 1249, 1250, 1261) took route 2 above: a station of another kind,
   already in the payload, carrying the same name.
   Two, 241 and 247, had only a near name — Taman Daya Meru reads close to PEKAN MERU, and Taman
   Teluk Gedung Indah close to SG. KEMBONG DI PULAU INDAH. Route 3 applies, so the district carries
   each of them and both are marked SOMEWHAT CONFIRMED.
   The last two had neither. Taman Selat Damai (244) and Bukit Hijau (246) carry the median of their
   district's non-camera stations, because no station of either name exists in the payload. A median
   is a coordinate this file invented, and an invented coordinate is worse than one we can show
   belongs to upstream. Check these two by hand. Delete them rather than keep them if nobody can
   confirm where the camera stands.
   CAM_FIX_KM retires all eleven the same way. A camera at 0, 0 disagrees with any point in this
   state by thousands of kilometres, so the override holds until JPS publishes a real one. */
const CAM_FIX = [
    239  => [3.17862, 101.42951],     // Jalan Sebaya              — the SIREN JALAN SEBAYA site, Klang, LOCATION CONFIRMED
    240  => [3.18646, 101.41317],     // Jalan Bukit Payung        — the SIREN JALAN BUKIT PAYUNG site, Klang, LOCATION CONFIRMED
    241  => [3.13646, 101.43895],     // Taman Daya Meru           — the PEKAN MERU rainfall and river mast, Klang, SOMEWHAT CONFIRMED
    242  => [3.02880, 101.47849],     // Taman Maznah              — the TAMAN MAZNAH flood gauge, Klang, LOCATION CONFIRMED
    244  => [2.995089, 101.410330],     // Taman Selat Damai       — physically found in Klang, LOCATION CONFIRMED
    245  => [3.15525, 101.47284],     // Kg Budiman                — the KG BUDIMAN rainfall and river mast, Petaling, LOCATION CONFIRMED
    246  => [3.243218, 101.391635],     // Bukit Hijau               — physically found at Jeram, LOCATION CONFIRMED
    247  => [2.91654, 101.32121],     // Taman Teluk Gedung Indah  — the SG. KEMBONG DI PULAU INDAH mast, Klang, SOMEWHAT CONFIRMED
    1249 => [3.02427, 101.53335],     // Jalan Jitu                — the SIREN JLN JITU TSM site, Klang, LOCATION CONFIRMED
    1250 => [3.03525, 101.52778],     // Kolam Takungan TSM        — the SIREN KOLAM TSM site, Klang, LOCATION CONFIRMED
    1261 => [3.02963, 101.52589],     // Kunci Air TSM             — the SIREN KUNCI AIR TSM site, Klang, LOCATION CONFIRMED
    1276 => [3.093060, 101.406711],     // Sg. Puluh Aman Perdana   — the point 1283 was published at, LOCATION CONFIRMED
    1277 => [3.02151, 101.52422],       // Taman Desa Kemuning      — the mast of that name, LOCATION CONFIRMED
    1278 => [3.194995, 101.533625],       // Paya Jaras               — published 33 km away, in Serdang, LOCATION CONFIRMED
    1279 => [3.120836, 101.6017783],    // Kolam Sg Kayu Ara        — published 34 km away, in Sepang, LOCATION CONFIRMED
    1280 => [3.17379, 101.86914],       // Sg Lui                   — the KG. SG. LUI mast, LOCATION CONFIRMED
    1281 => [3.09389, 101.79128],       // Sg Betong                — the point 1277 was published at, LOCATION CONFIRMED
    1282 => [3.00959, 101.77177],       // Kg Simpang Balak         — the SIREN KG. SG. BALAK site, SOMEWHAT CONFIRMED
    1283 => [2.89697, 101.72834],       // Jenderam Hilir           — the mast of that name, LOCATION CONFIRMED
    1284 => [2.94060, 101.74336],       // Kolam Takungan Sg Merab  — the K/TAKUNGAN SG. MERAB mast, LOCATION CONFIRMED
    1285 => [2.8272222, 101.6567808],   // Kg Bukit Serdang         — the point 1279 was published at
    1286 => [3.58450, 101.59203],       // Kg Jawa Kerling          — the SIREN KG. JAWA KERLING mast, 278 m from the point 1281 was published at, LOCATION CONFIRMED
    1287 => [3.198805, 101.760541],     // RP SK Hulu Klang       — published 69 km away, in Tanjung Karang, LOCATION CONFIRMED
    1288 => [3.424508, 101.181142],     // Pekan Tanjung Karang     — published 83 km away, in Bangi, LOCATION CONFIRMED
    1289 => [3.70943, 101.17493],       // Rimba KDR                — the mast of that name, LOCATION CONFIRMED
];
/* How close a sensor must be to a camera before its alert is allowed onto that camera's frames.
   js/config.js carries the same 2 for the live warning glyph. Change both together. */
const CAM_ALERT_KM = 2;
/* The lowest rainfall reading that is JPS's top class. `rainStatus()` in sources.php scores
   `> 60` as class 4, and frameTiers() compares with `>=`, so the two agree only at a value the
   feed cannot publish between. JPS reports rainfall to one decimal, so 60.1 is that value.
   IT STAYS AT THE TOP CLASS, AND `isCritical()` MOVING DOWN TO CLASS 3 DOES NOT MOVE IT. The panel
   gained a `heavy` rung on 2026-08-25 and the camera pill did not. `camAlert()` in js/stations.js
   drops that rung before it ranks anything, so this scorer and the live pill still ask one
   question. Move this to 30.1 and the archive answers a question no live frame asks. */
const RAIN_DANGER = 60.1;
const CACHE = STATE . '/.cache.json';
/* The camera still cache. Every ?cam= request used to reach JPS, so N readers on the camera wall
   aimed N times 90 fetches at one agency. 300 seconds is the lifetime the Cache-Control
   on this endpoint already claims, and it matches POLL_MS in js/config.js. A still cannot change
   faster than the payload that names it.
   CAM_URLS is a small map of camera id to image URL, written at the end of each rebuild. The
   handler used to decode all 312 KB of .cache.json to read one string out of it. */
const CAM_TTL  = 300;
const CAM_DIR  = STATE . '/.cam';
const CAM_URLS = STATE . '/.cams.json';
/* How long a stale still may stand in for a live one when the fetch fails. An upstream blip should
   cost a slightly old picture rather than the No picture panel. An upstream that stays down must
   not leave a frame of any age on screen with nothing saying so. */
const CAM_STALE = 3600;
const LOCK  = STATE . '/.refresh.lock';   // held for the length of a rebuild; see below
const HIST  = STATE . '/.history.db';
const READ  = 86400;         // seconds of history loaded per poll (trend + sparkline)
const RETAIN = 30 * 86400;   // seconds kept on disk; older samples are pruned
/* Seconds of odometer history loaded per poll. The longest window is 72 hours and a baseline has to
   sit behind it, so this carries 8 hours of margin. A poll that arrives late still finds a sample
   older than the far end of the window rather than reporting nothing. */
const ACC_READ = 80 * 3600;

/* A forced refresh skips the file cache, so it costs a full ~270-request fan-out at JPS. The button
   is public, so the guard sits here, not in the browser. One force a minute site-wide caps the
   worst case at ~4.5 requests a second. A cold rebuild already fires 270 in three seconds, which is
   90 a second, so the button cannot make a burst this site does not already make. */
const FORCE_EVERY = 60;
const FORCE_STAMP = STATE . '/.force.stamp';

/* Place search. One uncached lookup a second site-wide: Nominatim's policy asks no more, and this
   proxy is a public URL. A cached hit skips the limit, because it costs OpenStreetMap nothing. */
const PLACE_EVERY = 1;
const PLACE_STAMP = STATE . '/.place.stamp';
// A lock of its own, not the stamp file. Opening the stamp with mode 'c' creates and stamps it as a
// side effect of the check, so the first request would find a stamp it had just made.
const PLACE_LOCK  = STATE . '/.place.lock';
const PLACE_TTL   = 30 * 86400;   // place names do not move
const NOMINATIM   = 'https://nominatim.openstreetmap.org/search';

/* The coordinate gazetteer. About 35 queries would cover the roughly 163 portal rainfall names this
   app cannot place, which is a burst at one government host — the shape of the camera stampede.
   So it drips: at most GAZ_FILL prefixes per refresh, at most once every GAZ_EVERY, site-wide. */
const GAZ_FILL  = 5;                              // prefixes per refresh
const GAZ_EVERY = 600;                            // seconds between drips, site-wide
const GAZ_STAMP = STATE . '/.gaz.stamp';
const GAZ_KEY   = 'gazdone:';                     // one page row per prefix already queried
const GAZ_DISTRICT_KM = 50;   // a placement must corroborate the district the portal itself assigns

/* The rainfall history backfill. A full per-station 7-day fetch costs about 28 MB, so asking for
   every station on one refresh is about 2.7 GB in one request at one government host — the camera
   stampede in slow motion. It drips instead, the same shape GAZ_ above uses: at most HIST_FILL
   stations per refresh, at most once every HIST_EVERY, site-wide. */
const HIST_FILL  = 5;                             // stations per refresh
const HIST_EVERY = 600;                           // seconds between drips, site-wide
const HIST_STAMP = STATE . '/.hist.stamp';
const HIST_KEY   = 'histdone:';                   // one page row per station already seeded

/* The coverage box: Selangor, Kuala Lumpur and Putrajaya. The 683 stations span latitude 2.6088 to
   3.8470 and longitude 100.8229 to 101.9215, plus 0.1 degrees of margin so an edge place resolves.
   Nominatim reads `viewbox` as west,north,east,south. Published as `box`, a diagnostic beside
   `siteM` and `ttl` below. No client script reads it today. */
const BOX = [100.72, 3.95, 102.02, 2.50];

/* The weather layer. `wx:box` reuses the reserved-prefix pattern `place:` and `gazdone:` already
   follow, so the layer needs no store of its own.
   WX_PAST anchors on MET's own issue time and never on `now`. A window measured from `now` would
   drop a sample as the clock moved. That changes the body between two issues and breaks the ETag
   on ?wx=1. `cacheAge` caused the same fault on the payload. */
const WX_KEY    = 'wx:box';
const WX_PAST   = 3600;
const WX_PLACES = __DIR__ . '/wx-places.json';

/* MET Malaysia. Two products, two hosts, both reached from PHP only — the browser still talks to
   this origin and to the tile host and to nothing else.
   MET_KM is the radius a nowcast point speaks across. It comes from the decorrelation distance
   for rainfall, which grows with the period measured: about 7.8 km at 10 minutes and about 26.5 km
   at 3 hours. The card states a claim about a 3-hour window, so 16.5 km sits well inside it. A line
   that ever claims rain is falling AT THIS MOMENT needs a much tighter radius, near 3 km. Do not
   reuse this constant for one.
   It was 15.0, and the 1.5 km bought 17 stations. `metSection()` in `js/popup.js` hides the whole
   weather section when MET answers a station with a temperature and no rain, and 53 stations were
   hidden that way. Eleven of them sat at 15.0 to 15.5 km, which is the cutoff and not the physics.
   The 36 still hidden sit at 16.6 to 27.0 km. Do not chase those with a bigger number. The far end
   is Sabak Bernam, where MET built one point for a 28 km cell, and a radius that reaches it is the
   cell-scaled rule this file already rejects. The card names the point and the distance now, so a
   reader can weigh a claim made 16 km away. */
const MET_URL     = 'https://www.met.gov.my/nowcasting/';
const MET_DAY_URL = 'https://api.data.gov.my/weather/forecast/';
const MET_KM      = 16.5;
const MET_STALE   = 7200;    // 2 h — an old projection is worse than none
const MET_DAY_TTL = 21600;   // 6 h — the forecast changes once a day

/* MET warnings. A warning is worth having late and worthless stale, so the cache holds it a short
   time only. */
const MET_WARN_URL = 'https://api.data.gov.my/weather/warning';
const MET_WARN_TTL = 900;    // 15 min

/* How long a notice source can sit without a new row before this app calls it old.
 *
 * `api.data.gov.my/weather/warning` sat seven days on 2026-08-17. All 7 rows carried an issue stamp
 * of 2026-08-10, and most expired on 2026-08-13.
 *
 * Every counter stayed quiet. The fetch had succeeded, and the geography filter correctly refused
 * week-old warnings about Phuket.
 *
 * MET issues a bulletin at least daily, so 48 hours is a wide margin over the real cadence. */
const NOTICE_OLD = 172800;   // 48 h

/* The three notice feeds at publicinfobanjir.water.gov.my/ramalan/. Each page renders its table
   with JavaScript, so the data sits behind these requests rather than in the HTML. */
const JPS_NOTICE = 'https://publicinfobanjir.water.gov.my/wp-content/themes/enlighten/';

/* The flood alert takes the shorter clock because it is the only true flood alarm here. Its
   response was 2 bytes on every fetch during the design, and a late flood alert costs more than the
   request does. The four MET mirror files keep MET_WARN_TTL, the window MET warnings already use.

   300 equals TTL, the payload's own file cache, and that is a trade rather than a coincidence. The
   other scraped pages sit behind SCRAPE_TTL (15 min), which absorbs a hang three times before the
   payload asks again. jps-flood re-enters the fetch set on effectively every rebuild instead,
   because its own cache window expires no slower than the payload's does. `pageRow()` still stamps
   the page whether or not it answers, so a hang costs the timeout once per JPS_FLOOD_TTL rather
   than once per request — the same guard that turned the `infobanjirjpskl.water.gov.my`
   `Rainfall/LatestData/All` page's four-day hang into a fixed 25 s per cache miss instead of a
   25 s tax on every poll. jps-flood accepts that same shape of cost, on a shorter clock, on
   purpose: a live flood forecast arriving 15 minutes late is worse than a hang costing 25 s once
   every 5 rather than once every 15. */
const JPS_FLOOD_TTL = 300;

date_default_timezone_set('Asia/Kuala_Lumpur'); // upstream timestamps are local MYT, unlabelled

const HOST = 'infobanjirjps.selangor.gov.my';

// slope and assess live here, above the early-returning endpoints, so ?shots= can reach assess too.
// Hoisted out of the refresh path unchanged below; only the function heads moved.

/** Theil-Sen: the median of every pairwise slope in the window, in m/hour. Null if no pair spans. */
function slope(array $pts, int $at): ?float {
    $win = [];
    foreach ($pts as $p) if ($at - $p[0] >= 0 && $at - $p[0] <= TREND_MAX) $win[] = $p;
    $n = count($win);
    $sl = [];
    for ($i = 0; $i < $n; $i++) for ($j = $i + 1; $j < $n; $j++) {
        $dt = $win[$j][0] - $win[$i][0];
        if ($dt >= TREND_MIN) $sl[] = ($win[$j][1] - $win[$i][1]) / ($dt / 3600);
    }
    if (!$sl) return null;
    sort($sl);
    $m = count($sl);
    return $m % 2 ? $sl[($m - 1) / 2] : ($sl[intdiv($m, 2) - 1] + $sl[intdiv($m, 2)]) / 2;
}

/** Judge one sample. Returns [rate m/h, hours to $mark], the ETA null unless it is really climbing.
 *  Takes an index, not the latest point, so the previous poll faces the same rules. That is the
 *  whole on-delay, with nothing persisted. */
function assess(array $pts, int $i, ?float $mark): array {
    [$at, $lvl] = $pts[$i];
    $rate = slope(array_slice($pts, 0, $i + 1), $at);
    if ($rate === null || $rate < RISE_FLOOR || $i < 2 || $mark === null) return [$rate, null];
    // Strictly higher across three samples. Allowing equality let a level that had not moved in
    // five polls climb on a rate left over from an earlier step: a closed gate reported 0.9 h.
    if ($lvl <= $pts[$i - 2][1]) return [$rate, null];
    $day = [];
    foreach ($pts as $p) if ($p[0] < $at && $at - $p[0] <= RISE_DAY) $day[] = $p[1];
    if ($day && $lvl < max($day)) return [$rate, null];   // still inside its own daily envelope
    return [$rate, round(max(0, ($mark - $lvl) / $rate), 2)];
}

/**
 * Is a siren's alarm backed by the water it is wired to?
 *
 * True when a river inside SIREN_KM is at its Amaran mark, false when rivers are in reach and none
 * is, null when there is none to ask. Do not collapse the three: false is evidence against the
 * alarm, null is no evidence, and a siren nobody can check keeps the benefit of the doubt.
 *
 * Duration was tried first and fails in the direction that matters. JPS repeats the alarm every
 * 3 hours at Amaran and every 5 at Bahaya while the water stays up, so a real flood holds a siren
 * on for half a day. Any cutoff short enough to catch a stuck relay dismisses the real one.
 *
 * A river one mark lower, at Siaga, backs the alarm too when it climbs at RISE_FLOOR or faster. The
 * repository owner chose that on 2026-10-19. A siren can sound before the next river reading shows
 * the water at Amaran, and muting a real alarm is the worse of the two errors. The cost is that a
 * stuck relay beside a climbing river passes. RISE_FLOOR is the measured edge of ordinary sensor
 * noise, so a flat river never backs it.
 *
 * $rivers is [[lat, lng, status, rate], …]. Status 1 is Siaga, 2 is Amaran and 3 is Bahaya — see
 * wlStatus(). Rate is metres an hour, or null where no trend could be worked out.
 */
function sirenBacked(float $lat, float $lng, array $rivers): ?bool {
    $asked = false;
    foreach ($rivers as $r) {
        [$rlat, $rlng, $status] = $r;
        // Equirectangular, like every other distance in this file: at this latitude and over 5 km
        // the error against a great circle is centimetres, and the answer is a yes or no at 5 km.
        if (hypot($rlat - $lat, ($rlng - $lng) * cos(deg2rad($lat))) * 111 > SIREN_KM) continue;
        $asked = true;
        if ($status >= 2) return true;
        if ($status === 1 && ($r[3] ?? 0) >= RISE_FLOOR) return true;
    }
    return $asked ? false : null;
}

/**
 * The MET point nearest a station, or null when none is within MET_KM.
 *
 * This is Thiessen assignment, which is the same answer a Voronoi tessellation over the MET points
 * gives — a Voronoi cell holds exactly the area nearer its own seed than any other. So the polygons
 * are not built. `argmin` gives the identical result.
 *
 * Interpolation is not an option here and that is not a compromise. MET publishes a CATEGORY, and an
 * average of "Tiada Hujan" and "Hujan Lebat" is "Hujan", a reading MET never made. Kriging and
 * inverse distance weighting both beat Thiessen for areal rainfall in millimetres, and neither can
 * touch a category.
 *
 * Returns [point, km]. Equirectangular, like every other distance in this file.
 */
function metNearest(float $lat, float $lng, array $points): ?array {
    $best = null;
    $bestKm = INF;
    foreach ($points as $p) {
        $km = hypot($p['lat'] - $lat, ($p['lng'] - $lng) * cos(deg2rad($lat))) * 111;
        if ($km < $bestKm) { $bestKm = $km; $best = $p; }
    }
    return ($best !== null && $bestKm <= MET_KM) ? [$best, $bestKm] : null;
}

/**
 * The published position of a camera, or the corrected one where JPS shuffled a batch. See CAM_FIX.
 * Cameras only, because the shuffle touched no other kind, and only while the feed disagrees by
 * more than CAM_FIX_KM. That last test stops the table going stale: once JPS publishes the right
 * coordinate the feed wins again, with nothing to edit here.
 */
function camFix(string $kind, int $id, float $lat, float $lng): array {
    if ($kind !== 'camera' || !isset(CAM_FIX[$id])) return [$lat, $lng];
    [$flat, $flng] = CAM_FIX[$id];
    // Equirectangular, as everywhere else in this file — see sirenBacked() above.
    $off = hypot($flat - $lat, ($flng - $lng) * cos(deg2rad($flat))) * 111;
    return $off > CAM_FIX_KM ? [$flat, $flng] : [$lat, $lng];
}

/**
 * The upstream image URL for one camera.
 *
 * Reads the small map the rebuild writes. Falls back to the full payload when that map is absent,
 * which is the state a fresh deployment starts in and the state a failed rename leaves behind. A
 * missing map must degrade to a slower answer, never to a 404.
 */
function camUrl(int $id): ?string {
    if ($id <= 0) return null;
    $map = is_file(CAM_URLS) ? json_decode((string)@file_get_contents(CAM_URLS), true) : null;
    if (is_array($map) && isset($map[$id])) return $map[$id];
    $cams = is_file(CACHE) ? (json_decode((string)@file_get_contents(CACHE), true)['stations'] ?? []) : [];
    foreach ($cams as $s) {
        if ($s['kind'] === 'camera' && $s['id'] === 'camera-' . $id) return $s['image'] ?? null;
    }
    return null;
}

/**
 * Is this a camera URL on a host this server may fetch? Two hosts: the Selangor API and SPHTN in KL.
 * `?cam=` and captureShots() both ask, so the allowlist lives in one place.
 */
function camHostOk(string $url): bool {
    $h = parse_url($url, PHP_URL_HOST) ?? '';
    return strcasecmp($h, HOST) === 0 || strcasecmp($h, KL_HOST) === 0;
}

/**
 * Is this body a picture?
 *
 * A status code cannot decide what a body is. JPS answers a maintenance window with a short HTML
 * notice under HTTP 200, which is why pageHasData() guards the scraped pages in this file. Here the
 * cost is higher: an unchecked body is written to disk, served for CAM_TTL, and then offered again
 * as the stale fallback. One bad response becomes a standing failure.
 *
 * getimagesizefromstring() returns false for anything that is not an image, so it answers the
 * question directly rather than guessing from a length or a header.
 */
function camImageOk(string $body): bool {
    return $body !== '' && @getimagesizefromstring($body) !== false;
}

// ?cam=<id> streams a CCTV still. Upstream advertises these over plain http, which an https page
// can't load, so we fetch server-side. Only ids we already hold a URL for — never an arbitrary URL.
if (isset($_GET['cam'])) {
    $id  = (int)$_GET['cam'];
    $hit = $id > 0 ? CAM_DIR . "/$id.jpg" : null;

    /* A cached still answers without a lookup and without touching JPS. This is the whole point of
       the endpoint: 90 tiles times every reader used to be 90 times every reader at the agency. */
    if ($hit && is_file($hit) && ($age = time() - filemtime($hit)) < CAM_TTL) {
        header('Content-Type: image/jpeg');
        /* The remaining life of this file, not the whole of CAM_TTL. The disk cache and the browser
           cache compose: a file served at 299 seconds old under `max-age=300` reaches a reader 599
           seconds old, while both layers claim 300. This is the rule the ?sheet= header already
           follows, where a cached strip may not outlive one capture cycle. */
        header('Cache-Control: max-age=' . max(1, CAM_TTL - $age));
        readfile($hit);
        exit;
    }

    $url = camUrl($id);
    if (!$url || !camHostOk($url)) {
        http_response_code(404);
        exit;
    }
    /* curl, never file_get_contents. JPS publishes two A records for this host and one
       (58.27.97.62) blackholes SYNs. curl races both and lands on the live one in ~10ms. PHP's
       stream wrapper tries them serially with no connect timeout, so it ate Windows' full 21s TCP
       timeout on every other still. Prefer TLS. Fall back to what upstream advertised. */
    $try = fn($u) => fetchAll([$u], 1, false)[$u] ?? '';
    $img = $try(preg_replace('#^http://#i', 'https://', $url)) ?: $try($url);
    if (!camImageOk($img)) {
        /* Serve a recent stale still rather than a broken picture. Bounded by CAM_STALE: a blip
           costs a slightly old frame, and an outage falls through to the failure panel the client
           already draws for a dead camera. */
        if ($hit && is_file($hit) && time() - filemtime($hit) < CAM_STALE) {
            header('Content-Type: image/jpeg');
            header('Cache-Control: max-age=60');
            readfile($hit);
            exit;
        }
        http_response_code(502);
        exit;
    }

    /* Write a temporary file and rename it. Two readers can miss the cache at the same moment,
       and this must never serve a half written file as a picture. */
    if ($hit) {
        @mkdir(CAM_DIR, 0777, true);
        $tmp = $hit . '.' . getmypid();
        if (file_put_contents($tmp, $img, LOCK_EX) === false || !@rename($tmp, $hit)) @unlink($tmp);
    }
    header('Content-Type: image/jpeg');
    /* 300s = POLL_MS in js/config.js and CAM_TTL above. All three move together. */
    header('Cache-Control: max-age=' . CAM_TTL);
    echo $img;
    exit;
}

/* ?push=key, ?push=1 and ?push=test — Web Push. The public key, a phone's subscription, and one
   test send. The sending itself runs at the end of a refresh (pushSend() in push.php), never here.
   The connect is caught for the reason ?place= states: Content-Type is already sent, so an uncaught
   PDOException would put a fatal-error page inside a response a client parses as JSON.
   This is a public POST that writes to disk. It takes the guards log.php takes: POST alone, a
   bounded read, a body that must validate, and a ceiling on stored rows. */
if (isset($_GET['push'])) {
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    $mode = is_string($_GET['push']) ? $_GET['push'] : '';

    if ($mode === 'key') {
        $k = pushKeys();
        if (!$k) { http_response_code(503); echo '{"key":null}'; exit; }
        header('Cache-Control: max-age=3600');
        echo json_encode(['key' => $k['publicKey']]);
        exit;
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !in_array($mode, ['1', 'test'], true)) {
        http_response_code(405);
        echo '{"ok":false}';
        exit;
    }
    // One byte past the cap, so pushDoc() can see an oversize body and refuse it.
    $doc = pushDoc((string)file_get_contents('php://input', false, null, 0, PUSH_MAX_BODY + 1));
    if (!$doc) { http_response_code(400); echo '{"ok":false}'; exit; }

    if ($mode === 'test') {
        [$ok, $why] = pushTestSend($doc);
        http_response_code($ok ? 200 : ($why === 'rate limited' ? 429 : 503));
        echo json_encode(['ok' => $ok]);
        exit;
    }

    try {
        $db = new PDO('sqlite:' . HIST, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode=WAL');
        pushTable($db);
        pushStore($db, $doc, time());
    } catch (\InvalidArgumentException $e) {
        http_response_code($e->getCode() ?: 400);
        echo '{"ok":false}';
        exit;
    } catch (\Throwable $e) {
        error_log('push store: ' . $e->getMessage());
        http_response_code(503);
        echo '{"ok":false}';
        exit;
    }
    echo '{"ok":true}';
    exit;
}

/* ?place=<query> — turn a place name into a coordinate, inside the coverage area only.
   This adds no third party to the browser. The browser still talks only to this origin and to
   the basemap tiles (js/map.js, named in the About pane's Credits). Nominatim is reached from
   here, server-side, which is what keeps the About pane's privacy paragraph honest.
   Explicit, never per keystroke: the client calls this only when the reader picks the search row,
   as Nominatim's usage policy asks. */
if (isset($_GET['place'])) {
    header('Content-Type: application/json');
    $q = placeQuery(placeParam($_GET['place']));
    if ($q === null) {
        http_response_code(400);
        echo json_encode(['places' => [], 'error' => 'invalid place query']);
        exit;
    }

    /* The `page` table again, not a new store: one more slow upstream read with a long life.
       Created here as well as in the refresh path, because a place search can be the first thing
       that ever touches this file.
       Caught, unlike the refresh path's connect. This handler already sent Content-Type:
       application/json above, so an uncaught PDOException — unwritable .history.db, locked file,
       disk full — puts PHP's fatal-error page inside a response a client parses as JSON.
       A connect failure costs only the cache: $db stays null, the reads and writes below are
       skipped, and the lookup still runs and still passes the rate limit two blocks down. */
    $db = null;
    try {
        $db = new PDO('sqlite:' . HIST, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA journal_mode=WAL');
        $db->exec('CREATE TABLE IF NOT EXISTS page (url TEXT PRIMARY KEY, ts INTEGER, body TEXT) WITHOUT ROWID');
    } catch (\Throwable $e) {
        $db = null;
    }

    $key = 'place:' . $q;
    if ($db) {
        $sel = $db->prepare('SELECT ts, body FROM page WHERE url = ?');
        $sel->execute([$key]);
        $hit = $sel->fetch(PDO::FETCH_ASSOC);
        if ($hit && time() - (int)$hit['ts'] < PLACE_TTL) {
            header('Cache-Control: max-age=600');
            echo $hit['body'];
            exit;
        }
    }

    /* The limit guards the uncached path only. A repeat search costs OpenStreetMap nothing, so
       refusing it would punish the reader for a request that never leaves this box.
       Read-decide-write must be one atomic step. Two concurrent requests for two *different*
       uncached queries otherwise read the same stale mtime, both see themselves as first this
       second, and both call Nominatim. Two tabs or a reload race is ordinary traffic here, not an
       adversary. Nothing else serializes callers on this path, so this mtime check is the whole
       guard and has to be correct alone.
       The lock is taken, used and released here, never held across the fetch below. The fetch takes
       about a second cold, and holding the lock that long queues every reader behind the slowest. */
    $lock = fopen(PLACE_LOCK, 'c');
    flock($lock, LOCK_EX);
    // PHP's stat cache holds filemtime() per request, so a read after another process touched the
    // file inside this lock returns the old value. Without this the lock serializes without fixing.
    clearstatcache();
    [$allowed] = forceAllowed(
        time(), is_file(PLACE_STAMP) ? filemtime(PLACE_STAMP) : null, PLACE_EVERY);
    if ($allowed) touch(PLACE_STAMP);
    flock($lock, LOCK_UN);
    fclose($lock);
    if (!$allowed) {
        http_response_code(429);
        echo json_encode(['places' => [], 'error' => 'rate limited']);
        exit;
    }

    $url = NOMINATIM . '?' . http_build_query([
        'q'            => $q,
        'format'       => 'jsonv2',
        'limit'        => 8,
        'countrycodes' => 'my',
        'viewbox'      => implode(',', BOX),
        'bounded'      => 1,
    ]);
    // fetchAll, never file_get_contents — the same rule the whole file follows. It also carries the
    // identifying User-Agent that Nominatim's policy requires.
    $raw = json_decode(fetchAll([$url], 1, false)[$url] ?? '', true);
    if (!is_array($raw)) {
        http_response_code(502);
        echo json_encode(['places' => [], 'error' => 'unavailable']);
        exit;
    }

    /* Four fields, nothing else. The raw response is large, its shape moves between versions, and
       the client must not depend on a schema we do not own. `display_name` is the full address.
       Its first part repeats `name`, so the detail line takes the next three: district, state and
       usually the postcode area. */
    $places = [];
    foreach ($raw as $r) {
        $name = trim((string)($r['name'] ?? ''));
        $full = (string)($r['display_name'] ?? '');
        if ($name === '') $name = trim(explode(',', $full)[0] ?? '');
        if ($name === '') continue;
        $parts = array_slice(array_map('trim', explode(',', $full)), 1, 3);
        $places[] = [
            'name'   => $name,
            'detail' => implode(', ', array_filter($parts)),
            'lat'    => (float)($r['lat'] ?? 0),
            'lon'    => (float)($r['lon'] ?? 0),
        ];
    }

    $body = json_encode(['places' => $places, 'error' => null]);
    if ($db) {
        $db->prepare('INSERT OR REPLACE INTO page (url, ts, body) VALUES (?, ?, ?)')
           ->execute([$key, time(), $body]);
        /* The scraper's page rows are a fixed, small set and can never grow. A place row is keyed
           by whatever a reader typed into a public URL, so the table grows without bound unless
           something prunes it. Scoped to `place:%`: the scraped rows have their own shorter TTL and
           fixed keys. Runs on the uncached path only, which is already the slow one. */
        $db->prepare("DELETE FROM page WHERE url LIKE 'place:%' AND ts < ?")
           ->execute([time() - PLACE_TTL]);
    }
    header('Cache-Control: max-age=600');
    echo $body;
    exit;
}

/* The weather layer, straight off the row a refresh already wrote. This handler parses nothing
   and cannot reach MET. So it cannot be slow, and it cannot fail in a new way.
   The connect is caught for the reason ?place= states. Content-Type is already sent. So an
   uncaught PDOException would put a PHP fatal-error page inside a response a client parses as JSON.

   An empty answer is a real state on a server that has never refreshed. js/wx.js writes that into
   #wxHint, the hint span on the chip, rather than drawing an empty map. */
if (isset($_GET['wx'])) {
    header('Content-Type: application/json');
    $body = '{"points":[]}';
    try {
        $db  = new PDO('sqlite:' . HIST, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $sel = $db->prepare('SELECT body FROM page WHERE url = ?');
        $sel->execute([WX_KEY]);
        $hit = $sel->fetchColumn();
        if (is_string($hit) && $hit !== '') $body = $hit;
    } catch (\Throwable $e) {
        // No cache is a worse answer than a cached one and a better answer than a broken one.
    }
    /* The body holds MET's data and nothing else, so the hash moves only when MET reissues. That is
       about every 30 minutes against a poll every 8.5, so about three polls in four cost one 304.
       Never add a field here that changes without the data changing. */
    $etag = '"' . md5($body) . '"';
    header('ETag: ' . $etag);
    header('Cache-Control: max-age=60');
    if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) {
        http_response_code(304);
        exit;
    }
    echo $body;
    exit;
}

/* ?shots=<id> — which frames exist, and what the river beside the camera was doing at each one.
   The client asks when a lightbox opens and when a camera card opens.
   Shape is [[ts, tier, stationId], …]. `tier` is "now", "soon" or null.
   Rivers, gauges, sirens and rainfall, each against its own mark — the four kinds the live warning
   glyph can name, so the picture and the strip agree on every frame. Only the river gets `soon`,
   because only the river has a rate to project. Two things leave a tier null, and both draw an
   uncolored tick: the frame is older than the 30 days of levels we keep, or nothing with a mark
   sits within CAM_ALERT_KM. */
if (isset($_GET['shots'])) {
    header('Content-Type: application/json');
    header('Cache-Control: max-age=60');
    $id     = (int)$_GET['shots'];
    $frames = shotList($id);
    $rows   = array_map(fn($ts) => [$ts, null, null], $frames);

    $st  = is_file(CACHE) ? (json_decode(file_get_contents(CACHE), true)['stations'] ?? []) : [];
    $cam = null;
    foreach ($st as $s) if ($s['kind'] === 'camera' && $s['id'] === 'camera-' . $id) { $cam = $s; break; }

    if ($cam && $frames && is_file(HIST)) {
        $km = function (array $a, array $b): float {
            $x = ($a['lat'] - $b['lat']) * 111;
            $y = ($a['lng'] - $b['lng']) * 111 * cos(deg2rad($a['lat']));
            return sqrt($x * $x + $y * $y);
        };
        try {
            // Read-only. This connection must never be able to write .history.db, and a read-write
            // handle that is the last one open checkpoints the WAL on close.
            $db = new PDO('sqlite:' . HIST, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY,
            ]);
            // Start a day before the first frame. assess() looks back RISE_DAY for the tide guard, so
            // a frame near the window's start needs that much history too, or the guard runs short.
            $sel = $db->prepare('SELECT ts, level FROM level WHERE station = ? AND ts >= ? ORDER BY ts');

            /* sirenBacked()'s question, asked of each frame's own moment: was a river within
               SIREN_KM at its Amaran mark when the shutter went? Without it a stuck relay paints a
               month of calm photographs red — measured at 10 of 19 frames on Pekan Banting and 4 of
               19 on Kg. Melayu Subang, both with rivers metres below their marks throughout.
               `frameTiers` against the river's *warning* mark is the whole scorer. It returns `now`
               for exactly the frames that river was at Amaran for. The live rule reads today's
               river. This one cannot: a picture from last week is judged by last week's water.
               Same benefit of the doubt as live — no river in reach leaves the tiers alone. Called
               only for a siren that scored, so the 189 pairs in range cost nothing until one reads 1. */
            $sirenFrames = function (array $siren, array $tiers) use ($st, $km, $sel, $frames): array {
                $asked = false;
                $backedAt = [];
                foreach ($st as $r) {
                    if ($r['kind'] !== 'river' || empty($r['warning']) || !$r['lat']) continue;
                    if ($km($siren, $r) > SIREN_KM) continue;
                    $asked = true;
                    $sel->execute([$r['id'], $frames[0] - RISE_DAY]);
                    $s = array_map(fn($x) => [(int)$x['ts'], (float)$x['level']], $sel->fetchAll(PDO::FETCH_ASSOC));
                    foreach (frameTiers($frames, $s, (float)$r['warning'], 0, fn() => [null, null]) as $ts => $t) {
                        $backedAt[$ts] = true;
                    }
                }
                return $asked ? array_intersect_key($tiers, $backedAt) : $tiers;
            };

            $best = [];   // frameTs => [rank, tier, stationId, distKm] — see the tie-break note below
            foreach ($st as $r) {
                /* Each kind against its own mark. A river and a gauge publish one. A siren is 0 or 1
                   here, and 1 is the whole of "sounding". Rainfall takes JPS's own class boundary.
                   Anything else — a camera — has nothing to score. */
                $mark = match ($r['kind']) {
                    'river', 'gauge' => empty($r['danger']) ? null : (float)$r['danger'],
                    'siren'          => 1.0,
                    'rainfall'       => RAIN_DANGER,
                    default          => null,
                };
                if ($mark === null) continue;
                $d = $km($cam, $r);
                if ($d > CAM_ALERT_KM) continue;
                $sel->execute([$r['id'], $frames[0] - RISE_DAY]);
                $samples = array_map(fn($x) => [(int)$x['ts'], (float)$x['level']], $sel->fetchAll(PDO::FETCH_ASSOC));
                /* Only a river carries a forecast. Standing water, a sounding siren and rain now are
                   observed states with no rate to project, so those three take an assess that never
                   answers. That turns the `soon` half of frameTiers off. Same split as live, where
                   `isHot()` forecasts rivers and nothing else. */
                $tiers = $r['kind'] === 'river'
                    ? frameTiers($frames, $samples, $mark, RISE_ETA, 'assess')
                    : frameTiers($frames, $samples, $mark, 0, fn() => [null, null]);
                // A siren's 1 is a claim about a river, here as much as live. Ask the water.
                if ($r['kind'] === 'siren' && $tiers) $tiers = $sirenFrames($r, $tiers);
                foreach ($tiers as $ts => $t) {
                    $rank = $t === 'now' ? 0 : 1;
                    /* Worse tier wins, nearer river breaks a tie. camAlert() in js/stations.js ranks
                       the live glyph the same way. The two must agree, or a reader ignores the river
                       named on screen and the tick stays colored on another river in range. */
                    if (!isset($best[$ts]) || $rank < $best[$ts][0]
                        || ($rank === $best[$ts][0] && $d < $best[$ts][3])) {
                        $best[$ts] = [$rank, $t, $r['id'], $d];
                    }
                }
            }
            /* Only the worst-tier station rides along, so the client can drop a tick raised by an
               ignored sensor. It falls to uncolored, not to the second-worst river.
               ponytail: two hot rivers within 2 km of one camera is rare. If that changes, send a
               tier per station and let the client pick. */
            foreach ($rows as $k => $row) {
                if (isset($best[$row[0]])) $rows[$k] = [$row[0], $best[$row[0]][1], $best[$row[0]][2]];
            }
        } catch (\Throwable $e) {
            // A broken read must not become a cached 200 with a fatal-error body. Fall back to the
            // plain frame list. The client already renders null tiers as an uncolored strip.
            $rows = array_map(fn($ts) => [$ts, null, null], $frames);
        }
    }
    echo json_encode($rows);
    exit;
}

if (isset($_GET['shot'])) {
    $id    = (int)$_GET['shot'];
    $exact = isset($_GET['t']);
    $t     = (int)($_GET['t'] ?? 0);
    /* No timestamp means the newest stored frame. shotList() returns them oldest first, so the
       newest one is the last entry. The camera wall asks this way: it wants a picture from the
       archive rather than a live fetch at JPS, and it has no frame list to pick from.
       `$exact` is read from whether the caller supplied `t`, never from the resolved value. A
       caller that sent `t=0` asked for an exact frame and gets a 404, not the newest one. */
    if ($id > 0 && !$exact) {
        $all = shotList($id);
        $t   = $all ? end($all) : 0;
        /* Refuse a frame the archive has stopped refreshing. The caller asked for a picture that
           stands in for now, and this route answering 404 is what sends the camera wall to the live
           feed, and from there to the No picture panel if that is dead too. The `&t=` form is
           unaffected: it names one exact frame and a reader asking for a specific past moment is
           entitled to it however old it is. */
        $t = shotFresh($t, time());
    }
    $f = $id > 0 && $t > 0 ? shotFile($id, $t) : null;
    if (!$f) { http_response_code(404); exit; }
    // A frame is stored in whichever format was smaller, so the type comes off the file we found.
    header('Content-Type: ' . (str_ends_with($f, '.webp') ? 'image/webp' : 'image/jpeg'));
    header('Cache-Control: ' . shotCache($exact));
    readfile($f);
    exit;
}

/* ?sheet=<id> — the strip: every frame inside the clip window, side by side in one WebP, at
   SHEET_W x SHEET_H a cell. See buildSheet() in shots.php for how and why it is built on request
   rather than inside captureShots(). Same integer-only intake as ?cam=, ?shot= and ?shots=. No
   string parameter belongs on this handler: (int) is silent on an array, which is why those three
   never had the problem ?place= did. See the cast gotcha in CLAUDE.md. */
if (isset($_GET['sheet'])) {
    $path = buildSheet((int)$_GET['sheet'], time());
    if (!$path) { http_response_code(404); exit; }
    header('Content-Type: image/webp');
    /* Not `immutable`, unlike the frame above. A stored frame never changes once written, so a year
       is honest there. A strip's bytes at this same URL change every time captureShots() lays a new
       frame, up to once every SHOT_EVERY (30 min), so `immutable` here is a lie a browser holds for
       a year: reopen a camera after one capture cycle and you keep the old strip with no way to
       notice. max-age=900 is half of SHOT_EVERY, so a reopen inside that window is free and a
       cached strip can never outlive one capture cycle by more than that margin. */
    header('Cache-Control: public, max-age=900');
    readfile($path);
    exit;
}

/**
 * Which sirens need a detail call this rebuild.
 *
 * The list carries `status`, and this file already reads the status from there. A detail call adds
 * one field, `statusLastUpdate`, so a quiet siren needs one only to keep that timestamp current.
 * That costs 212 calls every five minutes, which is 61,056 requests a day for a daily heartbeat.
 *
 * A siren that claims to be sounding is fetched every rebuild, so an alarm loses no latency at all.
 * The rest ride the SIREN_TTL sweep.
 *
 * @param array $list  the StationSirens list, as the feed publishes it
 * @param bool  $sweep true when the SIREN_TTL window has elapsed
 * @return array the stationId values to fetch
 */
function sirenWanted(array $list, bool $sweep): array {
    $out = [];
    foreach ($list as $s) {
        // A missing status is quiet. The feed publishes the field on every row measured, and a row
        // without one is not evidence of an alarm.
        if ($sweep || (int)($s['status'] ?? 0) !== 0) $out[] = $s['stationId'];
    }
    return $out;
}

/**
 * The reading stamp for one siren, gauge or camera.
 *
 * A siren this rebuild did not fetch keeps the timestamp it already had. Not fetching a siren is
 * not evidence that it reported now. Without this, readTs() falls back to the poll time. That is
 * the one thing a sample stamp must never be, and it defeats the (station, ts) key. See the
 * reading-stamp gotcha in CLAUDE.md.
 *
 * Only a siren carries a stamp forward. A gauge and a camera must never borrow one.
 *
 * @param array $seen siren id to last known stamp, from the payload of the previous rebuild
 */
function stationUpdated(array $fg, array $sn, string $kind, int $id, array $seen): ?string {
    return $fg['statusLastUpdate'] ?? $sn['statusLastUpdate']
        ?? ($kind === 'siren' ? ($seen["siren-$id"] ?? null) : null);
}

/**
 * The Cache-Control for one frame response.
 *
 * `?shot=<id>&t=<unix>` names an exact frame. A stored frame never changes once written, so a year
 * is honest.
 *
 * `?shot=<id>` with no timestamp names whichever frame is newest. Those bytes change every
 * SHOT_EVERY, so `immutable` there is a promise this server cannot keep. 900 is half of
 * SHOT_EVERY, which is the reasoning ?sheet= already states for the strip.
 */
function shotCache(bool $exact): string {
    return $exact
        ? 'public, max-age=31536000, immutable'
        : 'public, max-age=900';
}

/* The age ceiling on the newest-frame route, as a function so --selftest can reach the shipped rule.
 * It returns the timestamp to serve, and 0 for "answer 404". Written inline first, which left the
 * check restating the arithmetic instead of calling it: `SHOT_FRESH - 60 <= SHOT_FRESH` is true
 * however this route behaves. A rule a test cannot call is a rule the test cannot guard. */
function shotFresh(int $t, int $now): int {
    return $t && $now - $t > SHOT_FRESH ? 0 : $t;
}

/**
 * May a forced refresh run now?
 *
 * @param int      $now       unix seconds
 * @param int|null $lastForce mtime of FORCE_STAMP, or null when no force has ever run
 * @return array{0: bool, 1: string} allowed, and why
 */
function forceAllowed(int $now, ?int $lastForce, int $window = FORCE_EVERY): array {
    if ($lastForce === null) return [true, 'first'];
    $since = $now - $lastForce;
    // A stamp in the future means a clock moved, not that someone forced a refresh in the future.
    // Refusing until it catches up would disable the button for as long as the skew lasts.
    if ($since < 0) return [true, 'clock moved'];
    return $since >= $window ? [true, 'ok'] : [false, 'rate limited'];
}

/**
 * Serve the cache instead of rebuilding? This one expression decides whether a request reaches JPS
 * at all, so the self-check exercises it directly rather than through a 270-request fan-out.
 */
function serveFromCache(int $age, bool $mine, bool $force): bool {
    return ($age < TTL && !$force) || !$mine;
}

/**
 * What a page-cache row becomes after a fetch attempt. Returns [write the row, the body to write].
 *
 * This server stamps every page it asked for, whether or not that page answered. A failure keeps the
 * copy already stored. Stamping only a success leaves a dead upstream stuck. Its ts never advances,
 * so $want selects it on every rebuild, and each rebuild pays the full CURLOPT_TIMEOUT for an answer
 * that is not coming. The KL rainfall table hung that way for four days and put 25 seconds on every
 * poll, which is most of what a reader waited for.
 *
 * This server never stamps a page it did not ask for. A new stamp on a fresh row would push its next
 * fetch out forever.
 *
 * Offline like forceAllowed() and serveFromCache(), and for the same reason. It decides how often
 * this server contacts an upstream.
 */
function pageRow(bool $asked, string $got, string $had): array {
    return [$asked, $got !== '' ? $got : $had];
}

/**
 * Does this body carry the kind of document the key names?
 *
 * A status code cannot answer that. The national portal serves a maintenance window as a 320-byte
 * `Notis Gangguan` notice under HTTP 200, and pageRow() stores whatever it is handed. So the notice
 * replaced two good tables, the readings for KL and Putrajaya went with them, and every counter
 * stayed quiet because the fetch had in fact succeeded.
 *
 * A body that fails here is treated as a fetch that never answered. The stored copy stays, the row
 * is stamped so the retry backs off, and the key lands in sources.stale where a reader can see it.
 *
 * Each test asks only what kind of document arrived. The parsers still do the reading. `met-now` is
 * tested on the map scaffolding rather than on a marker, because a nowcast with nothing to report is
 * a real state and must not read as an outage.
 */
function pageHasData(string $key, string $body): bool {
    if ($body === '') return false;
    return match (true) {
        $key === 'met-day', $key === 'met-warn' => json_decode($body) !== null,
        $key === 'met-now'                      => str_contains($body, 'map.setView'),
        /* The portal rainfall page carries no <tr> on a data row — see portalRows(). Its header
           holds four, and the empty form page holds the same four, so the shared test passes on a
           page with nothing in it. `data-th='No'` appears once per data row and nowhere else. */
        str_starts_with($key, 'prf-')           => str_contains($body, 'id="rainfall-data"')
                                                   || str_contains($body, "data-th='No'")
                                                   || str_contains($body, 'data-th="No"'),
        /* The rebuilt national water page (22 October 2026). The tbody id is the one thing the data
           table has and an error page, a maintenance notice and the legend tables do not. A state
           with no station still prints the tbody, with one `Tiada Data` row, and that is an answer. */
        str_starts_with($key, 'nat-')           => str_contains($body, 'id="waterlevel-data"')
                                                   || str_contains($body, "class='item'")
                                                   // The WordPress page for a state with no station, Putrajaya.
                                                   || str_contains($body, ">No Data</td>"),
        /* The KL camera page holds cards and no <tr>, so the shared test would call every good
           answer an outage. `camimg-` appears once per camera and nowhere else. */
        $key === 'kl-cam'                       => str_contains($body, 'camimg-'),
        /* The JPS notice feeds. `jsonLoose()` and not `json_decode()`, because JPS writes raw
           newline characters inside JSON string values. Without it a good page reads as an outage.
           An empty list IS data. met_rain22.json is legitimately `[]` on a dry day, and
           getdisse.php answered `[]` on every fetch during the design. */
        str_starts_with($key, 'jps-')           => jsonLoose($body) !== null,
        default                                 => str_contains($body, '<tr'),
    };
}

/* Which region each page speaks for. Only the national portal is known to publish a notice, so only
   its keys are here. A key absent from this table can still be recognised as a notice, and it simply
   contributes no region — the reader is told the source is down without a claim about where. */
const NOTICE_REGION = [
    'nat-SEL' => 'Selangor',
    'nat-WLH' => 'Kuala Lumpur',
    'nat-PTJ' => 'Putrajaya',
];

/**
 * Which known outage notice is this body, if any?
 *
 * The national portal answers a service outage with a page titled `Notis Gangguan`, under HTTP 200.
 * pageHasData() already refuses it, which keeps the stored table on the map. This function reads the
 * same body one step further and asks whether the source stated its own failure, because a source
 * that says it is down is worth repeating to a reader and a timeout is not.
 *
 * The test is the title, never the body text and never the image path. A table that prints these two
 * words in a cell is still a table, and a file name is something JPS can rename without telling
 * anyone.
 */
function noticeOf(string $body): ?string {
    if ($body === '') return null;
    return preg_match('~<title>\s*Notis\s+Gangguan~i', $body) ? 'publicinfobanjir' : null;
}

/* The `page` table also remembers the notice found on each page, under this reserved key prefix. The
   `place:` cache reserves a prefix in the same table for the same reason. No scraped URL can collide
   with either one. */
const NOTICE_KEY = 'notice:';

/**
 * What to do with a page's remembered notice after a fetch attempt.
 *
 * The memory exists because the page cache does not refetch every poll. pageRow() stamps a page that
 * failed, so a dead source backs off for SCRAPE_TTL while the payload rebuilds every TTL. Reading
 * this poll's fetch alone therefore found the notice on one rebuild in three. The banner appeared
 * and vanished every five minutes while the source stayed down.
 *
 * Only a fetch carries news. A poll that did not ask learns nothing and must leave the memory alone.
 *
 * Returns 'set' to remember this id, 'clear' to forget, and 'keep' to leave the memory as it is.
 */
function noticeRow(bool $asked, ?string $id): string {
    if (!$asked) return 'keep';
    return $id === null ? 'clear' : 'set';
}

/**
 * Normalize and validate a place query. Returns the normalized string, or null when it is unusable.
 *
 * Separate from the endpoint so the self-check can exercise it without a network call, exactly as
 * forceAllowed() and serveFromCache() are. The query never builds a path or a URL — it becomes one
 * query-string parameter to one fixed host — so the `?cam=` rule holds by construction here too.
 *
 * Not the client's squash(): that one strips punctuation to match station names, and `kg.` and `kg`
 * are different queries to a geocoder.
 */
function placeQuery(string $raw): ?string {
    // preg_replace with /u returns null on invalid UTF-8, and trim(null) is deprecated. The notice
    // lands in a response already typed application/json, breaking the parse for a client that sent
    // one bad byte. Reject here: the contract belongs to the validator, not to its caller.
    if (!mb_check_encoding($raw, 'UTF-8')) return null;
    $q = trim(preg_replace('/\s+/u', ' ', $raw));
    $n = mb_strlen($q);
    if ($n < 2 || $n > 80) return null;
    return mb_strtolower($q);
}

/**
 * The one call site that turns $_GET['place'] into the string placeQuery() expects.
 *
 * PHP's (string) cast on an array does not throw. It emits `Warning: Array to string conversion`
 * and yields the literal "Array", five characters that pass placeQuery() clean. ?place[]=x makes
 * $_GET['place'] an array, so the cast prints that warning into a response already typed
 * application/json, and then spends the site-wide rate limit on a garbage query. `?cam=` and
 * `?shots=` escaped this because `(int)` on an array is silent.
 * The fix sits here, not in placeQuery(). The validator's contract is about the content of a
 * string. Whether the value handed to it is one is the caller's job.
 */
function placeParam(mixed $v): string {
    return is_string($v) ? $v : '';
}

/* Rain over a window, as the difference of two odometer readings.
 *
 * `cumulativeRainfall` only ever climbs, so the rain between two samples is one subtraction. That is
 * the whole reason this reads an odometer instead of adding up `hourly` buckets. A sum loses the
 * rain in every gap and reports a small number with nothing to say it is short — this box has held
 * 9 of the last 24 clock hours, and a sum renders that as a dry day. A difference cannot lose rain.
 * A missed poll widens the window instead, and the payload can measure that wider window, so this
 * returns the span it actually covered and the card prints it.
 *
 * $odo must be ascending by timestamp, which is what the `ORDER BY ts` on the load gives.
 *
 * $partial opts a caller into a SHORT window. With no sample at or before the far end, the
 * measurement runs from the oldest sample there is, and the third return element says so. That is
 * still a difference and it still cannot lose rain. It covers less ground than the window names, so
 * the card prints a second asterisk on it and the readout gives the span it really covered. A window
 * this app measured over 20.9 h and labelled beats an em dash for the two days the archive takes to
 * fill.
 *
 * TWO WINDOWS CAN COME BACK WITH THE SAME SPAN, AND BOTH ARE PUBLISHED. The earliest record is the
 * earliest record, so an archive 23 h deep answers 24 h and 72 h with the same 23 h difference, each
 * marked short. Both columns then draw one number at one height. An earlier version dropped the
 * longer of the pair, on the reasoning that two equal bars read as a measurement of the 49 hours
 * between them. That is gone on purpose. A dash tells a reader nothing at all, and the mark plus the
 * span in the readout carry the shortfall on both columns. Do not put the drop back.
 *
 * $partial is false by default, which forbids the short answer outright. rainBacked() needs that:
 * it asks whether an hour of claimed rain reached the odometer, and a window narrower than the hour
 * would call live rain faulty. A wider window can only add rain, which is the safe way to be wrong.
 * A narrower one is the unsafe way.
 *
 * Returns [mm, spanHours, short], or null where the archive cannot answer:
 *   - nothing stored for this station yet
 *   - no sample at or before the far end, and the caller allowed no short answer
 *   - the odometer went backwards, which is the 1 January reset
 *   - both ends landed on one sample, so there is no span to measure
 */
function accWindow(array $odo, int $now, int $win, bool $partial = false): ?array {
    if (!$odo) return null;
    $last  = end($odo);
    $cut   = $now - $win;
    $base  = null;
    $short = false;
    foreach ($odo as $p) {
        if ($p[0] > $cut) break;
        $base = $p;
    }
    if ($base === null) {
        if (!$partial) return null;
        $base  = $odo[0];
        $short = true;
    }
    if ($base[0] === $last[0]) return null;
    if ($last[1] < $base[1]) return null;                 // the odometer reset
    return [round($last[1] - $base[1], 1), round(($last[0] - $base[0]) / 3600, 1), $short];
}

/**
 * Is a rain gauge's hourly total backed by the odometer on the same station?
 *
 * `hourlyRainfall` is a rolling one hour total and `cumulativeRainfall` only climbs, so rain the
 * first claims has to appear in the second across that same hour. True when the odometer rose,
 * false when it did not move while the gauge still claims rain, null when nothing can be asked —
 * the archive cannot reach back an hour, or the station publishes no odometer at all, which is
 * every KL gauge.
 *
 * Do not collapse the three. False is evidence against the reading and null is no evidence, and a
 * gauge nobody can check keeps the benefit of the doubt. That is `sirenBacked()`'s rule, and this
 * is the same shape of question: a reading is a claim, and another field of the same payload is the
 * check on it.
 *
 * **The window is the hour the reading itself names, and that is the whole safety of this.** A real
 * burst leaves the odometer flat immediately afterwards while the rolling hour still carries the
 * total, so a flat odometer over any longer window proves nothing and would call live rain faulty.
 * Over the hour the reading claims, flat is decisive. Measured 2026-08-14: T.K.P.M SG. KELAMBU held
 * 4.5 mm for twelve hours with an odometer that never moved and a daily total of 0.
 *
 * **$at IS THE READING'S OWN STAMP, NEVER THE POLL TIME.** The caller passed the poll time until
 * 2026-10-19. After a shower stopped, every poll then slid the hour past the rain while the rolling
 * total still carried it, so live gauges turned faulty and cleared again when the next shower came.
 * At 19:00 on 14 October nine gauges claimed rain and the poll-time window called eight of them
 * faulty. The reading's own hour called none of them faulty.
 *
 * A reading under RAIN_ASK is not judged. It paints no alert colour, so the verdict could only be
 * wrong.
 *
 * `accWindow()` does the reading, so a sparse archive widens the window rather than failing. That
 * widening can only add rain, so it can only move the answer toward true, which is the safe way for
 * it to be wrong.
 */
function rainBacked(?float $hourly, array $odo, int $at): ?bool {
    if ($hourly === null || $hourly < RAIN_ASK) return null;   // no claim worth checking
    $w = accWindow(array_values(array_filter($odo, fn($p) => $p[0] <= $at)), $at, 3600);
    return $w === null ? null : $w[0] > 0;
}

/**
 * Has a nonzero reading held one exact value for at least $win seconds?
 *
 * The check on a sensor that no other sensor can corroborate. A flood gauge sits on its own drainage
 * plane, so a river nearby is no evidence against it. The river check it took until 2026-10-19 called
 * real floods faulty for twelve hours and more. A sensor stuck on one number is the fault this
 * catches, and it needs no neighbour. Real water moves, so a real reading changes.
 *
 * $pts is [[ts, value], …] ascending, with the current reading last. The run is counted back from
 * the last reading over every reading of the same value. It must hold three distinct stamps, so two
 * daily readings that agree by chance are not a fault.
 */
function frozen(array $pts, int $win): bool {
    if (!$pts) return false;
    [$last, $v] = end($pts);
    if ($v <= 0) return false;
    $from  = $last;
    $stamp = [];
    for ($i = count($pts) - 1; $i >= 0 && $pts[$i][1] == $v; $i--) {
        $from = $pts[$i][0];
        $stamp[$from] = true;
    }
    return count($stamp) >= 3 && $last - $from >= $win;
}

/* The next value of a running rainfall total, built from the portal's own midnight column.
 *
 * `accWindow()` subtracts two samples, so it needs a number that only climbs. The portal publishes
 * `Rainfall from Midnight`, which resets every day. This app therefore keeps its own running number
 * and never stores the daily figure raw. Everything downstream — accWindow(), rainBacked(),
 * ACC_READ, RETAIN, the acc block — then works with no change at all.
 *
 * Within a day the total gains the rise since the last sample.
 *
 * ACROSS A MIDNIGHT the total gains two things: whatever the old day still owed, and the whole of
 * the new day so far. What the old day owed is yesterday's column minus the last reading this app
 * took from it. Nothing else reads a daily column. THE COLUMN IS OLDEST FIRST, so yesterday is the
 * LAST of the six — see portalRain().
 *
 * ONE MIDNIGHT, NEVER SEVERAL. A caller that missed a whole day cannot bridge it this way. It
 * restarts the total instead, accWindow() returns null on a total that goes backwards, and a dash
 * shows for a day while the archive recovers. Bridging five more columns buys a case only a day of
 * downtime reaches.
 *
 * THE RESET LANDS AT 00:05, NOT 00:00. The 00:00 record still carries the previous day's total.
 * This function never reads a clock, so that boundary costs it nothing — it compares two readings
 * and a fall is a reset whenever it happens. A mid-day glitch, measured at about one per station
 * per 20 days, takes the same path and still climbs.
 *
 * A NEGATIVE DAILY TOTAL IS REFUSED, the same way a null one is. Rain from midnight cannot run
 * backwards, so a negative is a fault rather than a reading. numOrNull() catches the -9999 sentinel
 * and lets a smaller negative through, and adding one here would drive the running total DOWN.
 * accWindow() would then null the one window that straddles it, which reads as an ordinary gap,
 * while every later poll kept climbing from the corrupted baseline. Refusing stores no sample, so
 * the series keeps its last good value and the next good reading continues from there.
 *
 * Returns the next total, or null where the caller has nothing to store.
 */
function portalOdo(?float $prevOdo, ?float $prevDaily, ?float $daily, ?float $yesterday): ?float {
    if ($daily === null || $daily < 0) return null;
    if ($prevOdo === null) return $daily;     // a station with no total starts at today's figure
    /* A running total with no previous daily reading beside it. This app cannot work out the
       increment, so it holds the total rather than restarting it. Restarting writes a small number
       after a large one, accWindow() reads that as a total going backwards, and every long window
       on that station answers null until the old values age out. The case is the deploy itself:
       before this change a Selangor station stored a year-to-date odometer here, and the first poll
       after it has no daily reading to measure against. Holding costs one poll of rain, once. The
       same poll stores the daily figure, so the next one measures normally. */
    if ($prevDaily === null) return $prevOdo;
    if ($daily >= $prevDaily) return round($prevOdo + ($daily - $prevDaily), 1);
    // A fall is a reset. Owe nothing rather than subtract where yesterday's column is missing or
    // sits below what this app already counted from it.
    $owed = max(0.0, ($yesterday ?? $prevDaily) - $prevDaily);
    return round($prevOdo + $owed + $daily, 1);
}

/* Whether a plain `cumulative` reading may overwrite a running total that was last extended through
 * portalOdo() — the return trip portalOdo()'s own $prevDaily === null guard does not cover.
 *
 * That guard holds the entry INTO the portal path: a running total with no #d beside it is held
 * rather than restarted. Nothing held the EXIT. The moment a station's portal row goes missing, or
 * arrives with both hourly and daily null, the accumulation block below falls back to
 * $s['cumulative'] — the year-to-date odometer JPS publishes, a different scale from portalOdo()'s
 * own running total — and writes it straight over the #c series with no check at all. Latent today,
 * 0 backwards steps measured, and it does not self-repair: accWindow() nulls the one window that
 * straddles a backward step, which reads as an ordinary gap, while a forward one draws a rain total
 * nobody measured. Both are a number from the wrong scale.
 *
 * $prevD's own timestamp matches $prevC's only when they were stamped in the same breath — the
 * accumulation block below writes both under one $ts, and only inside the portal branch. A #d entry
 * older than the last #c write, or no #d at all, means the ground under this station already
 * changed: nothing from the portal scale to protect, so the raw cumulative wins outright.
 *
 * Holding costs one poll, once, the same trade Task 6 accepted on the way in.
 */
function rainScaleHeld(?array $prevC, ?array $prevD): bool {
    return $prevC !== null && $prevD !== null && $prevD[0] === $prevC[0];
}

/* A station name reduced for comparison. Comparison only — never stored, never rendered.
   The two feeds spell one place several ways: `Kg. Melayu Ampang`, `KG MELAYU AMPANG`,
   `Kg.Melayu  Ampang`. Case, punctuation and spacing carry no information here, so they go. */
function portalKey(string $name): string {
    return strtolower(preg_replace('/[^a-z0-9]/i', '', $name));
}

/* Which portal row belongs to which station this app already holds.
 *
 * Three rules, strongest first, and nothing weaker is accepted:
 *
 *   1. the national station code, which 145 of 231 rainfall stations carry on both sides
 *   2. an equal name under portalKey()
 *   3. a UNIQUE suffix — the rainfall table drops the river prefix the portal's own gazetteer
 *      carries, so `Desa Pinggiran Putra (F2)` is the tail of `Sg.Langat di Desa Pinggiran Putra
 *      (F2)`. Exactly one candidate may end with it. A suffix that fits two identifies neither.
 *
 * A NEAR NAME IS NOT EVIDENCE. 17 rainfall stations have a close name and no equal one, and they
 * keep the source they have. This is the rule CAM_FIX states from the other side: a value this app
 * invents is worse than one it can show belongs to upstream.
 *
 * TWO ROWS CAN CLAIM ONE STATION. Measured, 262 rows match 252 distinct stations, because 10 rows
 * collide — one wins on the code and another on the name. The code wins, and the loser goes in
 * `clash` rather than disappearing. A silent pick here is a reading swapped for another station's
 * reading, on a station somebody watches, with nothing to say it happened.
 *
 * Returns:
 *   hit    stationId => row index, the winner for each station
 *   used   row index => true, every row that found a home
 *   clash  array of four shapes, each recording why a station or row went unclaimed:
 *          ['code', stationId, code] — the code exists on two rows or two of our stations
 *          ['name', stationId, key] — an equal name appears on two portal rows (ambiguous)
 *          [stationId, codeRow, nameRow] — the code match beat a name match, logging the loser
 *          ['row', row, [stationIds]] — two stations claimed one row with equal-strength rungs
 */
function portalMatch(array $rows, array $stations, string $kind): array {
    $mine = array_values(array_filter($stations, fn($s) => $s['kind'] === $kind));

    /* Three indexes, because evidence identifies a station only where it is unique on BOTH sides.
       A code two rows carry names neither of them. A code two of OUR stations carry is worse: it
       hands one station another station's rain. Both happen in the live feed. */
    $byCode = $byName = $mineByCode = [];
    foreach ($rows as $i => $r) {
        if (($r['code'] ?? '') !== '') $byCode[$r['code']][] = $i;
        $byName[portalKey($r['name'] ?? '')][] = $i;
    }
    foreach ($mine as $s) {
        if (($s['code'] ?? '') !== '') $mineByCode[$s['code']][] = $s['id'];
    }

    $cand = $clash = [];
    foreach ($mine as $s) {
        $key  = portalKey($s['name'] ?? '');
        $code = $s['code'] ?? '';

        // Rung 3. JAMBATAN S.K.C shares code 3813001 with Tanjung Malim, and taking the first row
        // gave it Tanjung Malim's rain. BATU 9 and BATU 20 share 3118104 on our own side.
        $codeRow = null;
        if ($code !== '') {
            $there = $byCode[$code] ?? [];
            $here  = $mineByCode[$code] ?? [];
            if (count($there) === 1 && count($here) === 1) $codeRow = $there[0];
            elseif ($there) $clash[] = ['code', $s['id'], $code];
        }

        /* Rung 2 is an equal name, and rung 1 is a suffix that exactly one row ends with. An
           ambiguous equal name REFUSES here. It never falls through to the suffix rule, because a
           name two rows carry proves ambiguity more strongly than a suffix proves identity. */
        $nameRow = null;
        $nameRung = 0;
        $named = $byName[$key] ?? [];
        if ($key !== '' && count($named) === 1) {
            $nameRow = $named[0];
            $nameRung = 2;
        } elseif (count($named) > 1) {
            $clash[] = ['name', $s['id'], $key];
        } elseif ($key !== '') {
            $ends = [];
            foreach ($rows as $i => $r) {
                $rk = portalKey($r['name'] ?? '');
                if ($rk !== $key && str_ends_with($rk, $key)) $ends[] = $i;
            }
            if (count($ends) === 1) { $nameRow = $ends[0]; $nameRung = 1; }
        }

        // The code wins, and this names the row it beat rather than dropping it in silence.
        if ($codeRow !== null && $nameRow !== null && $codeRow !== $nameRow) {
            $clash[] = [$s['id'], $codeRow, $nameRow];
        }
        $row = $codeRow ?? $nameRow;
        if ($row !== null) $cand[$s['id']] = [$row, $codeRow !== null ? 3 : $nameRung];
    }

    /* A portal row is one physical gauge, so it belongs to one station. Five rows were awarded to
       two stations each before this pass. The stronger rung wins, and two equal claims identify
       neither of them. */
    $perRow = [];
    foreach ($cand as $sid => [$row, $rung]) $perRow[$row][] = [$sid, $rung];

    $hit = $used = [];
    foreach ($perRow as $row => $claims) {
        usort($claims, fn($a, $b) => $b[1] <=> $a[1]);
        if (count($claims) > 1) {
            $clash[] = ['row', $row, array_column($claims, 0)];
            if ($claims[0][1] === $claims[1][1]) continue;
        }
        $hit[$claims[0][0]] = $row;
        $used[$row] = true;
    }
    return ['hit' => $hit, 'used' => $used, 'clash' => $clash];
}

/* Where a portal station stands, from the gazetteer this app filled in Task 7.
 *
 * Two rules and nothing weaker:
 *   1. an equal name under portalKey()
 *   2. a UNIQUE suffix — exactly one gazetteer name may end with this one
 *
 * Measured over the 133 stations this places, 83 join on an equal name and 50 on a unique suffix.
 * 30 more rows join on neither and stay off the map. THEY ARE COUNTED, NEVER GUESSED AT. A
 * coordinate this app invents is worse than one it can show belongs to upstream, which is the rule
 * CAM_FIX states after ten rounds of arguing about single pins.
 */
function gazPlace(string $name, array $gaz): ?array {
    $k = portalKey($name);
    if ($k === '') return null;
    $equal = $ends = [];
    foreach ($gaz as $g) {
        // A gazetteer loaded for a rebuild carries its keys. Working each one out here ran
        // portalKey() over every row for every name: 238 ms of a rebuild, measured 2026-09-15.
        $gk = $g['key'] ?? portalKey($g['name']);
        if ($gk === $k) $equal[] = $g;
        elseif (str_ends_with($gk, $k)) $ends[] = $g;
    }
    $win = count($equal) === 1 ? $equal[0] : (count($ends) === 1 ? $ends[0] : null);
    if ($win === null) return null;
    return ['lat' => $win['lat'], 'lng' => $win['lng'],
            'district' => $win['district'], 'state' => $win['state']];
}

/* Does a placement corroborate the district the portal itself assigns? CAM_FIX states the same rule
 * for cameras, in CLAUDE.md: the station name must geocode to the point, and that point must sit
 * near the median of the other stations in the district JPS itself assigns. A name alone is not
 * enough. gazPlace() proved the gap on its own: the gazetteer holds two entries for one station 81
 * km apart, `Sg. Bernam di Tanjung Malim` near the real town and `Sg. Bernam di Tanjung Malim (F2)`
 * near Putrajaya, and both of gazPlace()'s rules fired clean on the second one, because the portal
 * row asked for was named `Tanjung Malim (F2)`. Upstream contradicts itself, and this app has no
 * business picking a side without a second, independent check.
 *
 * GAZ_DISTRICT_KM (50) is measured, not guessed. Zero of about 470 stations this app already holds
 * sit more than 50 km from their own district's median. The same two rows above are refused at 40,
 * 50 and 60 km alike, so the number is not sitting on a cliff edge, and the worst legitimate
 * outlier measured, at 34.6 km, leaves a wide gap under the closest rejected placement, at 67.5 km.
 *
 * A district with fewer than 3 known stations has nothing to corroborate against, so it passes —
 * refusing on no evidence would be inventing a check rather than making one.
 */
function gazCorroborated(float $lat, float $lng, array $near): bool {
    if (count($near) < 3) return true;
    $mid = function (array $a) {
        sort($a);
        $n = count($a);
        return $n % 2 ? $a[($n - 1) / 2] : ($a[$n / 2 - 1] + $a[$n / 2]) / 2;
    };
    $cLat = $mid(array_column($near, 0));
    $cLng = $mid(array_column($near, 1));
    $km = hypot($lat - $cLat, ($lng - $cLng) * cos(deg2rad($cLat))) * 111;
    return $km <= GAZ_DISTRICT_KM;
}

/* Is this point the same instrument as one already held? The KL merge below refuses a same-kind
 * candidate within about 200 m of a station it already holds — same mast, different id space — and
 * that guard was missing from both portal placement passes.
 *
 * Measured on the live payload: 153 new stations, 79 within 50 m of a station already held and 87
 * within 200 m, 64 of the 79 publishing an IDENTICAL reading, which is the proof they are one
 * instrument rather than two close together. The portal publishes an old and a new record for one
 * site — its own gazetteer pairs `Pekan Banting` with `Pekan Banting (F2)` at the same coordinate —
 * and portalKey() cannot join them, because the `(F2)` suffix only satisfies gazPlace()'s OTHER
 * direction (a gazetteer name ending with the portal row's name), not the reverse.
 *
 * A duplicated station matters here specifically because js/alerts.js counts stations, not sites: a
 * duplicated gauge at its top class adds one to the app-bar number, the icon badge, the document
 * title and the toast, and isIgnored() keys on station id, so silencing one twin leaves the other
 * alerting. One check, shared by every pass that can add a second copy of a place this app already
 * holds.
 */
function posDupe(array $stations, string $kind, float $lat, float $lng): bool {
    foreach ($stations as $have) {
        if ($have['kind'] === $kind && abs($have['lat'] - $lat) < 0.002
                                     && abs($have['lng'] - $lng) < 0.002) {
            return true;
        }
    }
    return false;
}

/* Which prefixes to ask the station search for next.
 *
 * The set comes from the data rather than from a list: the first three characters of every portal
 * name this app could not match, lower cased, distinct. About 35 queries cover the roughly 163
 * unmatched names, and their union is the whole gazetteer this app needs.
 *
 * DO NOT REPLACE THIS WITH A FIXED LIST. A list is a thing somebody maintains, and it is wrong the
 * day the portal publishes a station whose name starts with something else.
 *
 * Capped per call because about 35 requests sent together is a burst at one government host, which
 * is the shape of the camera stampede this app has a rule against.
 */
function gazWanted(array $names, array $done, int $cap): array {
    $want = [];
    foreach ($names as $n) {
        $k = strtolower(preg_replace('/\s+/', '', $n));
        if (strlen($k) < 3) continue;
        $p = substr($k, 0, 3);
        if (isset($done[$p]) || isset($want[$p])) continue;
        $want[$p] = true;
        if (count($want) >= $cap) break;
    }
    return array_keys($want);
}

/** The baked district table. An absent or broken file costs the temperature and nothing else. */
function wxPlaces(): array {
    $j = is_file(WX_PLACES) ? json_decode((string)file_get_contents(WX_PLACES), true) : null;
    return is_array($j) ? $j : [];
}

/**
 * The archived rungs for each point, in the hour before `$anchor`.
 *
 * One query for every point, because 50 separate reads on one table is 50 round trips for nothing.
 * The caller filters each point against its own stamp afterwards.
 */
function wxPast(PDO $db, array $ids, int $anchor): array {
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $q  = $db->prepare("SELECT station, ts, level FROM level
                        WHERE station IN ($in) AND ts >= ? AND ts < ? ORDER BY ts");
    $q->execute([...array_map(fn($i) => 'wx-' . $i, $ids), $anchor - WX_PAST, $anchor]);
    $out = [];
    foreach ($q as $r) $out[substr((string)$r['station'], 3)][] = [(int)$r['ts'], (int)$r['level']];
    return $out;
}

/**
 * One row per weather point, ready to publish.
 *
 * The temperature joins on the baked district and on nothing else. A point with no baked row, or a
 * district MET does not publish, carries no temperature. The panel then draws no temperature block.
 */
function wxRows(array $pts, array $box, array $places, array $metDay, array $past): array {
    $out = [];
    foreach (wxInBox($pts, $box) as $p) {
        $id  = wxSlug($p['name']);
        $mine = array_values(array_filter($past[$id] ?? [], fn($s) => $s[0] < $p['stamp']));
        $row = ['id'    => $id,          'n'      => $p['name'],
                'lat'   => $p['lat'],    'lng'    => $p['lng'],
                'stamp' => $p['stamp'],  'rungs'  => $p['rungs'],
                'clocks'=> $p['clocks'], 'past'   => $mine];
        $d = strtolower((string)($places[$id]['district'] ?? ''));
        if ($d !== '' && isset($metDay[$d])) $row += $metDay[$d];
        $out[] = $row;
    }
    return $out;
}

/* **Upstream text reaches the page as markup.** About 25 places in js/ write a station name, a
   district or a basin into a template string, and some of them write it into a quoted attribute. The
   feeds are JPS and MET pages that this app does not control. So this removes the characters that
   open a tag or close an attribute, and the control characters, before the payload leaves. `&` and
   the apostrophe stay, because real names carry them and neither one can leave a text node or a
   double-quoted attribute. `$breaks` keeps tab, newline and return for a warning, whose text the
   page splits into items. The pattern has no `u` flag on purpose. On invalid UTF-8 that flag returns
   null and would blank the name. Every byte it removes is ASCII, and a multibyte character never
   holds one. See "Upstream text" in docs/FEATURES.md for why the fix sits here and not at the 25
   sites, and for the Content-Security-Policy that backs it up. */
/* **The title of one place, and it does not follow the rank order.** An alert puts a sensor first in
   the browser, so a sounding siren named its whole mast `SIREN TMN. MELAWATI`. A water level, then a
   rain gauge, then a flood gauge names the place. A siren or a camera names it only where no other
   kind is there. Among the names of one kind: the most common one, with case and spaces put aside,
   then the shortest. A leading `Siren` and a trailing feed tag such as `(F2)` are cut.
   A place with one sensor keeps that name, less the leading `Siren`. The result is never empty.
   See "Station titles" in docs/FEATURES.md. */
function siteName(array $members): string {
    $tidy = fn($n) => trim(preg_replace('/\s+/', ' ', (string)$n));
    $unsiren = fn(string $n) => trim(preg_replace('/^siren\b[\s:\-]*/i', '', $n));
    if (count($members) === 1) {
        $raw = $tidy($members[0]['name'] ?? '');
        return $unsiren($raw) ?: $raw;
    }
    foreach (['river', 'rainfall', 'gauge', 'siren', 'camera'] as $kind) {
        $names = [];
        foreach ($members as $m)
            if (($m['kind'] ?? '') === $kind && ($raw = $tidy($m['name'] ?? '')) !== '') $names[] = $raw;
        if (!$names) continue;
        $count = array_count_values(array_map('strtolower', $names));
        usort($names, fn($a, $b) => [$count[strtolower($b)], strlen($a), $a]
                                <=> [$count[strtolower($a)], strlen($b), $b]);
        $clean = trim(preg_replace('/\s*\(F\d+\)$/i', '', $unsiren($names[0])));
        return $clean ?: $names[0];
    }
    return $tidy($members[0]['name'] ?? '');
}

function plainText(string $s, bool $breaks = false): string {
    return preg_replace($breaks ? '/[<>"\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[<>"\x00-\x1F\x7F]/', '', $s) ?? '';
}
function plainDeep(mixed $v, bool $breaks = false): mixed {
    if (is_string($v)) return plainText($v, $breaks);
    if (is_array($v)) foreach ($v as $k => $x) $v[$k] = plainDeep($x, $breaks);
    return $v;
}
/* An id is a prefix and a code, and the client writes it into `data-*` attributes and a path. The KL
   and portal ids carry a code scraped from a page. A row whose id is off this shape is dropped, and
   the same shape is what push.php already holds a phone's lists to. */
function idShape(mixed $id): bool {
    return is_string($id) && preg_match('/^[A-Za-z0-9][A-Za-z0-9-]{0,63}$/D', $id) === 1;
}

/* `php api.php --selftest` — the guards above, checked offline. Here rather than in a second test
   file: the rules are arithmetic on a few integers, and a separate test would need a third file to
   hold them. CLI only, and it exits before the first header. */
if (PHP_SAPI === 'cli' && in_array('--selftest', $argv ?? [], true)) {
    $fail = 0;
    $ok = function (string $what, bool $pass) use (&$fail) {
        if (!$pass) $fail++;
        echo ($pass ? '  ok   ' : '  FAIL ') . $what . "\n";
    };
    $now = 1800000000;

    echo "forceAllowed():\n";
    $ok('no stamp at all is allowed',            forceAllowed($now, null)[0] === true);
    $ok('a stamp 61s old is allowed',            forceAllowed($now, $now - 61)[0] === true);
    $ok('a stamp exactly 60s old is allowed',    forceAllowed($now, $now - 60)[0] === true);
    $ok('a stamp 59s old is refused',            forceAllowed($now, $now - 59)[0] === false);
    $ok('a stamp from this second is refused',   forceAllowed($now, $now)[0] === false);
    $ok('a refusal says why',                    forceAllowed($now, $now)[1] === 'rate limited');
    /* A stamp in the future would lock the button out until the clock caught up. Same hazard
       readTs() guards on a JPS reading: a clock we do not own moved. */
    $ok('a stamp from the future is allowed',    forceAllowed($now, $now + 3600)[0] === true);
    $ok('the window is honored when passed',     forceAllowed($now, $now - 10, 5)[0] === true);

    echo "\nshotFresh():\n";
    $ok('the ceiling is two capture cycles', SHOT_FRESH === 2 * SHOT_EVERY);
    $ok('a frame inside the ceiling stands', shotFresh($now - SHOT_FRESH + 60, $now) === $now - SHOT_FRESH + 60);
    $ok('a frame on the ceiling stands',     shotFresh($now - SHOT_FRESH, $now) === $now - SHOT_FRESH);
    $ok('a frame past the ceiling is 404',   shotFresh($now - SHOT_FRESH - 60, $now) === 0);
    $ok('a frame from this second stands',   shotFresh($now, $now) === $now);
    /* An empty archive is 0 already, and 0 must stay 0 rather than become "no ceiling applied".
       shotList() returning [] is what puts it there. */
    $ok('an empty archive stays 404',        shotFresh(0, $now) === 0);
    /* A stamp in the future is the same hazard forceAllowed() guards above: a clock we do not own
       moved. A frame from ahead of now is not stale, so it stands. */
    $ok('a frame from the future stands',    shotFresh($now + 3600, $now) === $now + 3600);

    echo "\npayloadEtag():\n";
    /* Two reads of one build, one second apart. The bodies differ, and the ETag must not — this is
       the assertion that keeps the 304 alive, and nothing on a live server would report its loss. */
    $b1 = '{"fetched":"x","stations":[1,2],"cacheAge":0,"tookMs":40}';
    $b2 = '{"fetched":"x","stations":[1,2],"cacheAge":287,"tookMs":40}';
    $ok('cacheAge does not move the ETag',   payloadEtag($b1) === payloadEtag($b2));
    $ok('a reading does move the ETag',
        payloadEtag($b1) !== payloadEtag('{"fetched":"x","stations":[1,3],"cacheAge":0,"tookMs":40}'));
    $ok('a rebuild moves the ETag',
        payloadEtag($b1) !== payloadEtag('{"fetched":"y","stations":[1,2],"cacheAge":0,"tookMs":40}'));
    // A body with no cacheAge at all hashes as itself, rather than failing the replace and the call.
    $ok('a body without cacheAge still hashes', payloadEtag('{"a":1}') === '"' . md5('{"a":1}') . '"');
    $ok('the ETag is quoted',                str_starts_with(payloadEtag($b1), '"'));

    echo "\npayloadBody():\n";
    $build = ['fetched' => '2026-09-15T17:50:21+08:00',
              'stations' => [['id' => 'rf-1', 'name' => 'a "b" c/d', 'history' => [[1, 2.5]]]],
              'cacheAge' => 0, 'ttl' => 300, 'upstreamOk' => true, 'forced' => true,
              'forceWhy' => null, 'sourceUpdated' => null];
    $raw  = json_encode($build, JSON_UNESCAPED_SLASHES);
    $then = strtotime($build['fetched']) + 42;
    // A leading space is valid JSON and misses the fast path's anchor, so it reaches the slow path.
    $both = fn(array $x = []) => payloadBody($raw, $then, $x) === payloadBody(' ' . $raw, $then, $x);
    $read = fn(array $x = []) => json_decode(payloadBody($raw, $then, $x), true);
    /* `2.50` is a float the slow path writes back as `2.5`. So this one proves the fast path fired,
       and without it every assertion below could pass on the slow path alone. */
    $ok('the fast path edits bytes and decodes nothing',
        str_contains(payloadBody(str_replace('2.5', '2.50', $raw), $then), '[1,2.50]'));
    $ok('the fast path and the slow path agree',  $both());
    $ok('they agree on a refusal',                $both(['forced' => false, 'forceWhy' => 'rate limited']));
    $ok('they agree on an upstream failure',      $both(['upstreamOk' => false, 'error' => 'upstream unreachable']));
    $ok('cacheAge counts from fetched',           $read()['cacheAge'] === 42);
    $ok('the build\'s own forced flag stays out', $read()['forced'] === false);
    $ok('a refusal reaches the body',             $read(['forceWhy' => 'rate limited'])['forceWhy'] === 'rate limited');
    $ok('an upstream failure reaches the body',   $read(['upstreamOk' => false])['upstreamOk'] === false);
    $ok('the stations are untouched',             $read()['stations'] === $build['stations']);
    $ok('the ETag holds across two reads',
        payloadEtag(payloadBody($raw, $then)) === payloadEtag(payloadBody($raw, $then + 60)));
    $ok('an empty cache is still an object',      is_array(json_decode(payloadBody('', $then), true)));

    echo "\nsirenWanted():\n";
    $sirens = [
        ['stationId' => 1, 'status' => 0],
        ['stationId' => 2, 'status' => 1],
        ['stationId' => 3],
    ];
    $ok('a sweep asks for every siren',      sirenWanted($sirens, true) === [1, 2, 3]);
    $ok('no sweep asks only the loud one',   sirenWanted($sirens, false) === [2]);
    $ok('a missing status counts as quiet',  !in_array(3, sirenWanted($sirens, false), true));
    $ok('an all quiet list asks for none',   sirenWanted([['stationId' => 9, 'status' => 0]], false) === []);
    $ok('an empty list asks for none',       sirenWanted([], true) === []);
    /* The sweep window reuses forceAllowed(), the same way the place lookup reuses it at
       PLACE_EVERY. A stamp older than SIREN_TTL opens the sweep. */
    $ok('an hour old stamp opens a sweep',   forceAllowed($now, $now - SIREN_TTL, SIREN_TTL)[0] === true);
    $ok('a fresh stamp keeps it shut',       forceAllowed($now, $now - 60, SIREN_TTL)[0] === false);
    $ok('no stamp at all opens a sweep',     forceAllowed($now, null, SIREN_TTL)[0] === true);

    echo "\nstationUpdated():\n";
    $seen = ['siren-7' => '01/08/2026 09:00:00'];
    $ok('a fetched siren uses its own stamp',
        stationUpdated([], ['statusLastUpdate' => 'new'], 'siren', 7, $seen) === 'new');
    $ok('an unfetched siren keeps the old one',
        stationUpdated([], [], 'siren', 7, $seen) === '01/08/2026 09:00:00');
    $ok('an unknown siren still gets null',
        stationUpdated([], [], 'siren', 99, $seen) === null);
    $ok('a camera never borrows a siren stamp',
        stationUpdated([], [], 'camera', 7, $seen) === null);
    $ok('a gauge reads its own detail first',
        stationUpdated(['statusLastUpdate' => 'fg'], [], 'gauge', 7, $seen) === 'fg');

    echo "\npushLevel():\n";
    $pLive = ['online' => true, 'updated' => date('d/m/Y H:i:s', $now - 600)];
    $ok('a river at 3 is danger',        pushLevel(['kind' => 'river', 'status' => 3] + $pLive, $now) === 'danger');
    $ok('a river at 2 is warning',       pushLevel(['kind' => 'river', 'status' => 2] + $pLive, $now) === 'warning');
    $ok('a rising river is warning',     pushLevel(['kind' => 'river', 'status' => 1, 'rising' => true] + $pLive, $now) === 'warning');
    $ok('a river at 1 is nothing',       pushLevel(['kind' => 'river', 'status' => 1] + $pLive, $now) === null);
    $ok('a sounding siren is danger',    pushLevel(['kind' => 'siren', 'status' => 1] + $pLive, $now) === 'danger');
    $ok('a gauge at 2 is danger',        pushLevel(['kind' => 'gauge', 'status' => 2, 'depth' => 0.4] + $pLive, $now) === 'danger');
    $ok('a gauge at 1 is warning',       pushLevel(['kind' => 'gauge', 'status' => 1, 'depth' => 0.2] + $pLive, $now) === 'warning');
    $ok('rain class 4 is danger',        pushLevel(['kind' => 'rainfall', 'status' => 4, 'hourly' => 70] + $pLive, $now) === 'danger');
    $ok('rain class 3 is warning',       pushLevel(['kind' => 'rainfall', 'status' => 3, 'hourly' => 40] + $pLive, $now) === 'warning');
    $ok('a camera is nothing',           pushLevel(['kind' => 'camera'] + $pLive, $now) === null);
    $ok('a faulty reading is nothing',   pushLevel(['kind' => 'siren', 'status' => 1, 'backed' => false] + $pLive, $now) === null);
    $ok('an offline station is nothing', pushLevel(['kind' => 'river', 'status' => 3, 'online' => false,
                                                    'updated' => $pLive['updated']], $now) === null);
    $ok('a stale reading is nothing',    pushLevel(['kind' => 'river', 'status' => 3, 'online' => true,
                                                    'updated' => date('d/m/Y H:i:s', $now - 90000)], $now) === null);

    echo "\npushMatch():\n";
    $pLv  = ['wl-1' => 'danger', 'wl-2' => 'warning', 'wl-3' => 'danger'];
    $pOff = ['favWarn' => false, 'favDanger' => false, 'anyWarn' => false, 'anyDanger' => false];
    $ok('nothing on matches nothing',    pushMatch($pLv, $pOff, ['wl-1'], []) === []);
    $ok('any danger takes danger alone', pushMatch($pLv, ['anyDanger' => true] + $pOff, [], [])
                                           === ['wl-1' => 'danger', 'wl-3' => 'danger']);
    $ok('any warning takes both levels', pushMatch($pLv, ['anyWarn' => true] + $pOff, [], []) === $pLv);
    $ok('fav danger takes one favorite', pushMatch($pLv, ['favDanger' => true] + $pOff, ['wl-1', 'wl-2'], [])
                                           === ['wl-1' => 'danger']);
    $ok('fav warning takes favorites',   pushMatch($pLv, ['favWarn' => true] + $pOff, ['wl-1', 'wl-2'], [])
                                           === ['wl-1' => 'danger', 'wl-2' => 'warning']);
    $ok('an ignored id never matches',   pushMatch($pLv, ['anyWarn' => true] + $pOff, [], ['wl-2'])
                                           === ['wl-1' => 'danger', 'wl-3' => 'danger']);

    echo "\npushDiff():\n";
    $pd = fn($m, $l, $seen, $sent) => pushDiff($m, $l, $seen, $sent, $now);
    $ok('a new station notifies',        $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], [], [])['notify'] === ['wl-1']);
    $ok('the same level is quiet',       $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], ['wl-1' => 'danger'],
                                             ['wl-1' => ['danger', $now - 60]])['notify'] === []);
    $ok('a rise notifies',               $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], ['wl-1' => 'warning'],
                                             ['wl-1' => ['warning', $now - 60]])['notify'] === ['wl-1']);
    $ok('a fall is quiet',               $pd(['wl-1' => 'warning'], ['wl-1' => 'warning'], ['wl-1' => 'danger'],
                                             ['wl-1' => ['danger', $now - 60]])['notify'] === []);
    $ok('a dip and a return notifies',   $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], ['wl-1' => 'warning'],
                                             ['wl-1' => ['danger', $now - 600]])['notify'] === ['wl-1']);
    $ok('a reminder fires at 6 h',       $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], ['wl-1' => 'danger'],
                                             ['wl-1' => ['danger', $now - PUSH_AGAIN]])['notify'] === ['wl-1']);
    $ok('a reminder waits under 6 h',    $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], ['wl-1' => 'danger'],
                                             ['wl-1' => ['danger', $now - PUSH_AGAIN + 1]])['notify'] === []);
    $ok('a reminder fires at 6 h after a fall to warning',
        $pd(['wl-1' => 'warning'], ['wl-1' => 'warning'], ['wl-1' => 'warning'],
            ['wl-1' => ['danger', $now - PUSH_AGAIN]])['notify'] === ['wl-1']);
    $ok('all clear when every seen station is below warning',
        $pd([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]])['allClear'] === true);
    $ok('no all clear while a seen station is still at warning',
        $pd([], ['wl-1' => 'warning'], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]])['allClear'] === false);
    $ok('no all clear from nothing',     $pd([], [], [], [])['allClear'] === false);
    $ok('seen is the new matched set',   $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], [], [])['seen'] === ['wl-1' => 'danger']);
    $ok('sent stamps a notified id',     $pd(['wl-1' => 'danger'], ['wl-1' => 'danger'], [], [])['sent']
                                           === ['wl-1' => ['danger', $now]]);
    $ok('sent drops a cleared id',       $pd([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]])['sent'] === []);

    /* A station that drops out of the levels is not a station that fell below warning. It can be offline,
       stale, faulty, or its detail call can have failed this tick. "All clear" is a claim the app can
       stand behind only for a station it can read and that reads calm. The client keeps a stale alert
       listed for the same reason: silence must not be rendered as safety. */
    echo "\npushKnown():\n";
    // `$o + defaults`, not the other way round: the left side of `+` wins.
    $pk = fn(array $o) => pushKnown([$o + ['id' => 'wl-1', 'kind' => 'river', 'status' => 0, 'online' => true,
                                           'updated' => date('d/m/Y H:i:s', $now - 60)]], $now) === ['wl-1' => true];
    $ok('a calm live river is known',          $pk([]));
    $ok('an offline station is unknown',       !$pk(['online' => false]));
    $ok('a faulty reading is unknown',         !$pk(['backed' => false]));
    $ok('a failed detail call is unknown',     !$pk(['status' => -1]));
    $ok('a stale reading is unknown',          !$pk(['updated' => date('d/m/Y H:i:s', $now - 90000)]));

    echo "\npushDiff() all clear:\n";
    $pkn = ['wl-1' => true, 'wl-2' => true];
    $ok('a resolved station is an all clear',
        $pd2 = pushDiff([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]], $now, $pkn)
        and $pd2['allClear'] === true);
    $ok('a station that went dark is no all clear',
        pushDiff([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]], $now, [])['allClear'] === false);
    $ok('it stays in seen, so its return is not new',
        pushDiff([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - 60]], $now, [])['seen'] === ['wl-1' => 'danger']);
    $ok('one dark station blocks the all clear',
        pushDiff([], [], ['wl-1' => 'danger', 'wl-2' => 'danger'],
                 ['wl-1' => ['danger', $now - 60], 'wl-2' => ['danger', $now - 60]], $now, ['wl-1' => true])['allClear'] === false);
    $ok('a station dark for a day stops blocking',
        pushDiff([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - PUSH_STALE - 60]], $now, [])['allClear'] === true);
    $ok('its sent entry goes with it',
        pushDiff([], [], ['wl-1' => 'danger'], ['wl-1' => ['danger', $now - PUSH_STALE - 60]], $now, [])['sent'] === []);

    echo "\npushDoc():\n";
    $pSub  = ['endpoint' => 'https://fcm.googleapis.com/x', 'keys' => ['p256dh' => 'a', 'auth' => 'b']];
    $pGood = json_encode(['sub' => $pSub, 'on' => ['favWarn' => true, 'favDanger' => true, 'anyWarn' => false,
                          'anyDanger' => false], 'favs' => ['wl-1'], 'ignored' => []]);
    $ok('a good document passes',           is_array(pushDoc($pGood)));
    $ok('a warning switch locks its danger switch',
        pushDoc(json_encode(['sub' => $pSub, 'on' => ['favWarn' => true, 'anyWarn' => true],
                             'favs' => [], 'ignored' => []]))['on']
          === ['favWarn' => true, 'favDanger' => true, 'anyWarn' => true, 'anyDanger' => true]);
    $ok('a null sub passes, for a delete',
        pushDoc(json_encode(['sub' => null, 'endpoint' => 'https://x/y', 'on' => [], 'favs' => [], 'ignored' => []]))['sub'] === null);
    $ok('a delete keeps its endpoint',
        pushDoc(json_encode(['sub' => null, 'endpoint' => 'https://x/y', 'on' => [], 'favs' => [], 'ignored' => []]))['endpoint'] === 'https://x/y');
    $ok('an http endpoint fails',           pushDoc(json_encode(['sub' => ['endpoint' => 'http://x/y'] + $pSub,
                                                'on' => [], 'favs' => [], 'ignored' => []])) === null);
    // The host list. A good endpoint on each vendor's service passes. Everything that aims the server
    // elsewhere fails, whatever its shape.
    foreach (['https://fcm.googleapis.com/fcm/send/abc', 'https://updates.push.services.mozilla.com/wpush/v2/abc',
              'https://wns2-par02p.notify.windows.com/w/?token=x', 'https://web.push.apple.com/abc'] as $pOk)
        $ok("a push service passes: $pOk",  is_array(pushDoc(json_encode(['sub' => ['endpoint' => $pOk] + $pSub,
                                                'on' => [], 'favs' => [], 'ignored' => []]))));
    foreach (['https://169.254.169.254/latest/meta-data/', 'https://localhost/x', 'https://127.0.0.1/x',
              'https://[::1]/x', 'https://evil.example/x', 'https://evilfcm.googleapis.com/x',
              'https://fcm.googleapis.com.evil.example/x', 'https://fcm.googleapis.com@evil.example/x',
              'https://user:pw@fcm.googleapis.com/x', 'https://fcm.googleapis.com:8443/x',
              'https://notify.windows.com.evil.example/x', 'https:///x'] as $pEvil)
        $ok("a non-push host fails: $pEvil", pushDoc(json_encode(['sub' => ['endpoint' => $pEvil] + $pSub,
                                                'on' => [], 'favs' => [], 'ignored' => []])) === null);
    $ok('a sub with no keys fails',         pushDoc(json_encode(['sub' => ['endpoint' => 'https://x'], 'on' => [],
                                                                 'favs' => [], 'ignored' => []])) === null);
    $ok('a non-object fails',               pushDoc('[1,2]') === null);
    $ok('a bad station id fails',           pushDoc(json_encode(['sub' => $pSub, 'on' => [], 'favs' => ['../etc'],
                                                                 'ignored' => []])) === null);
    $ok('too many ids fail',                pushDoc(json_encode(['sub' => $pSub, 'on' => [],
                                                'favs' => array_fill(0, 1001, 'wl-1'), 'ignored' => []])) === null);
    $ok('a body over the cap fails',        pushDoc(str_repeat(' ', PUSH_MAX_BODY + 1) . $pGood) === null);
    // The live payload carries ids like these. The first shape the validator knew was too narrow.
    foreach (['kl-wl-0230501WL', 'pwl-3118104', 'prf-' . md5('x'), 'kl-rf-0232331RF', 'camera-100003'] as $pId)
        $ok("a real id passes: $pId",       is_array(pushDoc(json_encode(['sub' => $pSub, 'on' => [],
                                                'favs' => [$pId], 'ignored' => [$pId]]))));
    foreach (['a b', 'x/../y', "x\n", '', str_repeat('a', 65)] as $pBad)
        $ok('a malformed id fails: ' . json_encode($pBad), pushDoc(json_encode(['sub' => $pSub, 'on' => [],
                                                'favs' => [$pBad], 'ignored' => []])) === null);

    echo "\nplainText():\n";
    $ok('a tag loses its brackets',        plainText('<img src=x onerror=1>') === 'img src=x onerror=1');
    $ok('a quote cannot close an attribute', !str_contains(plainText('A" onmouseover="x'), '"'));
    $ok('a real name is untouched',        plainText("Taman Sri Muda (F2)") === 'Taman Sri Muda (F2)');
    $ok('an apostrophe and & stay',        plainText("O'Brien & Sons") === "O'Brien & Sons");
    $ok('a multibyte character stays',     plainText('Kuala Lumpur — Pusat') === 'Kuala Lumpur — Pusat');
    $ok('invalid UTF-8 is not blanked',    plainText("Taman \xC3 Muda") === "Taman \xC3 Muda");
    $ok('control characters go',           plainText("a\x00b\nc\t") === 'abc');
    $ok('a warning keeps its line breaks', plainText("a\nb\tc\x00", true) === "a\nb\tc");
    $ok('plainDeep reaches a nested value', plainDeep(['met' => ['at' => '<b>x'], 'n' => 3.5, 'k' => null]) === ['met' => ['at' => 'bx'], 'n' => 3.5, 'k' => null]);
    $ok('a station id passes',             idShape('kl-wl-0230501WL') && idShape('prf-' . md5('x')) && idShape('camera-100003'));
    foreach (['', 'a b', '"x', 'x"><img', "x\n", '-x', str_repeat('a', 65), null, 5] as $badId)
        $ok('an off-shape id fails: ' . json_encode($badId), !idShape($badId));

    echo "\nsiteName():\n";
    $sn = fn(string $kind, string $name) => ['kind' => $kind, 'name' => $name];
    $mast = [$sn('siren', 'SIREN TMN. MELAWATI'), $sn('river', 'TAMAN MELAWATI (F2)'),
             $sn('river', 'TAMAN MELAWATI'), $sn('rainfall', 'TMN MELAWATI')];
    $ok('a water level names the place, not the siren', siteName($mast) === 'TAMAN MELAWATI');
    $ok('and the order of the members changes nothing', siteName(array_reverse($mast)) === 'TAMAN MELAWATI');
    $ok('rain names it where no water level is there',
        siteName([$sn('siren', 'SIREN X'), $sn('rainfall', 'Taman Y (F2)')]) === 'Taman Y');
    $ok('the common name beats the shorter one',
        siteName([$sn('river', 'SG. AB'), $sn('river', 'Sungai  Abu'), $sn('river', 'SUNGAI ABU')]) === 'SUNGAI ABU');
    $ok('a siren alone with a camera loses the word',
        siteName([$sn('camera', 'Pekan Kajang'), $sn('siren', 'SIREN PEKAN KAJANG')]) === 'PEKAN KAJANG');
    $ok('one sensor keeps its tag', siteName([$sn('rainfall', 'Taman Y (F2)')]) === 'Taman Y (F2)');
    $ok('one siren loses the word', siteName([$sn('siren', 'Siren Parit Mahang')]) === 'Parit Mahang');
    $ok('a name that is only the word stays', siteName([$sn('siren', 'SIREN')]) === 'SIREN');
    $ok('SIRENA is not the word', siteName([$sn('siren', 'SIRENA JAYA')]) === 'SIRENA JAYA');
    $ok('a push message prints the site title',
        pushBody(['si-1'], ['si-1' => 'danger'], [['id' => 'si-1', 'kind' => 'siren',
            'name' => 'SIREN TMN. MELAWATI', 'siteName' => 'TAMAN MELAWATI']])['title'] === 'TAMAN MELAWATI at danger');

    echo "\npushBody():\n";
    $pSt = [
        ['id' => 'wl-1', 'kind' => 'river', 'name' => 'Sg. Klang di Jln Tun Razak', 'lat' => 3.17, 'lng' => 101.70,
         'level' => 5.32, 'danger' => 4.8, 'status' => 3],
        ['id' => 'rf-2', 'kind' => 'rainfall', 'name' => 'Taman Melawati', 'lat' => 3.21, 'lng' => 101.75,
         'hourly' => 41, 'status' => 3],
        ['id' => 'camera-9', 'kind' => 'camera', 'name' => 'Cam', 'lat' => 3.175, 'lng' => 101.70,
         'online' => true, 'image' => 'http://x/y.jpg'],
        ['id' => 'camera-8', 'kind' => 'camera', 'name' => 'Far', 'lat' => 3.30, 'lng' => 101.70,
         'online' => true, 'image' => 'http://x/z.jpg'],
    ];
    $pOne = pushBody(['wl-1'], ['wl-1' => 'danger'], $pSt);
    $ok('one station names it in the title',     $pOne['title'] === 'Sg. Klang di Jln Tun Razak at danger');
    $ok('one river states the reading and mark', $pOne['body'] === '5.32 m. Danger mark 4.80 m.');
    $ok('one station opens its card',            $pOne['url'] === '#station=wl-1');
    $ok('the near camera is the picture',        $pOne['image'] === 'api.php?cam=9');
    $ok('the tag is the one constant',           $pOne['tag'] === 'kvfw');
    $ok('a camera over 1 km is no picture',      pushCam($pSt[1], $pSt) === null);
    $ok('the near camera is found',              pushCam($pSt[0], $pSt) === 9);
    $pTwo = pushBody(['wl-1', 'rf-2'], ['wl-1' => 'danger', 'rf-2' => 'warning'], $pSt);
    $ok('several count by level',                $pTwo['title'] === '1 at danger, 1 at warning');
    $ok('several name the worst in the body',    str_starts_with($pTwo['body'], 'Sg. Klang di Jln Tun Razak. 5.32 m.'));
    $ok('several open the alert list',           $pTwo['url'] === '#alerts');
    $ok('rain states mm in an hour',             pushBody(['rf-2'], ['rf-2' => 'warning'], $pSt)['body'] === '41 mm in an hour.');
    $ok('a zero count drops its clause',         pushBody(['rf-2', 'wl-9'], ['rf-2' => 'warning', 'wl-9' => 'warning'], $pSt)['title']
                                                   === '2 at warning');
    $ok('a station with no lat gets no picture', pushCam(['id' => 'x', 'kind' => 'river'], $pSt) === null);
    $ok('all clear has its own words',           pushAllClear()['title'] === 'All clear');

    echo "\npushSend():\n";
    $pMem = new PDO('sqlite::memory:');
    pushTable($pMem);
    $pMem->exec("INSERT INTO push VALUES ('https://example.invalid/x', 'not json', '{}', '{}', 0)");
    pushSend($pMem, $pSt, $now);
    // With no key file the sender returns before it reads a row, so the row can only be expected to go
    // where a key exists.
    $ok('an unreadable row does not throw, and goes', pushKeys() === null
                                                   || (int)$pMem->query('SELECT COUNT(*) FROM push')->fetchColumn() === 0);
    // An encryptable-looking row whose send throws stays, whatever threw. Skipped without keys.
    // The host is a real push service, so the row reaches the send, and the keys are junk, so the
    // send throws before it opens a connection.
    $pMem->exec("INSERT INTO push VALUES ('https://fcm.googleapis.com/y', '"
        . json_encode(['sub' => ['endpoint' => 'https://fcm.googleapis.com/y', 'keys' => ['p256dh' => 'a', 'auth' => 'b']],
                       'on' => ['anyWarn' => true], 'favs' => [], 'ignored' => []]) . "', '{}', '{}', 0)");
    $pLive2 = [['id' => 'wl-1', 'kind' => 'river', 'status' => 3, 'online' => true,
                'updated' => date('d/m/Y H:i:s', $now - 60)]];
    pushSend($pMem, $pLive2, $now);
    $ok('a send that throws keeps its row',      pushKeys() === null
                                                   || (int)$pMem->query('SELECT COUNT(*) FROM push')->fetchColumn() === 1);
    // A stored row on a host that is not a push service is never called, and never deleted.
    $pMem->exec("INSERT INTO push VALUES ('https://example.invalid/w', '"
        . json_encode(['sub' => ['endpoint' => 'https://example.invalid/w', 'keys' => ['p256dh' => 'a', 'auth' => 'b']],
                       'on' => ['anyWarn' => true], 'favs' => [], 'ignored' => []]) . "', '{}', '{}', 0)");
    pushSend($pMem, $pLive2, $now);
    $ok('a row on a non-push host is kept, and not called',
        (int)$pMem->query("SELECT COUNT(*) FROM push WHERE endpoint = 'https://example.invalid/w'")->fetchColumn() === 1);
    pushSend($pMem, [], $now);
    $ok('an empty payload does not throw',       true);
    // An empty budget stops before the first phone. The row it did not reach keeps its state, which is
    // the safe one: the next tick starts from where this one stopped. Skipped without keys.
    $pMem2 = new PDO('sqlite::memory:');
    pushTable($pMem2);
    $pMem2->exec("INSERT INTO push VALUES ('https://example.invalid/z', 'not json', '{}', '{}', 0)");
    pushSend($pMem2, $pSt, $now, -1.0);
    $ok('a spent budget leaves the rest for the next tick',
        pushKeys() === null || (int)$pMem2->query('SELECT COUNT(*) FROM push')->fetchColumn() === 1);

    echo "\nportalRain():\n";
    /* The live page's own shape: an empty row, stray closing tags, then bare cell runs. A fixture
       that supplies the missing <tr> would test a page this upstream does not serve. */
    $prfFixture = "<table><tbody><tr></tr></tr></tr>"
        . "<td data-th='No'>1</td><td data-th='Station ID'>0232331RF</td>"
        . "<td>S.M.K Bandar Kinrara (F2)</td><td>Petaling</td><td>15/08/2026 00:00:00</td>"
        . "<td>0.0</td><td>0.0</td><td>2.5</td><td>0.0</td><td>0.0</td><td>7.5</td>"
        . "<td><a href='/index.php/rf-graph/?stationid=27398'>7.5</a></td>"
        . "<td class='info'>0.0</a></td></tr>"
        // A row with no code, no graph link and a -9999 hour. All three happen upstream.
        . "<td data-th='No'>2</td><td data-th='Station ID'></td>"
        . "<td>Jave Setia (F2)</td><td>Petaling</td><td>15/08/2026 00:00:00</td>"
        . "<td>0.0</td><td>0.0</td><td>0.0</td><td>0.0</td><td>0.0</td><td>5.0</td>"
        . "<td>5.0</td><td class='info'>-9,999.00</td></tr>"
        // A live shape measured 2026-08-15: the graph link the site prints for Taman Sri Muda
        // carries a trailing underscore the getrainfalllast7days.php endpoint requires — the
        // digits alone are a DIFFERENT id there, and answer with no history at all.
        . "<td data-th='No'>3</td><td data-th='Station ID'>3015084</td>"
        . "<td>Taman Sri Muda</td><td>Klang</td><td>15/08/2026 03:30:00</td>"
        . "<td>0.0</td><td>0.0</td><td>1.0</td><td>0.0</td><td>8.0</td><td>0.5</td>"
        . "<td><a href='/index.php/rf-graph/?stationid=3015084_'>0.0</a></td>"
        . "<td class='info'>0.0</a></td></tr>"
        // Twelve cells. A row this shape is a layout change, and it must be dropped.
        . "<td>x</td><td>x</td><td>x</td><td>x</td><td>x</td><td>x</td>"
        . "<td>x</td><td>x</td><td>x</td><td>x</td><td>x</td><td>x</td></tr>"
        . "</tbody></table>";

    $prf = portalRain(['prf-SEL' => $prfFixture]);
    $ok('three rows survive the width guard', count($prf) === 3);
    $ok('the code comes off data-th',        $prf[0]['code'] === '0232331RF');
    $ok('the name is cell 2',                $prf[0]['name'] === 'S.M.K Bandar Kinrara (F2)');
    $ok('the district is cell 3',            $prf[0]['district'] === 'Petaling');
    $ok('the stamp is normalised',           $prf[0]['updated'] === '15/08/2026 00:00:00');
    /* The mapping the header block gets wrong. Cell 11 is today and cell 12 is the hour. Read in
       header order they land one column left, which puts today's total under last Tuesday's date. */
    $ok('cell 11 is the day, not a daily column', $prf[0]['daily'] === 7.5);
    $ok('cell 12 is the hour',               $prf[0]['hourly'] === 0.0);
    $ok('the six daily columns are kept',    $prf[0]['days'] === [0.0, 0.0, 2.5, 0.0, 0.0, 7.5]);
    $ok('yesterday is the last of the six',  end($prf[0]['days']) === 7.5);
    // A string, never an int — see the trailing-underscore case right below.
    $ok('the graph id comes off the link',   $prf[0]['graphId'] === '27398');
    $ok('a missing code is null',            $prf[1]['code'] === null);
    $ok('a missing graph link is null',      $prf[1]['graphId'] === null);
    $ok('-9999 is no reading',               $prf[1]['hourly'] === null);
    $ok('a trailing underscore in the id survives', $prf[2]['graphId'] === '3015084_');
    $ok('an empty page yields nothing',      portalRain(['prf-SEL' => '']) === []);
    /* The form the endpoint serves without its two hidden inputs. It holds a table and no row, so
       pageHasData() lets it through and the parser has to answer for it. */
    $ok('a form page yields nothing',        portalRain(['prf-SEL' => '<table><tbody></tbody></table>']) === []);

    echo "\nportalRainUrls():\n";
    $ok('three states, three keys',          array_keys(portalRainUrls()) === ['prf-SEL', 'prf-WLH', 'prf-PTJ']);
    $ok('KL carries its full name, encoded',
        portalRainUrls()['prf-WLH'] === 'https://publicinfobanjir.water.gov.my/rainfalldata/Wilayah%20Persekutuan%20Kuala%20Lumpur');
    $ok('no url names the old site',         !str_contains(implode(' ', portalRainUrls() + nationalUrls()), 'wp-content'));

    echo "\nportalRain() on the rebuilt page (2026-11-02):\n";
    /* Two real rows. Row 1 has the HTML comment where a seventh daily cell used to be, which a parser
       drops. Row 2 is the Putrajaya shape, a single cell. A legend table ahead of the tbody must not
       reach the parser. */
    $newPrf = "<table><tr><td>Legend</td><td>x</td></tr></table>"
        . '<table><tbody id="rainfall-data">'
        . '<tr><td>1</td><td>0190811RF</td><td>RIMBA KDR</td><td>SABAK BERNAM</td><td>02/11/2026 10:30:00</td>'
        . '<td>2.50</td><td>2.00</td><td>8.00</td><td>0.50</td><td>13.00</td><td>17.00</td>'
        . '<!-- <td>0.50</td> -->'
        . '<td class="graph"><a href="http://infobanjirjps.selangor.gov.my/rainfall-graph.html?station=833&amp;lang=en" target="_blank">0.50</a></td>'
        . '<td class="state-cell normal">1.50</td></tr>'
        . '<tr><td>Tiada data Terkini</td></tr></tbody></table>';
    $np = portalRain(['prf-SEL' => $newPrf]);
    $ok('one row survives, the legend and the notice row do not', count($np) === 1);
    $ok('code, name and district read by position', $np[0]['code'] === '0190811RF' && $np[0]['name'] === 'RIMBA KDR' && $np[0]['district'] === 'SABAK BERNAM');
    $ok('the stamp is normalised',           $np[0]['updated'] === '02/11/2026 10:30:00');
    $ok('six daily columns, oldest first',   $np[0]['days'] === [2.5, 2.0, 8.0, 0.5, 13.0, 17.0]);
    $ok('cell 11 is today',                  $np[0]['daily'] === 0.5);
    $ok('cell 12 is the hour',               $np[0]['hourly'] === 1.5);
    // The new link names the Selangor station, not the portal's. The 7 day endpoint is gone anyway.
    $ok('the new link yields no graph id',   $np[0]['graphId'] === null);

    echo "\nnationalLevels() on the rebuilt page (2026-11-02):\n";
    $newNat = '<table><tr><td>a</td></tr></table><tbody id="waterlevel-data">'
        . '<tr><td>1</td><td>0000391WL</td><td>SG. KEMBONG DI PULAU INDAH</td><td>KLANG</td><td>Sungai Sembilang</td>'
        . '<td>Sg. Sembilang</td><td>02/11/2026 10:30:00</td>'
        . '<td class="state-cell normal"><a href="http://x/?station=1175" target="_blank">0.17</a></td>'
        . '<td>0.00</td><td>1.25</td><td>1.50</td><td>2.00</td></tr>'
        . '<tr><td>Tiada Data</td></tr></tbody>';
    $nl = nationalLevels(['nat-SEL' => $newNat]);
    $ok('one station, keyed by its full code', array_keys($nl) === ['0000391WL']);
    $ok('level is cell 7',                   $nl['0000391WL']['level'] === 0.17);
    $ok('alert, warning and danger are 9, 10, 11',
        [$nl['0000391WL']['alert'], $nl['0000391WL']['warning'], $nl['0000391WL']['danger']] === [1.25, 1.5, 2.0]);
    $ok('normal (cell 8) is not read',       !array_key_exists('normal', $nl['0000391WL']));
    $ok('the stamp is normalised',           $nl['0000391WL']['updated'] === '02/11/2026 10:30:00');
    $ok('an empty page yields nothing',      nationalLevels(['nat-PTJ' => '']) === []);
    $ok('a page with no tbody yields nothing', nationalLevels(['nat-SEL' => "<tr class='item'><td>1</td></tr>"]) === []);
    $ok('the national url names the state',  nationalUrls()['nat-PTJ'] === 'https://publicinfobanjir.water.gov.my/waterleveldata/Putrajaya');

    echo "\nnationalLevels() on the WordPress page (back about 2026-11-05):\n";
    $wpNat = "<table><tr class='item'>"
        . "<td data-th='Station ID'>0000391WL</td><td data-th='Station Name'>SG. KEMBONG DI PULAU INDAH</td>"
        . "<td data-th='District'>KLANG</td><td data-th='Last Update'>10/11/2026 12:45</td>"
        . "<td data-th='wl'>0.17</td><td data-th='Alert'>1.25</td><td data-th='Warning'>1.50</td>"
        . "<td data-th='Danger'>2.00</td></tr></table>";
    $wl = nationalLevels(['nat-SEL' => $wpNat]);
    $ok('one station, keyed by its code',    array_keys($wl) === ['0000391WL']);
    $ok('level is read by name',             $wl['0000391WL']['level'] === 0.17);
    $ok('marks are read by name',
        [$wl['0000391WL']['alert'], $wl['0000391WL']['warning'], $wl['0000391WL']['danger']] === [1.25, 1.5, 2.0]);
    $ok('the stamp is normalised',           $wl['0000391WL']['updated'] === '10/11/2026 12:45:00');
    $ok('both layouts in one call both read', count(nationalLevels(['a' => $newNat, 'b' => str_replace('0000391WL', '0000392WL', $wpNat)])) === 2);
    $ok('each key has a WordPress twin',     array_keys(nationalAltUrls()) === array_keys(nationalUrls())
                                             && array_keys(portalRainAltUrls()) === array_keys(portalRainUrls()));
    $ok('the twin names the old site',       str_contains(nationalAltUrls()['nat-SEL'], 'aras-air-data')
                                             && str_contains(portalRainAltUrls()['prf-SEL'], 'loginStatus=0'));

    echo "\nportalOdo():\n";
    $ok('a first sample starts at today',   portalOdo(null, null, 7.5, null) === 7.5);
    $ok('a rise within a day adds the rise', portalOdo(100.0, 7.5, 12.0, null) === 104.5);
    $ok('no rise adds nothing',              portalOdo(100.0, 7.5, 7.5, null) === 100.0);
    /* The midnight bridge. The last reading taken yesterday was 7.5, yesterday's column closed at
       9.0, and today has 2.0 so far. The total owes 1.5 from yesterday plus today's 2.0. */
    $ok('a reset bridges through yesterday', portalOdo(100.0, 7.5, 2.0, 9.0) === 103.5);
    /* Yesterday's column is missing, so the bridge falls back to what was already counted. The
       rain between the last reading and midnight is lost, and a lost millimetre beats a wrong one. */
    $ok('no column bridges to the last read', portalOdo(100.0, 7.5, 2.0, null) === 102.0);
    /* Yesterday's column BELOW the last reading taken from it. Upstream corrected a number
       downwards. Owe nothing rather than subtract. */
    $ok('a shrinking column owes nothing',   portalOdo(100.0, 7.5, 2.0, 6.0) === 102.0);
    /* A mid-day reset, which happens about once per station per 20 days. It reads exactly like a
       midnight, and the bridge treats it as one. accWindow() sees a total that still climbs. */
    $ok('a mid-day glitch still climbs',     portalOdo(100.0, 30.0, 0.0, 30.0) === 100.0);
    $ok('a null daily cannot be counted',    portalOdo(100.0, 7.5, null, 9.0) === null);
    /* A negative total is a fault, not a reading, and adding one would drive the running total
       DOWN. accWindow() would null one window and every later poll would keep climbing from the
       corrupted baseline, so the under-reporting would never repair itself. */
    $ok('a negative daily is refused',       portalOdo(100.0, 7.5, -0.1, null) === null);
    $ok('a large negative is refused too',   portalOdo(100.0, 7.5, -9999.0, 9.0) === null);
    /* The pair is stored together, so a missing previous total means a fresh station. Starting at
       today's total is right for it. */
    $ok('a missing previous total restarts', portalOdo(null, 7.5, 3.0, null) === 3.0);
    /* A total this app cannot advance is held, never restarted. Restarting writes a small number
       after a large one, which accWindow() reads as a total going backwards. This is the deploy
       transition: a station carrying a year-to-date odometer meets its first portal reading. */
    $ok('a total with no daily is held',     portalOdo(100.0, null, 3.0, null) === 100.0);

    /* The cycle this task builds: a series of daily readings becomes a running total, and
       accWindow() reads an exact window off it. Two days of polls across one midnight. */
    $day = [[$now - 30 * 3600, 2.0, null], [$now - 26 * 3600, 6.0, null],
            [$now - 20 * 3600, 1.0, 9.0],  [$now - 2 * 3600, 4.5, 9.0]];
    $odoSeries = [];
    $run = $wasDaily = null;
    foreach ($day as [$ts, $d, $yest]) {
        $run = portalOdo($run, $wasDaily, $d, $yest);
        $wasDaily = $d;
        $odoSeries[] = [$ts, $run];
    }
    /* 2.0 at the first sample, +4.0 to 6.0, then a reset owing 3.0 and adding 1.0, then +3.5.
       Total 13.5 mm, and the 24 hour window covers the last three of those samples. */
    $ok('the running total only climbs',
        $odoSeries[3][1] >= $odoSeries[2][1] && $odoSeries[2][1] >= $odoSeries[1][1]);
    $ok('a midnight loses no rain',          $odoSeries[3][1] === 13.5);
    $ok('the 24h window reads it exactly',
        accWindow($odoSeries, $now, 24 * 3600, true) === [7.5, 24.0, false]);

    echo "\nrainScaleHeld():\n";
    $ok('no previous #c at all: nothing to hold',
        rainScaleHeld(null, null) === false);
    $ok('a #c with no #d beside it: never was portal-scale, nothing to hold',
        rainScaleHeld([$now - 300, 900.0], null) === false);
    // #d exists but from an earlier poll — the portal path has not run since, so the ground under
    // this station already moved and there is nothing left to protect.
    $ok('a stale #d does not hold',
        rainScaleHeld([$now, 12.0], [$now - 300, 3.0]) === false);
    // Stamped in the same breath, which only happens inside the portal branch.
    $ok('a #c and #d stamped together holds',
        rainScaleHeld([$now, 12.0], [$now, 3.0]) === true);

    echo "\naccWindow():\n";
    $odo = [[$now - 80 * 3600, 1000.0], [$now - 72 * 3600, 1010.0],
            [$now - 24 * 3600, 1050.0], [$now, 1080.0]];
    $ok('24h is the difference over 24h',   accWindow($odo, $now, 24 * 3600) === [30.0, 24.0, false]);
    $ok('72h is the difference over 72h',   accWindow($odo, $now, 72 * 3600) === [70.0, 72.0, false]);
    /* The point of the odometer. The baseline is 30 hours back rather than 24, and the answer says
       so instead of claiming a 24 hour figure it does not have. A WIDER window is not a short one:
       the far end is covered, so this keeps one asterisk. */
    $ok('a stale baseline reports its real span',
        accWindow([[$now - 30 * 3600, 1000.0], [$now, 1012.0]], $now, 24 * 3600) === [12.0, 30.0, false]);
    $ok('no baseline in range gives null',
        accWindow([[$now - 2 * 3600, 1000.0], [$now, 1005.0]], $now, 24 * 3600) === null);
    /* A year-to-date total resets on 1 January. Publishing the negative would draw a bar backwards
       and poison a reader's idea of a wet week. */
    $ok('a reset gives null, never a negative',
        accWindow([[$now - 25 * 3600, 2400.0], [$now, 12.0]], $now, 24 * 3600) === null);
    $ok('one sample cannot answer',
        accWindow([[$now - 25 * 3600, 1000.0]], $now, 24 * 3600) === null);
    $ok('an empty archive gives null',      accWindow([], $now, 24 * 3600) === null);
    /* A genuinely dry day is 0 mm and must not be confused with an unanswerable window. The chart
       draws a zero bar for one and an em dash for the other. */
    $ok('a dry window is zero, not null',
        accWindow([[$now - 25 * 3600, 1000.0], [$now, 1000.0]], $now, 24 * 3600) === [0.0, 25.0, false]);

    /* The short answer. A young archive reaches 20.9 h and the 24 h window is asked for. Measuring
       what there is beats an em dash for the two days it takes to fill, as long as the answer says
       how far it really reached. */
    $young = [[$now - 20.9 * 3600, 1000.0], [$now, 1006.5]];
    $ok('a short window is refused by default',
        accWindow($young, $now, 24 * 3600) === null);
    $ok('a short window answers when the caller allows it',
        accWindow($young, $now, 24 * 3600, true) === [6.5, 20.9, true]);
    /* rainBacked() passes no flag, so it can never be handed a window narrower than the hour it asks
       about. A 20 minute window showing no rise is no evidence that an hour of rain is faulty. */
    $ok('rainBacked cannot draw a short window',
        accWindow([[$now - 1200, 1000.0], [$now, 1000.0]], $now, 3600) === null);
    // The short path obeys the reset guard and the one-sample guard the full path already obeys.
    $ok('a short window still refuses a reset',
        accWindow([[$now - 20 * 3600, 2400.0], [$now, 12.0]], $now, 24 * 3600, true) === null);
    $ok('a short window still needs two samples',
        accWindow([[$now - 20 * 3600, 1000.0]], $now, 24 * 3600, true) === null);

    /* Both long windows anchor to the earliest record, and BOTH publish it. An archive 23 h deep
       answers 24 h and 72 h with one 23 h difference, each marked short. An earlier version dropped
       the longer of the pair. These two assertions are what stops it coming back. */
    $reach23 = [[$now - 23 * 3600, 1000.0], [$now, 1006.5]];
    $ok('23h of records answers the 24h window',
        accWindow($reach23, $now, 24 * 3600, true) === [6.5, 23.0, true]);
    $ok('and answers the 72h window with the same span',
        accWindow($reach23, $now, 72 * 3600, true) === [6.5, 23.0, true]);
    /* A WIDENED window is not a short one, so the pair can carry different marks over one number.
       PUNCAK ATHENEUM holds 27 h: its 24 h window covers more ground than it names and keeps one
       asterisk, and its 72 h window covers less and takes two. */
    $reach27 = [[$now - 27 * 3600, 1000.0], [$now, 1006.5]];
    $ok('a 27h archive covers the 24h window whole',
        accWindow($reach27, $now, 24 * 3600, true) === [6.5, 27.0, false]);
    $ok('and falls short on the 72h window',
        accWindow($reach27, $now, 72 * 3600, true) === [6.5, 27.0, true]);

    echo "\nrainBacked():\n";
    // The odometer climbed 4.5 mm across the hour the gauge is claiming. The reading stands.
    $rose = [[$now - 2 * 3600, 680.5], [$now - 1800, 685.0], [$now, 685.0]];
    $ok('a reading the odometer confirms is backed', rainBacked(12.0, $rose, $now) === true);
    /* The measured fault. The gauge claims 12 mm in the last hour and its own total has not moved
       across that hour, so the claim has no rain behind it. */
    $flat = [[$now - 12 * 3600, 685.0], [$now - 3600, 685.0], [$now, 685.0]];
    $ok('a reading the odometer denies is not backed', rainBacked(12.0, $flat, $now) === false);
    // Under RAIN_ASK the reading paints nothing an alert would, so it is not judged at all.
    $ok('light rain is not judged',                  rainBacked(4.5, $flat, $now) === null);
    /* Benefit of the doubt, the same rule sirenBacked() obeys. A gauge nobody can check is not a
       gauge caught lying, and these three cases are every KL station plus a young archive. */
    $ok('no odometer at all cannot be asked',   rainBacked(12.0, [], $now) === null);
    $ok('an archive too young cannot be asked',
        rainBacked(12.0, [[$now - 600, 685.0], [$now, 685.0]], $now) === null);
    $ok('an odometer reset cannot be asked',
        rainBacked(12.0, [[$now - 2 * 3600, 2400.0], [$now, 4.5]], $now) === null);
    // A gauge claiming nothing is not making a claim, so there is nothing to back or to deny.
    $ok('a dry gauge is never marked faulty',   rainBacked(0.0, $flat, $now) === null);
    $ok('a gauge with no reading is not asked', rainBacked(null, $flat, $now) === null);
    /* The reason the window is the hour the reading names and not a longer one. Rain fell 40
       minutes ago and stopped, so the odometer is flat right now while the rolling hour still
       carries the total. A longer window would call this live rain faulty. */
    $burst = [[$now - 2 * 3600, 680.5], [$now - 2400, 685.0], [$now - 600, 685.0], [$now, 685.0]];
    $ok('a burst that has stopped is still backed', rainBacked(12.0, $burst, $now) === true);
    /* The fault of 2026-10-19. The reading is stamped 50 minutes ago and names the hour before that
       stamp. Rain reached the odometer 70 minutes ago, inside that hour. An hour back from the poll
       time misses it, and every gauge in a shower that had just stopped turned faulty. */
    $ts50 = $now - 3000;
    $late = [[$now - 3 * 3600, 680.0], [$now - 4200, 692.0], [$ts50, 692.0], [$now, 692.0]];
    $ok('the hour is the reading\'s own, not the poll\'s', rainBacked(12.0, $late, $ts50) === true);
    $ok('and the poll\'s hour would have denied it',       rainBacked(12.0, $late, $now) === false);

    echo "\nfrozen():\n";
    $d = 86400;
    $ok('one depth for three days is frozen',
        frozen([[$now - 3 * $d, 0.13], [$now - 2 * $d, 0.13], [$now - $d, 0.13], [$now, 0.13]], 3 * $d) === true);
    // Taman Maznah, as the archive holds it. Real standing water moves by a centimetre a day.
    $ok('a depth that moves is not frozen',
        frozen([[$now - 5 * $d, 0.64], [$now - 4 * $d, 0.62], [$now - 3 * $d, 0.64], [$now, 0.60]], 3 * $d) === false);
    $ok('a run shorter than the window is not frozen',
        frozen([[$now - 2 * $d, 0.13], [$now - $d, 0.13], [$now, 0.13]], 3 * $d) === false);
    $ok('two readings that agree are not three',
        frozen([[$now - 4 * $d, 0.13], [$now, 0.13]], 3 * $d) === false);
    $ok('dry ground is never frozen',
        frozen([[$now - 4 * $d, 0.0], [$now - 2 * $d, 0.0], [$now, 0.0]], 3 * $d) === false);
    $ok('the run starts after the last change',
        frozen([[$now - 5 * $d, 0.2], [$now - 2 * $d, 0.13], [$now - $d, 0.13], [$now, 0.13]], 3 * $d) === false);

    echo "\nportalKey():\n";
    $ok('case and punctuation go',    portalKey('S.M.K Bandar Kinrara (F2)') === 'smkbandarkinraraf2');
    $ok('spacing goes',               portalKey('  Kg.  Melayu   Ampang ') === 'kgmelayuampang');
    $ok('two spellings meet',         portalKey('Sg. Klang') === portalKey('SG KLANG'));

    echo "\nportalMatch():\n";
    $stations = [
        ['id' => 'rf-1', 'kind' => 'rainfall', 'code' => '0232331RF', 'name' => 'Bandar Kinrara'],
        ['id' => 'rf-2', 'kind' => 'rainfall', 'code' => null,        'name' => 'Kg Melayu Ampang'],
        ['id' => 'rf-3', 'kind' => 'rainfall', 'code' => null,        'name' => 'Desa Pinggiran Putra (F2)'],
        ['id' => 'rf-4', 'kind' => 'rainfall', 'code' => null,        'name' => 'Taman Sri Muda'],
        ['id' => 'wl-9', 'kind' => 'river',    'code' => '0232331RF', 'name' => 'Bandar Kinrara'],
    ];
    $rows = [
        0 => ['code' => '0232331RF', 'name' => 'Anything At All'],
        1 => ['code' => null,        'name' => 'KG. MELAYU AMPANG'],
        2 => ['code' => null,        'name' => 'Sg.Langat di Desa Pinggiran Putra (F2)'],
        3 => ['code' => null,        'name' => 'Taman Sri Mudah'],
    ];
    $m = portalMatch($rows, $stations, 'rainfall');
    $ok('a code beats a name',            $m['hit']['rf-1'] === 0);
    $ok('an equal name joins',            $m['hit']['rf-2'] === 1);
    $ok('a unique suffix joins',          $m['hit']['rf-3'] === 2);
    $ok('a near name never joins',        !isset($m['hit']['rf-4']));
    $ok('a river is not matched here',    !isset($m['hit']['wl-9']));
    $ok('used names every joined row',    $m['used'] === [0 => true, 1 => true, 2 => true]);
    $ok('nothing clashes here',           $m['clash'] === []);

    /* The collision the accounting found: 262 rows match 252 stations, so 10 rows claim a station
       another row already took. The code match wins and the loser is logged. */
    $clashRows = [
        0 => ['code' => '0232331RF', 'name' => 'Somewhere Else'],
        1 => ['code' => null,        'name' => 'Bandar Kinrara'],
    ];
    $c = portalMatch($clashRows, $stations, 'rainfall');
    $ok('the code row wins a collision',  $c['hit']['rf-1'] === 0);
    $ok('the name row is not used',       !isset($c['used'][1]));
    $ok('the collision is logged',        $c['clash'] === [['rf-1', 0, 1]]);

    /* Two gazetteer-style names both ending in one suffix. Neither may join: a suffix that fits two
       candidates identifies nothing, and picking either invents a fact. */
    $twoWay = [
        ['id' => 'rf-5', 'kind' => 'rainfall', 'code' => null, 'name' => 'Kuala Lumpur'],
    ];
    $ambiguous = [
        0 => ['code' => null, 'name' => 'Sg. Klang di Kuala Lumpur'],
        1 => ['code' => null, 'name' => 'Sg. Gombak di Kuala Lumpur'],
    ];
    $a = portalMatch($ambiguous, $twoWay, 'rainfall');
    $ok('an ambiguous suffix joins nothing', $a['hit'] === []);

    /* A code two rows carry identifies neither of them, and the name rule gets its chance instead.
       JAMBATAN S.K.C reached its own row this way once the code stopped outranking it. */
    $dupCode = [
        0 => ['code' => '3813001', 'name' => 'Tanjung Malim'],
        1 => ['code' => '3813001', 'name' => 'Jambatan SKC'],
    ];
    $d = portalMatch($dupCode, [
        ['id' => 'rf-201', 'kind' => 'rainfall', 'code' => '3813001', 'name' => 'JAMBATAN S.K.C'],
    ], 'rainfall');
    $ok('a code on two rows falls to the name', $d['hit']['rf-201'] === 1);

    /* A code two of OUR stations carry identifies neither. BATU 9 took BATU 20's rain this way. */
    $shared = [0 => ['code' => '3118104', 'name' => 'Batu 20']];
    $sh = portalMatch($shared, [
        ['id' => 'rf-230', 'kind' => 'rainfall', 'code' => '3118104', 'name' => 'BATU 9, HULU LANGAT'],
        ['id' => 'rf-236', 'kind' => 'rainfall', 'code' => '3118104', 'name' => 'BATU 20, HULU LANGAT'],
    ], 'rainfall');
    $ok('a code on two of ours joins neither',  $sh['hit'] === []);

    /* One row, two stations, one of them holding the stronger rung. The row is one gauge. */
    $one = [0 => ['code' => 'X1', 'name' => 'Bukit Fraser']];
    $o = portalMatch($one, [
        ['id' => 'rf-212', 'kind' => 'rainfall', 'code' => 'X1',  'name' => 'SOMEWHERE ELSE'],
        ['id' => 'rf-939', 'kind' => 'rainfall', 'code' => null,  'name' => 'Bukit Fraser'],
    ], 'rainfall');
    $ok('one row goes to the stronger claim',   $o['hit'] === ['rf-212' => 0]);

    /* Two equal claims on one row identify neither, and the row stays unclaimed. */
    $tie = [0 => ['code' => null, 'name' => 'Jenderam Hulu']];
    $t = portalMatch($tie, [
        ['id' => 'rf-260', 'kind' => 'rainfall', 'code' => null, 'name' => 'Jenderam Hulu'],
        ['id' => 'rf-832', 'kind' => 'rainfall', 'code' => null, 'name' => 'Jenderam Hulu'],
    ], 'rainfall');
    $ok('two equal claims identify neither',    $t['hit'] === []);

    echo "\ngazPlace():\n";
    $gaz = [
        ['name' => 'Sg.Langat di Desa Pinggiran Putra (F2)', 'lat' => 3.0, 'lng' => 101.5,
         'district' => 'Sepang', 'state' => 'Selangor'],
        ['name' => 'Bandar Kinrara',      'lat' => 3.05, 'lng' => 101.63,
         'district' => 'Petaling', 'state' => 'Selangor'],
        ['name' => 'Sg. Klang di Ampang', 'lat' => 3.15, 'lng' => 101.75,
         'district' => 'Kuala Lumpur', 'state' => 'Wilayah Persekutuan Kuala Lumpur'],
        ['name' => 'Sg. Gombak di Ampang','lat' => 3.20, 'lng' => 101.72,
         'district' => 'Gombak', 'state' => 'Selangor'],
    ];
    $ok('an equal name places',
        gazPlace('Bandar Kinrara', $gaz)['lat'] === 3.05);
    $ok('the district comes with it',
        gazPlace('Bandar Kinrara', $gaz)['district'] === 'Petaling');
    $ok('a unique suffix places',
        gazPlace('Desa Pinggiran Putra (F2)', $gaz)['lat'] === 3.0);
    /* Two gazetteer names end with `Ampang`. A suffix that fits two identifies neither, and picking
       one puts a pin on a river it does not belong to. */
    $ok('an ambiguous suffix places nothing', gazPlace('Ampang', $gaz) === null);
    $ok('an unknown name places nothing',     gazPlace('Nowhere At All', $gaz) === null);
    $ok('an empty gazetteer places nothing',  gazPlace('Bandar Kinrara', []) === null);
    $ok('an empty name places nothing',       gazPlace('', $gaz) === null);
    $keyed = array_map(fn($g) => $g + ['key' => portalKey($g['name'])], $gaz);
    $ok('a gazetteer with its keys answers the same',
        gazPlace('Desa Pinggiran Putra (F2)', $keyed) === gazPlace('Desa Pinggiran Putra (F2)', $gaz)
        && gazPlace('Ampang', $keyed) === null);

    echo "\ngazCorroborated():\n";
    // A fabricated district: three known points with median (3.00, 101.50).
    $near = [[3.00, 101.50], [3.01, 101.51], [2.99, 101.49]];
    $ok('a placement 60 km from the district refuses',
        gazCorroborated(3.541, 101.50, $near) === false);
    $ok('the same placement 10 km away passes',
        gazCorroborated(3.0901, 101.50, $near) === true);
    $ok('under 3 known stations passes, nothing to check against',
        gazCorroborated(9.0, 99.0, [[3.0, 101.5], [3.01, 101.51]]) === true);
    $ok('no known stations passes',
        gazCorroborated(9.0, 99.0, []) === true);

    echo "\nposDupe():\n";
    $have = [['kind' => 'river', 'lat' => 3.000, 'lng' => 101.500]];
    $ok('the same point, same kind, is a duplicate',
        posDupe($have, 'river', 3.000, 101.500) === true);
    $ok('0.001 degrees away is still a duplicate (about 110 m here)',
        posDupe($have, 'river', 3.001, 101.500) === true);
    $ok('0.003 degrees away is not (about 330 m)',
        posDupe($have, 'river', 3.003, 101.500) === false);
    $ok('the same point, a different kind, is not a duplicate',
        posDupe($have, 'rainfall', 3.000, 101.500) === false);
    $ok('an empty station list has nothing to duplicate',
        posDupe([], 'river', 3.000, 101.500) === false);

    echo "\ngazParse():\n";
    // The Johor row carries Sg. Paya Dato's real coordinate, genuinely outside BOX rather than a
    // stand-in — before the BOX check this function did not filter by state at all, which is what
    // that row used to demonstrate. It still demonstrates gazParse() reading state text as-is. It
    // is now also outside the box, which is the row this fixture uses to prove that check works on
    // a real place and not only on the -9999 sentinel.
    $gazJson = '[{"loc":[3.1,101.6],"title":"Sg. Klang di Kuala Lumpur, Kuala Lumpur, Wilayah Persekutuan Kuala Lumpur"},'
             . '{"loc":[2.38,103.87],"title":"Sg. Paya Dato, Mersing, Johor"},'
             . '{"loc":[3.0,101.5],"title":"Desa Pinggiran Putra (F2), Sepang, Selangor"},'
             . '{"loc":[0,0],"title":"Broken, Nowhere, Selangor"},'
             . '{"loc":[-9999,-9999],"title":"Sentinel, Nowhere, Selangor"}]';
    $g = gazParse($gazJson);
    $ok('every row inside the coverage box is read', count($g) === 2);
    $ok('the name is the first part',   $g[0]['name'] === 'Sg. Klang di Kuala Lumpur');
    $ok('the state is the last part',   $g[0]['state'] === 'Wilayah Persekutuan Kuala Lumpur');
    $ok('the district is the middle',   $g[0]['district'] === 'Kuala Lumpur');
    $ok('a zero coordinate is dropped', count(array_filter($g, fn($r) => $r['name'] === 'Broken')) === 0);
    $ok('a real place outside the coverage box is dropped',
        count(array_filter($g, fn($r) => $r['state'] === 'Johor')) === 0);
    $ok('the -9999 sentinel is truthy but still outside the box, and dropped',
        count(array_filter($g, fn($r) => $r['name'] === 'Sentinel')) === 0);
    $ok('bad json yields nothing',      gazParse('not json') === []);
    $ok('an empty body yields nothing', gazParse('') === []);

    echo "\ngazWanted():\n";
    $names = ['Bandar Kinrara', 'Bandar Utama', 'Kg Melayu Ampang', 'Sri Muda', 'sri kembangan'];
    $ok('three characters, lower case, distinct',
        gazWanted($names, [], 99) === ['ban', 'kgm', 'sri']);
    $ok('a short name is skipped',      gazWanted(['ab'], [], 99) === []);
    $ok('the cap is honoured',          count(gazWanted($names, [], 2)) === 2);
    $ok('a done prefix is not asked again', gazWanted($names, ['ban' => 1], 99) === ['kgm', 'sri']);
    $ok('a finished set asks for none',
        gazWanted($names, ['ban' => 1, 'kgm' => 1, 'sri' => 1], 99) === []);

    echo "\nseriesParse():\n";
    /* Field names measured against the live endpoint on 2026-08-15 (three stations, up to 8 days
       each), not guessed: `date_time`, no seconds, not `tarikh`. `clean_rainfall`, not `raw`.
       There is no single rolling-total field — `cum_hourly` and `cum_daily` stand in for it, and
       neither is the one to sum. See seriesParse()'s own comment in sources.php for the
       measurement that tells them apart. */
    $sJson = '[{"station_name":"X","date_time":"14/08/2026 10:00","clean_rainfall":2.5,"cum_hourly":2.5,"cum_daily":2.5,"tot_daily":0},'
           . '{"station_name":"X","date_time":"14/08/2026 10:05","clean_rainfall":0,"cum_hourly":2.5,"cum_daily":2.5,"tot_daily":0},'
           . '{"station_name":"X","date_time":"14/08/2026 10:10","clean_rainfall":1,"cum_hourly":3.5,"cum_daily":3.5,"tot_daily":0}]';
    $sr = seriesParse($sJson);
    $ok('every record is read',        count($sr) === 3);
    $ok('the stamp becomes unix',      $sr[0][0] === strtotime('2026-08-14 10:00:00 +0800'));
    /* clean_rainfall, never cum_hourly. Measured on Sg. Selangor di Teluk Penyamun Jeti (F2): a
       burst from 09:25 to 09:50 pushed cum_hourly and cum_daily to the same 111.5 together, then a
       gap to 10:50 reset cum_hourly to that bucket alone (0.5) while cum_daily kept the running
       112.0. cum_hourly is a rolling window, and summing a rolling window counts the same rain
       many times over. clean_rainfall summed across one calendar day reproduced cum_daily's own
       end-of-day figure on all 8 days measured, on 3 stations, to the last decimal. */
    $ok('the value is clean_rainfall', $sr[0][1] === 2.5);
    $ok('a zero bucket is kept',       $sr[1][1] === 0.0);
    $ok('the series is ascending',     $sr[0][0] < $sr[1][0] && $sr[1][0] < $sr[2][0]);
    $ok('bad json yields nothing',     seriesParse('not json') === []);
    $ok('an empty body yields nothing', seriesParse('') === []);
    /* strtotime() reads a slash-separated date as American m/d/y, so a day past 12 fails outright
       and a day at or under 12 only looks right by accident — "08/08/2026" cannot be told from
       August the 8th. seriesParse() has to use DateTime::createFromFormat() instead, the same rule
       myTime() already states for the other two scraped feeds. */
    $ok('a day past 12 still parses',
        seriesParse('[{"date_time":"20/08/2026 09:15","clean_rainfall":1}]')[0][0]
        === strtotime('2026-08-20 09:15:00 +0800'));
    /* This host's two sibling HTML feeds use -9999 as their no-reading sentinel (numOrNull()
       exists for exactly that), so a sentinel here is a real possibility rather than a
       hypothetical one. Rain over five minutes cannot be negative, so any negative bucket is a
       fault and is dropped rather than summed — see seedRebase() for why a dropped bucket, and
       not a clamped one, is what keeps the running total non-decreasing. */
    $ok('a sentinel bucket is dropped', seriesParse(
        '[{"date_time":"14/08/2026 10:00","clean_rainfall":-9999},'
      . '{"date_time":"14/08/2026 10:05","clean_rainfall":1}]'
    ) === [[strtotime('2026-08-14 10:05:00 +0800'), 1.0]]);
    $ok('an ordinary negative bucket is dropped too', seriesParse(
        '[{"date_time":"14/08/2026 10:00","clean_rainfall":-0.5},'
      . '{"date_time":"14/08/2026 10:05","clean_rainfall":1}]'
    ) === [[strtotime('2026-08-14 10:05:00 +0800'), 1.0]]);

    echo "\nseedRebase():\n";
    // No element may be lower than the one before it — the task's central claim, asserted
    // directly rather than left to a paragraph.
    $nondec = function (array $r): bool {
        for ($i = 1; $i < count($r); $i++) if ($r[$i][1] < $r[$i - 1][1] - 0.0001) return false;
        return true;
    };

    // No live sample at all: nothing to join to, so the seed runs from zero — portalOdo()'s own
    // starting rule for a station with no total yet.
    $rbA = seedRebase([[100, 2.0], [200, 3.0], [300, 1.0]], null);
    $ok('no live sample runs from zero', $rbA === [[100, 2.0], [200, 5.0], [300, 6.0]]);

    // Every bucket at or after the live sample: the live series already owns all of that ground,
    // so nothing is kept.
    $rbB = seedRebase([[500, 2.0], [600, 3.0]], [100, 50.0]);
    $ok('every bucket newer than firstLive keeps nothing', $rbB === []);

    /* R (35.0, the raw sum of the kept buckets) sits ABOVE firstLive's value (20.0), so the
       offset is negative and the early values land below zero. That is harmless — accWindow()
       only ever subtracts two samples, so a constant offset cancels — and the sequence still
       climbs throughout and still ends exactly on firstLive's own value. */
    $rbC = seedRebase([[100, 10.0], [200, 20.0], [300, 5.0]], [400, 20.0]);
    $ok('R above firstLive gives a negative offset',
        $rbC === [[100, -5.0], [200, 15.0], [300, 20.0]]);
    $ok('it still climbs under a negative offset', $nondec($rbC));
    $ok('it still ends exactly on firstLive', end($rbC)[1] === 20.0);

    /* A negative bucket reaching seedRebase() would dip the running sum, and a constant offset
       cannot repair a dip already inside it — only seriesParse() dropping the bucket first can.
       This is the end-to-end case: the same malformed feed that would have produced a real
       backwards step before that fix now produces none. */
    $rbD = seedRebase(seriesParse(
        '[{"date_time":"14/08/2026 10:00","clean_rainfall":10},'
      . '{"date_time":"14/08/2026 10:05","clean_rainfall":-9999},'
      . '{"date_time":"14/08/2026 10:10","clean_rainfall":8}]'
    ), null);
    $ok('a sentinel bucket never produces a backwards step', $nondec($rbD));
    $ok('the dropped bucket contributed nothing to the sum',
        $rbD === [[strtotime('2026-08-14 10:00:00 +0800'), 10.0],
                  [strtotime('2026-08-14 10:10:00 +0800'), 18.0]]);

    // The ordinary case: R (4.5) sits below firstLive's value (42.0), the offset is positive, and
    // the last kept value still lands exactly on firstLive's own value.
    $rbE = seedRebase([[100, 1.0], [200, 2.0], [300, 1.5], [500, 3.0]], [400, 42.0]);
    $ok('the ordinary case ends exactly on firstLive', end($rbE)[1] === 42.0);
    $ok('the ordinary case matches by hand',
        $rbE === [[100, 38.5], [200, 40.5], [300, 42.0]]);
    $ok('the ordinary case climbs throughout', $nondec($rbE));

    echo "\nserveFromCache():\n";
    $ok('a fresh cache is served',                 serveFromCache(10, true, false) === true);
    $ok('a force rebuilds a fresh cache',          serveFromCache(10, true, true) === false);
    $ok('a force that lost the lock is served',    serveFromCache(10, false, true) === true);
    $ok('a stale cache rebuilds',                  serveFromCache(TTL + 1, true, false) === false);
    $ok('a cache at exactly TTL rebuilds',         serveFromCache(TTL, true, false) === false);
    $ok('a stale cache that lost the lock waits',  serveFromCache(TTL + 1, false, false) === true);
    $ok('a forced loser never rebuilds',           serveFromCache(TTL + 1, false, true) === true);

    echo "\npageRow():\n";
    $ok('a page that answered is stored',          pageRow(true, 'new', 'old') === [true, 'new']);
    $ok('a page that failed is stamped, old copy', pageRow(true, '', 'old') === [true, 'old']);
    $ok('a first fetch that failed is stamped',    pageRow(true, '', '') === [true, '']);
    $ok('an unasked page is never stamped',        pageRow(false, '', 'old')[0] === false);

    echo "\npageHasData():\n";
    $ok('a table page is data',          pageHasData('nat-SEL', '<tbody id="waterlevel-data"><tr><td>1</td></tr>') === true);
    // The 320-byte Notis Gangguan the national portal serves under HTTP 200 while it is down.
    $ok('a notice page is not data',     pageHasData('nat-SEL', '<html><title>Notis Gangguan</title></html>') === false);
    $ok('an empty body is not data',     pageHasData('nat-SEL', '') === false);
    $ok('valid JSON is data',            pageHasData('met-warn', '[{"a":1}]') === true);
    $ok('an empty JSON list is data',    pageHasData('met-day', '[]') === true);
    $ok('a notice is not JSON',          pageHasData('met-day', '<html>Notis Gangguan</html>') === false);
    $ok('the nowcast map is data',       pageHasData('met-now', '<script>map.setView([3,101],8)</script>') === true);
    // A quiet nowcast publishes the map and no markers. That is weather, not an outage.
    $ok('a nowcast with no markers is data', pageHasData('met-now', 'map.setView([3,101],8)') === true);
    $ok('a nowcast notice is not data',  pageHasData('met-now', '<html>Notis Gangguan</html>') === false);

    echo "\npageHasData() on the portal pages:\n";
    $ok('a portal page with a row passes',   pageHasData('prf-SEL', '<tbody id="rainfall-data"><tr><td>1</td></tr>') === true);
    $ok('a state with no station passes',    pageHasData('prf-PTJ', '<tbody id="rainfall-data"><tr><td>Tiada data Terkini</td></tr></tbody>') === true);
    $ok('a portal page with no tbody fails', pageHasData('prf-SEL', "<table><tr><th>No.</th></tr></table>") === false);
    $ok('the 404 page fails',                pageHasData('prf-SEL', '<html><title>Not Found</title></html>') === false);
    $ok('an empty body fails',               pageHasData('prf-SEL', '') === false);
    /* The WordPress portal came back about 5 November 2026, so its table is an answer again. Its 404
       page, a Laravel 404 with no tbody, is not. */
    $ok('the WordPress water table passes',  pageHasData('nat-SEL', "<tr class='item'>") === true);
    $ok('the WordPress empty state passes',  pageHasData('nat-PTJ', "<td colspan='18'>No Data</td></table>") === true);
    $ok('the WordPress rainfall table passes', pageHasData('prf-SEL', "<td data-th='No'>1</td>") === true);
    $ok('the portal 404 fails on water',     pageHasData('nat-SEL', '<title>Page not found &#8211; Laman Web Rasmi</title>') === false);
    $ok('the portal 404 fails on rain',      pageHasData('prf-SEL', '<title>Page not found &#8211; Laman Web Rasmi</title>') === false);

    echo "\npageHasData() on the JPS notice feeds:\n";
    $ok('a JPS empty list is data',      pageHasData('jps-rain', '[]') === true);
    $ok('a JPS row set is data',         pageHasData('jps-sea', '[{"Heading_EN":"x"}]') === true);
    // The one that plain json_decode() gets wrong.
    $ok('a raw newline is still data',   pageHasData('jps-sea', "[{\"a\":\"x\ny\"}]") === true);
    $ok('a JPS notice is not data',      pageHasData('jps-flood', '<html>Notis Gangguan</html>') === false);

    echo "\njsonLoose():\n";
    /* --- jsonLoose(): JPS writes raw control characters inside JSON strings --- */
    $ok('valid JSON decodes',            jsonLoose('[{"a":1}]') === [['a' => 1]]);
    $ok('an empty list is an empty list', jsonLoose('[]') === []);
    $ok('a raw newline inside a string',  jsonLoose("[{\"a\":\"x\ny\"}]") === [['a' => "x\ny"]]);
    $ok('a raw tab inside a string',      jsonLoose("[{\"a\":\"x\ty\"}]") === [['a' => "x\ty"]]);
    $ok('a newline outside a string',     jsonLoose("[\n {\"a\":1}\n]") === [['a' => 1]]);
    $ok('an escaped quote survives',      jsonLoose('[{"a":"x\"y"}]') === [['a' => 'x"y']]);
    // A string ending in an escaped backslash. Without the escape tracking the parser reads the
    // closing quote as an opening one and every following newline goes unescaped.
    $ok('a trailing escaped backslash',   jsonLoose('[{"a":"x\\\\"},{"b":2}]') === [['a' => 'x\\'], ['b' => 2]]);
    $ok('an HTML notice is not an array', jsonLoose('<html>Notis Gangguan</html>') === null);
    $ok('an empty body is not an array',  jsonLoose('') === null);
    // The failure this exists for. A null decode and an empty feed look identical to a caller that
    // tests is_array(), which is why the return separates them.
    $ok('a bare scalar is not an array',  jsonLoose('"just a string"') === null);
    // A backslash immediately before a raw control byte. The escape branch used to append
    // the byte untouched, so a recoverable row decoded as null.
    $ok('a control byte after a backslash', jsonLoose("[{\"a\":\"x\\\\\ny\"}]") !== null);

    echo "\nhereNames() / hereParts():\n";
    /* --- hereNames() / hereParts(): a bulletin names six regions and one of them is ours --- */
    $ok('a land row naming Selangor',    hereNames('Heavy rain over Selangor', false) === true);
    $ok('a land row naming nowhere here', hereNames('Heavy rain over Sarawak', false) === false);
    $ok('a marine row naming the straits',
        hereNames('rough seas over the Straits of Melaka', true) === true);
    // The far stretch is CUT before the keep test reads it, so a row naming only the northern
    // straits has nothing left to match. See CLAUDE.md.
    $ok('a marine row naming the far straits',
        hereNames('rough seas over the Northern Straits of Melaka', true) === false);
    $ok('a marine row naming both stretches',
        hereNames('Northern Straits of Melaka and Central Straits of Melaka', true) === true);
    // The straits are open to a marine row only. A land row must name a place.
    $ok('a land row may not use the straits',
        hereNames('rough seas over the Straits of Melaka', false) === false);

    $BULLETIN = "Thunderstorms are expected over Sarawak until noon.\n"
              . "Heavy rain is expected over Selangor until 12:00 PM.\n"
              . "Strong winds are expected over Sabah until noon.";
    $ok('a bulletin keeps only the part naming here',
        hereParts($BULLETIN, false) === 'Heavy rain is expected over Selangor until 12:00 PM.');
    $ok('a bulletin naming nowhere here narrows to nothing',
        hereParts("Thunderstorms over Sarawak.\nStrong winds over Sabah.", false) === '');
    $ok('a single sentence naming here survives whole',
        hereParts('Heavy rain over Kuala Lumpur.', false) === 'Heavy rain over Kuala Lumpur.');
    $ok('two parts naming here both survive',
        hereParts("Rain over Selangor.\nWind over Putrajaya.", false)
        === 'Rain over Selangor. Wind over Putrajaya.');
    // A sentence split must not fire on a decimal or an abbreviation mid-sentence.
    $ok('a sentence splits on the period and the newline alone',
        hereParts('Waves reach 4.5 metres over Selangor.', false)
        === 'Waves reach 4.5 metres over Selangor.');
    $ok('a split never fires after a one-letter abbreviation',
        hereParts('Rain over Selangor • N. Sembilan • W.P. Putrajaya until 9:00 PM.', false)
        === 'Rain over Selangor • N. Sembilan • W.P. Putrajaya until 9:00 PM.');

    /* metWarnings() must keep every row it kept before. A row qualifying on its Malay half alone
       narrows to nothing in English, and the whole English text stands. */
    $MY = json_encode([[
        'heading_en' => 'Warning on Thunderstorms',
        'text_en'    => 'Thunderstorms are expected until noon.',
        'text_bm'    => 'Ribut petir dijangka di negeri Selangor sehingga tengah hari.',
        'valid_from' => date('Y-m-d\TH:i:s', time() - 60),
        'valid_to'   => date('Y-m-d\TH:i:s', time() + 3600),
    ]]);
    $r = metWarnings($MY, time());
    $ok('a row qualifying on Malay text is kept',  count($r) === 1);
    $ok('and it shows its whole English text',
        ($r[0]['text'] ?? '') === 'Thunderstorms are expected until noon.');
    $ok('metWarnings stamps kind and src',
        ($r[0]['kind'] ?? '') === 'weather' && ($r[0]['src'] ?? '') === 'met');
    $ok('a land storm links to the MET thunderstorm bulletin', ($r[0]['link'] ?? '') === WARN_LINK_STORM);

    echo "\nnoticeOf():\n";
    $ok('the notice page returns its id',  noticeOf('<html><title> Notis Gangguan </title><body></body></html>') === 'publicinfobanjir');
    $ok('a real table is not a notice',    noticeOf("<table><tr class='item'><td>1</td></tr></table>") === null);
    $ok('an empty body is not a notice',   noticeOf('') === null);
    // The match is on the title, not on the body. A table that happens to print the words in a cell
    // is still a table, and treating it as an outage would take a working feed off the map.
    $ok('the words in body text do not match', noticeOf('<html><title>Aras Air</title><body>Notis Gangguan</body></html>') === null);
    $ok('case and spacing do not matter',  noticeOf('<TITLE>notis   gangguan</TITLE>') === 'publicinfobanjir');

    echo "\nnoticeRow():\n";
    /* The first two are the whole point of the memory. Two rebuilds in three refetch no page, and on
       those the banner has to stand on what the last fetch found. */
    $ok('an unasked page keeps the memory',   noticeRow(false, 'publicinfobanjir') === 'keep');
    $ok('an unasked clean page keeps it too', noticeRow(false, null) === 'keep');
    $ok('a fetched notice is remembered',     noticeRow(true, 'publicinfobanjir') === 'set');
    $ok('a fetched page with no notice ends it', noticeRow(true, null) === 'clear');

    echo "\nplaceQuery():\n";
    $ok('a plain query normalizes',    placeQuery('Bandar Utama') === 'bandar utama');
    $ok('runs of space collapse',      placeQuery("  kg.   sg   lui \n") === 'kg. sg lui');
    $ok('one character is refused',    placeQuery('a') === null);
    $ok('two characters are allowed',  placeQuery('pj') === 'pj');
    $ok('whitespace only is refused',  placeQuery("   \t ") === null);
    $ok('80 characters are allowed',   placeQuery(str_repeat('a', 80)) === str_repeat('a', 80));
    $ok('81 characters are refused',   placeQuery(str_repeat('a', 81)) === null);

    echo "\nplaceParam():\n";
    $ok('a plain string passes through',  placeParam('kg lui') === 'kg lui');
    // ?place[]=x makes $_GET['place'] an array. (string) on that is a silent-looking "Array" that
    // would clear placeQuery()'s length check; placeParam() must refuse it outright instead.
    $ok('an array becomes empty string',  placeParam(['x']) === '');
    $ok('null becomes empty string',      placeParam(null) === '');
    $ok('empty string stays refused',     placeQuery(placeParam([])) === null);

    /* The bug is not the return value — the accidental path already returns null. It is that the
       call *emits* a deprecation, and `?place=` sets Content-Type: application/json first. One
       notice ahead of the body gives the client a parse error, so this counts diagnostics, not
       answers. An error handler rather than ob_start(): buffering sees the notice only while
       display_errors is on, so that check would pass on a box configured otherwise. */
    $notices = 0;
    set_error_handler(function ($no) use (&$notices) { $notices++; return true; });
    $bad = placeQuery("bandar \xB1\x31 utama");
    restore_error_handler();
    $ok('invalid UTF-8 is refused',       $bad === null);
    $ok('invalid UTF-8 raises no notice', $notices === 0);

    /* The place lookup reuses forceAllowed(): same arithmetic on the same two integers, with its
       own stamp file and window. A second copy is a second thing to get wrong. */
    echo "\nplace rate limit:\n";
    $ok('a lookup one second later is allowed',
        forceAllowed($now, $now - 1, PLACE_EVERY)[0] === true);
    $ok('a second lookup in one second is refused',
        forceAllowed($now, $now, PLACE_EVERY)[0] === false);

    /* sirenBacked() decides whether a sounding siren is believed, and a wrong answer is silent both
       ways: too strict and a real evacuation alarm never reaches the panel, too loose and the app
       bar sits red for days on a stuck relay. The siren coordinate is real: SIREN PEKAN BANTING.
       Its only real river is 4.26 km off, past SIREN_KM, so the test river stands 1.0 km off. */
    echo "\nsirenBacked():\n";
    [$slat, $slng] = [2.811543, 101.508659];        // SIREN PEKAN BANTING
    $near = [1.68, 2.7];                            // KG. SG. MANGGIS: level, Amaran mark
    $ok('no rivers in reach is unknown, not refused',
        sirenBacked($slat, $slng, []) === null);
    $ok('a river 1.0 km off below Amaran refuses',
        sirenBacked($slat, $slng, [[2.818, 101.515,0]]) === false);
    $ok('the same river at Amaran backs it',
        sirenBacked($slat, $slng, [[2.818, 101.515,2]]) === true);
    $ok('Bahaya backs it too',
        sirenBacked($slat, $slng, [[2.818, 101.515,3]]) === true);
    // Status 1 is Siaga, one mark below the level JPS says makes a siren sound.
    $ok('Siaga alone does not back it',
        sirenBacked($slat, $slng, [[2.818, 101.515,1]]) === false);
    $ok('a flat Siaga river does not back it',
        sirenBacked($slat, $slng, [[2.818, 101.515,1, 0.02]]) === false);
    // The water can reach Amaran before the next river reading says so.
    $ok('a Siaga river climbing past RISE_FLOOR backs it',
        sirenBacked($slat, $slng, [[2.818, 101.515,1, 0.15]]) === true);
    $ok('a climbing river under Siaga does not',
        sirenBacked($slat, $slng, [[2.818, 101.515,0, 0.5]]) === false);
    $ok('one river up among quiet ones backs it',
        sirenBacked($slat, $slng, [[2.818, 101.515,0], [2.80, 101.50, 3]]) === true);
    // A flooding river on the other side of the state says nothing about this siren.
    $ok('a river past SIREN_KM is not asked',
        sirenBacked($slat, $slng, [[3.20, 101.70, 3]]) === null);
    // The real river, 4.26 km off on 2026-11-10. Too far to speak for this siren.
    $ok('a quiet river 4.3 km off is not asked',
        sirenBacked($slat, $slng, [[2.849, 101.531, 0]]) === null);
    $ok('a far flood cannot back a near refusal',
        sirenBacked($slat, $slng, [[2.818, 101.515,0], [3.20, 101.70, 3]]) === false);

    /* camFix() overrides a coordinate the feed publishes, which is the one thing in this file that
       makes the map disagree with its source on purpose. Both directions have to hold: it must move
       a camera JPS has in the wrong state, and it must get out of the way the moment JPS is right.
       The numbers are the real ones — camera 1279 is Kolam Sg Kayu Ara, published in Sepang. */
    echo "\ncamFix():\n";
    [$plat, $plng] = [2.8272222, 101.6567808];      // what the feed publishes for 1279
    [$tlat, $tlng] = CAM_FIX[1279];                 // where Kayu Ara is
    $ok('a shuffled camera is moved to the corrected point',
        camFix('camera', 1279, $plat, $plng) === [$tlat, $tlng]);
    $ok('a camera not in the table is left alone',
        camFix('camera', 1269, $plat, $plng) === [$plat, $plng]);
    // The table is keyed by camera id, and every kind has its own id space — siren 1279 is a siren.
    $ok('another kind sharing the id is left alone',
        camFix('siren', 1279, $plat, $plng) === [$plat, $plng]);
    $ok('the table retires itself once the feed agrees',
        camFix('camera', 1279, $tlat, $tlng) === [$tlat, $tlng]);
    // Just inside CAM_FIX_KM: close enough that JPS is describing the same place, so the feed wins.
    $ok('a small disagreement defers to the feed',
        camFix('camera', 1279, $tlat + 0.01, $tlng) === [$tlat + 0.01, $tlng]);
    $ok('a large disagreement does not',
        camFix('camera', 1279, $tlat + 0.05, $tlng) === [$tlat, $tlng]);
    // Every entry must be inside the coverage box, or a typo would park a camera in another country.
    foreach (CAM_FIX as $id => [$flat, $flng]) {
        $ok("camera $id lands inside the coverage box",
            $flat >= BOX[3] && $flat <= BOX[1] && $flng >= BOX[0] && $flng <= BOX[2]);
    }

    /* The nowcast page bakes its data into L.marker() calls, so the parser is the only contract we
       have with it. A wording change must drop the marker, not read as clear weather — that is what
       the -1 rung is for, and what makes met.parsed fall when MET moves something. */
    echo "\nmetRung():\n";
    $ok('tiada hujan is clear',        metRung('Tiada Hujan') === 0);
    $ok('hujan is rain',               metRung('Hujan') === 1);
    $ok('hujan lebat is heavy',        metRung('Hujan Lebat') === 2);
    $ok('case does not matter',        metRung('  tiada   hujan ') === 0);
    $ok('the parser refuses an unknown word',  metRung('Ribut Petir') === -1);

    echo "\nmetClock():\n";
    $ok('an afternoon time converts',  metClock('03:10 PM') === '15:10');
    $ok('a morning time converts',     metClock('09:40 AM') === '09:40');
    $ok('noon converts',               metClock('12:10 PM') === '12:10');
    $ok('midnight converts',           metClock('12:40 AM') === '00:40');
    $ok('the parser refuses rubbish',  metClock('later') === null);

    echo "\nmetPoints():\n";
    $mk = fn(string $name, string $now, array $six) =>
        "lov[1] = L.marker([3.10220, 101.64480], {icon: cerahIcon}).addTo(mymap).bindPopup('"
        . "<span class=\"font-bold\">$name</span><br /><br /><span class=\"cuaca\">Sekarang: $now</span>"
        . "<br /><br /><span class=\"cuaca2\">Ramalan pada: <br />"
        . implode('', array_map(
            fn($v, $i) => '<span class="cuaca2">' . sprintf('%02d:10 PM', 3 + $i) . ": $v</span><br />",
            $six, array_keys($six)))
        . "<br /> <small>Tarikh kemaskini : 11/08/2026 02:40 PM</small>');";

    $one = metPoints($mk('Petaling Jaya', 'Tiada Hujan',
        ['Hujan', 'Hujan', 'Hujan Lebat', 'Tiada Hujan', 'Tiada Hujan', 'Tiada Hujan']));
    $ok('one marker parses',        count($one) === 1);
    $ok('the name comes through',   ($one[0]['name'] ?? '') === 'Petaling Jaya');
    $ok('the coordinate parses',    abs(($one[0]['lat'] ?? 0) - 3.1022) < 1e-6);
    $ok('seven rungs come out',     count($one[0]['rungs'] ?? []) === 7);
    $ok('now carries the first rung',  ($one[0]['rungs'][0] ?? -9) === 0);
    $ok('the parser reads heavy rain',   ($one[0]['rungs'][3] ?? -9) === 2);
    $ok('the parser reads 24 hour clocks',  ($one[0]['clocks'][1] ?? '') === '15:10');
    $ok('now carries no clock',     array_key_exists(0, $one[0]['clocks'] ?? [])
                                    && $one[0]['clocks'][0] === null);
    $ok('the stamp is a unix time', ($one[0]['stamp'] ?? 0) > 1000000000);

    /* A marker MET words differently must vanish, so the counter falls and somebody looks. */
    $bad = metPoints($mk('Nowhere', 'Ribut Petir',
        ['Hujan', 'Hujan', 'Hujan', 'Hujan', 'Hujan', 'Hujan']));
    $ok('an unreadable rung drops the marker', $bad === []);
    $ok('an empty page parses to nothing',     metPoints('') === []);

    /* The card sentence reads its two facts from the span. This is the one piece of logic here that
       can go quietly wrong. It runs first-to-last, not first-unbroken-run: 17 of 137 wet markers on
       one live page held the worst rung in more than one block, and reporting only the first block
       hides a return of the rain. */
    echo "\nmetSpan():\n";
    $ck = [null, '15:10', '15:40', '16:10', '16:40', '17:10', '17:40'];

    $ok('all clear says nothing',
        metSpan([0, 0, 0, 0, 0, 0, 0], $ck) === null);

    $a = metSpan([0, 0, 0, 2, 2, 0, 0], $ck);
    $ok('a later block reports its start',   $a['from'] === '16:10');
    $ok('and the first dry step after it',   $a['to'] === '17:10');
    $ok('and remains closed',                $a['open'] === false);
    $ok('and carries the worst rung',        $a['rung'] === 2);
    $ok('and the rung now',                  $a['now'] === 0);
    $ok('and the rung one hour out',         $a['hr1'] === 0);

    $b = metSpan([2, 2, 0, 0, 0, 0, 0], $ck);
    $ok('rain now carries no start',         $b['from'] === null);
    $ok('and ends at the first dry step',    $b['to'] === '15:40');

    $c = metSpan([2, 2, 2, 2, 2, 2, 2], $ck);
    $ok('rain to the last step remains open',  $c['open'] === true);
    $ok('and reports the final clock',       $c['to'] === '17:40');
    $ok('and still carries no start',        $c['from'] === null);

    /* The broken pattern. Rain at 16:10, dry at 16:40, raining again and still raining at the end. */
    $d = metSpan([0, 0, 0, 1, 0, 1, 1], $ck);
    $ok('a broken block spans first to last', $d['from'] === '16:10');
    $ok('and stays open past the window',     $d['open'] === true);
    $ok('and reports the final clock',        $d['to'] === '17:40');

    /* hr1 is step index 2, which is one hour out, and it is its own column on the card. */
    $e = metSpan([0, 0, 1, 2, 2, 0, 0], $ck);
    $ok('hr1 reads step index 2',            $e['hr1'] === 1);
    $ok('and does not change the worst rung', $e['rung'] === 2);

    /* The forecast call answers for three tiers of place. Only the district tier joins to a station,
       because api.php already normalizes `district`. A state row named "Selangor" otherwise
       overwrites a district of the same name on a day from another feed. */
    echo "\nmetDaily():\n";
    $rows = json_encode([
        ['location' => ['location_id' => 'Ds057', 'location_name' => 'Petaling'],
         'min_temp' => 24, 'max_temp' => 34],
        ['location' => ['location_id' => 'St008', 'location_name' => 'Selangor'],
         'min_temp' => 20, 'max_temp' => 40],
        ['location' => ['location_id' => 'Tn066', 'location_name' => 'Pelabuhan Klang'],
         'min_temp' => 21, 'max_temp' => 41],
        ['location' => ['location_id' => 'Ds058', 'location_name' => 'Kuala Lumpur'],
         'min_temp' => 25, 'max_temp' => 33],
    ]);
    $day = metDaily($rows);
    $ok('the parser keeps district rows',   isset($day['petaling']));
    $ok('the key comes back lowercase',     ($day['petaling']['tmax'] ?? 0) === 34);
    $ok('the minimum comes through',        ($day['petaling']['tmin'] ?? 0) === 24);
    $ok('the parser keeps a second district', ($day['kuala lumpur']['tmax'] ?? 0) === 33);
    $ok('the parser drops state rows',      !isset($day['selangor']));
    $ok('the parser drops town rows',       !isset($day['pelabuhan klang']));
    $ok('two districts come back in all',   count($day) === 2);
    /* **THE ROW CARRIES THE TWO TEMPERATURES AND NOTHING ELSE.** Ten assertions here scored a `sky`
       word read out of `summary_forecast`, and the repository owner cut that word on 2026-08-25.
       This one holds the deletion: a `summary_forecast` naming a thunderstorm must add no field.
       See metDaily() in sources.php for why the word went. */
    $none = metDaily(json_encode([[
        'location' => ['location_id' => 'Ds057', 'location_name' => 'Petaling'],
        'min_temp' => 24, 'max_temp' => 34,
        'summary_forecast' => 'Ribut petir di beberapa tempat']]))['petaling'] ?? [];
    $ok('a summary adds no field to the row', array_keys($none) === ['tmin', 'tmax']);
    $ok('rubbish parses to nothing',        metDaily('not json') === []);
    $ok('an empty body parses to nothing',  metDaily('') === []);

    /* The radius is the whole claim. A point inside it speaks for the station, a point outside it
       says nothing at all, and no station takes a value from a point it cannot reach. */
    echo "\nmetNearest():\n";
    $pts = [
        ['name' => 'Shah Alam',   'lat' => 3.0719, 'lng' => 101.5170],
        ['name' => 'Kuala Lumpur','lat' => 3.1593, 'lng' => 101.7114],
    ];
    // TAMAN SRI MUDA, 3.037984 / 101.534493 — about 4 km from Shah Alam.
    $near = metNearest(3.037984, 101.534493, $pts);
    $ok('the nearer point wins',       ($near[0]['name'] ?? '') === 'Shah Alam');
    $ok('the distance comes back',     $near[1] > 3.0 && $near[1] < 5.0);

    // F.D.C SEKINCHAN, 3.5 / 101.1 — far outside MET_KM of either point.
    $ok('a point out of reach gets nothing', metNearest(3.5, 101.1, $pts) === null);
    $ok('an empty list gets nothing',        metNearest(3.0379, 101.5344, []) === null);

    /* The warning feed publishes no location at all. This test dates from one live fetch. Every
       live row that day named waters near Phuket and Samui: real weather, and useless on this
       map. So the kind filter works as an exclude list. An include list drops a warning MET
       rewords. A dropped flood warning is the one failure this test must catch. */
    echo "\nmetWarnings():\n";
    $wnow = 1786400000;
    $row = fn(string $title, string $text, int $from, int $to) => [
        'warning_issue' => ['title_en' => $title, 'issued' => ''],
        'valid_from' => date('Y-m-d\TH:i:s', $from),
        'valid_to'   => date('Y-m-d\TH:i:s', $to),
        'heading_en' => $title, 'text_en' => $text,
    ];
    $rain = $row('Thunderstorms Warning', 'Thunderstorms over Selangor', $wnow - 60, $wnow + 3600);
    $sea  = $row('Third Category Warning on Strong Winds and Rough Seas',
                 'Waves over the waters of Phuket', $wnow - 60, $wnow + 3600);
    $old  = $row('Thunderstorms Warning', 'Yesterday', $wnow - 7200, $wnow - 3600);
    $soon = $row('Thunderstorms Warning', 'Tomorrow', $wnow + 3600, $wnow + 7200);

    $w = metWarnings(json_encode([$rain, $sea, $old, $soon]), $wnow);
    $ok('a live rain warning survives',    count($w) === 1);
    $ok('and it carries its text',         ($w[0]['text'] ?? '') === 'Thunderstorms over Selangor');
    $ok('the parser drops a far sea warning', !array_filter($w, fn($x) => str_contains($x['text'], 'Phuket')));
    $ok('the parser drops an expired row', !array_filter($w, fn($x) => $x['text'] === 'Yesterday'));
    $ok('the parser drops a future row',   !array_filter($w, fn($x) => $x['text'] === 'Tomorrow'));

    /* The Straits of Melaka is the Selangor coast. Port Klang stands on it, so a marine warning
       naming those straits stays, and one naming only distant water drops.
       These four assertions replace two that asserted the opposite. They used
       "Northern Straits of Melaka and Samui" as the row that belongs here, and it does not: that
       water is off Kedah, Penang and Thailand, about 300 km from Port Klang. The straits run about
       800 km, so the name alone does not place a row on our stretch of them. The bug was written
       into the test that was meant to catch it, which is why the far case now has a test of its
       own in both languages. */
    $near = $row('Third Category Warning on Strong Winds and Rough Seas',
                 'Waves over the waters of Straits of Melaka', $wnow - 60, $wnow + 3600);
    $far  = $row('Third Category Warning on Strong Winds and Rough Seas',
                 'Waves over the waters of Northern Straits of Melaka and Samui',
                 $wnow - 60, $wnow + 3600);
    $nearBm = $row('Amaran Angin Kencang dan Laut Bergelora', '', $wnow - 60, $wnow + 3600);
    $nearBm['text_bm'] = 'Ombak di perairan Selat Melaka';
    $farBm  = $row('Amaran Angin Kencang dan Laut Bergelora', '', $wnow - 60, $wnow + 3600);
    $farBm['text_bm'] = 'Ombak di perairan Utara Selat Melaka';

    /* Both stretches at once. Cutting the far name out rather than testing for it is what keeps
       this row: the central mention still answers after the northern one is gone. */
    $both = $row('Third Category Warning on Strong Winds and Rough Seas',
                 'Waves over the waters of Northern Straits of Melaka and Central Straits of Melaka',
                 $wnow - 60, $wnow + 3600);

    /* MET files a storm over water as "Warning on Thunderstorms", the same words it uses over
       land, so the heading cannot say which it is. The text can: it names the waters. */
    $wet = $row('Warning on Thunderstorms',
                'Thunderstorms over the waters of Selangor', $wnow - 60, $wnow + 3600);

    $ok('a Straits of Melaka sea warning stays',
        count(metWarnings(json_encode([$near]), $wnow)) === 1);
    $ok('the Malay wording matches too',
        count(metWarnings(json_encode([$nearBm]), $wnow)) === 1);
    $ok('the northern straits are not our straits',
        metWarnings(json_encode([$far]), $wnow) === []);
    $ok('the Malay northern wording drops too',
        metWarnings(json_encode([$farBm]), $wnow) === []);
    $ok('a row naming both stretches stays',
        count(metWarnings(json_encode([$both]), $wnow)) === 1);
    $ok('a storm over our waters is not judged as land',
        count(metWarnings(json_encode([$wet]), $wnow)) === 1);
    $ok('and it links to the marine bulletin',
        (metWarnings(json_encode([$wet]), $wnow)[0]['link'] ?? '') === WARN_LINK_SEA);
    $ok('a sea warning for other waters still drops',
        metWarnings(json_encode([$sea]), $wnow) === []);

    /* The row's own heading, never the bulletin it arrived in. One bulletin carries rows of
       different severities: five rows of one live sample all read "Third Category Warning on
       Strong Winds and Rough Seas" while their own headings read Third Category, Second Category,
       First Category, and twice a thunderstorm warning. Printing the bulletin title states a
       severity MET did not give this row. */
    $mixed = $row('Bulletin title', 'Thunderstorms over Selangor', $wnow - 60, $wnow + 3600);
    $mixed['heading_en'] = 'Warning on Strong Wind and Rough Seas (First Category)';
    $ok('the row heading wins over the bulletin title',
        metWarnings(json_encode([$mixed]), $wnow)[0]['title']
            === 'Warning on Strong Wind and Rough Seas (First Category)');

    /* A row with no heading still needs a name, so the bulletin title is the fallback. */
    $noHead = $row('Bulletin title', 'Thunderstorms over Selangor', $wnow - 60, $wnow + 3600);
    $noHead['heading_en'] = '';
    $ok('the bulletin title is the fallback',
        metWarnings(json_encode([$noHead]), $wnow)[0]['title'] === 'Bulletin title');

    /* `fresh` gates the ticker and nothing else. A warning stays listed for its whole validity and
       stops interrupting after WARN_FRESH. Both halves need a test: one wrong edit either drops a
       live warning from the panel, or leaves a three-day advisory scrolling for three days. */
    $new = $row('Thunderstorms Warning', 'Storms over Selangor', $wnow - 60, $wnow + 86400);
    $old2 = $row('Thunderstorms Warning', 'Storms over Selangor',
                 $wnow - WARN_FRESH - 60, $wnow + 86400);
    $ok('a new warning is fresh',        metWarnings(json_encode([$new]),  $wnow)[0]['fresh'] === true);
    $ok('an old warning is still listed', count(metWarnings(json_encode([$old2]), $wnow)) === 1);
    $ok('an old warning stops being fresh',
        metWarnings(json_encode([$old2]), $wnow)[0]['fresh'] === false);
    $ok('fresh is measured from validity, not from now',
        metWarnings(json_encode([$row('Thunderstorms Warning', 'Storms over Selangor',
            $wnow - WARN_FRESH + 600, $wnow + 86400)]), $wnow)[0]['fresh'] === true);

    $dupe = metWarnings(json_encode([$rain, $rain, $rain]), $wnow);
    $ok('three identical rows collapse to one', count($dupe) === 1);

    $none = $row('No Advisory', '', $wnow, $wnow);
    $none['valid_from'] = '';
    $none['valid_to']   = '';
    $ok('a row with no validity drops',      metWarnings(json_encode([$none]), $wnow) === []);
    $ok('rubbish parses to nothing',         metWarnings('not json', $wnow) === []);
    $ok('an empty body parses to nothing',   metWarnings('', $wnow) === []);

    /* A kind MET has not published before must still show, so long as it names somewhere here.
       The kind is not on any list. The place is what admits it. */
    $odd = $row('Flash Flood Warning', 'Flooding expected in Klang, Selangor', $wnow - 60, $wnow + 3600);
    $ok('an unknown kind still shows', count(metWarnings(json_encode([$odd]), $wnow)) === 1);
    $ok('and it links to the JPS page that mirrors every MET warning',
        (metWarnings(json_encode([$odd]), $wnow)[0]['link'] ?? '') === WARN_LINK_ANY);

    /* The place test on a land row, checked both ways. One half admits every state in the
       country. The other half silences the one this map serves. Both need a check, or a wrong
       edit hides in either one. */
    $away = $row('Thunderstorms Warning', 'Thunderstorms over Kelantan and Terengganu',
                 $wnow - 60, $wnow + 3600);
    $ok('a land warning naming nowhere here drops',
        metWarnings(json_encode([$away]), $wnow) === []);

    $kl = $row('Thunderstorms Warning', 'Thunderstorms over Kuala Lumpur', $wnow - 60, $wnow + 3600);
    $pj = $row('Thunderstorms Warning', 'Ribut petir di Putrajaya', $wnow - 60, $wnow + 3600);
    $lk = $row('Thunderstorms Warning', 'Hujan lebat di Lembah Klang', $wnow - 60, $wnow + 3600);
    $ok('Kuala Lumpur matches',   count(metWarnings(json_encode([$kl]), $wnow)) === 1);
    $ok('Putrajaya matches',      count(metWarnings(json_encode([$pj]), $wnow)) === 1);
    $ok('Lembah Klang matches',   count(metWarnings(json_encode([$lk]), $wnow)) === 1);

    /* MET words some warnings by coast rather than by state, and Selangor is on the west coast.
       A row worded that way covers this map without naming it, so it has to pass. The
       peninsula-wide wording deliberately does not, and both halves need a test to hold that
       line. */
    $wc = $row('Continuous Rain Warning', 'Heavy rain over the west coast of Peninsular Malaysia',
               $wnow - 60, $wnow + 3600);
    $wcBm = $row('Amaran Hujan Berterusan', '', $wnow - 60, $wnow + 3600);
    $wcBm['text_bm'] = 'Hujan lebat di pantai barat Semenanjung Malaysia';
    $pen = $row('Continuous Rain Warning', 'Heavy rain over Peninsular Malaysia',
                $wnow - 60, $wnow + 3600);

    $ok('a west coast warning matches',    count(metWarnings(json_encode([$wc]), $wnow)) === 1);
    $ok('pantai barat matches too',        count(metWarnings(json_encode([$wcBm]), $wnow)) === 1);
    $ok('a peninsula wide warning still drops', metWarnings(json_encode([$pen]), $wnow) === []);

    /* --- jpsMetWarnings(): the JPS mirror of the MET bulletins --- */
    $jm = fn(array $r) => json_encode([$r]);
    $liveFrom = date('d-m-Y H:i:s', time() - 3600);
    $liveTo   = date('d-m-Y H:i:s', time() + 3600);
    $row = fn(array $o = []) => $jm($o + [
        'Heading_EN' => 'THUNDERSTORMS WARNING',
        'Msg_EN'     => 'Heavy rain is expected over Selangor until noon.',
        'Msg_MY'     => 'Hujan lebat dijangka di Selangor.',
        'Valid_from' => $liveFrom,
        'Valid_to'   => $liveTo,
    ]);

    $w = jpsMetWarnings($row(), time());
    $ok('a live JPS row survives',       count($w) === 1);
    $ok('it carries the JPS heading',    ($w[0]['title'] ?? '') === 'THUNDERSTORMS WARNING');
    $ok('it is stamped weather and jps',
        ($w[0]['kind'] ?? '') === 'weather' && ($w[0]['src'] ?? '') === 'jps');
    // warnWhen() in js/ui.js tests the ISO shape and prints the raw string otherwise.
    // A JPS stamp printed verbatim puts two date formats in one modal. The merge sort is a strcmp
    // over this field, so a stamp outside that shape also misorders every same-day row.
    $ok('the stamp is normalized to ISO',
        (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $w[0]['from'] ?? ''));
    $ok('and so is the end stamp',
        (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $w[0]['to'] ?? ''));
    $ok('a fresh row is marked fresh',   ($w[0]['fresh'] ?? null) === true);

    $ok('a row outside its window drops',
        jpsMetWarnings($row(['Valid_from' => date('d-m-Y H:i:s', time() - 7200),
                             'Valid_to'   => date('d-m-Y H:i:s', time() - 3600)]), time()) === []);
    $ok('a row naming nowhere here drops',
        jpsMetWarnings($row(['Msg_EN' => 'Heavy rain over Sarawak.', 'Msg_MY' => 'Hujan di Sarawak.']),
                       time()) === []);
    // WARN_DROP already holds these. A seismic row and an empty advisory say nothing about weather
    // here, and met_cyclone.json publishes "No Advisory" as its permanent heartbeat row.
    $ok('a seismic row drops',
        jpsMetWarnings($row(['Heading_EN' => 'Moderate Earthquake in Flores Region']), time()) === []);
    $ok('an empty advisory drops',
        jpsMetWarnings($row(['Heading_EN' => 'No Advisory']), time()) === []);

    /* The row this whole task exists for. met_gelora.json publishes one national bulletin naming
       six regions, and only one of them is ours. */
    $GEL = $jm(['Heading_EN' => 'SECOND CATEGORY WARNING ON STRONG WINDS AND ROUGH SEAS',
                'Msg_EN'     => "SECTION A: FOR MALAYSIAN WATERS\n"
                              . "1) THUNDERSTORMS WARNING\n"
                              . "Thunderstorms are expected over the waters of Western Sarawak, "
                              . "Western Sabah, Selangor and Perak until 12:00 PM.\n"
                              . "2) This condition may cause rough seas off Sarawak.",
                'Msg_MY'     => '',
                'Valid_from' => $liveFrom, 'Valid_to' => $liveTo]);
    $g = jpsMetWarnings($GEL, time());
    $ok('the gelora bulletin survives',  count($g) === 1);
    $ok('and it keeps only the part naming here',
        str_contains($g[0]['text'] ?? '', 'Selangor')
        && !str_contains($g[0]['text'] ?? '', 'SECTION A')
        && !str_contains($g[0]['text'] ?? '', 'rough seas off Sarawak'));
    $ok('a JPS rough seas row links to the MET marine bulletin', ($g[0]['link'] ?? '') === WARN_LINK_SEA);

    $ok('an unreadable body yields nothing', jpsMetWarnings('<html>Notis</html>', time()) === []);
    $ok('an empty feed yields nothing',      jpsMetWarnings('[]', time()) === []);

    echo "\nfloodAlerts():\n";
    /* --- floodAlerts(): the JPS flood forecast --- */
    $fa = fn(array $o = []) => json_encode([$o + [
        'NotificationTypeCode' => 'NT_2D',
        'State'                => 'SELANGOR',
        'POINew'               => 'Sungai Klang di Jambatan Sulaiman!Sungai Gombak',
        'POIType'              => 'FP',
        'MessageDT'            => date('d-m-Y H:i:s', time() - 1800),
        'EstimatedDT'          => date('d-m-Y H:i:s', time() - 1800),
        'EstimatedEndDT'       => date('d-m-Y H:i:s', time() + 7200),
        'hide'                 => '0',
    ]]);

    $f = floodAlerts($fa(), time());
    $ok('a live flood alert survives',   count($f) === 1);
    $ok('it is stamped flood and jps',
        ($f[0]['kind'] ?? '') === 'flood' && ($f[0]['src'] ?? '') === 'jps');
    $ok('it links to the JPS flood alert page', ($f[0]['link'] ?? '') === FLOOD_LINK);
    $ok('the title names the alert type', ($f[0]['title'] ?? '') === 'Flood alert · Final');
    // POINew is a `!`-delimited list. A reader needs the places, not the delimiter.
    $ok('the text lists the points',
        ($f[0]['text'] ?? '') === 'Sungai Klang di Jambatan Sulaiman, Sungai Gombak (SELANGOR)');
    $ok('the stamp is normalized to ISO',
        (bool)preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/', $f[0]['from'] ?? ''));

    $ok('an early alert survives',   count(floodAlerts($fa(['NotificationTypeCode' => 'NT_7D']), time())) === 1);
    $ok('an update survives',        count(floodAlerts($fa(['NotificationTypeCode' => 'NT_UP']), time())) === 1);
    $ok('a siren notification survives',
        count(floodAlerts($fa(['NotificationTypeCode' => 'NT_DF']), time())) === 1);

    /* `fresh` has to measure from the issue stamp, not the forecast start. An NT_7D Early alert
       names a window seven days out, so `$now - $from` on that row is negative and any comparison
       against it is trivially true. Measuring from `MessageDT` instead keeps the row on screen (the
       panel reads validity, not freshness) while `fresh` answers a different question: how long ago
       did JPS speak. */
    $early7d = fn(string $said) => $fa([
        'NotificationTypeCode' => 'NT_7D',
        'MessageDT'      => $said,
        'EstimatedDT'    => date('d-m-Y H:i:s', time() + 7 * 86400),
        'EstimatedEndDT' => date('d-m-Y H:i:s', time() + 8 * 86400),
    ]);
    $earlyNow = floodAlerts($early7d(date('d-m-Y H:i:s', time())), time());
    $ok('a 7-day-ahead early alert still appears', count($earlyNow) === 1);
    $ok('and is fresh when JPS just issued it',    ($earlyNow[0]['fresh'] ?? null) === true);
    $earlyOld = floodAlerts($early7d(date('d-m-Y H:i:s', time() - 7 * 3600)), time());
    $ok('the same alert still appears 7h later',   count($earlyOld) === 1);
    $ok('but is no longer fresh',                  ($earlyOld[0]['fresh'] ?? null) === false);

    /* No fallback to `$from` when `MessageDT` cannot be read. `$from` on an NT_7D row is the
       forecast start, days in the future, so falling back there reopens the exact bug just fixed:
       `$now - $from` goes negative and `fresh` is trivially true. The row must still list — a point
       list this app cannot read is not a reason to drop a forecast either — it must simply never
       interrupt. Built by hand rather than through `$early7d()`, because that closure always writes
       a `MessageDT` key and this needs the key itself absent, not merely empty. */
    $early7dRow = fn(array $extra = []) => json_encode([[
        'NotificationTypeCode' => 'NT_7D',
        'State'                => 'SELANGOR',
        'POINew'               => 'Sungai Klang di Jambatan Sulaiman!Sungai Gombak',
        'EstimatedDT'          => date('d-m-Y H:i:s', time() + 7 * 86400),
        'EstimatedEndDT'       => date('d-m-Y H:i:s', time() + 8 * 86400),
        'hide'                 => '0',
    ] + $extra]);
    $earlyNoMsg = floodAlerts($early7dRow(), time());
    $ok('a 7-day-ahead alert with no MessageDT still appears', count($earlyNoMsg) === 1);
    $ok('and is not fresh with no issue time to measure from',
        ($earlyNoMsg[0]['fresh'] ?? null) === false);
    $earlyEmptyMsg = floodAlerts($early7dRow(['MessageDT' => '']), time());
    $ok('a 7-day-ahead alert with an empty MessageDT still appears', count($earlyEmptyMsg) === 1);
    $ok('and is not fresh either', ($earlyEmptyMsg[0]['fresh'] ?? null) === false);

    /* The three withdrawals drop. Every surface renders a notice only inside its validity window,
       so an alert that ended leaves the panel without help. A withdrawal row restates that, and it
       appears alone whenever the alert it withdraws expired between two polls. */
    $ok('a termination drops',  floodAlerts($fa(['NotificationTypeCode' => 'NT_TM']), time()) === []);
    $ok('a recall drops',       floodAlerts($fa(['NotificationTypeCode' => 'NT_RC']), time()) === []);
    $ok('a no-flood drops',     floodAlerts($fa(['NotificationTypeCode' => 'NT_NF']), time()) === []);
    $ok('an unknown code drops', floodAlerts($fa(['NotificationTypeCode' => 'NT_XX']), time()) === []);

    // JPS operators hide a message through their own update_showhidefloodalert.php endpoint. That
    // flag is a decision the source made, and this app does not overrule a source.
    $ok('a hidden row drops',   floodAlerts($fa(['hide' => '1']), time()) === []);

    $ok('a row outside its window drops',
        floodAlerts($fa(['EstimatedDT'    => date('d-m-Y H:i:s', time() - 7200),
                         'EstimatedEndDT' => date('d-m-Y H:i:s', time() - 3600)]), time()) === []);
    // Nothing can retire a row with no end, and every surface here renders inside a window.
    $ok('a row with no end drops',  floodAlerts($fa(['EstimatedEndDT' => '']), time()) === []);
    $ok('a row for another state drops',
        floodAlerts($fa(['State' => 'SARAWAK', 'POINew' => 'Sungai Rajang']), time()) === []);
    // The state alone can carry a row. A point list this app cannot read is not a reason to drop it.
    $ok('the state alone can carry a row',
        count(floodAlerts($fa(['POINew' => '']), time())) === 1);
    $ok('and the text is then the state',
        (floodAlerts($fa(['POINew' => '']), time())[0]['text'] ?? '') === 'SELANGOR');

    $ok('an unreadable body yields nothing', floodAlerts('<html>Notis</html>', time()) === []);
    $ok('an empty feed yields nothing',      floodAlerts('[]', time()) === []);

    /* Mirrors pageHasData()'s own `jps-` case: JPS writes a raw newline byte inside a JSON string
       value, which `json_decode()` refuses and `jsonLoose()` repairs. Before this used jsonLoose(),
       pageHasData() accepted and stored this exact body, and this function silently read it as zero
       rows — a real flood alert would vanish with every diagnostic reading healthy. */
    $rawNlBody = '[{"NotificationTypeCode":"NT_2D","State":"SELANGOR",'
               . '"POINew":"Sungai Klang di Jambatan Sulaiman!Sungai' . "\n" . 'Gombak",'
               . '"MessageDT":"' . date('d-m-Y H:i:s', time() - 1800) . '",'
               . '"EstimatedDT":"' . date('d-m-Y H:i:s', time() - 1800) . '",'
               . '"EstimatedEndDT":"' . date('d-m-Y H:i:s', time() + 7200) . '",'
               . '"hide":"0"}]';
    $ok('a raw newline in POINew still parses', count(floodAlerts($rawNlBody, time())) === 1);

    /* --- mergeNotices(): one array, newest first, reissues dropped --- */
    $mk = fn(string $t, string $x, string $from, string $src = 'met', ?string $to = null) =>
        ['title' => $t, 'text' => $x, 'from' => $from, 'to' => $to ?? $from,
         'fresh' => true, 'kind' => 'weather', 'src' => $src];

    $m = mergeNotices([$mk('B', 'older', '2026-08-10T09:00:00')],
                      [$mk('A', 'newer', '2026-08-17T08:00:00')]);
    $ok('the merge sorts newest first', array_column($m, 'title') === ['A', 'B']);

    /* met_gelora.json held two identical rows on 2026-08-17, so the duplicate test earns its place
       inside one source as well as across two. */
    $ok('an exact duplicate drops',
        count(mergeNotices([$mk('A', 'x', '2026-08-17T08:00:00'),
                            $mk('A', 'x', '2026-08-17T08:00:00')])) === 1);

    /* A JPS notice feed is an archive of reissues. MET reissues one standing bulletin every few
       hours and rewords its list of areas each time. So three reissues of one sea warning reached
       the panel as three cards on 2026-08-18. The key reads the window, never the text. */
    $W = ['2026-08-17T00:00:00', 'jps', '2026-08-21T00:00:00'];
    $reissue = [$mk('ROUGH SEAS', 'Selangor and Perak', ...$W),
                $mk('ROUGH SEAS', 'Selangor, Perak and Pahang', ...$W),
                $mk('ROUGH SEAS', 'Selangor, Perak, Penang and Kedah', ...$W)];
    $ok('three reissues of one bulletin make one row', count(mergeNotices($reissue)) === 1);
    /* JPS publishes newest first and usort() is stable, so the first row for a key is the newest
       issue of it. This assertion is the whole of what holds that claim. */
    $ok('and the newest issue is the one kept',
        mergeNotices($reissue)[0]['text'] === 'Selangor and Perak');
    /* One heading can carry a short-fuse warning inside a standing one. Rows 0 and 1 of
       met_gelora.json were exactly that on 2026-08-18, so the window has to separate them. */
    $ok('a different window is a different bulletin',
        count(mergeNotices($reissue, [$mk('ROUGH SEAS', 'Selangor and Perak',
              '2026-08-18T13:00:00', 'jps', '2026-08-18T17:00:00')])) === 2);

    /* JPS writes a heading in capitals and data.gov.my does not, so the key lowercases. Both rows
       carry one window here, because the window is the other half of the key. */
    $ok('a duplicate in another case drops',
        count(mergeNotices([$mk('STORM WARNING', 'x', '2026-08-17T09:00:00', 'jps')],
                           [$mk('Storm Warning', 'y', '2026-08-17T09:00:00')])) === 1);

    // Both sources emit ISO, so a strcmp orders two rows on one day correctly. A JPS stamp left
    // verbatim reads `17-08-2026 08:00:00`, and `T` sorts above a space at that position.
    $ok('two rows on one day sort by time',
        array_column(mergeNotices([$mk('early', 'a', '2026-08-17T08:00:00')],
                                  [$mk('late',  'b', '2026-08-17T09:00:00')]), 'title')
        === ['late', 'early']);
    $ok('an empty merge is an empty array', mergeNotices([], [], []) === []);

    // The separator must not appear in upstream text. With a bare `|` these two rows produced
    // one key, and a real warning went missing as a duplicate.
    $ok('a pipe in the title does not collide',
        count(mergeNotices([$mk('A|B', 'C', '2026-08-17T08:00:00')],
                           [$mk('A', 'B|C', '2026-08-17T09:00:00')])) === 2);

    /* --- noticeNewest() / noticeOld(): a page that answered with nothing recent --- */
    $DGM = json_encode([['valid_from' => '2026-08-10T09:00:00'],
                        ['valid_from' => '2026-08-09T09:00:00']]);
    $ok('the newest data.gov.my stamp wins',
        noticeNewest('met-warn', $DGM) === strtotime('2026-08-10T09:00:00'));
    $ok('a JPS body reads its own field',
        noticeNewest('jps-sea', json_encode([['Valid_from' => '17-08-2026 08:00:00']]))
        === strtotime('2026-08-17 08:00:00'));
    $ok('a body with no row has no stamp',   noticeNewest('met-warn', '[]') === 0);
    $ok('an unreadable body has no stamp',   noticeNewest('met-warn', '<html>') === 0);

    $T = strtotime('2026-08-17 10:00:00');
    $ok('a week-old feed is old',   noticeOld('met-warn', $DGM, $T, NOTICE_OLD) === true);
    $ok('a feed from this hour is not old',
        noticeOld('jps-sea', json_encode([['Valid_from' => '17-08-2026 08:00:00']]), $T, NOTICE_OLD) === false);
    /* Zero rows is NOT old. A calm day is the ordinary state of a warning feed, and an alarm on
       quiet is the cry-wolf failure the alert design standard rejects. The jps-beat heartbeat
       covers the empty case instead. */
    $ok('an empty feed is not old',          noticeOld('jps-rain', '[]', $T, NOTICE_OLD) === false);
    $ok('an unreadable feed is not old here', noticeOld('jps-rain', '<html>', $T, NOTICE_OLD) === false);

    /* --- beatDead(): the one feed that always carries a row --- */
    $ok('a heartbeat row is alive',
        beatDead(json_encode([['Heading_EN' => 'No Advisory']])) === false);
    $ok('an empty heartbeat is dead',      beatDead('[]') === true);
    $ok('an unreadable heartbeat is dead', beatDead('<html>Notis</html>') === true);

    echo "\nshotCache():\n";
    /* The two forms of ?shot= mean different things and must not share a header. `&t=` names one
       frame that never changes again, so a year is honest. The no timestamp form names whichever
       frame is newest, and that changes every SHOT_EVERY. A browser holding the second for a year
       keeps a stale picture with nothing to tell it so. */
    $ok('an exact frame is immutable',     str_contains(shotCache(true), 'immutable'));
    $ok('an exact frame lasts a year',     str_contains(shotCache(true), 'max-age=31536000'));
    $ok('the newest frame is never immutable', !str_contains(shotCache(false), 'immutable'));
    $ok('the newest frame lasts 900s',     str_contains(shotCache(false), 'max-age=900'));
    $ok('900 is half of SHOT_EVERY',       900 === (int)(SHOT_EVERY / 2));

    echo "\nwxSlug():\n";
    $ok('a plain name slugs',             wxSlug('Petaling Jaya') === 'petaling-jaya');
    $ok('case and runs collapse',         wxSlug('  KUALA   Kubu  Bharu ') === 'kuala-kubu-bharu');
    $ok('punctuation becomes one dash',   wxSlug('MET MALAYSIA (HQ)') === 'met-malaysia-hq');
    $ok('no leading or trailing dash',    wxSlug('- Sepang -') === 'sepang');

    echo "\nwxInBox():\n";
    $mkp = fn($n, $la, $ln) => ['name' => $n, 'lat' => $la, 'lng' => $ln, 'stamp' => $now,
                                'rungs' => [0, 0, 0, 0, 0, 0, 0],
                                'clocks' => [null, '01', '02', '03', '04', '05', '06']];
    $pts = [$mkp('Petaling Jaya', 3.100, 101.645), $mkp('Kota Bharu', 6.133, 102.238),
            $mkp('Teluk Intan', 4.021, 101.020),   $mkp('Muar', 2.046, 102.568)];
    $names = array_column(wxInBox($pts, BOX), 'name');
    $ok('a point inside is kept',         $names === ['Petaling Jaya']);
    $ok('a point north of the box goes',  !in_array('Teluk Intan', $names, true));
    $ok('a point east of the box goes',   !in_array('Kota Bharu', $names, true));
    $ok('a point south of the box goes',  !in_array('Muar', $names, true));

    echo "\nwxRows():\n";
    $one  = $mkp('Petaling Jaya', 3.100, 101.645);
    $day  = ['petaling' => ['tmin' => 24, 'tmax' => 32]];
    $rows = wxRows([$one], BOX, ['petaling-jaya' => ['district' => 'petaling']], $day, []);
    $ok('one point in the box makes one row', count($rows) === 1);
    $ok('the slug rides on the row',          $rows[0]['id'] === 'petaling-jaya');
    $ok('a baked district joins a temperature', ($rows[0]['tmax'] ?? null) === 32);
    $bare = wxRows([$one], BOX, [], $day, []);
    $ok('no baked row means no temperature',  !isset($bare[0]['tmax']));
    $miss = wxRows([$one], BOX, ['petaling-jaya' => ['district' => 'nowhere']], $day, []);
    $ok('a district MET lacks means no temperature', !isset($miss[0]['tmax']));
    /* wxRows() anchors the archive on the issue. A sample stamped at or after it belongs to the
       forecast half. It never belongs to the past half. */
    $arch = ['petaling-jaya' => [[$now - 1800, 1], [$now - 60, 2], [$now, 0], [$now + 60, 1]]];
    $back = wxRows([$one], BOX, [], [], $arch);
    $ok('the past holds only samples before the issue', count($back[0]['past']) === 2);
    $ok('the past keeps its order',       $back[0]['past'][0][0] === $now - 1800);

    echo $fail ? "\n$fail FAILED\n" : "\nall ok\n";
    exit($fail ? 1 : 0);
}

header('Content-Type: application/json');
$t0 = microtime(true);

/* The cached payload, as the bytes a reader gets.
 *
 * The request owns three fields and the build owns the rest. `forced` and `forceWhy` describe the
 * request that built the file, not the one reading it, so a read writes the defaults over them.
 * `cacheAge` is 0 in the file, because the rebuild wrote it, so a read writes the real age. It
 * counts from `fetched` and never from the mtime, because a lock touches the file. The status
 * popover reads it to say whether a poll came from JPS or from the file cache. It read 0 on every
 * poll once, when the file's own value beat the computed one. Every cached exit reads through here,
 * so no exit can replay a stale value. See payloadEtag() for the half that moved with `cacheAge`.
 *
 * **The fast path edits those fields in the stored bytes, and this decoded the whole file before.**
 * Decoding 418 KB and encoding it again was most of a warm poll's own work: 17 ms on the CLI and
 * more under Herd, measured 2026-09-15. The edit anchors on the run the rebuild writes straight
 * after `stations`, so it cannot land inside a station.
 * **A body of any other shape takes the slow path, which decodes.** So a reordered payload costs
 * time and never a wrong answer. Both paths keep the file's own key order and give the same bytes,
 * and --selftest holds them to that. A key in `$extra` that the run does not carry takes the slow
 * path too, because the run has no place to put it.
 */
function payloadBody(string $raw, int $now, array $extra = []): string {
    // $extra beats the defaults, so an explicit refusal passed in by a caller still reaches the reader.
    $own = fn(?string $fetched) => array_replace(['forced' => false, 'forceWhy' => null,
        'cacheAge' => max(0, $now - strtotime($fetched ?? 'now'))], $extra);
    /* Locals, not constants. --selftest runs near the top of this file and exits there, and a
       top-level `const` exists only once its own line has run. A function exists before any line
       runs. The first version used two constants, and the selftest died on the first of them. */
    $run = '/\],"cacheAge":\d+,"ttl":(\d+),"upstreamOk":(true|false),"forced":(?:true|false),'
         . '"forceWhy":(?:null|"(?:[^"\\\\]|\\\\.)*"),/';
    $inRun = ['cacheAge' => 1, 'upstreamOk' => 1, 'forced' => 1, 'forceWhy' => 1];
    if (preg_match('/^\{"fetched":"([^"\\\\]*)"/', $raw, $f)
        && !array_diff_key($set = $own($f[1]), $inRun)) {
        $body = preg_replace_callback($run, fn($m) => '],"cacheAge":' . $set['cacheAge']
            . ',"ttl":' . $m[1]
            . ',"upstreamOk":' . (array_key_exists('upstreamOk', $set) ? json_encode($set['upstreamOk']) : $m[2])
            . ',"forced":' . json_encode($set['forced'])
            . ',"forceWhy":' . json_encode($set['forceWhy'], JSON_UNESCAPED_SLASHES) . ',', $raw, 1, $n);
        if ($n === 1) return $body;
    }
    $j = json_decode($raw, true) ?: [];
    return json_encode(array_replace($j, $own($j['fetched'] ?? null)), JSON_UNESCAPED_SLASHES);
}

/**
 * Set the two validators on a payload response, and return the ETag.
 *
 * Three exits echo a payload and only one of them may exit, so the headers live here and the
 * exiting behavior lives in sendPayload() below. One function sets these headers, so no exit can
 * drift from the others. A default written into one exit alone reached none of the others once
 * already, which is the `forced` flag gotcha in CLAUDE.md.
 */
/* The ETag names the build, not the moment somebody read it.
 *
 * `cacheAge` counts up every second a payload sits in the file cache. Hash it and the validator
 * moves on every poll, no two requests ever match, and the 304 stops firing — silently, because a
 * validator that never matches is not an error, just the whole payload every time. That is why the
 * cacheAge repair above could not ship on its own: it was harmless only while the field was frozen
 * at 0, and the ETag was stable only because of that.
 *
 * Blanked rather than cut, so the hash still depends on the field being there. A separate function
 * from the header writing, so --selftest can call the rule rather than restate it.
 */
function payloadEtag(string $body): string {
    return '"' . md5(preg_replace('/"cacheAge":\d+/', '"cacheAge":0', $body, 1)) . '"';
}

function payloadValidators(string $body): string {
    $etag = payloadEtag($body);
    header('Cache-Control: no-cache');
    header('ETag: ' . $etag);
    return $etag;
}

/**
 * Write the payload to the browser, with validators.
 *
 * Two headers, and both matter. The server this runs behind serves every response
 * `Cache-Control: public, max-age=10800`, and this payload set none of its own, so a browser could
 * answer all 36 polls of the next three hours from its own cache. `no-cache` does not stop a
 * browser storing the response. It requires the browser to revalidate before reusing it, and the
 * ETag is what makes revalidating cheap: an unchanged payload costs 304 and about 200 bytes rather
 * than the whole payload.
 *
 * Every exit that echoes a payload calls this. There are three of them, and one is dead under Herd
 * and live on the deploy target. A default written into one exit alone reached none of the others
 * once already, which is the `forced` flag gotcha in CLAUDE.md.
 *
 * The service worker is unaffected. It returns without calling respondWith() for this URL, so
 * these headers reach the cache in the browser and nothing else.
 */
function sendPayload(string $body): never {
    $etag = payloadValidators($body);
    if (trim($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) {
        http_response_code(304);
        exit;
    }
    echo $body;
    exit;
}

function serveCache(array $extra = []): never {
    sendPayload(payloadBody((string)@file_get_contents(CACHE), time(), $extra));
}

/* Exactly one rebuild may be in flight at a time, process-wide.
 *
 * A cold rebuild fans out ~270 concurrent requests at JPS. Two visitors on an expired cache is 540,
 * three is 810. That is not a busy site, it is the shape of a flood from one address, and the
 * fastest way to have this IP blocked by the agency the whole page depends on. The window is real:
 * the rebuild takes ~3.5s warm and ~15s cold, and every open tab polls on its own 5-minute timer.
 *
 * `touch(CACHE)` used to claim the refresh, but only inside the `fastcgi_finish_request` branch,
 * and Herd's SAPI is `cgi-fcgi`, which lacks that function. So nothing claimed anything and every
 * concurrent miss stampeded. A lock file does not depend on the SAPI.
 *
 * The loser serves the stale payload rather than waiting. It is at most one poll old, and holding a
 * connection open 15s for data the caller already has is worse than data five minutes stale. */
$lock = fopen(LOCK, 'c');
$mine = $lock && flock($lock, LOCK_EX | LOCK_NB);

/* The Developer section's "Refresh now". It expires the *file* cache only. The scraped pages keep
   their own 15-minute cache in the `page` table, and the KL rainfall table takes ten seconds
   upstream, so re-scraping would triple the cost of one button press.
   Not a second refresh path: it falls into the same lock, and a loser still serves stale cache.
   GET only, because a cache-busting side effect does not belong on a non-idempotent method. That
   does not stop a prefetch, which issues a GET like any read. The rate limit does. */
$asked = ($_GET['force'] ?? '') === '1';
$force = $asked && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
$forceWhy = $asked && !$force ? 'not a GET' : '';
if ($force) {
    [$allowed, $forceWhy] = forceAllowed(time(), is_file(FORCE_STAMP) ? filemtime(FORCE_STAMP) : null);
    if (!$allowed) $force = false;
}

if (is_file(CACHE)) {
    $age = time() - filemtime(CACHE);
    if (serveFromCache($age, $mine, $force)) {
        /* Name the reason that actually stopped this force, most specific first. A request refused
           before the lock knows why. One that reached the lock and lost does not. */
        $why = !$asked ? ''
             : (!$force ? $forceWhy
             : (!$mine  ? 'another refresh is running'
                        : 'cache is fresh'));
        serveCache($asked ? ['forced' => false, 'forceWhy' => $why] : []);
    }
    /* The stamp is spent here, not above, so a force the lock turned away keeps its budget. No
       fan-out happened, so charging it a minute charges it for nothing. */
    if ($force) touch(FORCE_STAMP);
    // One upstream table takes ~10s to render, so blocking the page means a blank map for that
    // long. Hand back the stale payload, then refresh with the connection closed.
    // A force is the exception. Nobody asked to see an ordinary poll's rebuild. Refresh now exists
    // so a reader can see what the rebuild produced, so it waits in the foreground.
    if (!$force && function_exists('fastcgi_finish_request')) {
        /* Not sendPayload(): this branch keeps working after the response, so it must not exit here.
           The validators still have to match the other two exits, or a reader on the deploy target
           gets a payload with no ETag while everybody else gets one. */
        $body = payloadBody((string)@file_get_contents(CACHE), time());
        payloadValidators($body);
        echo $body;
        fastcgi_finish_request();
        ignore_user_abort(true);
    }
    // CLI (and any SAPI without that call) just falls through and refreshes in the foreground.
} elseif (!$mine) {
    // True cold start with nothing to serve. Waiting is the only honest option — but wait on the
    // lock, so the arrivals queue behind one rebuild instead of each starting their own.
    flock($lock, LOCK_EX);
    if (is_file(CACHE)) serveCache();   // the winner finished while we waited; use what it wrote
}

/**
 * The last SPARK_WIN of samples, one per bucket, as [ts, level]. Keeps the newest sample in each
 * bucket, never an average: this is a level graph, and an average smooths away the short sharp rise
 * the graph exists to show.
 *
 * $peak keeps the highest value in the bucket instead. For sirens, where samples are 0/1 and a
 * trigger that stopped inside one bucket is the whole point of the graph.
 *
 * $score, where a kind has one, appends the status that sample was at: [ts, value, code]. The hover
 * readout colours by it and marks anything at the warning rung or above. Scored HERE, not in the
 * browser, for the same reason the live reading is: there is one definition of a status in this app
 * and it is this file's, through wlStatus()/rainStatus(). A client comparing a historical value to
 * the marks beside it is a second definition, and the second one always drifts.
 * Kinds without a scorer keep the two-element shape, and every reader destructures [ts, value].
 */
function sparkPoints(array $points, int $now, int $bucket = SPARK_BUCKET, bool $peak = false,
                     ?callable $score = null): array {
    $out = [];
    foreach ($points as [$ts, $v]) {
        if ($now - $ts > SPARK_WIN) continue;
        $b = intdiv($ts, $bucket);
        if ($peak && isset($out[$b]) && $out[$b][1] >= $v) continue;
        $r = round($v, 3);
        $out[$b] = $score ? [$ts, $r, $score($r)] : [$ts, $r];
    }
    ksort($out);
    return array_values($out);
}

/**
 * The timestamp a reading was taken, not the one we happened to poll on.
 *
 * Two different clocks, and the gap is not small. Upstream changes a value every ~25 min (median,
 * over the archive) and we poll every ~8.5 min, so a level is a staircase: the same number arrives
 * four or five times. Storing each arrival at `now` puts the step at our poll, so both ends of a
 * rate carry up to a poll interval of error — over a short baseline, a rate wrong by 100%. That is
 * every phantom climb on a station whose level had not moved in five polls.
 *
 * The reading's own stamp also makes the (station, ts) primary key work: a repeated reading is one
 * row, not five. JPS stamps to the UPCOMING slot (17:45 at 17:36), so a future stamp is normal and
 * is pulled back to now rather than treated as an error.
 */
function readTs(?string $updated, int $now): int {
    $d = $updated ? DateTime::createFromFormat('d/m/Y H:i:s', $updated) : false;
    return $d ? min($now, $d->getTimestamp()) : $now;
}

/** Fetch many URLs concurrently. Returns [url => decoded|null], or [url => body] when $json is off. */
function fetchAll(array $urls, int $concurrency = 20, bool $json = true): array {
    $mh = curl_multi_init();
    $out = $handles = [];
    $queue = array_values($urls);
    $add = function () use (&$queue, &$handles, $mh) {
        if (!$queue) return;
        $url = array_shift($queue);
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 25,
            /* An empty string asks for every encoding this curl can decode, and curl decodes the
               answer. MET and the national portal compress: met-now falls from 237 KB to 23 KB,
               and a portal rainfall page to a seventh. Selangor's API sends plain bytes either way.
               Measured 2026-09-15. */
            CURLOPT_ENCODING       => '',
            // Contact URL in the UA: this box pulls ~1.1 GB/day off JPS from one residential IP,
            // the most conspicuous shape a web log has. Better their sysadmin reads what it is than
            // guesses. Identifying yourself is the polite form and the safe one.
            CURLOPT_USERAGENT      => 'flood-exp/1.0 (+https://github.com/illusionikx/selangor-flood-tracker)',
            CURLOPT_FOLLOWLOCATION => true,   // the national portal 301s to its canonical path
            CURLOPT_MAXREDIRS      => 3,
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[(int)$ch] = $url;
    };
    for ($i = 0; $i < $concurrency; $i++) $add();

    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.5);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $body = curl_multi_getcontent($ch);
            /* An error page is not data. Upstream answers 404 and 500 with a full HTML page, and
               without this the page cache stores one under the name of a table, `?cam=` serves one
               as image/jpeg, and pageRow() writes it over the good copy it already had. Every caller
               here already treats an empty body as a failed fetch, so this reuses that path. */
            if (curl_getinfo($ch, CURLINFO_HTTP_CODE) >= 400) $body = '';
            $out[$handles[(int)$ch]] = $json ? json_decode($body, true) : $body;
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            $add();
            $running = 1; // keep looping while the queue drains
        }
    } while ($running > 0 || $queue);

    curl_multi_close($mh);
    return $out;
}


$lists = fetchAll([
    'rainfall' => API . 'StationRainfalls',
    'river'    => API . 'StationRiverLevels',
    'siren'    => API . 'StationSirens',
    'gauge'    => API . 'StationFloodGauges',
    'camera'   => API . 'CCTVS',
]);
$get = fn($k) => $lists[API . $k] ?? [];

$rainfallList = $get('StationRainfalls');
$riverList    = $get('StationRiverLevels');

if (!$rainfallList && !$riverList) {
    // Upstream is down: serve the last good payload rather than a blank map, and say so.
    if (is_file(CACHE)) serveCache(['upstreamOk' => false, 'error' => 'upstream unreachable']);
    http_response_code(502);
    echo json_encode(['upstreamOk' => false, 'error' => 'upstream unreachable']);
    exit;
}

// Detail calls carry the actual mm / metres. Lists only carry status codes.
$detailUrls = [];
foreach ($rainfallList as $s) $detailUrls["rf-{$s['stationId']}"] = API . 'StationRainfalls/' . $s['stationId'];
foreach ($riverList as $s)    $detailUrls["wl-{$s['stationId']}"] = API . 'StationRiverLevels/' . $s['stationId'];
foreach ($get('CCTVS') as $s) $detailUrls["cam-{$s['stationId']}"] = API . 'CCTVS/' . $s['stationId'];
/* Sirens are fetched for `statusLastUpdate` alone. The list carries the status itself, so only a
   siren that claims to be sounding needs a detail every rebuild. The rest refresh on SIREN_TTL.
   The stamp is written whether or not the sweep found anything, so a rebuild that reaches here
   always moves the window. Compare the page cache rule in this file: never leave a row unable to
   advance its own timestamp. */
$sirenLast  = is_file(SIREN_STAMP) ? (int)file_get_contents(SIREN_STAMP) : null;
$sirenSweep = forceAllowed(time(), $sirenLast, SIREN_TTL)[0];
if ($sirenSweep) @file_put_contents(SIREN_STAMP, (string)time(), LOCK_EX);
foreach (sirenWanted($get('StationSirens'), $sirenSweep) as $sid) {
    $detailUrls["sn-$sid"] = API . 'StationSirens/' . $sid;
}
foreach ($get('StationFloodGauges') as $s) $detailUrls["fg-{$s['stationId']}"] = API . 'StationFloodGauges/' . $s['stationId'];
$now = time();

// Level history lives in sqlite (pdo_sqlite ships with PHP, so still no dependencies). The payload
// cache stays a flat file: it is one blob, always written and read whole, with nothing to query.
$db = new PDO('sqlite:' . HIST, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA journal_mode=WAL');  // two concurrent cold refreshes no longer lose each other's samples
// Safe under WAL. A power cut can lose the last commit, and it cannot damage the file. FULL paid a
// sync on every commit.
$db->exec('PRAGMA synchronous=NORMAL');
$db->exec('CREATE TABLE IF NOT EXISTS level (
    station TEXT    NOT NULL,
    ts      INTEGER NOT NULL,
    level   REAL    NOT NULL,
    PRIMARY KEY (station, ts)
) WITHOUT ROWID');  // the key also makes a retried poll idempotent — INSERT OR IGNORE and move on
/* A covering index for the three statements that read by time alone: the 24 hour read, the 80 hour
   odometer read and the prune. The key starts with `station`, so each of them scanned all 290,000
   rows on every rebuild. **An index on `ts` alone made both reads SLOWER**, 55 to 158 ms and 110 to
   287 ms, because every row it found took a second lookup into the table. `(ts, level)` carries each
   column those reads ask for, because an index on a WITHOUT ROWID table carries the key as well.
   Measured on a copy on 2026-09-15: 51 to 13 ms, 120 to 22 ms, and the prune 39 to 2 ms.
   **The cost is disk, and it is accepted.** The index nearly doubles the file, 8.4 MB to 15.4 MB
   after a VACUUM, against a camera archive near 1 GB. The first rebuild after a deploy builds it
   once, in under a second. */
$db->exec('CREATE INDEX IF NOT EXISTS level_ts ON level (ts, level)');
$db->exec('CREATE TABLE IF NOT EXISTS page (url TEXT PRIMARY KEY, ts INTEGER, body TEXT) WITHOUT ROWID');
// The coordinate gazetteer. Filled a few rows at a time by the drip at the end of this file, from
// the portal's own station search — the only place the portal publishes a coordinate.
$db->exec('CREATE TABLE IF NOT EXISTS station (name TEXT PRIMARY KEY, lat REAL, lng REAL,
                                               district TEXT, state TEXT) WITHOUT ROWID');
pushTable($db);   // a refresh with no subscriber yet still has to be able to SELECT from it

// The scraped pages ride along in the same concurrent batch, but on their own clock: the KL rainfall
// table takes ~10s to render upstream, against ~0.3s for a JSON call, and none of these sources
// updates faster than a quarter hour. Refetching them every 5 minutes would triple the cost of a
// poll for data that cannot have changed. A page that fails to fetch falls back to the last copy we
// stored — a slow upstream should cost freshness, never a whole region's worth of pins.
$extraUrls = nationalUrls() + klUrls() + metUrls($now) + portalRainUrls() + jpsUrls();
$stored = [];
foreach ($db->query('SELECT url, ts, body FROM page') as $r) $stored[$r['url']] = $r;
// The daily forecast and the warning feed each keep their own clock. Everything else keeps SCRAPE_TTL.
$ttlFor = fn(string $k) => match ($k) {
    'met-day'   => MET_DAY_TTL,
    'met-warn'  => MET_WARN_TTL,
    'jps-flood' => JPS_FLOOD_TTL,
    default     => SCRAPE_TTL,
};
$want = [];
foreach ($extraUrls as $k => $u) {
    if (($stored[$u]['ts'] ?? 0) < $now - $ttlFor($k)) $want[$k] = $u;
}
/* The national portal has shipped two sites on one host and switched between them, so each of its six
   keys also asks for its WordPress twin in the same batch. The twin costs one more request that
   answers 404 in half a second while the Laravel site is up. See the note beside NAT in sources.php. */
$altUrls = nationalAltUrls() + portalRainAltUrls();
$wantAlt = [];
foreach ($altUrls as $k => $u) if (isset($want[$k])) $wantAlt['alt-' . $k] = $u;

$raw = fetchAll($detailUrls + $want + $wantAlt, 20, false);
$details = [];
foreach ($detailUrls as $u) $details[$u] = json_decode($raw[$u] ?? '', true);

$keep = $db->prepare('INSERT OR REPLACE INTO page (url, ts, body) VALUES (?, ?, ?)');
$drop = $db->prepare('DELETE FROM page WHERE url = ?');
$pages = [];
/* Which pages this server asked for and did not get. pageRow() stamps a failure, so the `ts` column
   no longer shows a dead upstream — it advances on every attempt whether or not the page answered.
   That is the point of the stamp and it costs the one signal a reader had. This list is the
   replacement, and it rides in `sources` next to the parse counters for the same reason: a scraped
   feed fails silently, so the diagnostics have to say so. A key here means the map is drawing a
   stored copy of that table. `kl.parsed` cannot say it, because a stored copy parses as well as a
   fresh one. */
$pagesStale = [];
/* The notice each page last showed the server, page key => notice id. $stored already holds every
   row of the table, so the memory costs no second query. See noticeRow() for why it is remembered at
   all. */
$seen = [];
foreach ($stored as $su => $sr) {
    if (str_starts_with($su, NOTICE_KEY)) $seen[substr($su, strlen(NOTICE_KEY))] = $sr['body'];
}
// One transaction for every row this loop writes, rather than one commit per row.
$db->beginTransaction();
/* True on a refresh where the WordPress portal answered a table. Three drips below live on that site
   alone, and a drip stamps a prefix as asked whether or not it answered, so asking a dead site would
   spend the whole list for nothing. */
$legacyUp = false;
foreach ($extraUrls as $k => $u) {
    $got = $raw[$u] ?? '';
    $alt = isset($altUrls[$k], $wantAlt['alt-' . $k]) ? ($raw[$altUrls[$k]] ?? '') : '';
    if ($alt !== '' && pageHasData($k, $alt)) $legacyUp = true;
    $id  = null;
    if (!pageHasData($k, $got) && pageHasData($k, $alt)) {
        // Laravel gave nothing and WordPress gave a table. The row stays filed under the primary URL.
        $got = $alt;
    }
    if (!pageHasData($k, $got)) {
        /* Read the raw body before the next line clears it. A notice is the one failure that states
           its own cause, so it is the only one a reader hears about. Everything else stays in
           $pagesStale, which the status popover already carries. */
        $id = noticeOf($got) ?? noticeOf($alt);
        $got = '';
    }
    switch (noticeRow(isset($want[$k]), $id)) {
        case 'set':
            $keep->execute([NOTICE_KEY . $k, $now, $id]);
            $seen[$k] = $id;
            break;
        case 'clear':
            $drop->execute([NOTICE_KEY . $k]);
            unset($seen[$k]);
            break;
    }
    [$write, $body] = pageRow(isset($want[$k]), $got, $stored[$u]['body'] ?? '');
    if (isset($want[$k]) && $got === '') $pagesStale[] = $k;
    if ($write) $keep->execute([$u, $now, $body]);
    $pages[$k] = $body;
}
$db->commit();

/* Built from the memory, never from the loop above. A poll that refetched nothing still states the
   outage it was told about last time.
   Walked in $extraUrls order rather than in $seen order. The regions become a sentence a reader
   reads, so they keep the order the source list declares. Walking the memory instead hands that
   sentence the order sqlite returns rows in, and the region names move for no reason.
   A key this build no longer asks for contributes nothing, so a row left over from an older build is
   inert and no reader has to clean it up. */
$noticeHits = [];      // notice id => [region, …]
foreach ($extraUrls as $k => $u) {
    if (isset($seen[$k], NOTICE_REGION[$k])) $noticeHits[$seen[$k]][] = NOTICE_REGION[$k];
}

/* One entry per notice, never one per page. Three national pages carry the same notice, and three
   identical tiles on the strip claim one outage three times. */
$notices = [];
foreach ($noticeHits as $id => $regions) {
    $notices[] = ['id' => $id, 'regions' => array_values(array_unique($regions))];
}
$page = fn(string $k) => $pages[$k] ?? '';

/* The national portal's rainfall table, parsed here so every later pass can read it. Nothing
   consumes a reading from it yet. */
$prf = portalRain(array_intersect_key($pages, portalRainUrls()));

// The forecast URL carries the current date, so no later request reads a row a day old again. Two
// days of slack cover a clock that slips backward, so the delete never removes a row this code wants.
$db->prepare('DELETE FROM page WHERE url LIKE ? AND ts < ?')
   ->execute([MET_DAY_URL . '%', $now - 2 * 86400]);

/* MET publishes its own stamp, and that stamp decides whether the nowcast is worth keeping. A
   projection more than MET_STALE old describes weather that has already happened, and a card stating
   old weather is worse than a card stating nothing — the same rule that renders an offline gauge grey
   rather than steady. */
$metPts = metPoints($page('met-now'));
/* Two counts, because one cannot answer two questions. `parsed` is what the page yielded and is
   the alarm for a layout change: MET moves something and it falls to 0. `fresh` is what survived
   the stamp test and is what the map actually drew from. Publishing only the survivors made a
   quiet upstream look exactly like a broken parser — both report 0 — and the Verify line in
   CLAUDE.md tells a reader that 0 means MET moved something. It only means that when `parsed` is
   0. `parsed` high and `fresh` 0 is an upstream that has stopped updating, which is a different
   fault with a different fix. */
$metParsed = count($metPts);
$metPts = array_values(array_filter($metPts, fn($p) => $p['stamp'] >= $now - MET_STALE));
$metDay = metDaily($page('met-day'));

/* The weather layer, built in the pass that already parsed the nowcast. Two writes, both cheap.
   The archive first, because MET publishes no past and this app has to record one. `ts` is MET's
   own issue stamp and never the poll time. That is the rule readTs() states for every other
   writer to this table. The (station, ts) primary key dedupes a re-read of one issue to one row.

   No station id starts with `wx-`, so nothing here can mistake these rows for a station's own
   level.

   The row second. ?wx=1 then echoes it and parses nothing. */
$wxPts = wxInBox($metPts, BOX);
if ($wxPts) {
    $put = $db->prepare('INSERT OR IGNORE INTO level (station, ts, level) VALUES (?, ?, ?)');
    $db->beginTransaction();
    foreach ($wxPts as $p) $put->execute(['wx-' . wxSlug($p['name']), $p['stamp'], $p['rungs'][0]]);
    $db->commit();

    $ids    = array_map(fn($p) => wxSlug($p['name']), $wxPts);
    $anchor = max(array_column($wxPts, 'stamp'));
    $rows   = wxRows($metPts, BOX, wxPlaces(), $metDay, wxPast($db, $ids, $anchor));
    $keep->execute([WX_KEY, $now, json_encode(['points' => $rows])]);
}

/* Three producers, one array. See mergeNotices() for the sort and the duplicate rule.
   `warnings` counts toward nothing, and that separation is what let this surface pass the alert
   design standard — see the rule beside the payload key below. */
$warnMet   = metWarnings($page('met-warn'), $now);
$warnJps   = array_merge(jpsMetWarnings($page('jps-rain'),  $now),
                         jpsMetWarnings($page('jps-storm'), $now),
                         jpsMetWarnings($page('jps-sea'),   $now));
$warnFlood = floodAlerts($page('jps-flood'), $now);
/* $warnAll, not $metWarn: this is the merged union of all three producers, and the old name
   differed from $warnMet only in word order. That near-miss already caused a real bug in this
   branch — sources.metwarn.parsed counted the merged rows instead of the MET-only rows, which
   would have permanently masked the seven-day outage this counter exists to expose. $warnMet,
   $warnJps and $warnFlood now read as one family with $warnAll as their union. */
$warnAll   = mergeNotices($warnMet, $warnJps, $warnFlood);

/* A source that answered with nothing recent. This is NOT sources.stale, which names a page that
   did not answer at all. api.data.gov.my/weather/warning sat seven days on 2026-08-17 with every
   counter quiet, because the fetch had succeeded. */
$pagesOld = [];
foreach (['met-warn', 'jps-rain', 'jps-storm', 'jps-sea', 'jps-beat'] as $k) {
    // A feed this server does not ask for has no page, and no page is not an old page. See jpsUrls().
    if (isset($extraUrls[$k]) && noticeOld($k, $page($k), $now, NOTICE_OLD)) $pagesOld[] = $k;
}
/* The heartbeat speaks for the whole mirror. jps-rain goes legitimately empty most days, so it
   holds no evidence itself. */
if (isset($extraUrls['jps-beat']) && beatDead($page('jps-beat')) && !in_array('jps-beat', $pagesOld, true)) {
    $pagesOld[] = 'jps-beat';
}

// One-off carry-over from the flat file, so trends survive the switch instead of going null for an
// hour. Deletes itself; drop this block once no deployment has a .history.json left.
if (is_file($old = STATE . '/.history.json')) {
    $ins = $db->prepare('INSERT OR IGNORE INTO level (station, ts, level) VALUES (?, ?, ?)');
    $db->beginTransaction();
    foreach (json_decode(file_get_contents($old), true) ?: [] as $k => $points) {
        foreach ($points as $p) $ins->execute([$k, $p[0], $p[1]]);
    }
    $db->commit();
    unlink($old);
}

$hist = [];
foreach ($db->query('SELECT station, ts, level FROM level WHERE ts >= ' . ($now - READ) . ' ORDER BY ts') as $r) {
    $hist[$r['station']][] = [(int)$r['ts'], (float)$r['level']];
}
/* The odometer series, on its own clock. `$hist` loads READ, which is 24 hours and right for a
   trend, and short for a 72 hour total. So the cumulative keys take a second read at ACC_READ.
   The `#c` suffix keeps them in the one table with no schema change, and RETAIN prunes them with
   everything else. No station id ends in `#c`, so these rows can never be read as a level. */
/* `#b` rides on the same read. It is a rain gauge's odometer verdict per reading, 1 for denied and 0
   for anything else, and the on-delay in the rainfall block reads the one before the current
   reading. */
$odo = [];
foreach ($db->query('SELECT station, ts, level FROM level WHERE (station LIKE \'%#c\' OR station LIKE \'%#d\' OR station LIKE \'%#b\') AND ts >= '
                    . ($now - ACC_READ) . ' ORDER BY ts') as $r) {
    $odo[$r['station']][] = [(int)$r['ts'], (float)$r['level']];
}
/* Flood gauge depths over GAUGE_READ, for frozen(). A gauge reports once a day, so READ holds one
   reading. A range on the key, the same shape as the siren `lastOn` query below. */
$gaugeHist = [];
foreach ($db->query("SELECT station, ts, level FROM level WHERE station >= 'gauge-' AND station < 'gauge.'
                     AND ts >= " . ($now - GAUGE_READ) . ' ORDER BY ts') as $r) {
    $gaugeHist[$r['station']][] = [(int)$r['ts'], (float)$r['level']];
}

// The gazetteer this app has filled so far, for gazPlace() below. Loaded once, whole — the drip
// leaves it partly filled for weeks, and every placement pass this refresh reads the same rows.
$gaz = [];
foreach ($db->query('SELECT name, lat, lng, district, state FROM station') as $r) {
    $gaz[] = $r + ['key' => portalKey($r['name'])];   // see gazPlace() for why the key rides along
}

$samples = [];

$stations = [];

foreach ($rainfallList as $s) {
    $d = $details[API . 'StationRainfalls/' . $s['stationId']] ?? [];
    $stations[] = [
        'kind'     => 'rainfall',
        'id'       => 'rf-' . $s['stationId'],
        'name'     => $s['stationName'],
        'district' => $s['districtName'],
        'basin'    => $s['mainRiverBasin'],
        'lat'      => (float)$s['latitude'],
        'lng'      => (float)$s['longitude'],
        /* -1 none .. 4 very heavy. Wherever there is a reading, the class comes from rainStatus() —
           the same scorer the two scraped feeds use. One definition of a status, and it is this
           file's. The list publishes -1 on 144 of 233 gauges that report a real number, which is
           why this started as a fallback.
           IT IS NO LONGER A FALLBACK, AND THE FEED'S OWN CLASS TABLE IS WHY. Measured 2026-08-25:
           TAMAN FRIM KEPONG reported 51.5 mm an hour against its own published `spHeavy` of 31, and
           JPS still published `status: 2`. So the field contradicts the table beside it in the same
           response. 4 of 281 gauges disagreed with rainStatus() on that poll, every one of them a
           class low. Trusting the field listed a gauge at 38.5 mm/h and skipped the one at 51.5.
           This moves a pin colour and a heat weight on those 4, always upward, and only where the
           feed understates a reading it publishes itself. */
        'status'   => isset($d['hourlyRainfall'])
                        ? rainStatus((float)$d['hourlyRainfall']) : (int)$s['status'],
        'online'   => (int)$s['stationStatus'] === 1,
        'code'     => $s['station_Id'] ?? null,   // national JPS code — the key the other feeds share
        'source'   => 'selangor',
        'hourly'   => $d['hourlyRainfall']     ?? null,
        // Both are already in the detail response and both were discarded on every poll until now.
        // `hour3` saves adding up clock hours, and `cumulative` is a year-to-date odometer — see
        // accWindow(). Neither reaches a browser: the acc block below reads them and then drops them.
        'hour3'      => $d['threeHoursRainfall']  ?? null,
        'cumulative' => $d['cumulativeRainfall']  ?? null,
        'daily'    => $d['dailyRainfall']      ?? null,
        'updated'  => $d['statusLastUpdate']   ?? null,
    ];
}

foreach ($riverList as $s) {
    $d   = $details[API . 'StationRiverLevels/' . $s['stationId']] ?? [];
    $key = 'wl-' . $s['stationId'];
    $lvl = isset($d['waterLevel1']) ? (float)$d['waterLevel1'] : null;

    $danger = $d['wL1SPDanger'] ?? null;
    $stations[] = [
        'kind'     => 'river',
        'id'       => $key,
        'name'     => $s['stationName'],
        'district' => $s['districtName'],
        'basin'    => $s['mainRiverBasin'],
        'lat'      => (float)$s['latitude'],
        'lng'      => (float)$s['longitude'],
        /* -1 offline, 0 normal, 1 alert, 2 warning, 3 danger. The list carries -1 on 15 stations
           that are online and reporting, so where there is a reading and a mark the code comes from
           wlStatus(), the same one the national portal's rows use. A status the reader can check
           against the number beside it beats one the feed asserts and the number contradicts. */
        'status'   => (int)$s['wL1Status'] < 0 && $lvl !== null
          ? wlStatus($lvl, $d['wL1SPAlert'] ?? null, $d['wL1SPWarning'] ?? null, $danger)
          : (int)$s['wL1Status'],
        'online'   => (int)$s['stationStatus'] === 1,
        'level'    => $lvl,
        'alert'    => $d['wL1SPAlert']  ?? null,
        'warning'  => $d['wL1SPWarning'] ?? null,
        'danger'   => $danger,
        'code'     => $s['station_Id'] ?? null,
        'source'   => 'selangor',
        'updated'  => $d['waterLevel1LastUpdate'] ?? null,
    ];
}

/* The last `statusLastUpdate` this server saw for each siren, read from the payload it wrote on the
   previous rebuild. A siren we did not fetch this time keeps the timestamp it already had.
   Not fetching a siren is not evidence that it reported now. Without this, readTs() falls back to
   the poll time, which is the one thing a sample stamp must never be. It also defeats the
   (station, ts) key that holds a repeated reading to one row: measured at 6 rows per siren per
   hour against a daily heartbeat. See the reading-stamp gotcha in CLAUDE.md. */
$sirenSeen = [];
foreach ((json_decode((string)@file_get_contents(CACHE), true)['stations'] ?? []) as $p) {
    if (($p['kind'] ?? '') === 'siren' && !empty($p['updated'])) $sirenSeen[$p['id']] = $p['updated'];
}

foreach ([['siren', 'StationSirens'], ['gauge', 'StationFloodGauges'], ['camera', 'CCTVS']] as [$kind, $ep]) {
    foreach ($get($ep) as $s) {
        $cam = $kind === 'camera' ? ($details[API . 'CCTVS/' . $s['stationId']] ?? []) : [];
        // Gauges report flood depth over the marked spot: negative is dry ground.
        $fg  = $kind === 'gauge' ? ($details[API . 'StationFloodGauges/' . $s['stationId']] ?? []) : [];
        // Siren detail exists only for the timestamp — the list says a siren is "online" forever,
        // including ones that last reported over a year ago.
        $sn  = $kind === 'siren' ? ($details[API . 'StationSirens/' . $s['stationId']] ?? []) : [];
        $updated = stationUpdated($fg, $sn, $kind, (int)$s['stationId'], $sirenSeen);

        // A siren that hasn't checked in for two of its daily heartbeats is not idle, it is out of
        // contact — and "IDLE" on a dead siren is the most dangerous thing this map could print.
        // No timestamp at all is left alone: that is missing evidence, not evidence of failure.
        $stale = $kind === 'siren' && $updated
              && ($t = DateTime::createFromFormat('d/m/Y H:i:s', $updated))
              && $now - $t->getTimestamp() > SIREN_STALE;

        [$lat, $lng] = camFix($kind, (int)$s['stationId'], (float)$s['latitude'], (float)$s['longitude']);

        $stations[] = [
            'image'    => $cam['imageUrl'] ?? null,
            'shot'     => isset($cam['lastUpdate']) ? date('d/m/Y H:i:s', strtotime($cam['lastUpdate'])) : null,
            'depth'    => $fg['floodLevel'] ?? null,
            'warning'  => $fg['spWarning']  ?? null,
            'danger'   => $fg['spDanger']   ?? null,
            'kind'     => $kind,
            'id'       => $kind . '-' . $s['stationId'],
            'name'     => trim($s['stationName']),
            'district' => $s['districtName'],
            'basin'    => $s['mainRiverBasin'],
            'lat'      => $lat,
            'lng'      => $lng,
            'status'   => (int)($fg['status'] ?? $s['status'] ?? 0),
            'online'   => !$stale && (bool)($s['isOnline'] ?? ((int)($s['stationStatus'] ?? 0) === 1)),
            'source'   => 'selangor',
            'updated'  => $updated,
        ];
    }
}

/** SPHTN covers two federal territories and labels neither; only Putrajaya names itself. */
function klState(?string $district): string {
    return stripos($district ?? '', 'putrajaya') !== false ? 'Putrajaya' : 'Kuala Lumpur';
}

/* The gazetteer spells the federal territory in full. This app draws three states and names them
   the way every other station in the payload already does. */
function portalState(string $s): string {
    if (stripos($s, 'putrajaya') !== false) return 'Putrajaya';
    if (stripos($s, 'kuala lumpur') !== false) return 'Kuala Lumpur';
    return 'Selangor';
}

// --- KL (SPHTN) ------------------------------------------------------------------------------
// Adds Kuala Lumpur, which the Selangor API does not cover. Its catchment reaches into Selangor, so
// some of its stations are ones we already hold: same mast, different id space (the two feeds share
// no station codes at all), which is why the de-duplication is by position rather than by key.
// The whole page set, because rainfall now arrives as one page per district and klStations() picks
// its own keys out by prefix. See KL_RAIN in sources.php.
$kl = klStations($pages);
$klAdded = $klDupes = 0;
foreach ($kl as $s) {
    if (posDupe($stations, $s['kind'], $s['lat'], $s['lng'])) { $klDupes++; continue; }
    $klAdded++;
    $stations[] = $s['kind'] === 'river' ? [
        'kind' => 'river', 'id' => 'kl-wl-' . $s['code'], 'name' => $s['name'],
        'district' => $s['district'], 'basin' => $s['basin'], 'lat' => $s['lat'], 'lng' => $s['lng'],
        'status' => wlStatus($s['level'], $s['alert'], $s['warning'], $s['danger']),
        'online' => $s['level'] !== null,
        'level' => $s['level'], 'alert' => $s['alert'], 'warning' => $s['warning'], 'danger' => $s['danger'],
        'code' => $s['code'], 'source' => 'kl', 'state' => klState($s['district']),
        'updated' => $s['updated'],
    ] : [
        'kind' => 'rainfall', 'id' => 'kl-rf-' . $s['code'], 'name' => $s['name'],
        'district' => $s['district'], 'basin' => null, 'lat' => $s['lat'], 'lng' => $s['lng'],
        'status' => rainStatus($s['hourly']), 'online' => $s['hourly'] !== null,
        'hourly' => $s['hourly'], 'daily' => $s['daily'],
        'code' => $s['code'], 'source' => 'kl', 'state' => klState($s['district']),
        'updated' => $s['updated'],
    ];
}

/* KL cameras. The id carries KL_CAM_OFFSET, see sources.php. SPHTN names no district on a camera, so
   it reads Kuala Lumpur. That is true of all three the page lists today, and `state` is what the
   district filter keys on. No position de-duplication: it is by kind, and no Selangor camera stands
   inside KL. `online` is true because the page lists the camera. The tile already falls into
   `.camfail` when its still does not load, which is the only liveness evidence the page gives. */
$klCams = klCameras($pages['kl-cam'] ?? '');
foreach ($klCams as [$cid, $cname, $clat, $clng, $cimg]) {
    $stations[] = [
        'image' => $cimg, 'shot' => null, 'depth' => null, 'warning' => null, 'danger' => null,
        'kind' => 'camera', 'id' => 'camera-' . (KL_CAM_OFFSET + $cid), 'name' => $cname,
        'district' => 'Kuala Lumpur', 'basin' => null, 'lat' => $clat, 'lng' => $clng,
        'status' => 0, 'online' => true, 'source' => 'kl', 'state' => 'Kuala Lumpur', 'updated' => null,
    ];
}

// --- National portal -------------------------------------------------------------------------
// Authoritative per the operator's call, so its reading and thresholds win wherever the station code
// matches — at the cost of up to 30 min more lag than the state feeds, which is the trade we chose.
// It publishes no coordinates, so it can only ever correct a station another feed already placed;
// the ones it alone knows about are counted and dropped rather than pinned at a guessed location.
$nat = nationalLevels(array_map($page, array_keys(nationalUrls())));
$natUsed = [];
foreach ($stations as &$s) {
    $n = ($s['kind'] === 'river' && $s['code']) ? ($nat[$s['code']] ?? null) : null;
    if (!$n || $n['level'] === null) continue;
    $natUsed[$s['code']] = true;
    $s['level']   = $n['level'];
    $s['alert']   = $n['alert']   ?? $s['alert'];
    $s['warning'] = $n['warning'] ?? $s['warning'];
    $s['danger']  = $n['danger']  ?? $s['danger'];
    $s['updated'] = $n['updated'] ?? $s['updated'];
    $s['online']  = true;
    // The portal publishes values, not a status code, so status is re-derived from its own
    // thresholds — mixing its level with the state feed's status code would let the two disagree.
    $s['status']  = wlStatus($s['level'], $s['alert'], $s['warning'], $s['danger']);
    $s['source']  = 'national';
}
unset($s);

/* Every already-held station's point, grouped by state and district — the same two fields the
   district outlier sweep in CLAUDE.md groups on, and what gazCorroborated() below checks a new
   placement against. Built here, once, from the stations this app held BEFORE either new-station
   pass below runs: a placement this task adds must corroborate against ground this app already
   knew, never against another guess this same task just made.
   State and district are not normalised to their final form yet — that runs far below, near
   $sourceTs — so this repeats the same two rules here: an unset state is Selangor, and district
   case folds to Title Case, or "HULU SELANGOR" and "Hulu Selangor" would count as two districts and
   split the very evidence this check needs. */
$distKey = fn(?string $state, string $district) => ($state ?: 'Selangor') . '|'
    . mb_convert_case(trim($district), MB_CASE_TITLE, 'UTF-8');
$distPts = [];
foreach ($stations as $s) {
    if (!$s['lat'] || !$s['lng'] || !$s['district']) continue;
    $distPts[$distKey($s['state'] ?? null, $s['district'])][] = [$s['lat'], $s['lng']];
}

/* The rivers the portal alone knows about. $nat is keyed by station code and $natUsed names every
   code that corrected a station this app already held, so the difference is the new set.
   22 of these are the Kuala Lumpur rivers the SPHTN table never placed, which is the gap this
   whole source exists to close. */
$natNew = $natSkip = $natDistrict = $natDupe = 0;
foreach ($nat as $code => $n) {
    if (isset($natUsed[$code]) || $n['level'] === null) continue;
    $at = gazPlace($n['name'], $gaz);
    if ($at === null) { $natSkip++; continue; }
    // gazPlace() matched a name; this corroborates the point against the district the portal
    // itself assigns it, the same way CAM_FIX corroborates a camera against its own district.
    $near = $distPts[$distKey(portalState($at['state']), $at['district'])] ?? [];
    if (!gazCorroborated($at['lat'], $at['lng'], $near)) { $natDistrict++; continue; }
    // Same guard the KL merge above uses — see posDupe()'s own comment for the measurement.
    if (posDupe($stations, 'river', $at['lat'], $at['lng'])) { $natDupe++; continue; }
    $natNew++;
    $stations[] = [
        'kind'    => 'river',
        'id'      => 'pwl-' . $code,
        'name'    => $n['name'],
        'district'=> $at['district'],
        'basin'   => null,
        'lat'     => $at['lat'], 'lng' => $at['lng'],
        'status'  => wlStatus($n['level'], $n['alert'], $n['warning'], $n['danger']),
        'online'  => true,
        'level'   => $n['level'], 'alert' => $n['alert'],
        'warning' => $n['warning'], 'danger' => $n['danger'],
        'code'    => $code, 'source' => 'national',
        'state'   => portalState($at['state']),
        'updated' => $n['updated'],
    ];
}

// --- National portal, rainfall ------------------------------------------------------------------
// The portal is the preferred rainfall source. It publishes a per-day running total the Selangor
// API does not and Kuala Lumpur has never had, which is what makes a 24 hour window exact rather
// than a sum of rolling hours. See portalOdo() and the accumulation block below.
//
// It publishes no coordinate, so this pass only ever corrects a station another feed already placed.
// The rows it alone knows about are placed in a later pass, from the portal's own station search.
$prfHit = portalMatch($prf, $stations, 'rainfall');

$prfUsed = 0;
/* Station id => graph id, for the history backfill at the end of this file. It cannot read
   $s['graphId'] there: the accumulation block below unsets that key before the payload goes out,
   and the backfill runs after the payload. Keep the map instead. */
$graphIds = [];
foreach ($stations as &$s) {
    $i = $prfHit['hit'][$s['id']] ?? null;
    if ($i === null) continue;
    $r = $prf[$i];
    if ($r['hourly'] === null && $r['daily'] === null) continue;   // a row with nothing to give
    $prfUsed++;
    $s['hourly']  = $r['hourly'] ?? $s['hourly'];
    $s['daily']   = $r['daily']  ?? $s['daily'];
    $s['updated'] = $r['updated'] ?? $s['updated'];
    $s['online']  = $s['hourly'] !== null;
    // One definition of a status, and it is this file's. Mixing the portal's reading with another
    // feed's status code lets the two disagree on one card.
    $s['status']  = rainStatus($s['hourly']);
    $s['source']  = 'portal';
    // The six daily columns and the graph id ride here for the passes below. Neither reaches a
    // browser: the accumulation block reads `pdays` and then drops it.
    $s['pdays']   = $r['days'];
    if ($r['graphId'] !== null) $graphIds[$s['id']] = $r['graphId'];
}
unset($s);

/* Rows the portal alone knows about. Placed from the gazetteer, or counted and dropped.
   `state` decides which half of the map a station belongs to, and district names collide across
   states — Kuala Lumpur and Selangor both have a Gombak — so anything keyed by district must key by
   state and district together. See dkey() in js/util.js. */
$prfNew = $prfSkip = $prfDistrict = $prfDupe = 0;
foreach ($prf as $i => $r) {
    if (isset($prfHit['used'][$i])) continue;
    $at = gazPlace($r['name'], $gaz);
    if ($at === null) { $prfSkip++; continue; }
    // gazPlace() matched a name; this corroborates the point against the district the portal
    // itself assigns it, the same way CAM_FIX corroborates a camera against its own district.
    $near = $distPts[$distKey(portalState($at['state']), $at['district'])] ?? [];
    if (!gazCorroborated($at['lat'], $at['lng'], $near)) { $prfDistrict++; continue; }
    // Same guard the KL merge above uses — see posDupe()'s own comment for the measurement. The
    // portal's own gazetteer publishes an old and a new record for one site, e.g. `Batu Caves` and
    // `Batu Caves (F2)` a metre apart, and portalKey() cannot join them: the `(F2)` suffix only
    // satisfies gazPlace()'s OTHER direction, never this one.
    if (posDupe($stations, 'rainfall', $at['lat'], $at['lng'])) { $prfDupe++; continue; }
    $prfNew++;
    $id = 'prf-' . ($r['code'] ?? md5($r['name']));
    $stations[] = [
        'kind'     => 'rainfall',
        'id'       => $id,
        'name'     => $r['name'],
        'district' => $at['district'],
        'basin'    => null,
        'lat'      => $at['lat'], 'lng' => $at['lng'],
        'status'   => rainStatus($r['hourly']),
        'online'   => $r['hourly'] !== null,
        'hourly'   => $r['hourly'], 'daily' => $r['daily'],
        'code'     => $r['code'], 'source' => 'portal',
        'state'    => portalState($at['state']),
        'updated'  => $r['updated'],
        'pdays'    => $r['days'],
    ];
    // Same map the override pass fills, and for the same reason: the backfill runs after the
    // payload, and `pdays` is unset before then.
    if ($r['graphId'] !== null) $graphIds[$id] = $r['graphId'];
}

/* What the gazetteer holds and what it still owes, counted before the payload goes out. The drip
   itself runs at the end of this file, after the echo, so it cannot report on itself. */
$gazDone = [];
foreach ($stored as $su => $sr) {
    if (str_starts_with($su, GAZ_KEY)) $gazDone[substr($su, strlen(GAZ_KEY))] = 1;
}
// Only the rows that found no home. A matched row needs no coordinate: it already has one.
$gazNames = [];
foreach ($prf as $i => $r) if (!isset($prfHit['used'][$i])) $gazNames[] = $r['name'];
/* The station search lives under /wp-content/, so it answers only while the WordPress portal is the
   one up. It was parked 2026-11-02 and follows `$legacyUp` since 2026-11-10. The 542 rows already in
   the table still place a station through gazPlace() either way. */
$gazAsk = $legacyUp ? gazWanted($gazNames, $gazDone, GAZ_FILL) : [];

/* What the archive already seeded and which stations are next, counted before the payload goes out.
   `$graphIds` is the map the two placement passes filled — the station's own `graphId` key is
   unset before this point, which is why that map exists. The drip itself runs at the end of this
   file, after the echo, so it cannot report on itself — the same split GAZ_ above uses. */
$histDone = [];
foreach ($stored as $su => $sr) {
    if (str_starts_with($su, HIST_KEY)) $histDone[substr($su, strlen(HIST_KEY))] = 1;
}
$histTodo = [];
foreach ($graphIds as $id => $g) {
    if (isset($histDone[$id])) continue;
    $histTodo[$id] = $g;
    if (count($histTodo) >= HIST_FILL) break;
}

/* Being stamped is not the same claim as having answered. seriesParse('') returns [] on a failed
   request, seedRebase() then returns [] too, zero rows are written, and the stamp below is written
   regardless — the same rule pageRow() states for a page that never answers, and the right one:
   a request that dies must not be asked again on every refresh forever. But it means `seeded`
   climbing to count($histDone) and `pending` reaching 0 look exactly like a finished backfill even
   where a table moved and every request came back empty — the graphId integer-cast fault Task 9
   found, with the detection removed. That one silently left 23% of stations seeded with nothing.
   Queried rather than trusted: does the archive hold a #c row for this station AT ALL, not windowed
   to ACC_READ (80h) the way $odo above is — a station seeded days ago and never polled live since
   reads empty there, and looks like a fresh failure on a seed that was fine. */
$histEmpty = 0;
if ($histDone) {
    $keys = array_map(fn($id) => $id . '#c', array_keys($histDone));
    $ph   = implode(',', array_fill(0, count($keys), '?'));
    $chk  = $db->prepare("SELECT DISTINCT station FROM level WHERE station IN ($ph)");
    $chk->execute($keys);
    $withRows = array_flip($chk->fetchAll(PDO::FETCH_COLUMN));
    foreach (array_keys($histDone) as $id) if (!isset($withRows[$id . '#c'])) $histEmpty++;
}

// --- Rainfall history --------------------------------------------------------------------------
// Rain now is the river's rise in an hour, so this is the earlier signal of the two — worth keeping
// even though nothing computes a trend from it. Same table, same window; only the bucket differs.
foreach ($stations as &$s) {
    if ($s['kind'] !== 'rainfall' || !isset($s['hourly'])) continue;
    $key = $s['id'];
    $ts  = readTs($s['updated'] ?? null, $now);
    // This poll's own reading is not in the table yet, so it is appended to every series read here.
    $pts = array_merge($hist[$key] ?? [], [[$ts, (float)$s['hourly']]]);
    $s['history'] = sparkPoints($pts, $now, RAIN_BUCKET, false, fn($v) => rainStatus($v));
    $samples[$key] = [$ts, (float)$s['hourly']];

    /* Five nested windows, computed here because the client works nothing out. Each entry is
       [mm, derived, spanHours], and null where nothing can answer honestly. `derived` is a ladder
       of three rungs rather than a flag, and the card prints one asterisk per rung: 0 read straight
       off a feed, 1 this app worked it out over the whole window, 2 this app worked it out over a
       shorter window and the readout names the span it really covered.
       The five keys are declared up front so the order is fixed whatever any of them resolves to. */
    $acc = ['h1' => null, 'h3' => null, 'day' => null, 'h24' => null, 'h72' => null];
    $acc['h1'] = [round((float)$s['hourly'], 1), 0, null];
    if (($s['daily'] ?? null) !== null) $acc['day'] = [round((float)$s['daily'], 1), 0, null];

    /* The 3 hour window. Selangor publishes its own total, and it is read straight off the feed.
       Everything else measures it from the running total, which is exact.
       accHours() is gone. It added one rolling hour per clock hour, which only tiles where the
       readings sit exactly an hour apart. They sit a median 46 minutes apart, so every boundary
       counted about 14 minutes of rain twice — zero error on a dry station and up to 60 mm during
       heavy rain, which is the worst shape an error can take here. */
    if (($s['hour3'] ?? null) !== null) {
        $acc['h3'] = [round((float)$s['hour3'], 1), 0, null];
    }

    /* The running total. A portal station builds one from the midnight column — see portalOdo().
       A Selangor station that took no portal reading keeps using the year-to-date odometer the
       detail endpoint publishes. Both are numbers that only climb, so accWindow() reads either. */
    $run = null;
    $odoSays = null;   // rainBacked()'s answer, where this station has a running total to ask
    if (($s['source'] ?? '') === 'portal' && ($s['daily'] ?? null) !== null) {
        // end() takes its argument by reference, so both series go into a variable first. Passing
        // an expression there is a PHP notice and a value this code would then read as null.
        $cSeries = $odo[$key . '#c'] ?? [];
        $dSeries = $odo[$key . '#d'] ?? [];
        $prev    = $cSeries ? end($cSeries) : null;
        $prevD   = $dSeries ? end($dSeries) : null;
        $run     = portalOdo(
            $prev[1]  ?? null,
            $prevD[1] ?? null,
            (float)$s['daily'],
            // Oldest first, so yesterday is the last of the six.
            ($s['pdays'] ?? []) ? end($s['pdays']) : null,
        );
        // The daily reading itself, so the next poll knows what it already counted. Its own suffix,
        // for the same reason `#c` has one: no station id ends in `#d`.
        if ($run !== null) $samples[$key . '#d'] = [$ts, (float)$s['daily']];
    } elseif (($s['cumulative'] ?? null) !== null) {
        // The return trip from the portal scale — see rainScaleHeld()'s own comment. $cSeries and
        // $dSeries are read fresh here rather than reused from the branch above, because a station
        // takes exactly one of the two branches per poll.
        $cSeries = $odo[$key . '#c'] ?? [];
        $dSeries = $odo[$key . '#d'] ?? [];
        $prevC   = $cSeries ? end($cSeries) : null;
        $prevD   = $dSeries ? end($dSeries) : null;
        $run     = rainScaleHeld($prevC, $prevD) ? $prevC[1] : (float)$s['cumulative'];
    }

    if ($run !== null) {
        $series = array_merge($odo[$key . '#c'] ?? [], [[$ts, $run]]);
        foreach (['h3' => 10800, 'h24' => 86400, 'h72' => 259200] as $k => $win) {
            if ($acc[$k] !== null) continue;          // the feed already answered this window
            if (($w = accWindow($series, $now, $win, true)) !== null)
                $acc[$k] = [$w[0], $w[2] ? 2 : 1, $w[1]];
        }
        /* Nothing filters the pair. Both long windows anchor to the oldest sample there is, so a
           young archive answers both with one number over one span, each marked short. */
        // $ts and never $now. See rainBacked() for the fault the poll time caused.
        $odoSays      = rainBacked($s['hourly'] ?? null, $series, $ts);
        $s['accFrom'] = $series[0][0];
        $samples[$key . '#c'] = [$ts, $run];
    }

    /* The verdict. The odometer outranks everything: rain that reached it is rain. A denial counts
       only when the reading before this one was denied too, so one odd reading never flips a gauge.
       Rain readings arrive about 15 minutes apart, so the delay costs one reading. A sensor held on
       one value of RAIN_ASK or more for FROZEN_RAIN is stuck, and that check needs no odometer, so
       it reaches the KL gauges too. Sirens and flood gauges take no on-delay: a siren stamps a new
       reading every 8 to 12 hours, and a delay of one would let a stuck relay sound for half a day. */
    $prevB = null;
    foreach ($odo[$key . '#b'] ?? [] as $p) {
        if ($p[0] >= $ts) break;
        $prevB = $p[1];
    }
    if ($odoSays !== null) $samples[$key . '#b'] = [$ts, $odoSays === false ? 1.0 : 0.0];
    $stuck = ($s['hourly'] ?? 0) >= RAIN_ASK && frozen($pts, FROZEN_RAIN);
    $s['backed'] = $odoSays === true ? true
        : ($stuck || ($odoSays === false && $prevB === 1.0) ? false : null);
    // The card says which check failed, and how long the reading held, from this field alone.
    if ($stuck && $odoSays !== true) $s['frozen'] = FROZEN_RAIN;

    $s['acc'] = $acc;
    unset($s['hour3'], $s['cumulative'], $s['pdays']);   // read here, never sent to a browser
}
unset($s);

/* `pdays` rides on a station between the override pass and the block above, and no browser may
   ever see it. The block above drops it for every station it processes, and it skips a station
   holding no hourly reading, so this pass closes that gap. Widening the gate above instead would
   run the history body on a null reading, and `(float) null` would store a fabricated 0.0 mm
   sample on a gauge that reported nothing. */
foreach ($stations as &$s) unset($s['pdays']);
unset($s);

// --- Gauge history -----------------------------------------------------------------------------
// Depth over a flood-prone spot is a level like any other, so it takes the same table, window and
// bucket as a river. A line between two readings is honest: the water really was in between. No
// trend or ETA off it — the marks are 0.15 m and 0.3 m, and a rate against numbers that small from
// a centimetre sensor is mostly noise. The graph answers what a gauge is asked: filling or draining.
foreach ($stations as &$s) {
    // Offline gauges are frozen on old flood readings — several still hold April's 3.55 m. Sampling
    // one every poll would draw a flat line at a number from months ago, which is the one thing a
    // graph of it must not do: a straight line reads as "steady", not as "nobody is listening".
    if ($s['kind'] !== 'gauge' || !isset($s['depth']) || !$s['online']) continue;
    $key = $s['id'];
    $ts  = readTs($s['updated'] ?? null, $now);
    $hist[$key] = array_merge($hist[$key] ?? [], [[$ts, (float)$s['depth']]]);
    $s['history'] = sparkPoints($hist[$key], $now, SPARK_BUCKET, false,
        fn($v) => gaugeStatus($v, $s['warning'] ?? null, $s['danger'] ?? null));
    $samples[$key] = [$ts, (float)$s['depth']];
    /* A flood gauge is checked against itself and nothing else. It took sirenBacked() until
       2026-10-19, and a river 5 km off on another drainage plane is no evidence about water standing
       at one spot. That check called real floods faulty for twelve hours and more. Null and not true
       where the reading moves: the gauge is not confirmed, it is only not caught. */
    $frz = frozen(array_merge($gaugeHist[$key] ?? [], [[$ts, (float)$s['depth']]]), FROZEN_GAUGE);
    $s['backed'] = $frz ? false : null;
    if ($frz) $s['frozen'] = FROZEN_GAUGE;
}
unset($s);

// --- Siren history -------------------------------------------------------------------------------
// A siren is 0 or 1, so this is a log, not a trend. The popup draws it as a band, never a line.
// "Silent for the last 12 hours" is the answer a siren pin is opened for, and the only evidence for
// it used to be a heartbeat timestamp. Out-of-contact sirens are skipped like offline gauges: a
// flat IDLE band from a sensor nobody can hear is a lie.
// ponytail: full-resolution samples. Bucket to the hour if the table bloats.
// The siren's `backed` verdict is worked out after the trend pass below, because it reads each
// river's rate.
foreach ($stations as &$s) {
    if ($s['kind'] !== 'siren' || !$s['online']) continue;
    $key = $s['id'];
    $ts  = readTs($s['updated'] ?? null, $now);
    $hist[$key] = array_merge($hist[$key] ?? [], [[$ts, (float)$s['status']]]);
    $s['history'] = sparkPoints($hist[$key], $now, SPARK_BUCKET, true);
    $samples[$key] = [$ts, (float)$s['status']];
}
unset($s);

/* `lastOn`: when each siren last reported 1, out of everything `.history.db` keeps (RETAIN, 30 days).
   The card's `Last triggered` row reads it. `history` cannot answer, because it holds 12 hours.
   A range on the key and not a LIKE, so SQLite walks the primary key. Measured at 3 ms on 2,225
   siren rows. A siren sounding on this poll is answered by its own status, not by this field. */
$lastOn = $db->query("SELECT station, MAX(ts) FROM level WHERE station >= 'siren-' AND station < 'siren.'
                      AND level > 0 GROUP BY station")->fetchAll(PDO::FETCH_KEY_PAIR);
foreach ($stations as &$s) {
    if ($s['kind'] === 'siren') $s['lastOn'] = isset($lastOn[$s['id']]) ? (int)$lastOn[$s['id']] : null;
}
unset($s);

// --- Sites -------------------------------------------------------------------------------------
// A rainfall gauge, a river gauge and sometimes a camera share one mast, and every feed publishes
// them as separate stations at the same point. 113 pairs hold two or more, and another 46 sit a few
// metres apart because two feeds typed the same mast differently. One place, one `site` key, one
// pin.
//
// Grouped greedily in build order, so the first station at a spot defines it. Measured on 671
// placed stations: 0 m leaves 546 pins, 25 m leaves 435, 50 m leaves 417, then it crawls — 414 at
// 75 m, 408 at 100 m — until 200 m swallows separate installations. The distribution is bimodal:
// sensors are bolted to one mast or hundreds of metres apart, so almost everything worth merging is
// inside 25 m. 50 m buys the 18 masts that straddle a river or span one compound.
$sites = [];
foreach ($stations as &$s) {
    $s['site'] = null;
    if (!$s['lat'] || !$s['lng']) continue;
    foreach ($sites as $key => [$lat, $lng]) {
        $m = hypot($lat - $s['lat'], ($lng - $s['lng']) * cos(deg2rad($lat))) * 111000;
        if ($m <= SITE_M) { $s['site'] = $key; continue 2; }
    }
    $sites[$s['id']] = [$s['lat'], $s['lng']];   // its own id keys the site it starts
    $s['site'] = $s['id'];
}
unset($s);

// One title for each place, computed here once so that the browser and a push message agree.
$bySite = [];
foreach ($stations as $i => $s) $bySite[$s['site'] ?? $s['id']][] = $i;
foreach ($bySite as $at) {
    $name = siteName(array_map(fn($i) => $stations[$i], $at));
    foreach ($at as $i) $stations[$i]['siteName'] = $name;
}

// --- Trend -------------------------------------------------------------------------------------
// Runs last, over whichever reading won: a rate computed from a level we then overrode would be a
// rate for a number nobody is shown.
// slope and assess are named functions defined above, near ?cam=, so the ?shots= endpoint can reach
// them too. That endpoint returns early and never enters the refresh path below.

foreach ($stations as &$s) {
    if ($s['kind'] !== 'river') continue;
    $key = $s['id'];
    $lvl = $s['level'];
    $s['rate'] = $s['eta'] = null;
    $s['rising'] = false;
    $s['history'] = [];
    $s['ratio'] = ($lvl !== null && ($s['danger'] ?? null)) ? round($lvl / $s['danger'], 3) : null;
    if ($lvl === null) continue;

    $ts = readTs($s['updated'] ?? null, $now);
    $points = $hist[$key] ?? [];
    // Same stamp as the last sample means the same reading came back. Append nothing.
    if (!$points || end($points)[0] !== $ts) $points[] = [$ts, $lvl];
    $hist[$key] = $points;
    $last = count($points) - 1;

    // Hours to its own danger mark at the current rate. Reported whenever it is climbing at all, so
    // the popup can say "4 h away" on a station that isn't flagged — the flag is a cutoff on this
    // number, and a cutoff nobody can see the other side of is just an assertion.
    $mark = $s['danger'] ?? $s['warning'] ?? $s['alert'] ?? null;
    [$rate, $eta] = assess($points, $last, $mark);
    $s['rate'] = $rate === null ? null : round($rate, 3);
    $s['eta']  = $eta;
    // Two consecutive polls, both inside the cutoff. One is a spike.
    $prev = $last > 0 ? assess($points, $last - 1, $mark)[1] : null;
    $s['rising'] = $eta !== null && $eta <= RISE_ETA && $prev !== null && $prev <= RISE_ETA;
    // The SPHTN arrow no longer stands in at cold start: "Rising" is now a claim about reaching a
    // danger mark within hours, and a bare direction arrow is no evidence for that.
    // [unix seconds, metres, status] — the graph plots against the clock, so it needs the clock, and
    // the readout names the band each sample was in.
    $s['history'] = sparkPoints($points, $now, SPARK_BUCKET, false,
        fn($v) => wlStatus($v, $s['alert'] ?? null, $s['warning'] ?? null, $s['danger'] ?? null));
    $samples[$key] = [$ts, $lvl];
}
unset($s);

/* Does the water agree that a siren is sounding? Decided after the trend pass, so the river
   statuses are final (the national override already ran) and each river carries its rate. The
   client reads the flag, exactly as it reads `rising`. Only a siren that claims to sound is asked.
   Every placed river is listed once as [lat, lng, status, rate]. 212 sirens against 109 rivers is
   23k distance tests, and building the list inside the loop would build it 212 times. */
$riverMarks = [];
foreach ($stations as $r) {
    if ($r['kind'] === 'river' && $r['lat'] && $r['lng'])
        $riverMarks[] = [$r['lat'], $r['lng'], (int)$r['status'], $r['rate'] ?? null];
}
foreach ($stations as &$s) {
    if ($s['kind'] === 'siren' && $s['online'])
        $s['backed'] = $s['status'] > 0 ? sirenBacked($s['lat'], $s['lng'], $riverMarks) : null;
}
unset($s);

// --- State + district tidy-up -------------------------------------------------------------------
// No feed publishes a state, so it is taken from *which feed placed the pin*, which is knowledge we
// already have and not a guess from the name: the Selangor API only covers Selangor, SPHTN only
// covers KL and Putrajaya. Guessing from district names would be worse than useless here — KL has a
// Gombak constituency and Selangor has a Gombak district, and they are different places.
// It is stamped where the station is *built*, not here: `source` is later overwritten to 'national'
// wherever that portal's reading wins, which would have relabelled every matched KL river Selangor.
// Known imprecision: SPHTN publishes a few stations just over the KL border (Bentong is in Pahang)
// and they end up filed under Kuala Lumpur. Better a station in the wrong list than one nowhere.
//
// Case is normalised at the same time because the two feeds disagree — "HULU SELANGOR" against
// "Bukit Bintang" — and a filter list mixing both reads as two different data sets.
foreach ($stations as &$s) {
    $s['state'] ??= 'Selangor';                  // set by the SPHTN block; everything else is Selangor
    $s['district'] = $s['district']
        ? mb_convert_case(trim($s['district']), MB_CASE_TITLE, 'UTF-8')
        : null;
}
unset($s);

// Freshness of the readings themselves (upstream stamps them "d/m/Y H:i:s"), not just of our fetch.
/* `$feedTs` is the same newest stamp, per feed, since 2026-10-14. js/net.js raises a notice when a
   feed's newest reading passes FEED_LATE_MS against the reader's own clock. So the notice also
   rises when this server stops answering and no new payload arrives at all. */
$sourceTs = 0;
$feedTs = [];
foreach ($stations as $s) {
    if (empty($s['updated'])) continue;
    $d = DateTime::createFromFormat('d/m/Y H:i:s', $s['updated']);
    if (!$d) continue;
    $sourceTs = max($sourceTs, $d->getTimestamp());
    $f = $s['source'] ?? '';
    if ($f !== '') $feedTs[$f] = max($feedTs[$f] ?? 0, $d->getTimestamp());
}

/* Weather onto stations. Two joins, because the two feeds key differently. The nowcast joins by
   distance, since MET places its points by town and nothing links them to a station code. The
   forecast joins by district, which needs no coordinates at all.
   This adds no alert surface. Nothing here touches a status, a colour or a count. */
$metMatched = $metDayMatched = 0;

foreach ($stations as &$s) {
    $met = [];

    if ($metPts && $s['lat'] && $s['lng']) {
        $hit = metNearest($s['lat'], $s['lng'], $metPts);
        if ($hit) {
            [$p, $km] = $hit;
            /* The join carries `now` and `hr1` whenever a point is in reach, because the card gives
               each of them a column and "clear" is an answer. Only the span keys — rung, from, to,
               open — depend on there being rain to describe, and metSpan() returns null when there
               is not. The `+` operator keeps the left side, so the two copies of `now` agree by
               construction.
               `stamp` is MET's own issue time for this nowcast, which the card's ⋮ menu prints. It
               is not our poll time and must not become one: this page is cached for SCRAPE_TTL, so a
               reader would otherwise be told a forecast was minutes old when MET issued it an hour
               ago. metPoints() drops any marker whose stamp will not parse, so a point that reaches
               here always has one. */
            $span = metSpan($p['rungs'], $p['clocks']);
            $met = ['at'  => $p['name'], 'km'  => round($km, 1), 'stamp' => $p['stamp'],
                    'now' => $p['rungs'][0], 'hr1' => $p['rungs'][2]] + ($span ?: []);
            $metMatched++;
        }
    }

    /* Kuala Lumpur is one district to MET and thirteen constituencies to JPS — Segambut, Batu,
       Setiawangsa and the rest. Every one of them carries state "Kuala Lumpur", so the state is
       the key there. Every other station keys on district name alone.
       That is safe here, for two measured reasons. MET publishes 157 district
       rows and repeats no name among them, so its map cannot collide with itself. Our own station
       set holds exactly one ambiguous district name, "gombak", which sits in Selangor and in Kuala
       Lumpur. The branch above already separates those two. Re-measure both counts before you widen
       this join to another state. */
    $dk = $s['state'] === 'Kuala Lumpur' ? 'kuala lumpur' : strtolower(trim((string)$s['district']));
    if (isset($metDay[$dk])) {
        $met += $metDay[$dk];
        $metDayMatched++;
    }

    if ($met) $s['met'] = $met;
}
unset($s);

/* The last step before the bytes leave: text that a page will treat as markup is made plain, and a
   station with an id the client cannot carry is dropped and logged. This runs after every join, so it
   changes no name that a join compared. */
$stations = array_values(array_filter($stations, function ($s) {
    if (idShape($s['id'] ?? null) && (!isset($s['site']) || idShape($s['site']))) return true;
    error_log('payload: dropped a station with an id off the allowed shape');
    return false;
}));
$stations = array_map(fn($s) => plainDeep($s), $stations);
$warnAll  = array_map(fn($w) => plainDeep($w, true), $warnAll);
$notices  = plainDeep($notices);

$payload = json_encode([
    'fetched'  => date('c'),
    'stations' => $stations,
    // payloadBody() edits the run from cacheAge to forceWhy in the stored bytes. Keep those five keys
    // together, in this order and straight after `stations`, or every cached read takes the slow path.
    'cacheAge' => 0,
    'ttl'      => TTL,
    'upstreamOk' => true,
    'forced'   => $force,
    // forceWhy explains a refusal. A successful force has nothing to explain, so it publishes null
    // rather than the self-check label ('ok', 'first' or 'clock moved') forceAllowed() returned.
    'forceWhy' => $force ? null : ($forceWhy ?: null),
    'sourceUpdated' => $sourceTs ? date('c', $sourceTs) : null,
    'feeds'    => array_map(fn($t) => date('c', $t), $feedTs),
    'tookMs'   => (int)round((microtime(true) - $t0) * 1000),
    // Published so the map can draw the mast radius it actually grouped by, rather than keeping a
    // second copy of this number client-side for the two to drift apart.
    'siteM'    => SITE_M,
    // Diagnostics only, like siteM and ttl above: the box this endpoint bounds Nominatim results
    // to, published so curl or the Developer section's Raw payload link shows the real numbers. No
    // client script reads it. js/ui.js's out-of-area message is a hand-written list of state names,
    // which a box cannot generate — a box has no idea it covers "Selangor".
    'box'      => BOX,
    'endpoints' => [
        'StationRainfalls'  => count($rainfallList),
        'StationRiverLevels'=> count($riverList),
        'StationSirens'     => count($get('StationSirens')),
        'StationFloodGauges'=> count($get('StationFloodGauges')),
        'CCTVS'             => count($get('CCTVS')),
    ],
    'details'  => ['requested' => count($detailUrls), 'ok' => count(array_filter($details))],
    // Scrapers fail by returning nothing, so the counts are the alarm: klAdded 0 or natMatched 0
    // means a table layout moved, not that the rivers went quiet.
    'sources'  => [
        'kl'       => ['parsed' => count($kl), 'added' => $klAdded, 'merged' => $klDupes, 'cameras' => count($klCams)],
        // `placed` is how many rivers the portal alone knew about, pinned from the gazetteer.
        // `district` is a different failure from `unplaced`: gazPlace() found a name match, but
        // gazCorroborated() would not stand behind the point — see gazCorroborated()'s own comment.
        // `dupe` is a fourth, and the newest: gazPlace() and gazCorroborated() both agreed, but
        // posDupe() found the point already belongs to a station this app holds — see its own
        // comment for the measurement that added this counter.
        // `unmapped` is what is left once a code corrected a station, placed a new one, or was
        // refused by the district or duplicate check — no coordinate for it anywhere in the
        // gazetteer yet.
        'national' => ['parsed' => count($nat), 'applied' => count($natUsed),
                       'placed' => $natNew, 'unplaced' => $natSkip, 'district' => $natDistrict,
                       'dupe' => $natDupe,
                       'unmapped' => count($nat) - count($natUsed) - $natNew - $natDistrict - $natDupe],
        'met'      => ['parsed' => $metParsed, 'fresh' => count($metPts), 'matched' => $metMatched],
        'metday'   => ['parsed' => count($metDay), 'matched' => $metDayMatched],
        // The MET source alone, never the merged total. This counter is the per-source alarm and
        // 0 means data.gov.my moved something. Counting the merge masks that forever, because the
        // JPS mirror keeps the number above 0 on its own.
        'metwarn'  => ['parsed' => count($warnMet)],
        // `parsed` is the alarm for a layout change. `applied` is how many stations took a portal
        // reading. `clash` counts every ambiguity portalMatch() logs: a code two rows or two
        // stations share, a name two rows share, a code match overriding a weaker name match on
        // one station, and two stations claiming one row. `placed` and `unplaced` are the rows the
        // portal alone knew about — gazPlace() pinned one, or the row is counted and dropped.
        // `district` is a third, different count: gazPlace() pinned a point, but gazCorroborated()
        // refused it — a coordinate found and not trusted, not a coordinate that was never found.
        // `dupe` is a fourth: gazPlace() and gazCorroborated() both agreed, but posDupe() found the
        // point already belongs to a station this app holds, most often the portal's own OLD and
        // NEW record for one site — see posDupe()'s own comment.
        'portalrf' => ['parsed' => count($prf), 'applied' => $prfUsed,
                       'clash'  => count($prfHit['clash']),
                       'placed' => $prfNew, 'unplaced' => $prfSkip, 'district' => $prfDistrict,
                       'dupe'   => $prfDupe],
        // `pending` is what the NEXT drip will ask for, capped at GAZ_FILL. It reaching 0 is the
        // backfill finishing, which is success — see watch.php in Task 10.
        'gaz' => ['stations' => (int)$db->query('SELECT COUNT(*) FROM station')->fetchColumn(),
                  'asked'    => count($gazDone), 'pending' => count($gazAsk)],
        // `pending` reaching 0 is the seed finishing, which is success — see watch.php in Task 10.
        // `empty` is a station already stamped seeded that holds no #c row at all — seriesParse('')
        // returns [] on a failed request, seedRebase() then returns [] too, and the stamp is written
        // regardless. Without this, `seeded` climbing and `pending` reaching 0 look exactly like a
        // finished backfill even when every request failed. See $histEmpty's own comment above.
        'hist' => ['seeded' => count($histDone), 'pending' => count($histTodo), 'empty' => $histEmpty],
        // The JPS mirror of the MET bulletins, and the JPS flood forecast. Read `parsed` as
        // `met.parsed` reads. 0 means the scrape found nothing, which on these feeds is a real and
        // common state. `old` below is what names a feed that has stopped moving.
        'jpsmet'    => ['parsed' => count($warnJps)],
        'floodalert' => ['parsed' => count($warnFlood)],
        // Empty on a healthy poll. A key here names a source that answered with nothing recent,
        // which a parse counter cannot see: a week-old bulletin parses as well as a fresh one.
        'old'       => $pagesOld,
        // Empty on a healthy poll. A key here names a table the map is drawing from a stored copy.
        'stale'    => $pagesStale,
    ],
    // A regional notice, not a station reading. isHot() and every count in alerts() read the
    // station list alone, and this key feeds neither — see js/alerts.js for the rule.
    'warnings' => $warnAll,
    // Empty on a healthy poll, so a reader of this key needs no special case. See noticeOf().
    'notices'  => $notices,
    'offline'  => count(array_filter($stations, fn($s) => !$s['online'])),
], JSON_UNESCAPED_SLASHES);

$ins = $db->prepare('INSERT OR IGNORE INTO level (station, ts, level) VALUES (?, ?, ?)');
$db->beginTransaction();
foreach ($samples as $k => [$ts, $v]) $ins->execute([$k, $ts, $v]);
$db->exec('DELETE FROM level WHERE ts < ' . ($now - RETAIN));
$db->commit();

/* The id to URL map the ?cam= handler reads. This uses the same stations the payload carries, so
   the two cannot disagree. Write a temporary file and rename it. A reader can arrive while this
   runs, and rename is atomic on one filesystem. */
$camMap = [];
foreach ($stations as $s) {
    if ($s['kind'] === 'camera' && !empty($s['image'])) {
        $camMap[(int)explode('-', $s['id'])[1]] = $s['image'];
    }
}
$camTmp = CAM_URLS . '.' . getmypid();
if (file_put_contents($camTmp, json_encode($camMap), LOCK_EX) === false || !@rename($camTmp, CAM_URLS)) {
    @unlink($camTmp);
}

/* A temporary file and a rename, the way `.cams.json` is written above. Three readers take this file
   with no lock, and `LOCK_EX` binds nobody who does not ask for it. So a reader inside the write
   window read half a file, decoded nothing, and served a payload with no stations.
   The direct write is the fallback for Windows. It refuses a rename over a file that a reader holds
   open, and a lost write rebuilds the whole payload on the next poll. */
$cacheTmp = CACHE . '.' . getmypid();
if (file_put_contents($cacheTmp, $payload) === false || !@rename($cacheTmp, CACHE)) {
    @unlink($cacheTmp);
    file_put_contents(CACHE, $payload, LOCK_EX);
}
/* Not sendPayload(): captureShots() still has to run below, so this exit must not exit either. The
   validators come from the same function as the other two exits.
   The guard is for the deploy target. There the fastcgi branch above answers a reader from stale
   cache, closes the connection, and falls through to here to rebuild. It has already set these
   headers for that reader. Setting them again after the connection closes warns in the log and
   reaches nobody. `headers_sent()` is true exactly in that case and false on every other path. */
if (!headers_sent()) payloadValidators($payload);
echo $payload;

/* Last, and still inside the refresh lock. The payload is already on the wire, so nothing the map
   needs is waiting on this — but with no `fastcgi_finish_request` under Herd the connection cannot
   actually be closed, so one poll in six takes a few seconds longer than the rest. That is the cost
   of not having a background worker; a cron on api.php would spend it where nobody is watching.
   `ignore_user_abort` so a client that gave up doesn't leave a half-written capture behind. */
ignore_user_abort(true);
flush();

/* The push sender, BEFORE the camera capture and still inside the refresh lock. The payload is already
   on the wire, so nothing a reader waits on is held up. It runs first because the capture is the slow
   step: on 2026-11-04 a cold rebuild plus a capture hit PHP's 30 second limit inside shots.php, and
   a sender queued behind it never ran. A flood warning must not wait on the camera archive. See
   pushSend() in push.php for what it does and when it stays quiet. */
pushSend($db, $stations, $now);
captureShots($stations);

/* The gazetteer drip. At the END of a refresh, never on a reader's poll, and never as a burst —
   exactly the rule captureShots() obeys for the camera archive.
   forceAllowed() at its own window is the site-wide guard, the same one ?force=1 and ?place= use.
   A stamp file caps the rate however many readers arrive at once, and the refresh lock already
   stops two rebuilds running together. */
[$gazOk] = forceAllowed($now, is_file(GAZ_STAMP) ? filemtime(GAZ_STAMP) : null, GAZ_EVERY);
if ($gazOk) {
    $ask = $gazAsk;
    if ($ask) {
        touch(GAZ_STAMP);
        $urls = [];
        foreach ($ask as $p) $urls[$p] = gazUrl($p);
        $got = fetchAll($urls, 3, false);
        $put = $db->prepare('INSERT OR REPLACE INTO station (name, lat, lng, district, state)
                             VALUES (?, ?, ?, ?, ?)');
        $db->beginTransaction();
        foreach ($ask as $p) {
            foreach (gazParse($got[$urls[$p]] ?? '') as $g) {
                // Three states, because that is the map. The endpoint answers for the country.
                if (!preg_match('/selangor|kuala lumpur|putrajaya/i', $g['state'])) continue;
                $put->execute([$g['name'], $g['lat'], $g['lng'], $g['district'], $g['state']]);
            }
            // Stamped whether or not it answered, the same rule pageRow() states: a prefix that
            // never answers must not be asked again on every refresh forever.
            $keep->execute([GAZ_KEY . $p, $now, '1']);
        }
        $db->commit();
    }
}

/* The history seed. One request per station, ONE TIME EVER, dripped exactly like the gazetteer
   above. A full per-station fetch on every refresh costs 28 MB, which is about 2.7 GB each day at
   one government host. That is the camera stampede in slow motion, and it is the thing this app
   has a rule against. At 5 stations per refresh the 425 stations complete in about 21 hours.
   The seed is what makes a 24 hour and a 72 hour window answer on the FIRST poll rather than after
   two days of ordinary polling. */
[$histOk] = forceAllowed($now, is_file(HIST_STAMP) ? filemtime(HIST_STAMP) : null, HIST_EVERY);
if ($histOk) {
    $todo = $histTodo;
    if ($todo) {
        touch(HIST_STAMP);
        $urls = [];
        foreach ($todo as $id => $g) $urls[$id] = seriesUrl($g);
        $got = fetchAll($urls, 3, false);
        $ins2   = $db->prepare('INSERT OR IGNORE INTO level (station, ts, level) VALUES (?, ?, ?)');
        // The earliest sample this app has already stored for a station's running total, if any —
        // read fresh per station rather than off $odo, which only holds ACC_READ (80h) of it. A
        // station polled for days before its turn in the drip comes up would lose the join if this
        // read the windowed copy instead of the table itself. It would also miss a station getting
        // its first-ever #c sample on this very request: $odo was loaded before this poll wrote
        // its own live samples, so a fresh table read is the only copy that can see one just written.
        $first2 = $db->prepare('SELECT ts, level FROM level WHERE station = ? ORDER BY ts LIMIT 1');
        $db->beginTransaction();
        foreach ($todo as $id => $g) {
            $pts = seriesParse($got[$urls[$id]] ?? '');
            $key = $id . '#c';

            // Disjoint buckets add up, so a running total is a running sum. This is the ONE place
            // in this app that adds rainfall readings together, and it is allowed because these
            // buckets do not overlap. Everything else takes a difference — see accWindow(). The
            // arithmetic that turns $pts and the earliest live sample into rows to insert is pure,
            // so it lives in seedRebase() beside seriesParse(), where --selftest can reach it
            // offline rather than only by watching a live drip.
            $first2->execute([$key]);
            $row       = $first2->fetch(PDO::FETCH_NUM);
            $firstLive = $row !== false ? [(int)$row[0], (float)$row[1]] : null;
            foreach (seedRebase($pts, $firstLive) as [$ts2, $v]) {
                $ins2->execute([$key, $ts2, $v]);
            }
            // Stamped whether or not it answered, the same rule pageRow() states.
            $keep->execute([HIST_KEY . $id, $now, '1']);
        }
        $db->commit();
    }
}
