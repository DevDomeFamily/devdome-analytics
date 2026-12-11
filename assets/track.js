/*
 * analytics.processdome.com client tracker.
 * Drop into any site:
 *   <script src="https://analytics.processdome.com/track.js" data-site="productdome.com" defer></script>
 *
 * Sends: pageview, amazon_outbound_click,
 *        safari_overlay_shown, safari_open_click, android_intent_click,
 *        internal_click, search, 404_hit.
 */
(function () {
  // document.currentScript is only set while this tag executes, so it is read here, before the
  // prerender wait below may defer the rest of the tracker to a later event.
  var CURRENT_SCRIPT = document.currentScript;
  function run() {
  // One-shot per page load: if track.js is included or injected twice (the connector tag AND a manually
  // pasted tag, or a plugin double-enqueue), each copy fires its own pageview ~seconds apart, inflating
  // pageview counts. Guard on a window flag so exactly one instance runs per document.
  if (window.__ddTrackerLoaded) return;
  window.__ddTrackerLoaded = true;
  // Owner device opt-out (M056, 20 Oct 2026): open any page of the site with #dd-ignore once and this browser is
  // never counted again (#dd-unignore turns it back on). A local flag only; nothing leaves the device.
  try {
    var hsh = location.hash;
    if (hsh === "#dd-ignore") { localStorage.setItem("dd_ignore", "1"); }
    else if (hsh === "#dd-unignore") { localStorage.removeItem("dd_ignore"); }
    if (localStorage.getItem("dd_ignore") === "1") return;
  } catch (_) {}
  var SCRIPT = CURRENT_SCRIPT;
  // The connector injects this tag with `async`, where document.currentScript is null at run time, so
  // it prints window.__DDCFG just before the tag. Prefer that; fall back to the script's own data-*
  // attrs for manually-pasted (defer) tags on non-WP sites.
  // 29 Oct 2026: plugin 1.1.8+ prints the config under a per-site random global named by the tag's data-c
  // attribute (a fixed window.__DDCFG was one block-list text rule away from breaking every site). The
  // async tag has no currentScript, so the tag is found by its data-c; window.__DDCFG stays for older plugins.
  // 21 Nov 2026: speed plugins rewrite the page around this tag. Some merge this file into a bundle or rebuild the
  // tag, so data-c is gone (WP-Optimize, its default minify); some move the settings block below the tag, so the
  // named global does not exist yet. The tracker then ran on its defaults and posted every page view to
  // <this site>/api/event, a 404 (live case: 137 clicks and no page view in a week). So: (1) when no tag names the
  // settings, the settings object is found by its shape; (2) when they are still missing and this tag carries none of
  // its own, the tracker looks again later (see the wait below) before using defaults.
  // Codex audit, same day: a hand-pasted tag that carries its settings as attributes (and no data-c) is left out of
  // both additions. It never takes settings found by shape and never waits, whatever else is on the page.
  var tagOwn = !!(SCRIPT && !SCRIPT.getAttribute("data-c") && (SCRIPT.getAttribute("data-site") || SCRIPT.getAttribute("data-site-id") || SCRIPT.getAttribute("data-endpoint")));
  var CFG = {}, cfgFound = false;
  try {
    var cn = SCRIPT && SCRIPT.getAttribute("data-c");
    if (!cn) {
      var cs = document.querySelectorAll("script[data-c]");
      for (var ci = 0; ci < cs.length; ci++) {
        var nm = cs[ci].getAttribute("data-c");
        if (nm && window[nm] && typeof window[nm] === "object") { cn = nm; if (!SCRIPT) SCRIPT = cs[ci]; break; }
      }
    }
    if (cn && window[cn] && typeof window[cn] === "object") { CFG = window[cn]; cfgFound = true; }
    else if (window.__DDCFG && typeof window.__DDCFG === "object") { CFG = window.__DDCFG; cfgFound = true; }
    else if (!tagOwn) {
      // By shape. Where this tag names its site or its endpoint, the settings must agree with it. Two different
      // settings objects = neither is trusted (the same object under two names is one).
      var want = SCRIPT && (SCRIPT.getAttribute("data-site-id") || SCRIPT.getAttribute("data-site")), wantEp = SCRIPT && SCRIPT.getAttribute("data-endpoint"), hit = null, clash = false;
      var sameUrl = function (a, b) { try { return new URL(a, location.href).href === new URL(b, location.href).href; } catch (_) { return a === b; } };
      var wk = Object.keys(window);
      for (var wi = 0; wi < wk.length; wi++) {
        try { // a cross-origin parent or frame throws on any property read
          var wv = window[wk[wi]];
          if (wv && wv !== hit && typeof wv === "object" && typeof wv.endpoint === "string" && typeof wv.siteId === "string" && "fp" in wv && "cookieless" in wv && (!want || wv.siteId === want) && (!wantEp || sameUrl(wv.endpoint, wantEp))) {
            if (hit) clash = true;
            hit = wv;
          }
        } catch (_) {}
      }
      if (hit && !clash) { CFG = hit; cfgFound = true; }
    }
  } catch (_) { if (window.__DDCFG && typeof window.__DDCFG === "object") { CFG = window.__DDCFG; cfgFound = true; } else CFG = {}; }
  if (!cfgFound && !tagOwn && !run.x && (run.w || 0) < 3) {
    // Not there yet. Look again when the document is parsed, then at load, then once more after the other load
    // handlers have run. One limit for the whole wait: 3 seconds after the first miss the tracker starts on what it
    // has, so a stalled or slow page never holds the page view longer than that.
    var st = run.w || 0, rs = document.readyState;
    window.__ddTrackerLoaded = false; // nothing has started: the later attempt, or another copy of the tag, may run
    if (!st && rs !== "complete") setTimeout(function () { run.x = 1; run(); }, 3000);
    if (rs === "complete") { run.w = 3; setTimeout(run, 0); }
    else if (!st && rs === "loading") { run.w = 1; document.addEventListener("DOMContentLoaded", run, { once: true }); }
    else if (st < 2) { run.w = 2; window.addEventListener("load", run, { once: true }); }
    return;
  }
  var SITE   = CFG.site || (SCRIPT && (SCRIPT.getAttribute("data-site") || SCRIPT.getAttribute("data-site-id"))) || location.hostname;
  var API    = CFG.endpoint || (SCRIPT && SCRIPT.getAttribute("data-endpoint")) || resolveDefaultEndpoint();
  var SITE_ID = CFG.siteId || (SCRIPT && SCRIPT.getAttribute("data-site-id")) || SITE;
  // DevDome Account ID (DD + 8 digits) — public, routes events into the owning account at ingest.
  var ACCOUNT = CFG.account || (SCRIPT && SCRIPT.getAttribute("data-account")) || null;
  // When the WP connector injects __DDCFG.fp it also prints an INLINE first-party outbound-click detector
  // (beacons same-origin → ad-blockers/privacy browsers can't drop it). That owns outbound clicks, so
  // track.js must NOT also fire them here (double count). track.js still does pageviews/engagement.
  var FP_CLICKS = !!(CFG.fp);
  // The site's click switches (review 2026-09-11, synced from the plugin copy 2026-10-02): the connector
  // prints them in __DDCFG; manually pasted tags may carry data-click-tracking / data-outbound-tracking.
  // Default on. CLICKS gates internal / search / ad clicks, OUTBOUND gates the outbound (Clicks metric) send.
  var CLICKS   = (CFG.clicks !== undefined) ? !!CFG.clicks : !(SCRIPT && SCRIPT.getAttribute("data-click-tracking") === "false");
  var OUTBOUND = (CFG.outbound !== undefined) ? !!CFG.outbound : !(SCRIPT && SCRIPT.getAttribute("data-outbound-tracking") === "false");

  // Honor "Do Not Track" when the site enabled the switch — bail before any identity or beacon.
  var RESPECT_DNT = (CFG.respectDnt !== undefined) ? !!CFG.respectDnt
    : (SCRIPT && SCRIPT.getAttribute("data-respect-dnt") === "true");
  // "Track AI Referrals" (owner 2026-09-15): sent with every event as ai_ref; the ingest labels a visit that arrived
  // from an AI assistant (ChatGPT, Perplexity, Claude, Gemini, Copilot, ...) as source "ai" only while it is on.
  var AI_REF   = (CFG.ai !== undefined) ? !!CFG.ai : !(SCRIPT && SCRIPT.getAttribute("data-ai-tracking") === "false");
  // The bot detector: the plugin's own copy in first-party mode (data-botd / CFG.botd), else the file next to the endpoint.
  var BOTD_URL = CFG.botd || (SCRIPT && SCRIPT.getAttribute("data-botd")) || "";
  if (RESPECT_DNT && (navigator.doNotTrack === "1" || window.doNotTrack === "1" || navigator.msDoNotTrack === "1" || navigator.globalPrivacyControl === true)) return; // GPC counts like DNT (DeepSeek round 6)

  function resolveDefaultEndpoint() {
    try {
      var src = SCRIPT && SCRIPT.src;
      if (!src) return "/api/event";
      var u = new URL(src);
      return u.origin + "/api/event";
    } catch (_) { return "/api/event"; }
  }

  // --- identity ---------------------------------------------------------
  //
  // TWO MODES. The site owner chooses; the tracker never decides for them.
  //
  //   COOKIELESS (the default for new sites)
  //     Nothing is written to the visitor's device: no cookie, no localStorage,
  //     no sessionStorage. The tracker sends NO id at all, and the server derives
  //     a rotating one from the request (see the worker). "No cookies" is then a
  //     statement about behaviour, not a slogan — which is the only reason it is
  //     allowed to appear on the website.
  //     Cost, stated plainly: a visitor returning tomorrow is a new visitor.
  //
  //   RETURNING VISITORS (opt-in — sets a first-party cookie)
  //     A random id in localStorage + a mirror cookie, so the same person is
  //     recognised across days and the redirect/transit hops on this domain can
  //     log a click under the SAME visit. This is what affiliate attribution
  //     needs. The dashboard warns that enabling it may require consent.
  //
  // The id never rides a shareable URL. The one exception is a same-domain /dd-go buy link the
  // visitor is clicking right now (see the click handler): the session and visitor id go on that
  // redirect so the edge can log the click under the same visit. Cookieless mode appends nothing.
  var COOKIELESS = (CFG.cookieless !== undefined) ? !!CFG.cookieless
    : !(SCRIPT && SCRIPT.getAttribute("data-cookieless") === "false"); // cookieless unless the tag says otherwise (DeepSeek round 5)

  function uid() {
    return (crypto && crypto.randomUUID) ? crypto.randomUUID()
      : (Date.now().toString(36) + Math.random().toString(36).slice(2, 10));
  }
  function readCookie(n) {
    var m = document.cookie.match(new RegExp("(?:^|; )" + n + "=([^;]+)"));
    return m ? decodeURIComponent(m[1]) : null;
  }
  function writeCookie(n, v) {
    try { document.cookie = n + "=" + encodeURIComponent(v) + "; path=/; max-age=63072000; SameSite=Lax" + (location.protocol === "https:" ? "; Secure" : ""); } catch (_) {}
  }
  function getVisitorId() {
    // Cookieless: touch NOTHING. Not even a read — reading localStorage is still
    // "accessing information on the visitor's device", which is the thing the law
    // and the promise are both about. The server supplies the id instead.
    if (COOKIELESS) return null;

    var v = null;
    try {
      var k = "td_vid";
      v = localStorage.getItem(k) || readCookie("dd_vid");
      if (!v) v = uid();
      localStorage.setItem(k, v);
    } catch (_) { v = readCookie("dd_vid") || uid(); }
    writeCookie("dd_vid", v);
    return v;
  }
  function getSessionId() {
    if (COOKIELESS) return null;
    try {
      var k = "td_sid", ts_k = "td_sid_ts";
      var now = Date.now();
      var s = sessionStorage.getItem(k);
      var ts = parseInt(sessionStorage.getItem(ts_k) || "0", 10);
      if (!s || (now - ts) > 30*60*1000) { s = uid(); sessionStorage.setItem(k, s); }
      sessionStorage.setItem(ts_k, String(now));
      return s;
    } catch (_) { return uid(); }
  }

  // --- device / ua ------------------------------------------------------
  function detect() {
    var ua = navigator.userAgent || "";
    var isIOS     = /iPad|iPhone|iPod/.test(ua);
    var isAndroid = /Android/.test(ua);
    var isMobile  = isIOS || isAndroid || /Mobile/.test(ua);
    var inApp     = /(FBAN|FBAV|Instagram|TikTok|Snapchat|Twitter|Line|Reddit|Pinterest|LinkedInApp)/i.test(ua);
    var browser = "other";
    if (/Edg\//.test(ua)) browser = "edge";
    else if (/Chrome\//.test(ua)) browser = "chrome";
    else if (/Firefox\//.test(ua)) browser = "firefox";
    else if (/Safari\//.test(ua) && !/Chrome\//.test(ua)) browser = "safari";
    var os = isIOS ? "ios" : isAndroid ? "android" : /Windows/.test(ua) ? "windows" : /Mac OS/.test(ua) ? "macos" : /Linux/.test(ua) ? "linux" : "other";
    return {
      device_type: isMobile ? "mobile" : "desktop",
      browser: browser, os: os,
      user_agent: ua,
      screen_width: screen.width, screen_height: screen.height,
      language: navigator.language,
      timezone: (Intl.DateTimeFormat().resolvedOptions().timeZone) || null,
      _isIOS: isIOS, _isAndroid: isAndroid, _inApp: inApp
    };
  }

  var DEV = detect();
  var VID = getVisitorId();
  var SID = getSessionId();
  // Build id of THIS file (7 Dec 2026): rides every event as `tb`, so a stale cached or bundled copy can be told
  // from the current one. Change it with every tracker change; the plugin's assets/track.js is the same bytes.
  var TB = "20261211a";
  // Page load id (7 Dec 2026): random, held in memory only (never stored on the device), new for every document
  // load and every client-side route change. Rides the page view and its dwell pings as `pl`, so the server can
  // join a ping to its page view even when the cookieless session id changed in between.
  function newLoadId() {
    try { var a = new Uint8Array(9); crypto.getRandomValues(a); var s = ""; for (var i = 0; i < a.length; i++) s += (a[i] + 256).toString(16).slice(1); return s; }
    catch (_) { return (Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2) + "00000000").slice(0, 18); }
  }
  var PLID = newLoadId();

  // In-app browsers (FB/IG/TikTok/... webviews) usually strip the referrer, but the app itself IS
  // the traffic source — its UA token names it. Sent as in_app ONLY when there is no referrer; the
  // backend then attributes the visit to the app's domain instead of "direct/unknown".
  function appRefFromUa(ua) {
    if (/FBAN|FBAV|FB_IAB/i.test(ua)) return "facebook.com";
    if (/Instagram/i.test(ua)) return "instagram.com";
    if (/TikTok/i.test(ua)) return "tiktok.com";
    if (/Snapchat/i.test(ua)) return "snapchat.com";
    if (/Twitter/i.test(ua)) return "x.com";
    if (/Reddit/i.test(ua)) return "reddit.com";
    if (/Pinterest/i.test(ua)) return "pinterest.com";
    if (/LinkedInApp/i.test(ua)) return "linkedin.com";
    if (/Line\//i.test(ua)) return "line.me";
    return null;
  }

  // page_path for storage: pathname + search, but with the internal transit-stitch param (_dd) and the
  // well-known marketing/tracking params stripped. These never define page CONTENT, so leaving them in
  // fragmented one logical page into many Pages rows (/ vs /?srsltid=… vs /?utm_*) and — for _dd — leaked
  // an internal stitch value into a stored path. Content-bearing params (?p=, ?category=…) are kept, so
  // the drill-down still matches. Mirrors the display normalization the dashboard would otherwise need.
  // 7 Dec 2026: one-time secrets are dropped too: _wpnonce, reset-token, the _gl / _ga_* linker values, and `key`
  // where it is a credential (a WooCommerce order key, or beside a password-reset action). The path itself is never
  // changed. Same rule as scrubStoredUrl in the backend (ingest.ts), which stays the authority.
  var DROP_PARAMS = /^(_dd|dd_ref|dd_out|utm_[a-z]+|srsltid|gclid|gclsrc|gbraid|wbraid|dclid|fbclid|msclkid|mc_cid|mc_eid|gad_source|_ga|_ga_[a-z0-9]+|_gl|yclid|igshid|ttclid|twclid|_wpnonce|reset-token)$/i;
  function cleanQuery(search, path) {
    var qs = new URLSearchParams(search);
    var reset = qs.getAll("action").some(function (a) { return /^(rp|resetpass|lostpassword)$/i.test(a); }) || /\/(wp-login\.php|lost-password)(\/|$)/i.test(path || "");
    // Pair by pair, and always written back the same way (as this tracker always did), so one page has one spelling.
    var keep = new URLSearchParams();
    qs.forEach(function (v, k) { var kk = k.replace(/^\?+/, ""); if (!(DROP_PARAMS.test(kk) || (/^key$/i.test(kk) && (reset || /^wc_order_/i.test(v))))) keep.append(k, v); });
    var q = keep.toString();
    return q ? "?" + q : "";
  }
  // The one-time secrets alone, cut from any address an event carries (page address, referrer, click target), so
  // none of them leaves the browser. Campaign tags stay: the backend reads them from the page address. An address
  // with nothing to cut is returned as it is, spelling untouched. A #fragment that carries values is cut too.
  var SECRET_PARAMS = /^(_wpnonce|reset-token|_gl|_ga_[a-z0-9]+)$/i;
  function stripSecrets(v) {
    if (!v || typeof v !== "string") return v;
    try {
      var u = new URL(v, location.href), cut = 0, keep = new URLSearchParams();
      var reset = u.searchParams.getAll("action").some(function (a) { return /^(rp|resetpass|lostpassword)$/i.test(a); }) || /\/(wp-login\.php|lost-password)(\/|$)/i.test(u.pathname);
      u.searchParams.forEach(function (val, k) { var kk = k.replace(/^\?+/, ""); if (SECRET_PARAMS.test(kk) || (/^key$/i.test(kk) && (reset || /^wc_order_/i.test(val)))) cut++; else keep.append(k, val); });
      var fragCut = u.hash.indexOf("=") >= 0;
      if (!cut && !fragCut) return v;
      if (cut) u.search = keep.toString();
      if (fragCut) u.hash = "";
      return u.href;
    } catch (_) { return v; }
  }
  function cleanPagePath() {
    try { return location.pathname + cleanQuery(location.search, location.pathname); }
    catch (_) { return location.pathname + location.search; }
  }
  // The full page address as sent: a #fragment that carries values (#access_token=...) never leaves the browser;
  // a plain anchor (#reviews) stays. The query is sent whole: the backend reads utm_* and dd_ref from it, then scrubs.
  function pageUrl() {
    return stripSecrets(location.href);
  }
  // Same scrub for the referrer: a stitch/marketing param in document.referrer (e.g. ?_dd=301:…)
  // must not fragment the referrer list or leak internal markers.
  function cleanRef(r) {
    if (!r) return null;
    try {
      var u = new URL(r);
      if (!u.search) return r;
      var qs = u.searchParams, keys = [];
      qs.forEach(function (_v, k) { if (DROP_PARAMS.test(k)) keys.push(k); });
      if (!keys.length) return r;
      keys.forEach(function (k) { qs.delete(k); });
      u.search = qs.toString();
      return u.toString();
    } catch (_) { return r; }
  }

  // --- send -------------------------------------------------------------
  // Ad-block presence probe (owner 29 Oct 2026): one cross-origin GET to a bait URL that matches plain
  // EasyPrivacy rules ("/beacon.js", "/collect?event=") on the hosted analytics host. A list-based blocker
  // (uBlock Origin, Brave Shields, AdGuard, Opera/Vivaldi built-ins) refuses the request and fetch rejects;
  // everyone else gets a 204. Rides every event as adb=1/0 so the dashboard can count the visitors whose
  // data only arrived because First-Party Delivery kept the real tracker on the site's own domain.
  // The devdome hosts themselves are on no public list (checked 29 Oct 2026), so the bait path is what
  // gets blocked, never the host. Unknown (probe still running) = the key is simply absent.
  var ADB = null;
  try {
    fetch("https://analytics.devdome.com/beacon.js/collect?event=1", { mode: "no-cors", cache: "no-store", credentials: "omit" })
      .then(function () { ADB = false; }, function () { ADB = true; });
  } catch (_) {}
  function basePayload() {
    var p = {
      site_id: SITE_ID,
      site_domain: SITE,
      page_url: pageUrl(),
      page_path: cleanPagePath(),
      referrer: cleanRef(document.referrer) || null,
      visitor_id: VID,
      session_id: SID,
      device_type: DEV.device_type,
      browser: DEV.browser,
      os: DEV.os,
      user_agent: DEV.user_agent,
      screen_width: DEV.screen_width,
      screen_height: DEV.screen_height,
      language: DEV.language,
      timezone: DEV.timezone,
      wd: (navigator.webdriver === true),  // automation flag (Selenium/Puppeteer/Playwright/agentic browsers)
      ai_ref: AI_REF ? 1 : 0,
      tb: TB,
      pl: PLID
    };
    if (ACCOUNT) p.account_id = ACCOUNT;
    if (ADB !== null) p.adb = ADB ? 1 : 0;
    // optional source marker from URL params
    try {
      var qs = new URLSearchParams(location.search);
      var src = qs.get("utm_source") || qs.get("ref") || qs.get("source");
      if (src) p.source_marker = src;
    } catch (_) {}
    if (!p.referrer && DEV._inApp) {
      var appR = appRefFromUa(DEV.user_agent);
      if (appR) p.in_app = appR;
    }
    return p;
  }

  function post(body) {
    return fetch(API, { method: "POST", headers: {"Content-Type":"text/plain;charset=UTF-8"}, body: body, keepalive: true, mode: "cors" });
  }
  // The endpoint is on another origin than the page (hosted mode). First-Party Delivery and the
  // plugin relay keep the endpoint on the site itself.
  var THIRD_PARTY = (function () { try { return new URL(API, location.href).origin !== location.origin; } catch (_) { return true; } })();
  // Offline / transient-failure outbox: a beacon or fetch that doesn't go through is queued to
  // localStorage (capped) and retried on the next page load, so a network blip doesn't silently drop
  // the event. The backend dedups pageviews loosely (max engaged per session/page), so a rare retry
  // duplicate is harmless.
  //
  // COOKIELESS: the outbox is DISABLED. It is still storage on the visitor's device — the promise is
  // "we write nothing", not "we write nothing that identifies you", and an events queue would make
  // that promise false on a technicality. The cost is small and honest: an event lost to a network
  // blip stays lost instead of being retried.
  function queue(body) {
    if (COOKIELESS) return;
    // the page load id is memory-only: the stored copy goes without it
    try { var o = JSON.parse(body); if (o && o.pl) { delete o.pl; body = JSON.stringify(o); } } catch (_) {}
    try { var a = JSON.parse(localStorage.getItem("td_outbox") || "[]"); a.push(body);
      if (a.length > 50) a = a.slice(-50); localStorage.setItem("td_outbox", JSON.stringify(a)); } catch (_) {}
  }
  function flushOutbox() {
    if (COOKIELESS) return;
    try {
      var a = JSON.parse(localStorage.getItem("td_outbox") || "[]");
      if (!a.length) return;
      localStorage.removeItem("td_outbox");
      a.forEach(function (b) { try { post(b).catch(function () { queue(b); }); } catch (_) { queue(b); } });
    } catch (_) {}
  }

  function namesMessaging(v) {
    var forms = [String(v)];
    for (var i = 0; i < 2; i++) { try { forms.push(decodeURIComponent(forms[forms.length - 1])); } catch (_) { break; } }
    return forms.some(function (x) { return /whatsapp|telegram|(^|[^a-z0-9-])(wa|t)\.me(?![a-z0-9-])|(^|[^a-z])tg:/i.test(x); });
  }
  function send(event_type, extra, useBeacon, onAnswer) {
    var p = basePayload();
    if (CFG.debug && window.console) { try { console.log("DevDome Analytics:", event_type, extra || {}); } catch (_) {} } // Debug mode (Codex round 8: the switch had no effect)
    p.event_type = event_type;
    if (extra) { for (var k in extra) p[k] = extra[k]; }
    p.referrer = stripSecrets(p.referrer);
    if (p.target_url) p.target_url = stripSecrets(p.target_url);
    // A destination that names a messaging service anywhere in it (a Telegram or WhatsApp invitation, a group link, a
    // prefilled message; also once- or twice-encoded) is never reported: its path or its text can be private.
    if (p.target_url && namesMessaging(p.target_url)) return;
    var body = JSON.stringify(p);
    // Use text/plain so the request is CORS-"simple" (no preflight). A preflighted beacon fired on
    // page-unload (the dwell/engagement ping) gets dropped by browsers; text/plain delivers reliably.
    // The worker parses the JSON body regardless of content-type.
    // 2026-10-19 (ad-block exposure study): sendBeacon only to a FIRST-PARTY endpoint. EasyPrivacy's
    // `*$ping,third-party` rule (uBlock Origin, Brave, every HaGeZi tier) drops every third-party
    // beacon, and sendBeacon reports success before the extension blocks it, so the fetch fallback
    // below never ran: engagement, dwell, interacted and clicks were silently lost on those visitors.
    // fetch with keepalive survives page unload the same way and is filtered like any other request.
    if (useBeacon && navigator.sendBeacon && !THIRD_PARTY) {
      // sendBeacon returns false when the UA queue is full / payload too large — fall through to fetch.
      try { if (navigator.sendBeacon(API, new Blob([body], { type: "text/plain;charset=UTF-8" }))) return; } catch (_) {}
    }
    try {
      var sent = post(body);
      sent.catch(function () { queue(body); });
      // (its own chain: an answer that cannot be read must never put a delivered event in the outbox)
      if (onAnswer) sent.then(function (r) { return r.json(); }).then(onAnswer).catch(function () {});
    } catch (_) { queue(body); }
  }

  // --- events -----------------------------------------------------------
  // Transit stitch: a server-side redirect (e.g. /p/<asin>/) appends ?_dd=<via>:<from-path> to the
  // landing URL so we can record the hop it skipped — track.js never ran on the redirecting URL
  // itself. Read it, wipe it from the address bar, then attach it to this pageview.
  var STITCH = (function () {
    try {
      var qs = new URLSearchParams(location.search);
      var raw = qs.get("_dd");
      if (!raw) return null;
      var i = raw.indexOf(":");
      var from = i >= 0 ? raw.slice(i + 1) : raw;
      if (!from) return null;
      qs.delete("_dd");
      var q = qs.toString();
      try { history.replaceState(null, "", location.pathname + (q ? "?" + q : "") + location.hash); } catch (_) {}
      return { transit_from: from, transit_via: (i >= 0 ? raw.slice(0, i) : "302") };
    } catch (_) { return null; }
  })();
  flushOutbox();
  // Universal cross-CMS redirect detection: the Navigation Timing API reports how many same-origin
  // HTTP redirects the browser followed to reach this page — any platform, any plugin, any redirect
  // mechanism, with NO server cooperation. (Cross-origin redirects before arrival are hidden by the
  // browser for privacy and the intermediate URL is never exposed to JS; the ?_dd stitch supplies the
  // exact hop where the server cooperates.) rc>0 → this landing was reached through a redirect chain.
  var _bdDone = "off"; // BotD state of this document's first page view, reused by route views
  var _pvFlush = null; // sends the first page view at once if it is still waiting for BotD
  var pvExtra = STITCH ? { transit_from: STITCH.transit_from, transit_via: STITCH.transit_via } : {};
  try {
    var navEntry = performance.getEntriesByType && performance.getEntriesByType("navigation")[0];
    var rc = (navEntry && typeof navEntry.redirectCount === "number") ? navEntry.redirectCount
      : ((performance.navigation && performance.navigation.redirectCount) || 0);
    if (rc > 0) pvExtra.rc = rc;
  } catch (_) {}
  // BotD (self-hosted automation detector): run it, then send the pageview WITH its verdict so a
  // profile-spoofing automation (headless / Selenium / Puppeteer / Playwright / ...) is scored a bot at
  // insert even though browser/os/device look real. Bounded + fail-open: the pageview always goes out
  // within ~700ms even if BotD is slow, blocked, or unsupported — it is never delayed away or dropped.
  // Signals (20 Oct 2026, closed-vendor study items 3-13, measured server-side, never a verdict here): viewport vs
  // screen, touch points, cores, memory, fullscreen / standalone, automation and AI-agent markers, the newest Chrome
  // major whose shipped API this engine really has (claimed version vs engine), and whether BotD ran.
  function sigFields(bd) {
    var s = { vw: window.innerWidth || 0, vh: window.innerHeight || 0, tp: navigator.maxTouchPoints || 0, hc: navigator.hardwareConcurrency || 0, dm: navigator.deviceMemory || 0, fs: 0, am: 0, ev: 0, bd: bd };
    try { s.fs = (document.fullscreenElement || (window.matchMedia && matchMedia("(display-mode: standalone)").matches)) ? 1 : 0; } catch (_) {}
    try {
      if (navigator.webdriver === true) s.am |= 1;
      if (document.modelContext) s.am |= 2;                                           // WebMCP = an AI agent browser API
      if (window._bot || window.__nightmare || window.callPhantom || window._phantom || window.phantom) s.am |= 4;
      if (window.__polypane) s.am |= 8;
      if (Math.random() === Math.random()) s.am |= 16;                                 // seeded / stubbed RNG
    } catch (_) {}
    // Feature ladder (Chrome family only): each API shipped in the named Chrome major; the engine's real major is at
    // least the last rung it passes. The server compares it with the major the user agent string claims.
    try {
      if (/Chrome\/|CriOS\//.test(navigator.userAgent)) {
        var ladder = [[90, function () { return !!navigator.userAgentData; }], [110, function () { return !![].toSorted; }], [117, function () { return !!Object.groupBy; }], [119, function () { return !!Promise.withResolvers; }], [120, function () { return !!URL.canParse; }], [122, function () { return !!Set.prototype.union; }], [123, function () { return CSS.supports("field-sizing", "content"); }], [129, function () { return !!Intl.DurationFormat; }], [135, function () { return typeof Float16Array !== "undefined"; }], [136, function () { return !!RegExp.escape; }]];
        for (var i = 0; i < ladder.length; i++) { var ok = false; try { ok = !!ladder[i][1](); } catch (_) {} if (ok) s.ev = ladder[i][0]; else break; }
      }
    } catch (_) {}
    return s;
  }
  (function () {
    var sent = false, _bd = "off";
    // The landing page as it is NOW: a Back press changes the address before any handler runs, so the first view
    // is sent with this snapshot, never with whatever the address has become (Codex round 2).
    var land = basePayload(); // address, path, load id, referrer and source marker of the landing page
    if (!("source_marker" in land)) land.source_marker = null; // so a later address cannot lend the landing its source
    function firePv(verdict) {
      if (sent) {
        // the first view already left (timer, route change, hide): keep a late answer for the route views that follow
        if (verdict && typeof verdict.bot !== "undefined") { pvExtra.botd = verdict.bot; if (verdict.kind) pvExtra.botd_kind = verdict.kind; if (verdict.dets) pvExtra.botd_dets = verdict.dets; _bdDone = "ok"; }
        return;
      }
      sent = true;
      if (verdict && typeof verdict.bot !== "undefined") {
        pvExtra.botd = verdict.bot;
        if (verdict.kind) pvExtra.botd_kind = verdict.kind;
        if (verdict.dets) pvExtra.botd_dets = verdict.dets;
      }
      try { pvExtra.sig = sigFields(_bd); } catch (_) {}
      _bdDone = _bd;
      var first = {}, k;
      for (k in land) first[k] = land[k];
      for (k in pvExtra) first[k] = pvExtra[k];
      send("pageview", first);
    }
    setTimeout(function () { if (!sent) { _bd = "timeout"; } firePv(null); }, 700);
    // 7 Dec 2026 (Codex review): a route change or a closing page inside those 700 ms sends the pending first view
    // NOW, while the address and the load id are still the landing page's.
    _pvFlush = function () { if (!sent) { _bd = "timeout"; firePv(null); } };
    window.addEventListener("pagehide", _pvFlush);
    var url = null, dynImport = null;
    // Local copy first; else the file next to the DevDome endpoint; on a first-party endpoint (same origin as the page)
    // the DevDome CDN, never the site root (Codex round 7).
    // M040 (20 Oct 2026): the detector lives on the neutral host as /b.js; next to a neutral endpoint (/v) it is /b.js too.
    var BOTD_CDN = "https://a.devdome.com/b.js";
    try {
      if (BOTD_URL) url = new URL(BOTD_URL, location.href).href;
      else { var apiU = new URL(API, location.href); url = (apiU.origin === location.origin) ? BOTD_CDN : new URL(apiU.pathname === "/v" ? "/b.js" : "/botd.js", API).href; }
    } catch (_) { url = BOTD_CDN; }
    // new Function defers the import() syntax to runtime so ancient browsers that can't parse it
    // (and strict-CSP no-eval pages) fail HERE — caught, fail-open — never break the rest of track.js.
    try { dynImport = new Function("u", "return import(u)"); } catch (_) {}
    if (url && dynImport) {
      try {
        dynImport(url)
          .then(function (B) { return B.load(); })
          .then(function (a) { var r = a.detect(); try { r = { r: r, d: a.getDetections && a.getDetections() }; } catch (_) { r = { r: r }; } return r; })
          .then(function (x) {
            var r = x && x.r, bv = r && r.bot;
            var isBot = (bv === true) || (bv && bv.result === "bad");
            var kind = (r && r.botKind) || (bv && bv.type) || "";
            // 6 Dec 2026: BotD keeps only its LAST positive check; the server needs all of them (ingest.ts BOTD_TV_DETS)
            var dets = [];
            try { var d = x.d || {}; for (var k in d) if (d[k] && d[k].bot) dets.push(String(k).replace(/^detect/, "")); } catch (_) {}
            _bd = "ok";
            firePv({ bot: !!isBot, kind: String(kind || ""), dets: dets.join(",") });
          })
          .catch(function () { _bd = "blocked"; firePv(null); });
      } catch (_) { _bd = "blocked"; firePv(null); }
    } else { _bd = "unsupported"; }
  })();

  // --- human-interaction signal (the behavioral layer) ------------------------------------------
  // UA / IP / OS are strings a bot sets; even dwell is fakeable (headless idles so the engagement ping
  // fires). What a bot rarely produces is genuine INPUT. We record whether ANY trusted interaction
  // happened — mousemove / scroll / wheel / touch / key / pointer. `event.isTrusted` is set by the
  // browser for real hardware input and cannot be forged by a page script (dispatchEvent → false), so
  // a script faking events fails it. Reported on the engagement beacon; a session with dwell but ZERO
  // interaction is scored a bot server-side. Passive + capture so it never blocks or misses an event.
  var _interacted = false;
  function markInteract(e) { if (!_interacted && e && e.isTrusted) _interacted = true; }
  ["pointerdown", "pointermove", "mousemove", "wheel", "scroll", "touchstart", "keydown"].forEach(function (evt) {
    window.addEventListener(evt, markInteract, { passive: true, capture: true });
  });
  // Scroll depth (22 Oct 2026, goals item 19): the deepest point of the page the visitor has seen, as a percent
  // of the page height, measured on scroll and once at load (a short page is 100 without scrolling). Rides
  // the engagement ping as `sd`; the backend keeps the max per (session, page) and scroll-depth goals read it.
  var _scrollPct = 0;
  function measureScroll() {
    try {
      var de = document.documentElement, b = document.body;
      var h = Math.max(de.scrollHeight || 0, b ? b.scrollHeight || 0 : 0);
      var seen = (window.pageYOffset || de.scrollTop || 0) + (window.innerHeight || de.clientHeight || 0);
      var pct = h > 0 ? Math.round(100 * seen / h) : 0;
      if (pct > _scrollPct) _scrollPct = Math.min(100, pct);
    } catch (e) {}
  }
  window.addEventListener("scroll", measureScroll, { passive: true });
  setTimeout(measureScroll, 1000);
  // Mouse path shape (2026-10-20, closed-vendor bot study item 1): CDP-driven automation dispatches
  // mousemove events that ARE isTrusted, so the boolean above passes them; what it cannot fake cheaply
  // is a human path, which curves and stutters. The first 60 trusted mousemoves are kept as (t, x, y)
  // and reduced at flush time to three small numbers that ride the engagement ping as `mk`:
  // points, straightness (end-to-end distance over path length, 0-100; a scripted path is ~100) and
  // the timing irregularity (coefficient of variation of the gaps, 0-255; a scripted path is ~0).
  // No coordinates leave the page. Measurement only on the server until the numbers say more.
  var _mp = [], _MP_MAX = 60;
  window.addEventListener("mousemove", function (e) {
    if (!e || !e.isTrusted || _mp.length >= _MP_MAX) return;
    _mp.push([Date.now(), e.clientX, e.clientY]);
  }, { passive: true, capture: true });
  function mouseShape() {
    var n = _mp.length;
    if (n < 2) return n ? [n, 0, 0] : null;
    var path = 0, gaps = [], i;
    for (i = 1; i < n; i++) {
      var dx = _mp[i][1] - _mp[i - 1][1], dy = _mp[i][2] - _mp[i - 1][2];
      path += Math.sqrt(dx * dx + dy * dy);
      gaps.push(_mp[i][0] - _mp[i - 1][0]);
    }
    var ex = _mp[n - 1][1] - _mp[0][1], ey = _mp[n - 1][2] - _mp[0][2];
    var straight = path > 0 ? Math.round(100 * Math.sqrt(ex * ex + ey * ey) / path) : 0;
    var mean = 0, v = 0;
    for (i = 0; i < gaps.length; i++) mean += gaps[i];
    mean = mean / gaps.length;
    for (i = 0; i < gaps.length; i++) v += (gaps[i] - mean) * (gaps[i] - mean);
    var cv = mean > 0 ? Math.round(100 * Math.sqrt(v / gaps.length) / mean) : 0;
    return [n, Math.min(100, straight), Math.min(255, cv)];
  }
  // Scroll step shape (2026-11-30, measurement only): a scripted scroll (scrollBy in a loop, a CDP wheel with
  // a fixed delta) moves in identical steps at a regular rhythm; a person does not. It also covers visits
  // where the mouse never moves (touch, keyboard), which the mouse shape cannot judge. Two sources, each
  // kept as running statistics (no list): trusted vertical wheel events (size = |deltaY|; Ctrl + wheel is
  // zoom, skipped) and changes of the page's scroll position between scroll events (size = pixels moved;
  // the first event only sets the start point, so a restored or anchored position is not a step). Rides the
  // engagement ping as `sk`: [wheel events, wheel size CV, wheel gap CV, scroll steps, step size CV, step
  // gap CV], every CV 0-255 as in `mk` (a metronome is ~0). A notched mouse wheel repeats one size, so the
  // size alone says nothing: the server reads size and gap together.
  // A shape = [events, size mean, size M2, gaps, gap mean, gap M2, last time] (Welford's running variance).
  var _wh = [0, 0, 0, 0, 0, 0, 0], _sc = [0, 0, 0, 0, 0, 0, 0], _scY = -1;
  function shapeAdd(s, size, t) {
    var d, g;
    s[0]++; d = size - s[1]; s[1] += d / s[0]; s[2] += d * (size - s[1]);
    if (s[0] > 1) { g = t - s[6]; s[3]++; d = g - s[4]; s[4] += d / s[3]; s[5] += d * (g - s[4]); }
    s[6] = t;
  }
  function shapeCv(n, mean, m2) {
    return n > 1 && mean > 0 ? Math.min(255, Math.round(100 * Math.sqrt(m2 / n) / mean)) : 0;
  }
  function scrollShape() {
    if (!_wh[0] && !_sc[0]) return null;
    return [Math.min(65535, _wh[0]), shapeCv(_wh[0], _wh[1], _wh[2]), shapeCv(_wh[3], _wh[4], _wh[5]),
      Math.min(65535, _sc[0]), shapeCv(_sc[0], _sc[1], _sc[2]), shapeCv(_sc[3], _sc[4], _sc[5])];
  }
  window.addEventListener("wheel", function (e) {
    if (!e || !e.isTrusted || e.ctrlKey || !e.deltaY) return;
    shapeAdd(_wh, Math.abs(e.deltaY), Date.now());
  }, { passive: true, capture: true });
  window.addEventListener("scroll", function () {
    var y = window.pageYOffset || document.documentElement.scrollTop || 0;
    if (_scY >= 0 && y !== _scY) shapeAdd(_sc, Math.abs(y - _scY), Date.now());
    _scY = y;
  }, { passive: true });

  // engaged time (dwell): accumulate visible time on this page, report cumulative seconds on
  // hide/unload via beacon. Multiple sends per page are fine — the backend takes the max per
  // (session, page), so a hide→show→leave cycle never double-counts.
  // Cap dwell at 30 min: a tab left open for hours (a "zombie" session) must not keep heart-beating
  // forever — that inflates engagement counts and average session duration. Past the cap we stop.
  var _eng = 0, _t0 = Date.now(), _lastEng = 0, _lastInt = false, _lastSd = 0, _ENG_CAP = 1800;
  function flushEngaged() {
    var total = _eng + (document.visibilityState === "visible" ? (Date.now() - _t0) : 0);
    var secs = Math.min(Math.round(total / 1000), _ENG_CAP);
    // Dedup: on navigation both visibilitychange(hidden) AND pagehide fire flushEngaged in the same instant
    // → the same dwell got logged twice (184,184 / 42,42). Skip a repeat of the last value already sent —
    // UNLESS the interaction state changed since: the final flush may be the ONLY carrier of
    // `interacted:true` (first input after the last heartbeat), and dropping it on a same-second
    // rounding tie would let the idle-proxy sweep bot a real visitor.
    // `interacted` rides the ping so the backend can tell a real visit (input happened) from an idle bot.
    if (secs >= 1 && (secs !== _lastEng || _interacted !== _lastInt || _scrollPct !== _lastSd)) { _lastEng = secs; _lastInt = _interacted; measureScroll(); _lastSd = _scrollPct; var mk = mouseShape(); var eng = { engaged_seconds: secs, interacted: _interacted, sd: _scrollPct }; if (mk) eng.mk = mk; var sk = scrollShape(); if (sk) eng.sk = sk; send("engagement", eng, true, hbAnswer(_hbPage)); }
    if (secs >= _ENG_CAP) { clearInterval(_hb); }
  }
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "hidden") { _eng += Date.now() - _t0; flushEngaged(); }
    else { _t0 = Date.now(); }
  });
  window.addEventListener("pagehide", flushEngaged);
  // Heartbeat. 4 Dec 2026 (owner: usage must go down): the tick stays (5 s, then every 20 s), but it sends
  // only what the backend will keep. The backend (ingest.ts) keeps a ping when it is the first of its page,
  // adds 60 s of dwell to the last kept one, or is the first to carry an interaction; every other ping was
  // received, billed and thrown away (measured 3 Dec 2026: 186,514 of 641,240 requests). The browser does
  // not guess what the backend holds: the ANSWER to each dwell ping says it (`eng`: the dwell second from
  // which the next ping is kept, and whether an interaction is held), and hbAnswer stores that. A tick below
  // that second, with no new interaction, is skipped. No answer (the ping was lost, blocked, sent by
  // sendBeacon, or the backend held nothing) = nothing is known = the tick sends, exactly as before.
  // An answer speaks for 60 s only, counted from the moment its ping was SENT (_hbAt), on the device clock
  // AND on the page's own running clock (_hbRun: the device clock can be set back, the running clock can
  // stand still while the device sleeps; both must agree). After a long hidden spell, or once the backend's
  // memory or the visitor's cookieless identity may have changed, the tick sends again (the backend gives no
  // answer when either could happen inside those 60 s: ingest.ts engHeld, public.ts engAnswerOk). A skipped
  // tick still measures scroll depth, as the ping it replaces did.
  var _hbNext = 0, _hbInt = false, _hbPage = 0, _hbAt = -1e12, _hbRun = -1e12;
  function hbRun() { try { return performance.now(); } catch (_) { return Date.now(); } }
  function hbAnswer(page) { var at = Date.now(), run = hbRun(); return function (a) { if (page === _hbPage && a && a.eng) { _hbNext = +a.eng[0] || 0; _hbInt = !!a.eng[1]; _hbAt = at; _hbRun = run; } }; }
  function hbFresh() { var a = Date.now() - _hbAt, r = hbRun() - _hbRun; return a >= 0 && a < 60000 && r >= 0 && r < 60000; }
  function hbBeat() {
    if (document.visibilityState !== "visible") return;
    var s = Math.min(Math.round((_eng + (Date.now() - _t0)) / 1000), _ENG_CAP);
    if (hbFresh() && s < _hbNext && s < _ENG_CAP && !(_interacted && !_hbInt)) { measureScroll(); return; }
    flushEngaged();
  }
  setTimeout(hbBeat, 5000);
  var _hb = setInterval(hbBeat, 20000);
  window.addEventListener("pagehide", function () { clearInterval(_hb); });

  // --- SPA route tracking -----------------------------------------------
  // Client-side routers (Next/React/Framer/Wix Studio…) navigate via history.pushState — no document
  // reload, so only the FIRST page of the visit was counted. Hook pushState/replaceState + popstate:
  // on a real path change, close out the leaving page's dwell (URL is still the old one inside the
  // wrapper), then reset dwell and fire a fresh pageview for the new path. basePayload() reads
  // location at send time, so the new URL rides automatically.
  (function () {
    var lastPath = location.pathname + location.search;
    function routed() {
      var p = location.pathname + location.search;
      if (p === lastPath) return;
      lastPath = p;
      _eng = 0; _t0 = Date.now(); _lastEng = 0; _hbNext = 0; _hbInt = false; _hbPage++;
      PLID = newLoadId();
      // 7 Dec 2026: a route view carries the same measurements as the first view (it used to go out bare):
      // the viewport as it is now, and the BotD answer this document already has.
      var rx = {};
      try {
        if (typeof pvExtra.botd !== "undefined") { rx.botd = pvExtra.botd; if (pvExtra.botd_kind) rx.botd_kind = pvExtra.botd_kind; if (pvExtra.botd_dets) rx.botd_dets = pvExtra.botd_dets; }
        rx.sig = sigFields(_bdDone);
      } catch (_) {}
      send("pageview", rx);
    }
    function wrap(fn) {
      var orig = history[fn];
      if (!orig) return;
      history[fn] = function (st, ti, u) {
        // Only a PATH/QUERY change is a navigation — hash scrolls and our own ?_dd cleanup are not.
        var willChange = false;
        try { if (u != null) { var nu = new URL(u, location.href); willChange = (nu.pathname + nu.search) !== (location.pathname + location.search); } } catch (_) {}
        if (willChange) { try { if (_pvFlush) _pvFlush(); } catch (_) {} try { flushEngaged(); } catch (_) {} }
        var r = orig.apply(this, arguments);
        if (willChange) routed();
        return r;
      };
    }
    wrap("pushState");
    wrap("replaceState");
    window.addEventListener("popstate", function () { try { if (_pvFlush && (location.pathname + location.search) !== lastPath) _pvFlush(); } catch (_) {} setTimeout(routed, 0); });
  })();

  // 404 detection (Astro/React apps that render not-found pages should set <meta name="page-status" content="404">)
  var statusMeta = document.querySelector('meta[name="page-status"]');
  if (statusMeta && statusMeta.getAttribute("content") === "404") send("custom", { event_name: "404" });

  // search submit
  document.addEventListener("submit", function (e) {
    var f = e.target;
    if (!f || !f.querySelector) return;
    var inp = f.querySelector('input[type="search"], input[name="q"], input[name="query"]');
    if (CLICKS && inp && inp.value) send("custom", { event_name: "search" }); // the query text is never sent (personal)
  }, true);

  // Transit/redirect cloaking slug: /go//i//p//r//check//price//amazon/<ASIN>. These 302 the visitor
  // onward and the SERVER side of the hop owns the analytics row (factory edge worker: server-edge;
  // WP plugins: server-pi/server-rm/AM). track.js must NOT also send a redirect for the click — every
  // deployment logs the hop server-side, so a client send double-counted each buy click (one click =
  // redirect via=click + the server hop row, both counted as clicks).
  var TRANSIT_SLUG = /^\/(?:go|i|p|r|check|price|amazon|link)\/(B[0-9A-Z]{9}|[0-9]{9}[0-9X])\/?$/i;
  // File downloads (owner 26 Oct 2026, item 20b): a link whose path ends in one of these is a download.
  var DOWNLOAD_RE = /\.(pdf|zip|rar|7z|gz|tgz|tar|dmg|pkg|exe|msi|apk|deb|rpm|doc|docx|xls|xlsx|csv|ppt|pptx|key|odt|ods|odp|rtf|txt|epub|mobi|mp3|wav|wma|m4a|ogg|flac|midi|mid|mp4|mov|avi|mpeg|mpg|wmv|mkv|webm|psd|ai|eps|svgz|ics|vcf)$/i;

  // Form submissions (owner 27 Oct 2026, queue 5): every submit of a <form> is the custom event "form_submit"
  // with the form's id, name or action path as the label (Events tab, "Form submissions"). Field values are
  // never read. The site search form is skipped: its submit is already the "search" event above.
  document.addEventListener("submit", function (e) {
    var f = e.target;
    if (!f || !f.tagName || String(f.tagName).toUpperCase() !== "FORM") return;
    try { if (f.getAttribute("role") === "search" || f.querySelector('input[name="s"]')) return; } catch (_) {}
    var label = f.getAttribute("id") || f.getAttribute("name") || "";
    if (!label) { try { label = new URL(f.getAttribute("action") || location.href, location.href).pathname; } catch (_) { label = location.pathname; } }
    send("custom", { event_name: "form_submit", target_url: String(label).slice(0, 200) }, true);
  }, true);

  // click delegation — count EVERY outbound click (amazon OR any other external/affiliate link,
  // e.g. a transit domain like fitnesswares.com/i/<asin>). Same-site links are internal navigation.
  document.addEventListener("click", function (e) {
    var a = e.target && e.target.closest ? e.target.closest("a") : null;
    if (!a) return;
    var href = a.getAttribute("href") || "";
    if (!href || /^(#|mailto:|tel:|sms:|javascript:)/i.test(href)) return;
    // Per-LINK dedup: a connector-cloaked buy link (data-ddtarget) is counted at the edge by /dd-go
    // when the browser navigates to it. Don't also count it here, or every such click doubles. But
    // FIRST stitch this visitor's session/visitor id onto the /dd-go URL, so the edge click joins THIS
    // human's session — it's then scored human by the same session logic AND becomes the exit step in
    // the full path (reddit -> transit -> page -> exit). Without it the click is session-less and the
    // path breaks at the exit. Raw (un-rewritten) outbound links are still counted below.
    if (a.hasAttribute("data-ddtarget")) {
      // A connector-cloaked buy link: clicking it navigates the browser to /dd-go (a top-level user
      // navigation — privacy browsers / tracker-blockers ALLOW it; it's also the only way the visitor
      // reaches the product, so that domain is always reachable), and the EDGE logs the click. The edge
      // used to have NO browser profile, so every such click scored bot. Fix: ride the visitor's PROFILE
      // (browser/os/device) + SESSION on the /dd-go URL itself, so the edge logs the click WITH the
      // profile and scores it on its own merits — human for a real browser, bot for a profile-less
      // crawler that just fetched the bare href. We deliberately do NOT fire a separate /api/event beacon
      // here: that background POST is exactly what privacy browsers (Mullvad/Brave/etc.) and ad-blockers
      // drop, which silently loses the click. The navigation is the reliable counter → one row, no dup.
      try {
        var dh = a.getAttribute("href") || "";
        if (dh.indexOf("/dd-go") !== -1 && dh.indexOf("?") !== -1) {
          var add = "";
          if (!/[?&]sid=/.test(dh) && SID && VID) add += "&sid=" + encodeURIComponent(SID) + "&vid=" + encodeURIComponent(VID); // cookieless: no ids at all, never the string "null"
          if (!/[?&]b=/.test(dh))   add += "&b=" + encodeURIComponent(DEV.browser) + "&o=" + encodeURIComponent(DEV.os) + "&d=" + encodeURIComponent(DEV.device_type);
          if (navigator.webdriver === true && !/[?&]wd=/.test(dh)) add += "&wd=1";
          if (ACCOUNT && !/[?&]ac=/.test(dh)) add += "&ac=" + encodeURIComponent(ACCOUNT);
          if (add) a.setAttribute("href", dh + add);
        }
      } catch (_) {}
      return;
    }
    var asin = a.getAttribute("data-asin") || null;
    // Resolve to absolute so we can tell outbound (different host) from same-site links.
    var url = href, outbound = false;
    try { var u = new URL(href, location.href); url = u.href; outbound = !!u.host && u.host !== location.host; }
    catch (_) {}
    // Transit/redirect slug: the navigation itself reaches the server hop, which logs the redirect
    // event (with the real IP + capture marker). Just don't count it as an internal_click.
    var slugM = null;
    try { slugM = TRANSIT_SLUG.exec((u && u.pathname) || ""); } catch (_) {}
    if (slugM) return;
    // File downloads (item 20b): counted as the custom event "download" with the file URL (Events tab,
    // "File downloads"). An outbound file link still counts as an outbound click below; a same-site file
    // link is a download, not an internal navigation.
    var isFile = false;
    try { isFile = DOWNLOAD_RE.test((u && u.pathname) || ""); } catch (_) {}
    if (isFile) {
      send("custom", { event_name: "download", target_url: url }, true);
      if (!outbound) return;
    }
    // ⛔ HARD RULE (owner 2026-08-14): EVERY outbound click is counted, always —
    // amazon or not, social or not. Internal clicks stay internal_click and are
    // never part of the Clicks metric. This REVERTS the 2026-07-21 "buy clicks
    // only" narrowing. The wire event stays 'amazon_outbound_click' purely for
    // continuity (60+ queries and all history count that name); asin is simply
    // null on non-amazon links. Transit slugs and data-ddtarget links returned
    // above — their server hop owns the click, so no double count.
    if (outbound) {
      // Skip when the connector's inline first-party detector owns clicks (FP_CLICKS) — no double count.
      if (!FP_CLICKS && OUTBOUND) {
        send("amazon_outbound_click", { asin: asin, target_url: url, via: "click" }, true);
      }
    } else {
      if (CLICKS) send("internal_click", { target_url: url, via: "click" });
    }
  }, true);

  // --- JS / meta-refresh redirects = the page's EXIT LINK (owner 2026-10-15, brandbulb /go/backorder/:
  // "the exit link must be counted by default if it's a hop, in the core of the analytics").
  // A page that leaves by script (location.replace/assign/href) or <meta http-equiv=refresh> is a hop
  // the click listener never sees: no anchor, no click. The Navigation API fires `navigate` for every
  // document-initiated navigation BEFORE it commits, with the destination URL; a user's own link click
  // is userInitiated and already counted above, so only script-initiated OUTBOUND navigations are
  // sent here, as the same `redirect` event the server hops use (the dashboard then shows the page
  // with "⇥ exit link N" and folds it into Clicks). Same-host moves are not exits. One send per page.
  // Browsers without the Navigation API (Firefox < 147, Safari < 18.4): meta refresh is still read
  // from the DOM and sent on pagehide when no click happened; a plain location.replace there is lost.
  (function () {
    if (!OUTBOUND) return;
    var sentExit = false, lastClickUrl = "", lastClickAt = 0;
    document.addEventListener("click", function (e) {
      var a = e.target && e.target.closest ? e.target.closest("a") : null;
      if (!a) return;
      try { lastClickUrl = new URL(a.getAttribute("href") || "", location.href).href; lastClickAt = Date.now(); } catch (_) {}
    }, true);
    function outboundUrl(href) {
      try { var u = new URL(href, location.href); return (/^https?:$/.test(u.protocol) && u.host && u.host !== location.host) ? u.href : ""; } catch (_) { return ""; }
    }
    function exit(url) {
      if (sentExit || !url) return;
      if (url === lastClickUrl && Date.now() - lastClickAt < 2000) return; // the click listener owns it
      sentExit = true;
      send("redirect", { target_url: url, via: "js", capture: "client-redirect" }, true);
    }
    var metaUrl = "";
    try {
      var m = document.querySelector('meta[http-equiv="refresh" i]');
      var mm = m && /url\s*=\s*['"]?([^'"]+)/i.exec(m.getAttribute("content") || "");
      if (mm) metaUrl = outboundUrl(mm[1].trim());
    } catch (_) {}
    if (window.navigation && typeof window.navigation.addEventListener === "function") {
      window.navigation.addEventListener("navigate", function (e) {
        try {
          if (e.userInitiated || e.formData || e.downloadRequest || e.hashChange) return;
          if (e.navigationType !== "push" && e.navigationType !== "replace") return;
          exit(outboundUrl(e.destination && e.destination.url));
        } catch (_) {}
      });
    } else if (metaUrl) {
      window.addEventListener("pagehide", function () { if (Date.now() - lastClickAt > 2000) exit(metaUrl); });
    }
  })();

  // ad click (heuristic): clicks INSIDE a cross-origin ad iframe can't be read, but clicking one
  // blurs the window and makes that iframe document.activeElement. If the cursor is over it, we
  // record an ad_click. We only learn that an ad was clicked — never which ad or its destination.
  var _overAd = false, _lastAd = 0;
  var AD_SRC = /googlesyndication|doubleclick|adservice|adsystem|googleads|adnxs|amazon-adsystem|media\.net|taboola|outbrain|ezoic|adthrive|mediavine/i;
  function looksLikeAd(el) {
    if (!el || el.tagName !== "IFRAME") return false;
    var src = el.getAttribute("src") || el.src || "";
    if (AD_SRC.test(src)) return true;
    var p = el;
    for (var i = 0; i < 4 && p; i++) {
      var sig = (p.id || "") + " " + (p.className || "");
      if (/(^|[\s_-])(ads?|adslot|adsbygoogle|ad-unit|ad-container|advert)([\s_-]|$)/i.test(sig)) return true;
      p = p.parentElement;
    }
    return false;
  }
  // Track hover over ad iframes via mouseover/mouseout on the iframe ELEMENT (these reach the parent,
  // unlike mousemove inside a cross-origin frame). A blur with the ad iframe focused + cursor over it = click.
  document.addEventListener("mouseover", function (e) { if (looksLikeAd(e.target)) _overAd = true; }, true);
  document.addEventListener("mouseout",  function (e) { if (looksLikeAd(e.target)) _overAd = false; }, true);
  window.addEventListener("blur", function () {
    setTimeout(function () {
      var el = document.activeElement;
      if (!looksLikeAd(el) || !_overAd) return;
      var now = Date.now(); if (now - _lastAd < 1000) return; _lastAd = now;
      var src = el.getAttribute("src") || el.src || "", host = "ad";
      try { host = new URL(src, location.href).host || "ad"; } catch (_) {}
      if (CLICKS) send("custom", { event_name: "ad_click", target_url: host, via: "ad" }, true);
    }, 0);
  });

  // Custom events (2026-10-09): the site's own code calls dd('event', 'signup') and the dashboard's
  // Events tab lists every name with humans / people / bots. Names are lower-cased, 1-40 chars of
  // a-z 0-9 _ . - (the worker enforces the same rule); anything else is ignored here, not sent.
  function customEvent(name) {
    if (typeof name !== "string") return false; // the server takes strings only; never coerce a number or object
    var n = name.trim().toLowerCase();
    if (!/^[a-z0-9][a-z0-9_.-]{0,39}$/.test(n)) return false;
    send("custom", { event_name: n });
    return true;
  }
  // The short alias is installed ONLY when the page has no `dd` of its own (Codex r1: a site's
  // existing global, its properties and its own "event" command must not be hijacked);
  // __traffic.event(name) works on every page regardless.
  if (typeof window.dd === "undefined") {
    window.dd = function (cmd, arg) { return cmd === "event" ? customEvent(arg) : false; };
  }
  // expose for the mobile handler module
  window.__traffic = { send: send, event: customEvent, DEV: DEV, SITE: SITE, API: API };
  }
  // 2026-10-19: a prerendered page (Chrome Speculation Rules; WordPress Speculative Loading prerenders
  // by default since 6.8) runs scripts before anyone sees it. Nothing is sent and no dwell clock starts
  // until the browser activates the page; a prerender the visitor never opens counts nothing.
  if (document.prerendering) document.addEventListener("prerenderingchange", run, { once: true });
  else run();
})();
