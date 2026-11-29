/* Thing Collector: one Alpine component holding all UI state. The server is the
 * source of truth; the browser only remembers conveniences in localStorage. */

(function () {
  'use strict';

  var LS = {
    session: 'tc_session_id',
    location: 'tc_location_id',
    tab: 'tc_tab',
    camera: 'tc_camera'
  };
  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var ME = window.TC_ME || { user: {}, collections: [], collection_id: 0, role: 'member', kind: null, kinds: [] };
  /** The drawer's kind: its words, card fields, sorts, conditions and links (see kinds/README.md). */
  var KD = ME.kind || { kind: 'generic', has_source: false, manual: true, year_min: 1000, words: {}, fields: [], sorts: [], conditions: [], links: [] };
  /** Batches and the last location are remembered per collection. */
  function ck(k) { return k + '_' + ME.collection_id; }
  function signedOut() { window.location.reload(); } // index.php shows the sign-in page

  function lsGet(k) {
    try {
      var v = window.localStorage.getItem(k);
      if (v === null && k.indexOf('tc_') === 0) {
        // Saved before the rename (brickscan_*): move it to the new key once.
        var old = 'brickscan_' + k.slice(3);
        v = window.localStorage.getItem(old);
        if (v !== null) { window.localStorage.setItem(k, v); window.localStorage.removeItem(old); }
      }
      return v;
    } catch (e) { return null; }
  }
  function lsSet(k, v) { try { if (v === null || v === undefined) { window.localStorage.removeItem(k); } else { window.localStorage.setItem(k, String(v)); } } catch (e) { /* private mode */ } }

  function ApiError(message, status, data) { this.message = message; this.status = status; this.data = data || {}; }
  ApiError.prototype = Object.create(Error.prototype);

  async function parse(res) {
    var data;
    try { data = await res.json(); } catch (e) { throw new ApiError('The server sent an unreadable answer (HTTP ' + res.status + ').', res.status); }
    if (res.status === 401) { signedOut(); throw new ApiError('Signed out.', 401, data); }
    if (!res.ok || data.ok === false) { throw new ApiError(data.error || ('HTTP ' + res.status), res.status, data); }
    return data;
  }
  async function apiGet(url) {
    var res;
    try { res = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' }); }
    catch (e) { throw new ApiError('Can’t reach the server. Check your connection.', 0); }
    return parse(res);
  }
  async function apiPost(url, body) {
    var res;
    try {
      res = await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': CSRF }, body: JSON.stringify(body || {}) });
    } catch (e) { throw new ApiError('Can’t reach the server. Check your connection.', 0); }
    return parse(res);
  }

  // Hardware and library objects live outside Alpine's reactive data (Proxies break them).
  var cam = null;
  var worker = null;
  var clientSeq = 0;
  var searchTimer = null;
  var listRequest = 0;
  var audioCtx = null;

  function beep(ok) {
    try {
      audioCtx = audioCtx || new (window.AudioContext || window.webkitAudioContext)();
      var o = audioCtx.createOscillator(), g = audioCtx.createGain();
      o.frequency.value = ok ? 1320 : 440; g.gain.value = 0.06;
      o.connect(g); g.connect(audioCtx.destination); o.start(); o.stop(audioCtx.currentTime + 0.09);
    } catch (e) { /* no audio */ }
    if (navigator.vibrate) { try { navigator.vibrate(ok ? 40 : [30, 40, 30]); } catch (e) {} }
  }

  /** Same rules as the server's Capture::classify, enough to de-duplicate locally. */
  function localKey(raw) {
    var s = String(raw).trim().replace(/\s+/g, '');
    var m = s.match(/^(\d{2,7})-(\d{1,2})$/);
    if (m) return m[1].replace(/^0+/, '') + '-' + parseInt(m[2], 10);
    if (/^\d{2,7}$/.test(s)) return s.replace(/^0+/, '') + '-1';
    if (/^\d{8}$|^\d{12,14}$/.test(s)) { while (s.length > 13 && s[0] === '0') s = s.slice(1); while (s.length < 13) s = '0' + s; return s; }
    return s;
  }

  window.tcApp = function () {
    return {
      tab: 'drawers',
      me: ME,
      view: ME.view || null, // { kind, name } at /vinyl, /cds ...: only that kind is shown
      kd: KD,
      manual: { title: '', creator: '', year: '' },
      newDrawer: { name: '', kind: '' }, // kind chosen in init(), from the kinds still free
      newDrawerOpen: false,
      share: { name: '', email: '', members: [] },
      sessionId: null,
      queue: [],
      typed: '',
      albumSearch: { q: '', loading: false, done: false, albums: [] },
      importOpen: false,
      importText: '',
      commitLocation: '',
      committing: false,
      locations: [],
      filters: {},
      totals: { items: 0, copies: 0, unassigned: 0 },
      camera: { on: false, error: '', label: '', count: 0, mirrored: false, flash: false },
      inv: { items: [], total: 0, offset: 0, hasMore: false, loading: false, q: '', location: 'all', f: {}, sort: 'recent' },
      detail: null,      // the card being shown; kept after closing so the close can animate
      detailOpen: false,
      newLoc: { name: '', note: '' },
      editLoc: { id: 0 },
      toasts: [],

      // Alpine calls init() by itself. Don't add x-init too, or everything starts twice.
      async init() {
        var free = this.availableKinds(), vk = this.view && this.view.kind;
        this.newDrawer.kind = (vk && free.some(function (k) { return k.kind === vk; })) ? vk : ((free[0] || {}).kind || '');
        if (!this.hasCollection()) {
          // A new account, or the last collection was deleted: start one first.
          this.tab = 'drawers'; this.newDrawerOpen = true;
          var self0 = this;
          this.$nextTick(function () { if (self0.$refs.newDrawerName) self0.$refs.newDrawerName.focus(); });
          return;
        }
        var t = lsGet(LS.tab);
        if (t === 'drawers' || t === 'scan' || t === 'inventory' || t === 'locations' || t === 'sharing') this.tab = t;
        // In a view, the open collection may be of another kind (switched elsewhere): start on the list.
        if (!this.inView(this.currentCollection())) this.tab = 'drawers';
        if (this.view && !this.shownCollections().length) this.newDrawerOpen = true;
        this.commitLocation = lsGet(ck(LS.location)) || '';
        this.share.name = this.collectionName();
        this.startWorker();
        await Promise.all([this.refreshMeta(), this.resumeOrStart()]);
        if (this.tab === 'inventory') this.loadItems();
        if (this.tab === 'sharing') this.loadMembers();
        var self = this;
        document.addEventListener('visibilitychange', function () { if (document.hidden && self.camera.on) self.stopCamera(); });
      },

      // ---------------------------------------------------------- toasts
      toast(text, kind) {
        var id = ++clientSeq, self = this;
        this.toasts.push({ id: id, text: text, kind: kind || 'info' });
        setTimeout(function () { self.dismissToast(id); }, kind === 'error' ? 6000 : 3500);
      },
      dismissToast(id) { this.toasts = this.toasts.filter(function (t) { return t.id !== id; }); },

      setTab(t) {
        if (!this.hasCollection()) t = 'drawers';
        this.tab = t; lsSet(LS.tab, t);
        if (t !== 'scan' && this.camera.on) this.stopCamera();
        if (t === 'inventory') this.loadItems();
        if (t === 'sharing') this.loadMembers();
        if (t !== 'scan') this.refreshMeta();
      },

      // ---------------------------------------------------------- account
      hasCollection() { return !!this.me.collection_id; },
      currentCollection() {
        var id = this.me.collection_id;
        return this.me.collections.find(function (x) { return x.id === id; }) || null;
      },
      /** Whether a collection belongs on this page: every one does, except in a view of another kind. */
      inView(c) { return !this.view || (!!c && c.kind === this.view.kind); },
      shownCollections() { return this.me.collections.filter(this.inView, this); },
      /** After switching to (or creating) a collection: stay in this view if it fits, else go to the full app. */
      reloadFor(kind) {
        if (this.view && kind && kind !== this.view.kind) { window.location.href = document.baseURI; return; }
        window.location.reload();
      },
      collectionName() {
        var id = this.me.collection_id;
        var c = this.me.collections.find(function (x) { return x.id === id; });
        return c ? c.name : '';
      },
      async switchCollection(id) {
        if (this.camera.on) this.stopCamera();
        var c = this.me.collections.find(function (x) { return x.id === parseInt(id, 10); });
        try { await apiPost('api/auth.php?action=switch', { collection_id: parseInt(id, 10) }); this.reloadFor(c ? c.kind : null); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async signOut() {
        if (this.camera.on) this.stopCamera();
        try { await apiPost('api/auth.php?action=logout', {}); } catch (e) { /* signed out either way */ }
        window.location.reload();
      },
      async loadMembers() {
        try { var d = await apiGet('api/auth.php?action=members'); this.share.members = d.members; }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async addMember() {
        try {
          var d = await apiPost('api/auth.php?action=add_member', { email: this.share.email.trim() });
          this.share.members = d.members;
          this.toast('Shared with ' + this.share.email.trim() + '.', 'ok');
          this.share.email = '';
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async removeMember(m) {
        var leaving = m.email.toLowerCase() === (this.me.user.email || '').toLowerCase();
        if (!confirm(leaving ? 'Leave “' + this.collectionName() + '”? You’ll need its owner to share it again.'
          : 'Stop sharing this collection with ' + m.email + '?')) return;
        try {
          var d = await apiPost('api/auth.php?action=remove_member', { member_id: m.id });
          if (d.left) { window.location.reload(); return; }
          this.share.members = this.share.members.filter(function (x) { return x.id !== m.id; });
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async renameCollection() {
        var name = this.share.name.trim(), id = this.me.collection_id;
        try {
          await apiPost('api/auth.php?action=rename', { name: name });
          this.me.collections.forEach(function (c) { if (c.id === id) c.name = name; });
          this.toast('Renamed.', 'ok');
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- session
      async resumeOrStart() {
        var saved = parseInt(lsGet(ck(LS.session)) || '', 10);
        if (saved > 0) {
          try {
            var d = await apiGet('api/session.php?action=items&session_id=' + saved);
            this.sessionId = saved;
            this.queue = d.items.map(this.fromServer.bind(this));
            return;
          } catch (e) { if (e.status !== 404) { this.toast(e.message, 'error'); return; } }
        }
        await this.newSession();
      },
      async newSession() {
        try {
          var d = await apiPost('api/session.php?action=start', { device_label: navigator.userAgent.slice(0, 120) });
          this.sessionId = d.session_id; lsSet(ck(LS.session), d.session_id); this.queue = [];
        } catch (e) { this.toast('Couldn’t start a batch: ' + e.message, 'error'); }
      },

      fromServer(r) {
        var it = Object.assign({ clientId: ++clientSeq, key: r.item_key, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [] }, r);
        // A lookup cut off by a reload is never going to answer: offer a retry instead.
        if (it.status === 'pending') { it.status = 'error'; it.message = 'Lookup was interrupted.'; }
        return it;
      },

      // ---------------------------------------------------------- capture
      startWorker() {
        try {
          worker = new Worker(window.TC_WORKER_URL);
          var self = this;
          worker.onmessage = function (ev) { self.onResult(ev.data); };
        } catch (e) { worker = null; }
      },

      capture(raw, source, qty) {
        raw = String(raw || '').trim();
        if (!raw || !this.sessionId) return;
        var key = localKey(raw);
        var existing = this.queue.find(function (q) { return q.key === key && q.status !== 'error'; });
        if (existing) {
          if (source === 'scan') this.toast((existing.title || existing.display_id || raw) + ' is already in this batch. Use + for another copy.');
          return;
        }
        var item = { clientId: ++clientSeq, key: key, raw_value: raw, status: 'pending', source: source, qty: qty || 1,
          title: '', display_id: '', image_url: '', details: {}, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [] };
        this.queue.unshift(item);
        this.send(item);
      },

      send(item) {
        var msg = { clientId: item.clientId, sessionId: this.sessionId, barcode: item.raw_value, source: item.source, qty: item.qty || 1,
          csrf: CSRF, endpoint: new URL('api/scan_handler.php', document.baseURI).href };
        if (worker) { worker.postMessage(msg); return; }
        var self = this; // no worker support: same request on the main thread
        fetch(msg.endpoint, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF },
          body: JSON.stringify({ session_id: msg.sessionId, barcode: msg.barcode, source: msg.source, qty: msg.qty }) })
          .then(function (r) { return r.json().then(function (d) { return { status: r.status, data: d }; }); })
          .catch(function () { return { status: 0, data: { ok: false, error: 'Can’t reach the server.' } }; })
          .then(function (res) { self.onResult({ clientId: msg.clientId, httpStatus: res.status, data: res.data }); });
      },

      onResult(m) {
        var idx = this.queue.findIndex(function (q) { return q.clientId === m.clientId; });
        if (idx < 0) return;
        if (m.httpStatus === 401) { signedOut(); return; }
        var d = m.data || {};
        var item = this.queue[idx];
        if (d.status === 'duplicate') {
          this.queue.splice(idx, 1);
          var other = this.queue.find(function (q) { return q.item_id === d.duplicate_of; });
          this.toast((d.title || d.display_id || item.raw_value) + ' is already in this batch' + (other ? '. Use + for another copy.' : '.'));
          if (!other) this.reloadQueue();
          return;
        }
        if (!d.item_id) {
          item.status = 'error'; item.message = d.error || 'Lookup failed.';
          if (m.httpStatus === 404) { this.toast('This batch was closed. Starting a new one.', 'error'); this.newSession(); }
          else if (m.httpStatus === 409) this.toast(d.error, 'error');
          return;
        }
        var keep = { clientId: item.clientId, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [] };
        Object.assign(item, d, keep, { key: d.item_key || item.key });
        if (d.status === 'found') this.flashCamera();
      },

      async reloadQueue() {
        try {
          var d = await apiGet('api/session.php?action=items&session_id=' + this.sessionId);
          var pending = this.queue.filter(function (q) { return q.status === 'pending' && !q.item_id; });
          this.queue = pending.concat(d.items.map(this.fromServer.bind(this)));
        } catch (e) { this.toast(e.message, 'error'); }
      },

      submitTyped() {
        var v = this.typed.trim();
        if (!v) return;
        if (this.kd.text_search && this.isWords(v)) { this.searchAlbums(v); return; }
        this.clearAlbumSearch();
        this.capture(v, 'typed', 1);
        this.typed = '';
      },
      /** Words to search by, rather than a barcode, code or link. */
      isWords(v) {
        return /\p{L}/u.test(v) && !/musicbrainz\.org|^[0-9a-f]{8}-[0-9a-f]{4}-/i.test(v);
      },
      async searchAlbums(q) {
        var s = this.albumSearch;
        s.q = q; s.loading = true; s.done = false; s.albums = [];
        try {
          var d = await apiGet('api/session.php?action=search&q=' + encodeURIComponent(q));
          if (s.q !== q) return; // a newer search was started
          s.albums = d.albums; s.done = true;
        } catch (e) { this.toast(e.message, 'error'); }
        finally { if (s.q === q) s.loading = false; }
      },
      /** Add the album's likeliest release in this kind's format to the batch; its row offers the other releases. */
      pickAlbum(a) {
        this.capture('https://musicbrainz.org/release-group/' + a.id, 'typed', 1);
        this.clearAlbumSearch();
        this.typed = '';
      },
      clearAlbumSearch() { this.albumSearch = { q: '', loading: false, done: false, albums: [] }; },
      albumLine(a) {
        return [a.creator, a.year, a.type, a.releases ? a.releases.toLocaleString() + (a.releases === 1 ? ' release' : ' releases') : '']
          .filter(Boolean).join(' \u00b7 ');
      },

      async retry(it) {
        it.status = 'pending'; it.message = '';
        var oldId = it.item_id;
        it.clientId = ++clientSeq; it.item_id = undefined;
        // Drop the failed (or interrupted) row first, so the new attempt isn't seen as a repeat of it.
        if (oldId) { try { await apiPost('api/session.php?action=remove_item', { item_id: oldId }); } catch (e) { /* gone already */ } }
        this.send(it);
      },

      async setQty(it, qty) {
        qty = Math.max(0, Math.min(99, qty));
        var prev = it.qty; it.qty = qty; // show first, confirm later
        try { await apiPost('api/session.php?action=set_qty', { item_id: it.item_id, qty: qty }); }
        catch (e) { it.qty = prev; this.toast(e.message, 'error'); }
      },

      async removeItem(it) {
        if (!it.item_id) { this.queue = this.queue.filter(function (q) { return q !== it; }); return; }
        var before = this.queue.slice();
        this.queue = this.queue.filter(function (q) { return q !== it; });
        try { await apiPost('api/session.php?action=remove_item', { item_id: it.item_id }); }
        catch (e) { this.queue = before; this.toast(e.message, 'error'); }
      },

      async assign(it, withName) {
        var body = { item_id: it.item_id, identifier: it.fixNum };
        if (withName) { body.name = it.fixName; body.creator = it.fixCreator; body.year = it.fixYear ? parseInt(it.fixYear, 10) : null; }
        try {
          var d = await apiPost('api/session.php?action=assign', body);
          if (d.merged_into) {
            this.queue = this.queue.filter(function (q) { return q !== it; });
            var target = this.queue.find(function (q) { return q.item_id === d.merged_into; });
            if (target) Object.assign(target, d, { clientId: target.clientId, key: target.key });
            this.toast(this.kd.words.merged);
            return;
          }
          var keep = { clientId: it.clientId, key: it.key, fixNum: it.fixNum, fixName: it.fixName, fixCreator: it.fixCreator, fixYear: it.fixYear };
          Object.assign(it, d, keep, { needsName: !!d.needs_name, fixing: !!d.needs_name });
          if (d.status === 'found' && d.identifier && it.input_type === 'barcode') this.toast('Got it. That barcode will be recognised next time.');
        } catch (e) { this.toast(e.message, 'error'); }
      },

      /** Music: list the other releases that share this barcode (or album), to pick the right one. */
      async showReleases(it) {
        if (it.choosing) { it.choosing = false; return; }
        try {
          var d = await apiGet('api/session.php?action=releases&item_id=' + it.item_id);
          it.releases = d.releases; it.choosing = true;
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async pickRelease(it, r) {
        it.fixNum = r.identifier;
        await this.assign(it);
        it.choosing = false; it.fixNum = '';
      },

      async commit() {
        if (this.committing) return;
        this.committing = true;
        lsSet(ck(LS.location), this.commitLocation || null);
        try {
          var d = await apiPost('api/session.php?action=commit', { session_id: this.sessionId, location_id: this.commitLocation ? parseInt(this.commitLocation, 10) : null });
          var parts = [];
          if (d.added) parts.push(d.added + ' new');
          if (d.updated) parts.push(d.updated + ' updated');
          if (d.skipped) parts.push(d.skipped + ' skipped');
          this.toast(parts.length ? 'Added to inventory: ' + parts.join(', ') + '.' : 'Nothing to add.', 'ok');
          lsSet(ck(LS.session), null);
          await this.newSession();
          this.refreshMeta();
        } catch (e) {
          this.toast(e.message, 'error');
        } finally { this.committing = false; }
      },

      async discardBatch() {
        if (!confirm('Throw away this whole batch? Nothing in it has been added to the inventory.')) return;
        try { await apiPost('api/session.php?action=discard', { session_id: this.sessionId }); } catch (e) { /* already closed */ }
        lsSet(ck(LS.session), null);
        await this.newSession();
      },

      statusLabel(it) {
        return { pending: 'Looking up', found: it.in_inventory ? 'In inventory' : 'New', not_found: 'Not found', error: 'Failed', duplicate: 'Duplicate' }[it.status] || it.status;
      },
      batchCount() { return this.queue.length; },
      pendingCount() { return this.queue.filter(function (q) { return q.status === 'pending'; }).length; },
      commitCount() { return this.queue.filter(function (q) { return q.status === 'found' && (q.qty > 0 || (q.in_inventory && this.commitLocation)); }, this).length; },
      batchSummary() {
        var c = { found: 0, not_found: 0, error: 0, pending: 0 };
        var books = 0;
        this.queue.forEach(function (q) {
          if (q.match_source === 'bookland') { books++; return; }
          if (c[q.status] !== undefined) c[q.status]++;
        });
        var out = [];
        if (c.found) out.push(c.found + ' found');
        if (c.pending) out.push(c.pending + ' looking up');
        if (c.not_found) out.push(c.not_found + ' ' + this.kd.words.needs_identifier);
        if (c.error) out.push(c.error + ' failed');
        if (books) out.push(books + (books === 1 ? ' book' : ' books') + ' for a books collection');
        return out.join(' · ');
      },

      // ---------------------------------------------------------- import
      importParsed() {
        var counts = {}, order = [];
        String(this.importText || '').split(/\r?\n/).forEach(function (line) {
          var m = line.replace(/^﻿/, '').match(/^[\s"']*(\d{2,7}(?:-\d{1,2})?)(?!\d)/);
          if (!m) return;
          var k = localKey(m[1]);
          if (!counts[k]) { counts[k] = { raw: m[1], qty: 0 }; order.push(k); }
          counts[k].qty++;
        });
        return order.map(function (k) { return counts[k]; });
      },
      importSummary() {
        var p = this.importParsed();
        if (!p.length) return '';
        var copies = p.reduce(function (a, b) { return a + b.qty; }, 0);
        var w = this.kd.words;
        return p.length + ' ' + (p.length === 1 ? w.one : w.many) + (copies !== p.length ? ' (' + copies + ' ' + w.copies + ')' : '');
      },
      loadImportFile(ev) {
        var f = ev.target.files && ev.target.files[0];
        if (!f) return;
        var self = this, r = new FileReader();
        r.onload = function () { self.importText = String(r.result || ''); };
        r.readAsText(f);
        ev.target.value = '';
      },
      runImport() {
        var list = this.importParsed(), self = this, added = 0;
        if (list.length + this.queue.length > 500) { this.toast('A batch holds 500 items. Split the list up.', 'error'); return; }
        list.forEach(function (x) {
          var before = self.queue.length;
          self.capture(x.raw, 'import', Math.min(99, x.qty));
          if (self.queue.length > before) added++;
        });
        this.toast('Looking up ' + added + ' ' + (added === 1 ? this.kd.words.one : this.kd.words.many) + '…');
        this.importText = ''; this.importOpen = false;
      },

      // ---------------------------------------------------------- camera
      async startCamera() {
        this.camera.error = '';
        if (!window.BrickCamera) { this.camera.error = 'Scanner script failed to load.'; return; }
        try {
          cam = cam || new window.BrickCamera(document.getElementById('bs-video'));
          var self = this;
          var saved = null; try { saved = JSON.parse(lsGet(LS.camera) || 'null'); } catch (e) {}
          var info = await cam.start(saved, function (code) { self.onDetected(code); });
          this.camera.on = true;
          this.camera.label = info.label || '';
          this.camera.count = info.count;
          this.camera.mirrored = info.facing === 'user';
          lsSet(LS.camera, JSON.stringify(info.pref));
        } catch (e) {
          this.camera.on = false;
          this.camera.error = (e && e.name === 'NotAllowedError') ? this.kd.words.camera_denied
            : (e && e.message) ? e.message : 'Couldn’t start the camera.';
        }
      },
      stopCamera() { if (cam) cam.stop(); this.camera.on = false; },
      async nextCamera() {
        if (!cam) return;
        try {
          var info = await cam.next();
          this.camera.label = info.label || ''; this.camera.mirrored = info.facing === 'user';
          lsSet(LS.camera, JSON.stringify(info.pref));
        } catch (e) { this.toast(e.message || 'Couldn’t switch camera.', 'error'); }
      },
      onDetected(code) {
        var key = localKey(code);
        var dupe = this.queue.some(function (q) { return q.key === key && q.status !== 'error'; });
        beep(!dupe);
        this.capture(code, 'scan', 1);
      },
      flashCamera() {
        if (!this.camera.on) return;
        var self = this; this.camera.flash = true;
        setTimeout(function () { self.camera.flash = false; }, 250);
      },

      // ---------------------------------------------------------- inventory
      async refreshMeta() {
        if (!this.hasCollection()) return;
        try {
          var d = await apiGet('api/library.php?action=locations');
          this.locations = d.locations; this.filters = d.filters || {}; this.totals = d.totals;
          if (this.commitLocation && !this.locations.some(function (l) { return String(l.id) === this.commitLocation; }, this)) this.commitLocation = '';
        } catch (e) { this.toast(e.message, 'error'); }
      },
      searchSoon() {
        var self = this; clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { self.loadItems(); }, 250);
      },
      async loadItems(more) {
        var my = ++listRequest;
        var off = more ? this.inv.offset + this.inv.items.length : 0;
        var qs = 'action=items&location=' + encodeURIComponent(this.inv.location) + this.filterQuery()
          + '&q=' + encodeURIComponent(this.inv.q) + '&sort=' + encodeURIComponent(this.inv.sort) + '&offset=' + off;
        this.inv.loading = true;
        try {
          var d = await apiGet('api/library.php?' + qs);
          if (my !== listRequest) return; // a newer request was sent; drop this answer
          if (more) { this.inv.items = this.inv.items.concat(d.items); }
          else { this.inv.items = d.items; this.inv.offset = 0; }
          this.inv.total = d.total; this.inv.hasMore = d.has_more;
        } catch (e) { if (my === listRequest) this.toast(e.message, 'error'); }
        finally { if (my === listRequest) this.inv.loading = false; }
      },
      openItem(s) {
        this.detail = Object.assign({}, s, { edit: { quantity: s.quantity, location_id: s.location_id ? String(s.location_id) : '', condition: s.condition || '', notes: s.notes || '',
          title: s.title || '', creator: s.creator || '', year: s.year || '' } });
        this.detailOpen = true;
      },
      closeDetail() { this.detailOpen = false; },
      /** The catalog card's facts as label/value rows, in the kind's own words. */
      detailRows(x) {
        var rows = [], d = x.details || {}, w = this.kd.words;
        if (w.identifier && x.display_id) rows.push({ label: w.identifier, value: x.display_id });
        if (w.creator && x.creator) rows.push({ label: w.creator, value: x.creator });
        if (x.year) rows.push({ label: 'Year', value: String(x.year) });
        this.kd.fields.forEach(function (f) {
          var v = d[f.key];
          if (v === null || v === undefined || v === '') return;
          rows.push({ label: f.label, value: f.type === 'int' ? Number(v).toLocaleString() : String(v) });
        });
        if (x.barcode) rows.push({ label: 'Barcode', value: x.barcode });
        return rows;
      },
      async saveItem() {
        var d = this.detail; if (!d) return;
        try {
          var body = { item_id: d.id, quantity: d.edit.quantity,
            location_id: d.edit.location_id ? parseInt(d.edit.location_id, 10) : null, condition: d.edit.condition, notes: d.edit.notes };
          // Hand-filled cards can be renamed; looked-up ones keep what the lookup said.
          if (this.kd.manual && !d.identifier) { body.title = d.edit.title; body.creator = d.edit.creator; body.year = d.edit.year ? parseInt(d.edit.year, 10) : null; }
          var r = await apiPost('api/library.php?action=update_item', body);
          var i = this.inv.items.findIndex(function (s) { return s.id === d.id; });
          if (i >= 0) this.inv.items.splice(i, 1, r.item);
          this.detailOpen = false; this.toast('Saved.', 'ok'); this.refreshMeta();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async deleteCatalogItem(d) {
        if (!confirm('Remove ' + [d.display_id, d.title].filter(Boolean).join(' ') + ' from the inventory?')) return;
        try {
          await apiPost('api/library.php?action=delete_item', { item_id: d.id });
          this.inv.items = this.inv.items.filter(function (s) { return s.id !== d.id; });
          this.inv.total = Math.max(0, this.inv.total - 1);
          this.detailOpen = false; this.toast('Removed from inventory.', 'ok'); this.refreshMeta();
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- the kind's fields
      filterQuery() {
        var f = this.inv.f, out = '';
        Object.keys(f).forEach(function (k) { if (f[k]) out += '&f[' + encodeURIComponent(k) + ']=' + encodeURIComponent(f[k]); });
        return out;
      },
      kindFields(flag) { return this.kd.fields.filter(function (f) { return !flag || f[flag]; }); },
      /** "Star Wars › Microfighters": the fields marked as a path, in order. */
      pathText(x) {
        var d = x.details || {};
        return this.kindFields('path').map(function (f) { return d[f.key]; }).filter(Boolean).join(' › ');
      },
      /** "625 pcs" / "625 pieces" for each field with a unit. */
      unitTexts(x, short) {
        var d = x.details || {};
        return this.kindFields('unit').filter(function (f) { return d[f.key]; }).map(function (f) {
          return Number(d[f.key]).toLocaleString() + ' ' + (short && f.unit_short ? f.unit_short : f.unit);
        });
      },
      /** Fields not shown in the path or unit lines, with a value: "Label Parlophone". */
      otherFields(x) {
        var d = x.details || {};
        return this.kd.fields.filter(function (f) { return !f.path && !f.unit && d[f.key] !== null && d[f.key] !== undefined && d[f.key] !== ''; });
      },
      cardText(x) {
        var d = x.details || {};
        var parts = this.kindFields('card').map(function (f) { return d[f.key]; });
        if (this.kd.words.creator) parts.unshift(x.creator);
        return parts.filter(Boolean).join(' · ');
      },
      linkUrl(l, x) {
        return l.url.replace('{identifier}', encodeURIComponent(x.identifier || '')).replace('{display_id}', encodeURIComponent(x.display_id || ''));
      },
      countText(n) { return n.toLocaleString() + ' ' + (n === 1 ? this.kd.words.one : this.kd.words.many); },

      // ---------------------------------------------------------- cards typed in by hand
      async addManual() {
        var m = this.manual;
        if (!m.title.trim() || !this.sessionId) return;
        try {
          var d = await apiPost('api/session.php?action=add_manual', { session_id: this.sessionId, title: m.title.trim(),
            creator: m.creator.trim(), year: m.year ? parseInt(m.year, 10) : null, qty: 1 });
          this.queue.unshift(this.fromServer(d));
          this.manual = { title: '', creator: '', year: '' };
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- drawers
      /** Open a drawer at its cards. Another drawer means switching, which reloads the page. */
      openDrawer(c) {
        if (c.id === this.me.collection_id) { this.setTab('inventory'); return; }
        lsSet(LS.tab, 'inventory');
        this.switchCollection(c.id);
      },
      drawerCount(c) {
        return c.item_count.toLocaleString() + ' ' + (c.item_count === 1 ? c.one : c.many);
      },
      /** Where the open drawer sits on the drawers screen; its fill color follows from that. */
      drawerIndex() {
        var id = this.me.collection_id;
        return Math.max(0, this.shownCollections().findIndex(function (c) { return c.id === id; }));
      },
      /**
       * Kinds a new collection can be: one of each per owner, except kinds that take a
       * name of their own ("Anything else"), which can be started as often as wanted.
       */
      availableKinds() {
        var owned = this.me.collections.filter(function (c) { return c.role === 'owner' && !c.named; })
          .map(function (c) { return c.kind; });
        return this.me.kinds.filter(function (k) { return k.named || owned.indexOf(k.kind) < 0; });
      },
      /** Whether to offer "New collection": a kind is free, and in a view (/vinyl ...) it's that one. */
      canStartDrawer() {
        var free = this.availableKinds(), vk = this.view && this.view.kind;
        return vk ? free.some(function (k) { return k.kind === vk; }) : free.length > 0;
      },
      /** Whether the kind picked for a new collection asks for a name (only "Anything else"). */
      newDrawerNamed() {
        var k = this.newDrawer.kind;
        var d = this.me.kinds.find(function (x) { return x.kind === k; });
        return !!(d && d.named);
      },
      /** Whether the open collection has a name of its own, rather than its kind's. */
      collectionNamed() { var c = this.currentCollection(); return !!(c && c.named); },
      booksCollection() {
        return this.me.collections.find(function (c) { return c.kind === 'books'; }) || null;
      },
      async deleteCollection() {
        var name = this.collectionName();
        var typed = window.prompt('This deletes \u201c' + name + '\u201d and everything in it, for good.\n\nType its name to confirm:');
        if (typed === null) return;
        if (typed.trim() !== name) { this.toast('The name didn\u2019t match, so nothing was deleted.', 'error'); return; }
        if (this.camera.on) this.stopCamera();
        try {
          await apiPost('api/auth.php?action=delete_collection', { confirm_name: typed.trim() });
          lsSet(ck(LS.session), null); lsSet(ck(LS.location), null);
          window.location.reload();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async deleteAccount() {
        var owned = this.me.collections.filter(function (c) { return c.role === 'owner'; });
        var shared = owned.filter(function (c) { return c.others > 0; });
        var msg = 'This deletes your account for good'
          + (owned.length ? ', with ' + (owned.length === 1 ? 'your collection \u201c' + owned[0].name + '\u201d' : 'your ' + owned.length + ' collections') + ' and everything in ' + (owned.length === 1 ? 'it' : 'them') : '')
          + '.'
          + (shared.length ? '\n\nShared with other people, and deleted for them too: ' + shared.map(function (c) { return '\u201c' + c.name + '\u201d'; }).join(', ') + '.' : '')
          + '\n\nType your email address to confirm:';
        var typed = window.prompt(msg);
        if (typed === null) return;
        if (typed.trim().toLowerCase() !== String(this.me.user.email).toLowerCase()) { this.toast('The address didn\u2019t match, so nothing was deleted.', 'error'); return; }
        if (this.camera.on) this.stopCamera();
        try {
          await apiPost('api/account.php?action=delete', { confirm_email: typed.trim() });
          try { window.localStorage.clear(); } catch (e) { /* private mode */ }
          window.location.reload();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      /** A book was scanned into another collection: open the books one, or start one. */
      async goToBooks() {
        var b = this.booksCollection();
        if (b) { this.switchCollection(b.id); return; }
        if (!this.me.kinds.some(function (k) { return k.kind === 'books'; })) { this.toast('Books aren\u2019t offered on this site.', 'error'); return; }
        if (this.camera.on) this.stopCamera();
        try {
          await apiPost('api/auth.php?action=create_collection', { kind: 'books' });
          this.reloadFor('books');
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async createDrawer() {
        var n = this.newDrawerNamed() ? this.newDrawer.name.trim() : '';
        if (!this.newDrawer.kind || (this.newDrawerNamed() && !n)) return;
        if (this.camera.on) this.stopCamera();
        try {
          await apiPost('api/auth.php?action=create_collection', { name: n, kind: this.newDrawer.kind });
          lsSet(LS.tab, 'scan'); // a new drawer opens ready to scan into
          this.reloadFor(this.newDrawer.kind);
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- locations
      async createLocation() {
        try {
          await apiPost('api/library.php?action=create_location', { name: this.newLoc.name, note: this.newLoc.note });
          this.newLoc = { name: '', note: '' }; this.refreshMeta();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async saveLocation() {
        try {
          await apiPost('api/library.php?action=update_location', { location_id: this.editLoc.id, name: this.editLoc.name, note: this.editLoc.note });
          this.editLoc = { id: 0 }; this.refreshMeta();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async deleteLocation(l) {
        var where = l.total_count === l.item_count ? '' : ' (' + l.total_count + ' across all your collections)';
        if (!confirm('Delete “' + l.name + '”? It is gone from every collection. The ' + this.countText(l.item_count) + ' here' + where + ' stay in the inventory with no location.')) return;
        try {
          await apiPost('api/library.php?action=delete_location', { location_id: l.id });
          if (String(l.id) === this.commitLocation) this.commitLocation = '';
          this.refreshMeta();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      viewLocation(l) { this.inv.location = String(l.id); this.setTab('inventory'); }
    };
  };
})();
