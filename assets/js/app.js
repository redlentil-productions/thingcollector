/* Thing Collector: one Alpine component holding all UI state. The server is the
 * source of truth; the browser only remembers conveniences in localStorage.
 *
 * Pages (the address follows them, so Back and reload work):
 *   #collections  #locations  #account   the three tabs
 *   #c/12         a collection's inventory
 *   #l/7          a location's inventory (every collection and owner)
 * Settings open in a lightbox; scanning lives in the panel pinned to the bottom. */

(function () {
  'use strict';

  var LS = {
    session: 'tc_session_id',  // + '_' + collection id: each collection has its own batch
    putIn: 'tc_put_in',
    open: 'tc_open_places',
    addTo: 'tc_add_to',
    camera: 'tc_camera'
  };
  var CSRF = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  var ME = window.TC_ME || { user: {}, collections: [], kinds: [], kind_defs: {} };
  var DEFS = ME.kind_defs || {};
  var BLANK_DEF = { kind: 'generic', has_source: false, manual: true, year_min: 1000, words: { one: 'thing', many: 'things', copies: 'copies' }, fields: [], sorts: [], conditions: [], links: [] };
  /** A kind's words, card fields, sorts, conditions and links (see kinds/README.md). */
  function defOf(kind) { return DEFS[kind] || DEFS.generic || BLANK_DEF; }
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
  function lsSet(k, v) { try { if (v === null || v === undefined || v === '') { window.localStorage.removeItem(k); } else { window.localStorage.setItem(k, String(v)); } } catch (e) { /* private mode */ } }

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
  /**
   * A photo as a JPEG data URL, at most 1568 px on its long edge: enough to read a label,
   * and small enough to upload quickly from a phone. (The model works at about that size.)
   */
  async function shrinkPhoto(file) {
    var MAX = 1568, img;
    try { img = await createImageBitmap(file, { imageOrientation: 'from-image' }); }
    catch (e) {
      img = await new Promise(function (ok, fail) {
        var el = new Image(), url = URL.createObjectURL(file);
        el.onload = function () { URL.revokeObjectURL(url); ok(el); };
        el.onerror = function () { URL.revokeObjectURL(url); fail(new Error('That file isn’t a photo this browser can open.')); };
        el.src = url;
      });
    }
    var w = img.width, h = img.height, s = Math.min(1, MAX / Math.max(w, h));
    var canvas = document.createElement('canvas');
    canvas.width = Math.round(w * s); canvas.height = Math.round(h * s);
    canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
    return canvas.toDataURL('image/jpeg', 0.85);
  }
  /** "api/x.php?action=y" plus a collection, for calls about one collection. */
  function col(url, cid) { return url + (url.indexOf('?') < 0 ? '?' : '&') + 'collection_id=' + encodeURIComponent(cid); }

  // Hardware and library objects live outside Alpine's reactive data (Proxies break them).
  var cam = null;
  var worker = null;
  var clientSeq = 0;
  var searchTimer = null;
  var lastLb = { loc: null, col: null };
  var STUB_LOC = { id: 0, name: '', note: '', parent_id: null, role: '', owner: {}, shared: false, item_count: 0, suggestions: 0 };
  var STUB_COL = { id: 0, name: '', kind: '', role: '', one: '', many: '', item_count: 0, named: false };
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
  /**
   * Which kind of thing a capture surely is, for "Match by barcode": an ISBN is a book, a
   * typed set number is LEGO, a MusicBrainz link is music. Other barcodes could be anything.
   */
  function guessKinds(raw, source) {
    var s = String(raw).trim().replace(/[\s-]/g, '');
    if (/^(978|979)\d{10}$/.test(s) || (/^\d{9}[\dXx]$/.test(s) && source !== 'scan')) return ['books'];
    if (source !== 'scan' && /^\d{3,7}(-\d{1,2})?$/.test(String(raw).trim())) return ['lego'];
    if (/musicbrainz\.org/i.test(raw)) return ['cds', 'vinyl', 'cassettes'];
    return null;
  }

  window.tcApp = function () {
    return {
      me: ME,
      view: ME.view || null, // { kind, name } at /vinyl, /cds ...: only that kind's collections are shown
      page: 'collections',
      colId: null,
      locId: null,
      tree: [],
      treeLoaded: false,
      open: {},             // location id => expanded in the tree
      members: {},          // collection id => its people, for the badges and popover
      pop: null,            // the "who has access" popover
      lb: null,             // a settings lightbox: { type: 'col'|'loc'|'newcol', id }
      cset: { email: '', name: '' },
      lset: { d: null, name: '', note: '', parent: '', email: '', child: '', suggest: '', sugName: '', sugParent: '' },
      modal: null,          // a confirmation: { title, lines, list, input, confirm, danger, run, busy }
      newLoc: null,
      newCol: { name: '', kind: '' },
      kd: BLANK_DEF,        // the open collection's kind
      colMeta: { filters: {}, totals: { items: 0, copies: 0, unassigned: 0 } },
      inv: { items: [], total: 0, offset: 0, hasMore: false, loading: false, q: '', location: 'all', f: {}, sort: 'recent' },
      ldet: null,           // the open location's path, access and suggestions
      linv: { items: [], total: 0, offset: 0, hasMore: false, loading: false, q: '', scope: 'all', kind: '', owner: '', f: {}, sort: 'recent', kinds: [], owners: [], filters: {} },
      detail: null,         // the card being shown; kept after closing so the close can animate
      detailOpen: false,
      // scanning
      scanOpen: false,
      putIn: lsGet(LS.putIn) || '',
      addTo: lsGet(LS.addTo) || 'match',
      sessions: {},         // collection id => open batch id
      queue: [],
      typed: '',
      manual: { title: '', creator: '', year: '' },
      albumSearch: { q: '', loading: false, done: false, albums: [] },
      importOpen: false,
      photo: { busy: false, keep: lsGet('tc_keep_photos') !== '0' }, // a photo being read; keep it on the card (on unless turned off)
      billing: { loaded: false, own_keys_allowed: false, site_key: false, billing: false, markup_percent: 40, reserve_micros: 0,
                 key_hint: null, balance_micros: 0, admin: false, history: [] },
      keyForm: { key: '', busy: false, error: '' },
      grantForm: { email: '', amount: '', note: '', busy: false },
      importText: '',
      committing: false,
      camera: { on: false, error: '', label: '', count: 0, mirrored: false, flash: false },
      toasts: [],

      // Alpine calls init() by itself. Don't add x-init too, or everything starts twice.
      async init() {
        var self = this;
        var free = this.availableKinds(), vk = this.view && this.view.kind;
        this.newCol.kind = (vk && free.some(function (k) { return k.kind === vk; })) ? vk : ((free[0] || {}).kind || '');
        if (this.addTo !== 'match' && !this.writable().some(function (c) { return String(c.id) === self.addTo; })) this.addTo = 'match';
        this.startWorker();
        window.addEventListener('hashchange', function () { self.route(); });
        document.addEventListener('visibilitychange', function () { if (document.hidden && self.camera.on) self.stopCamera(); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') self.escape(); });
        await this.loadTree();
        this.route();
        if (!this.me.collections.length && !this.tree.length) { this.openNewCollection(); }
        this.resumeBatches();
      },

      // ---------------------------------------------------------- pages
      route() {
        var h = (window.location.hash || '').replace(/^#\/?/, '');
        var m;
        this.pop = null;
        if ((m = h.match(/^c\/(\d+)$/)) && this.collection(+m[1])) { this.showCollection(+m[1]); return; }
        if ((m = h.match(/^l\/(\d+)$/)) && this.place(+m[1])) { this.showLocation(+m[1]); return; }
        this.page = h === 'locations' || h === 'account' ? h : 'collections';
        if (this.page === 'account') this.loadBilling();
        window.scrollTo(0, 0);
      },
      go(hash) { if (window.location.hash === '#' + hash) this.route(); else window.location.hash = hash; },
      tabOf() { return { collection: 'collections', location: 'locations' }[this.page] || this.page; },
      escape() {
        if (this.modal) { this.modal = null; return; }
        if (this.newLoc) { this.newLoc = null; return; }
        if (this.detailOpen) { this.detailOpen = false; return; }
        if (this.lb) { this.lb = null; return; }
        if (this.pop) { this.pop = null; return; }
        if (this.scanOpen) { this.toggleScan(); }
      },
      locked() { return !!(this.lb || this.modal || this.newLoc || this.detailOpen || this.scanOpen); },

      // ---------------------------------------------------------- toasts
      toast(text, kind) {
        var id = ++clientSeq, self = this;
        this.toasts.push({ id: id, text: text, kind: kind || 'info' });
        setTimeout(function () { self.dismissToast(id); }, kind === 'error' ? 6000 : 3500);
      },
      dismissToast(id) { this.toasts = this.toasts.filter(function (t) { return t.id !== id; }); },
      plural(n, one, many) { return n.toLocaleString() + ' ' + (n === 1 ? one : many); },

      // ---------------------------------------------------------- collections
      collection(id) { return this.me.collections.find(function (c) { return c.id === id; }) || null; },
      /** Whether a collection belongs on this page: every one does, except in a view of another kind. */
      inView(c) { return !this.view || (!!c && c.kind === this.view.kind); },
      shownCollections() { return this.me.collections.filter(this.inView, this); },
      /** Collections this person can add things to: theirs, and ones shared with them. */
      writable() { return this.me.collections; },
      ownerName(c) { return c.role === 'owner' ? 'yours' : (c.owner ? c.owner.split(' ')[0] : 'someone else') + '’s'; },
      drawerCount(c) { return this.plural(c.item_count, c.one, c.many); },
      async refreshMe() {
        try { var d = await apiGet('api/auth.php?action=me'); this.me.collections = d.collections; }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async showCollection(id) {
        var c = this.collection(id);
        if (!c) { this.go('collections'); return; }
        if (this.colId !== id) {
          this.inv = { items: [], total: 0, offset: 0, hasMore: false, loading: false, q: '', location: 'all', f: {}, sort: 'recent' };
          this.colMeta = { filters: {}, totals: { items: 0, copies: 0, unassigned: 0 } };
        }
        this.colId = id; this.kd = defOf(c.kind); this.page = 'collection';
        window.scrollTo(0, 0);
        this.loadMembers(id);
        await this.loadColMeta();
        this.loadItems();
      },
      currentCol() { return this.collection(this.colId); },
      async loadColMeta() {
        try { var d = await apiGet(col('api/library.php?action=locations', this.colId)); this.colMeta = { filters: d.filters || {}, totals: d.totals }; }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async loadMembers(cid) {
        try { var d = await apiGet(col('api/auth.php?action=members', cid)); this.members[cid] = d.members; }
        catch (e) { /* the badges just stay empty */ }
      },
      /** Everyone a collection is shared with, except you. */
      colOthers(c) {
        var me = this.me.user.id;
        return (this.members[c.id] || []).filter(function (m) { return m.user_id !== me; });
      },
      searchSoon(fn) {
        var self = this; clearTimeout(searchTimer);
        searchTimer = setTimeout(function () { self[fn](); }, 250);
      },
      filterQuery(f) {
        var out = '';
        Object.keys(f).forEach(function (k) { if (f[k]) out += '&f[' + encodeURIComponent(k) + ']=' + encodeURIComponent(f[k]); });
        return out;
      },
      async loadItems(more) {
        var my = ++listRequest, cid = this.colId;
        var off = more ? this.inv.offset + this.inv.items.length : 0;
        var qs = 'action=items&location=' + encodeURIComponent(this.inv.location) + this.filterQuery(this.inv.f)
          + '&q=' + encodeURIComponent(this.inv.q) + '&sort=' + encodeURIComponent(this.inv.sort) + '&offset=' + off;
        this.inv.loading = true;
        try {
          var d = await apiGet(col('api/library.php?' + qs, cid));
          if (my !== listRequest) return; // a newer request was sent; drop this answer
          var items = d.items.map(function (s) { return Object.assign(s, { collection_id: cid, can_edit: true }); });
          if (more) { this.inv.items = this.inv.items.concat(items); }
          else { this.inv.items = items; this.inv.offset = 0; }
          this.inv.total = d.total; this.inv.hasMore = d.has_more;
        } catch (e) { if (my === listRequest) this.toast(e.message, 'error'); }
        finally { if (my === listRequest) this.inv.loading = false; }
      },
      defOf_(kind) { return defOf(kind); },
      kindFields(def, flag) { return def.fields.filter(function (f) { return !flag || f[flag]; }); },
      /** "Star Wars › Microfighters": the fields marked as a path, in order. */
      pathText(x, def) {
        var d = x.details || {};
        return this.kindFields(def || this.kd, 'path').map(function (f) { return d[f.key]; }).filter(Boolean).join(' › ');
      },
      /** "625 pcs" / "625 pieces" for each field with a unit. */
      unitTexts(x, short, def) {
        var d = x.details || {};
        return this.kindFields(def || this.kd, 'unit').filter(function (f) { return d[f.key]; }).map(function (f) {
          return Number(d[f.key]).toLocaleString() + ' ' + (short && f.unit_short ? f.unit_short : f.unit);
        });
      },
      cardText(x, def) {
        def = def || defOf(x.kind);
        var d = x.details || {};
        var parts = this.kindFields(def, 'card').map(function (f) { return d[f.key]; });
        if (def.words.creator) parts.unshift(x.creator);
        return parts.filter(Boolean).join(' · ');
      },
      countText(n, def) { def = def || this.kd; return this.plural(n, def.words.one, def.words.many); },
      linkUrl(l, x) {
        return l.url.replace('{identifier}', encodeURIComponent(x.identifier || '')).replace('{display_id}', encodeURIComponent(x.display_id || ''));
      },

      // ---------------------------------------------------------- new collection
      /**
       * Kinds a new collection can be: one of each per owner, except kinds that take a
       * name of their own ("Anything else"), which can be started as often as wanted.
       */
      availableKinds() {
        var owned = this.me.collections.filter(function (c) { return c.role === 'owner' && !c.named; }).map(function (c) { return c.kind; });
        return this.me.kinds.filter(function (k) { return k.named || owned.indexOf(k.kind) < 0; });
      },
      newColNamed() {
        var k = this.newCol.kind;
        var d = this.me.kinds.find(function (x) { return x.kind === k; });
        return !!(d && d.named);
      },
      openNewCollection() {
        var free = this.availableKinds();
        if (!free.some(function (k) { return k.kind === this.newCol.kind; }, this)) this.newCol.kind = (free[0] || {}).kind || '';
        this.newCol.name = '';
        this.lb = { type: 'newcol' };
      },
      async createCollection() {
        var n = this.newColNamed() ? this.newCol.name.trim() : '';
        if (!this.newCol.kind || (this.newColNamed() && !n)) return;
        try {
          var d = await apiPost('api/auth.php?action=create_collection', { name: n, kind: this.newCol.kind });
          await this.refreshMe();
          this.lb = null;
          this.toast('Started ' + (this.collection(d.collection_id) || {}).name + '.', 'ok');
          this.go('c/' + d.collection_id);
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- locations tree
      async loadTree() {
        try {
          var d = await apiGet('api/places.php?action=tree'), first = !this.treeLoaded;
          this.tree = d.locations; this.treeLoaded = true;
          if (first) {
            // Remembered on this device; the first time, the top-level places start open.
            var saved = null; try { saved = JSON.parse(lsGet(LS.open) || 'null'); } catch (e) {}
            var self = this;
            if (saved) { saved.forEach(function (id) { self.open[id] = true; }); }
            else { this.tree.forEach(function (l) { if (l.parent_id === null) self.open[l.id] = true; }); }
          }
        }
        catch (e) { this.toast(e.message, 'error'); }
      },
      place(id) { return this.tree.find(function (l) { return l.id === id; }) || null; },
      kids(id) { return this.tree.filter(function (l) { return l.parent_id === id; }); },
      roots() {
        var me = this.me.user.id;
        // Yours first, then places shared with you; each by name.
        return this.tree.filter(function (l) { return l.parent_id === null; })
          .sort(function (a, b) { return ((a.owner.id !== me) - (b.owner.id !== me)) || a.name.localeCompare(b.name); });
      },
      depthOf(id) { var d = 0, l = this.place(id); while (l && l.parent_id !== null) { d++; l = this.place(l.parent_id); } return d; },
      /** Things in a place and every place inside it. */
      total(id) {
        var l = this.place(id); if (!l) return 0;
        return this.kids(id).reduce(function (n, k) { return n + this.total(k.id); }.bind(this), l.item_count);
      },
      /** The expanded tree as rows, parents before children. */
      treeRows() {
        var out = [], self = this;
        (function walk(list, d) {
          list.forEach(function (l, i) {
            out.push({ l: l, d: d, first: d === 0 && out.length === 0, root: d === 0 });
            if (self.open[l.id]) walk(self.kids(l.id), d + 1);
          });
        })(this.roots(), 0);
        return out;
      },
      /** The red rules down the left of a row: one for each level it sits in. */
      rules(d) {
        var parts = [];
        for (var k = 0; k <= d; k++) parts.push('linear-gradient(var(--tc-red), var(--tc-red)) calc(var(--ind) * ' + k + ') 0 / var(--tc-rule) 100% no-repeat');
        return 'background:' + parts.join(', ') + ', var(--tc-white);';
      },
      toggle(id) {
        this.open[id] = !this.open[id];
        var o = this.open; lsSet(LS.open, JSON.stringify(Object.keys(o).filter(function (k) { return o[k]; }).map(Number)));
      },
      /** Places as dropdown options, indented: [{ id, label, depth }]. */
      placeOptions(filter) {
        var out = [], self = this;
        (function walk(list, d) {
          list.forEach(function (l) {
            if (!filter || filter(l)) out.push({ id: l.id, label: ' '.repeat(d) + l.name + (d === 0 && l.role !== 'owner' ? ' (' + self.personName(l.owner) + '’s)' : ''), depth: d, l: l });
            walk(self.kids(l.id), d + 1);
          });
        })(this.roots(), 0);
        return out;
      },
      personName(u) { return u ? (u.name || u.email) : ''; },
      firstName(u) { var n = this.personName(u); return u && u.name ? n.split(' ')[0] : n; },
      initial(u) { return (this.personName(u) || '?').trim().charAt(0).toUpperCase(); },
      isMe(u) { return !!u && u.id === this.me.user.id; },
      subtreeIds(id) { var out = [id], self = this; this.kids(id).forEach(function (k) { out = out.concat(self.subtreeIds(k.id)); }); return out; },

      // ---------------------------------------------------------- a location's page
      async showLocation(id) {
        if (this.locId !== id) {
          this.linv = { items: [], total: 0, offset: 0, hasMore: false, loading: false, q: '', scope: 'all', kind: '', owner: '', f: {}, sort: 'recent', kinds: [], owners: [], filters: {} };
          this.ldet = null;
        }
        this.locId = id; this.page = 'location';
        var self = this; this.subtreeIds(id).forEach(function () {}); // (tree already loaded)
        var l = this.place(id); while (l && l.parent_id !== null) { this.open[l.parent_id] = true; l = this.place(l.parent_id); }
        window.scrollTo(0, 0);
        this.loadLocDetail();
        this.loadLocItems();
      },
      currentLoc() { return this.place(this.locId); },
      async loadLocDetail(id) {
        id = id || this.locId;
        try {
          var d = await apiGet('api/places.php?action=detail&id=' + id);
          if (id === this.locId) this.ldet = d;
          return d;
        } catch (e) { this.toast(e.message, 'error'); return null; }
      },
      async loadLocItems(more) {
        var my = ++listRequest, L = this.linv;
        var off = more ? L.offset + L.items.length : 0;
        var qs = 'action=items&id=' + this.locId + '&scope=' + encodeURIComponent(L.scope) + '&kind=' + encodeURIComponent(L.kind)
          + '&owner=' + encodeURIComponent(L.owner) + (L.kind ? this.filterQuery(L.f) : '') + '&q=' + encodeURIComponent(L.q)
          + '&sort=' + encodeURIComponent(L.sort) + '&offset=' + off;
        L.loading = true;
        try {
          var d = await apiGet('api/places.php?' + qs);
          if (my !== listRequest) return;
          if (more) { L.items = L.items.concat(d.items); } else { L.items = d.items; L.offset = 0; }
          L.total = d.total; L.hasMore = d.has_more; L.kinds = d.kinds; L.owners = d.owners; L.filters = d.filters || {};
        } catch (e) { if (my === listRequest) this.toast(e.message, 'error'); }
        finally { if (my === listRequest) L.loading = false; }
      },
      setLocKind(k) { this.linv.kind = k; this.linv.f = {}; if (!['recent', 'name', 'year', 'year_old', 'owner'].includes(this.linv.sort)) this.linv.sort = 'recent'; this.loadLocItems(); },
      locSorts() {
        var s = [{ value: 'recent', label: 'Recently added' }, { value: 'name', label: 'Name' }, { value: 'year', label: 'Year (newest)' },
          { value: 'year_old', label: 'Year (oldest)' }, { value: 'owner', label: 'Owner' }];
        if (this.linv.kind) this.kindFields(defOf(this.linv.kind), 'sort').forEach(function (f) { s.push({ value: f.key, label: f.sort_label || f.label }); });
        return s;
      },
      /** Things in this place, grouped by kind for the page. */
      locGroups() {
        var groups = [], by = {};
        this.linv.items.forEach(function (i) {
          if (!by[i.kind]) { by[i.kind] = { kind: i.kind, name: defOf(i.kind).name, items: [] }; groups.push(by[i.kind]); }
          by[i.kind].items.push(i);
        });
        return groups;
      },
      itemOwner(i) { return i.owner_id === this.me.user.id ? 'Yours' : (i.owner_name ? i.owner_name.split(' ')[0] + '’s' : 'Someone’s'); },
      /** Everyone besides you who can see a place: its owner and the people it's shared with, directly or through a place it's in. */
      locOthers() {
        if (!this.ldet) return [];
        var a = this.ldet.access, me = this.me.user.id, out = [], seen = {};
        [a.owner].concat(a.direct, a.via).forEach(function (p) {
          var key = p.email.toLowerCase();
          if (seen[key] || p.id === me || p.user_id === me) return;
          seen[key] = true; out.push(p);
        });
        return out;
      },

      // ---------------------------------------------------------- the item card
      openItem(s) {
        this.detail = Object.assign({}, s, { def: defOf(s.kind), edit: { quantity: s.quantity, location_id: s.location_id ? String(s.location_id) : '', condition: s.condition || '', notes: s.notes || '',
          title: s.title || '', creator: s.creator || '', year: s.year || '',
          details: defOf(s.kind).fields.reduce(function (o, f) { var v = (s.details || {})[f.key]; o[f.key] = v === null || v === undefined ? '' : String(v); return o; }, {}) } });
        this.detailOpen = true;
      },
      closeDetail() { this.detailOpen = false; },
      /** A card's color swatch ("#af714e"), from its kind's first color field, or ''. */
      swatchOf(x) {
        var def = (x && (x.def || defOf(x.kind))) || null, d = (x && x.details) || {};
        var f = def ? def.fields.find(function (f) { return f.type === 'color'; }) : null;
        var v = f ? d[f.key] : '';
        return typeof v === 'string' && /^#[0-9a-f]{6}$/i.test(v) ? v : '';
      },
      /** Fills a picture box with the swatch when there's no picture. */
      swatchStyle(x) { var c = !x.image_url && this.swatchOf(x); return c ? 'background-color:' + c : ''; },
      /** The catalog card's facts as label/value rows, in the kind's own words. */
      detailRows(x) {
        var rows = [], d = x.details || {}, def = x.def || defOf(x.kind), w = def.words;
        if (x.collection_name) rows.push({ label: 'Collection', value: x.collection_name + (x.owner_name && x.owner_id !== this.me.user.id ? ' (' + x.owner_name.split(' ')[0] + '’s)' : '') });
        if (w.identifier && x.display_id) rows.push({ label: w.identifier, value: x.display_id });
        if (w.creator && x.creator) rows.push({ label: w.creator, value: x.creator });
        if (x.year) rows.push({ label: 'Year', value: String(x.year) });
        def.fields.forEach(function (f) {
          var v = d[f.key];
          if (v === null || v === undefined || v === '') return;
          rows.push({ label: f.label, value: f.type === 'int' ? Number(v).toLocaleString() : String(v), color: f.type === 'color' ? String(v) : null });
        });
        if (x.barcode) rows.push({ label: 'Barcode', value: x.barcode });
        if (!x.can_edit) {
          if (x.location) rows.push({ label: 'Location', value: x.location });
          if (x.quantity !== 1) rows.push({ label: 'Copies', value: String(x.quantity) });
          if (x.notes) rows.push({ label: 'Notes', value: x.notes });
        }
        return rows;
      },
      /** Places a card can go: any place you can use, and where it is now (even a place you can't see). */
      detailPlaces() {
        var d = this.detail, opts = this.placeOptions();
        if (d && d.location_id && !this.place(d.location_id)) opts.unshift({ id: d.location_id, label: d.location + ' (not shared with you)', depth: 0 });
        return opts;
      },
      async saveItem() {
        var d = this.detail; if (!d) return;
        try {
          var body = { item_id: d.id, quantity: d.edit.quantity,
            location_id: d.edit.location_id ? parseInt(d.edit.location_id, 10) : null, condition: d.edit.condition, notes: d.edit.notes };
          // Hand-filled cards can be renamed; looked-up ones keep what the lookup said.
          if (d.def.manual && !d.identifier) { body.title = d.edit.title; body.creator = d.edit.creator; body.year = d.edit.year ? parseInt(d.edit.year, 10) : null; body.details = d.edit.details; }
          await apiPost(col('api/library.php?action=update_item', d.collection_id), body);
          this.detailOpen = false; this.toast('Saved.', 'ok');
          this.afterItemChange();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async deleteCatalogItem(d) {
        this.confirm({ title: 'Remove ' + d.title + '?', lines: ['It comes out of ' + (d.collection_name || 'the inventory') + ' for good.'], confirm: 'Remove from inventory', danger: true,
          run: async function () {
            await apiPost(col('api/library.php?action=delete_item', d.collection_id), { item_id: d.id });
            this.detailOpen = false; this.toast('Removed from inventory.', 'ok'); this.afterItemChange();
          } });
      },
      /** Take one kept photo off the open card. */
      removePhoto(p) {
        var d = this.detail; if (!d) return;
        this.confirm({ title: 'Remove this photo?', lines: ['It’s deleted from ' + (d.title || 'the card') + ' for good.'], confirm: 'Remove photo', danger: true,
          run: async function () {
            var r = await apiPost(col('api/library.php?action=delete_photo', d.collection_id), { photo_id: p.id, item_id: d.id });
            d.photos = (d.photos || []).filter(function (q) { return q.id !== p.id; });
            if (r.item) d.image_url = r.item.image_url;
            this.toast('Photo removed.', 'ok');
            if (this.page === 'collection') this.loadItems();
            if (this.page === 'location') this.loadLocItems();
          } });
      },
      afterItemChange() {
        if (this.page === 'collection') { this.loadItems(); this.loadColMeta(); }
        if (this.page === 'location') this.loadLocItems();
        this.loadTree(); this.refreshMe();
      },

      // ---------------------------------------------------------- who has access
      async openPop(ev, type, id) {
        var key = type + ':' + id;
        if (this.pop && this.pop.key === key) { this.pop = null; return; }
        var r = ev.currentTarget.getBoundingClientRect();
        var left = Math.max(16, Math.min(r.left + window.scrollX - 8, window.scrollX + document.documentElement.clientWidth - 16 - 352));
        this.pop = { key: key, type: type, id: id, x: left, y: r.bottom + window.scrollY + 6, data: null };
        try {
          if (type === 'col') {
            var d = await apiGet(col('api/auth.php?action=members', id));
            this.members[id] = d.members;
            if (this.pop && this.pop.key === key) this.pop.data = this.colAccess(id, d.members);
          } else {
            var l = await apiGet('api/places.php?action=detail&id=' + id);
            if (this.pop && this.pop.key === key) this.pop.data = this.locAccess(l);
          }
        } catch (e) { this.pop = null; this.toast(e.message, 'error'); }
      },
      /** The popover's groups for a collection. */
      colAccess(id, ms) {
        var c = this.collection(id), me = this.me.user.id, self = this;
        var line = function (m, sub) { return { name: m.name || m.email, sub: sub, pending: m.pending, initial: (m.name || m.email).charAt(0).toUpperCase() }; };
        var owner = ms.filter(function (m) { return m.role === 'owner'; });
        var with_ = ms.filter(function (m) { return m.role !== 'owner' && !m.pending; });
        var pending = ms.filter(function (m) { return m.pending; });
        return { title: c ? c.name : '', manage: c && c.role === 'owner', ownerName: owner[0] ? self.firstName(owner[0]) : '',
          groups: [
            { label: 'Owner', people: owner.map(function (m) { return line(m, m.user_id === me ? 'You' : m.email); }) },
            { label: 'Shared with', people: with_.map(function (m) { return line(m, m.user_id === me ? 'You' : m.email); }) },
            { label: 'Invited, not signed in yet', people: pending.map(function (m) { return line(m, 'Invite waiting'); }) }
          ].filter(function (g) { return g.people.length; }) };
      },
      /** The popover's groups for a location. */
      locAccess(l) {
        var a = l.access, me = this.me.user.id;
        var line = function (p, sub) { return { name: p.name || p.email, sub: sub, pending: !!p.pending, initial: (p.name || p.email).charAt(0).toUpperCase() }; };
        var direct = a.direct.filter(function (p) { return !p.pending; }), via = a.via.filter(function (p) { return !p.pending; });
        var pending = a.direct.concat(a.via).filter(function (p) { return p.pending; });
        return { title: l.location.name, manage: l.location.role === 'owner', ownerName: this.firstName(a.owner),
          groups: [
            { label: 'Owner', people: [line(a.owner, a.owner.id === me ? 'You' : a.owner.email)] },
            { label: 'Shared here', people: direct.map(function (p) { return line(p, p.user_id === me ? 'You' : p.email); }) },
            { label: 'Through a place it’s in', people: via.map(function (p) { return line(p, (p.user_id === me ? 'You, via ' : 'via ') + p.via.name); }) },
            { label: 'Invited, not signed in yet', people: pending.map(function (p) { return line(p, p.via ? 'via ' + p.via.name : 'Invite waiting'); }) }
          ].filter(function (g) { return g.people.length; }) };
      },

      // ---------------------------------------------------------- confirmations
      confirm(m) { this.modal = Object.assign({ lines: [], list: [], input: null, value: '', confirm: 'OK', danger: false, busy: false }, m); },
      modalReady() { var m = this.modal; return m && !m.busy && (!m.input || m.value.trim().toLowerCase() === String(m.input.expect).toLowerCase()); },
      async runModal() {
        var m = this.modal; if (!this.modalReady()) return;
        m.busy = true;
        try { await m.run.call(this); if (this.modal === m) this.modal = null; }
        catch (e) { m.busy = false; this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- collection settings
      async openColSettings(id) {
        this.pop = null;
        var c = this.collection(id); if (!c) return;
        this.cset = { email: '', name: c.name };
        this.lb = { type: 'col', id: id };
        this.loadMembers(id);
      },
      lbCol() { return this.lb && this.lb.type === 'col' ? this.collection(this.lb.id) : null; },
      async addColMember() {
        var c = this.lbCol(), email = this.cset.email.trim();
        try {
          var d = await apiPost(col('api/auth.php?action=add_member', c.id), { email: email });
          this.members[c.id] = d.members; this.cset.email = '';
          this.toast('Shared ' + c.name + ' with ' + email + '.', 'ok'); this.refreshMe();
        } catch (e) { this.toast(e.message, 'error'); }
      },
      removeColMember(m) {
        var c = this.lbCol(), self = this, leaving = m.user_id === this.me.user.id;
        this.confirm({
          title: leaving ? 'Leave ' + c.name + '?' : (m.pending ? 'Cancel the invite to ' + m.email + '?' : 'Stop sharing ' + c.name + ' with ' + (m.name || m.email) + '?'),
          lines: [leaving ? 'You’ll need ' + (c.owner || 'its owner') + ' to share it again. Things of yours in your places stay where they are.'
            : m.pending ? 'They haven’t signed in yet, so nothing else changes.' : 'They can no longer see or change ' + c.name + '.'],
          confirm: leaving ? 'Leave ' + c.name : (m.pending ? 'Cancel invite' : 'Stop sharing'), danger: true,
          run: async function () {
            var d = await apiPost(col('api/auth.php?action=remove_member', c.id), { member_id: m.id });
            if (d.left) { self.lb = null; await self.refreshMe(); self.go('collections'); self.toast('You left ' + c.name + '.', 'ok'); return; }
            self.loadMembers(c.id); self.refreshMe();
          } });
      },
      async renameCollection() {
        var c = this.lbCol(), name = this.cset.name.trim();
        try {
          await apiPost(col('api/auth.php?action=rename', c.id), { name: name });
          c.name = name; this.toast('Renamed.', 'ok');
        } catch (e) { this.toast(e.message, 'error'); }
      },
      deleteCollection() {
        var c = this.lbCol(), self = this;
        this.confirm({ title: 'Delete ' + c.name + '?', lines: ['This removes ' + c.name + ' for good: all ' + this.drawerCount(c) + ', any batch in progress, and everyone it’s shared with. Your locations stay.'],
          input: { label: 'Type ' + c.name + ' to confirm', expect: c.name }, confirm: 'Delete ' + c.name, danger: true,
          run: async function () {
            await apiPost(col('api/auth.php?action=delete_collection', c.id), { confirm_name: c.name });
            lsSet(LS.session + '_' + c.id, null);
            self.lb = null; await self.refreshMe(); self.loadTree(); self.go('collections'); self.toast('Deleted ' + c.name + '.', 'ok');
          } });
      },

      // ---------------------------------------------------------- location settings
      async openLocSettings(id) {
        this.pop = null;
        var l = this.place(id); if (!l) return;
        this.lset = { d: null, name: l.name, note: l.note || '', parent: l.parent_id ? String(l.parent_id) : '', email: '', child: '', suggest: '', sugName: '', sugParent: '' };
        this.lb = { type: 'loc', id: id };
        this.lset.d = await this.loadLocDetail(id);
      },
      lbLoc() { return this.lb && this.lb.type === 'loc' ? this.place(this.lb.id) : null; },
      /** The open place's details, or an empty stand-in while they load. */
      ld() { return this.lset.d || { suggestions: [], path: [], location: {}, access: { owner: {}, direct: [], via: [] } }; },
      /** The open lightbox's place or collection, or the last one shown while it closes (so nothing reads null). */
      ll() { var l = this.lbLoc(); if (l) lastLb.loc = l; return l || lastLb.loc || STUB_LOC; },
      lc() { var c = this.lbCol(); if (c) lastLb.col = c; return c || lastLb.col || STUB_COL; },
      lbOwner() { var l = this.lbLoc(); return !!l && l.role === 'owner'; },
      async reloadLoc() {
        var id = this.lb ? this.lb.id : this.locId;
        await this.loadTree();
        if (this.lb && this.lb.type === 'loc') { if (!this.place(id)) { this.lb = null; } else { this.lset.d = await this.loadLocDetail(id); } }
        if (this.page === 'location') { if (!this.place(this.locId)) { this.go('locations'); return; } this.loadLocDetail(); this.loadLocItems(); }
      },
      /** Where the open place can move: the owner's places, not itself or anything inside it, and not too deep. */
      moveOptions() {
        var l = this.lbLoc(); if (!l) return [];
        var inside = this.subtreeIds(l.id), height = this.heightOf(l.id), max = 4, self = this;
        return this.placeOptions(function (p) { return p.owner.id === l.owner.id; }).map(function (o) {
          var off = inside.indexOf(o.id) >= 0 ? (o.id === l.id ? ' (this one)' : ' (inside this one)') : (o.depth + 2 + height > max ? ' (too deep)' : '');
          return Object.assign({}, o, { off: off });
        });
      },
      heightOf(id) { var h = 0, self = this; this.kids(id).forEach(function (k) { h = Math.max(h, 1 + self.heightOf(k.id)); }); return h; },
      async saveLocName() {
        try { await apiPost('api/places.php?action=update', { id: this.lb.id, name: this.lset.name, note: this.lset.note }); this.toast('Saved.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async moveLoc() {
        try { await apiPost('api/places.php?action=move', { id: this.lb.id, parent_id: this.lset.parent || null }); this.toast('Moved.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      /** What moving would cost: people who have it only through its current place. */
      moveWarning() {
        var d = this.lset.d, l = this.lbLoc(); if (!d || !l) return '';
        var now = String(l.parent_id || ''), to = this.lset.parent;
        if (now === to || !d.access.via.length) return '';
        var target = to ? this.subtreeIds(+to) : [];
        var gone = d.access.via.filter(function (p) { return true; }).map(function (p) { return p.name || p.email; });
        return gone.length ? 'Moving it takes everything inside along. ' + gone.join(' and ') + (gone.length === 1 ? ' has' : ' have') + ' it through ' + d.access.via.map(function (p) { return p.via.name; }).filter(function (v, i, a) { return a.indexOf(v) === i; }).join(' and ') + ', and may lose it if it moves out.' : '';
      },
      async shareLoc() {
        var email = this.lset.email.trim();
        try { await apiPost('api/places.php?action=share', { id: this.lb.id, email: email }); this.lset.email = ''; this.toast('Shared with ' + email + '.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      /** Stop sharing (owner) or leave (yourself), after showing what would move. */
      async removeLocMember(locId, p, leaving) {
        var self = this, l = this.place(locId);
        try {
          var pv = await apiGet('api/places.php?action=removal_preview&id=' + locId + '&member_id=' + p.member_id);
          var lines = [], list = [];
          var who = leaving ? 'Your' : (p.name ? p.name.split(' ')[0] + '’s' : 'Their');
          if (p.pending) lines.push('They haven’t signed in yet, so nothing else changes.');
          else if (!pv.loses_access) lines.push((leaving ? 'You' : (p.name || p.email)) + ' still ' + (leaving ? 'have' : 'has') + ' it through another place, so nothing moves.');
          else {
            if (pv.items) {
              lines.push(who + ' ' + this.plural(pv.items, 'thing', 'things') + ' in ' + l.name + (pv.by_collection ? ' (' + Object.keys(pv.by_collection).map(function (k) { return pv.by_collection[k] + ' from ' + k; }).join(', ') + ')' : '')
                + ' move to a copy of the places they’re in, in ' + (leaving ? 'your' : 'their') + ' own locations' + (pv.copy_name ? ' (starting with ' + pv.copy_name + ')' : '') + ':');
              list = pv.places.map(function (x) { return x.path + ' (' + x.items + ')'; });
            }
            lines.push(leaving ? 'You’ll no longer see ' + l.name + ' or anything inside it.' : (p.name || p.email) + ' can no longer see ' + l.name + ' or anything inside it.');
          }
          this.confirm({ title: leaving ? 'Leave ' + l.name + '?' : (p.pending ? 'Cancel the invite to ' + p.email + '?' : 'Stop sharing ' + l.name + ' with ' + (p.name || p.email) + '?'),
            lines: lines, list: list, confirm: leaving ? 'Leave ' + l.name : (p.pending ? 'Cancel invite' : 'Stop sharing'), danger: true,
            run: async function () {
              var d = await apiPost('api/places.php?action=remove_member', { id: locId, member_id: p.member_id });
              if (leaving) { self.lb = null; await self.loadTree(); if (self.page === 'location' && !self.place(self.locId)) self.go('locations'); self.toast('You left ' + l.name + '.', 'ok'); return; }
              self.toast(d.items ? 'Stopped sharing. ' + self.plural(d.items, 'thing', 'things') + ' moved to their own copy.' : 'Stopped sharing.', 'ok');
              self.reloadLoc();
            } });
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async addChild() {
        var name = this.lset.child.trim(); if (!name) return;
        try { await apiPost('api/places.php?action=create', { name: name, parent_id: this.lb.id }); this.lset.child = ''; this.open[this.lb.id] = true; this.toast('Added ' + name + '.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      deleteLoc() {
        var l = this.lbLoc(), self = this, kids = this.kids(l.id), up = l.parent_id ? this.place(l.parent_id).name : 'the top level';
        var lines = [];
        if (kids.length) lines.push(kids.map(function (k) { return k.name; }).join(', ') + (kids.length === 1 ? ' moves' : ' move') + ' up into ' + up + ', with everything in ' + (kids.length === 1 ? 'it' : 'them') + '.');
        lines.push(l.item_count ? 'The ' + this.plural(l.item_count, 'thing', 'things') + ' directly in ' + l.name + ' stay in their collections, with no location.' : 'Nothing is directly in it.');
        this.confirm({ title: 'Delete ' + l.name + '?', lines: lines, confirm: 'Delete ' + l.name, danger: true,
          run: async function () {
            await apiPost('api/places.php?action=delete', { id: l.id });
            self.lb = null; self.toast('Deleted ' + l.name + '.', 'ok');
            await self.loadTree(); if (self.page === 'location' && !self.place(self.locId)) self.go('locations');
          } });
      },
      // suggestions
      async suggest(action) {
        var body = { id: this.lb.id, action: action };
        if (action === 'rename') body.new_name = this.lset.sugName;
        if (action === 'move') body.new_parent_id = this.lset.sugParent || null;
        try { await apiPost('api/places.php?action=suggest', body); this.lset.suggest = ''; this.toast('Suggestion sent to ' + this.firstName(this.lbLoc().owner) + '.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async decide(s, approve) {
        try { await apiPost('api/places.php?action=decide', { suggestion_id: s.id, approve: approve }); this.toast(approve ? 'Done.' : 'Dismissed.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      async withdraw(s) {
        try { await apiPost('api/places.php?action=withdraw', { suggestion_id: s.id }); this.toast('Withdrawn.', 'ok'); this.reloadLoc(); }
        catch (e) { this.toast(e.message, 'error'); }
      },
      suggestionText(s) {
        var who = s.mine ? 'You' : this.firstName(s.author);
        if (s.action === 'rename') return who + ' suggested renaming this to “' + s.new_name + '”.';
        if (s.action === 'move') return who + ' suggested moving this ' + (s.new_parent_id ? 'into ' + s.new_parent_name : 'to the top level') + '.';
        return who + ' suggested deleting this.';
      },
      approveLabel(s) { return s.action === 'rename' ? 'Rename to ' + s.new_name : s.action === 'move' ? 'Move it' : 'Delete it'; },

      // ---------------------------------------------------------- new location
      openNewLoc(parentId) {
        this.newLoc = { name: '', note: '', parent: parentId ? String(parentId) : '' };
        var self = this; this.$nextTick(function () { var n = document.getElementById('nl-name'); if (n) n.focus(); });
      },
      newLocClash() {
        var n = this.newLoc.name.trim().toLowerCase(); if (!n) return '';
        var p = this.newLoc.parent ? +this.newLoc.parent : null;
        var me = this.me.user.id;
        var sibs = p ? this.kids(p) : this.tree.filter(function (l) { return l.parent_id === null && l.owner.id === me; });
        var hit = sibs.find(function (l) { return l.name.toLowerCase() === n; });
        return hit ? 'There’s already a ' + hit.name + ' ' + (p ? 'in ' + this.place(p).name : 'at the top level') + '. Pick another name.' : '';
      },
      newLocWho() {
        var id = this.newLoc.parent ? +this.newLoc.parent : null;
        if (!id) return 'A new place at the top level. It’s yours, and only you can see it until you share it.';
        var p = this.place(id);
        if (p.role !== 'owner') return 'It will belong to ' + this.firstName(p.owner) + ', like everything in ' + p.name + '. You and ' + this.firstName(p.owner) + ' can both see it, and only ' + this.firstName(p.owner) + ' can rename or move it.';
        return p.shared ? 'It’s shared like ' + p.name + ': everyone who can see ' + p.name + ' will see it too.' : 'Only you can see it, like the rest of ' + p.name + '.';
      },
      async createLoc() {
        var n = this.newLoc; if (!n.name.trim() || this.newLocClash()) return;
        try {
          await apiPost('api/places.php?action=create', { name: n.name.trim(), note: n.note.trim(), parent_id: n.parent || null });
          var pid = n.parent ? +n.parent : null; this.newLoc = null;
          for (var p = pid; p; p = (this.place(p) || {}).parent_id) this.open[p] = true;
          await this.loadTree(); this.toast('Added ' + n.name.trim() + (pid ? ' inside ' + this.place(pid).name : '') + '.', 'ok');
        } catch (e) { this.toast(e.message, 'error'); }
      },

      // ---------------------------------------------------------- account
      sharedByYou() {
        var me = this.me.user.id, self = this, out = [];
        this.me.collections.filter(function (c) { return c.role === 'owner' && c.others > 0; }).forEach(function (c) { out.push({ type: 'col', id: c.id, name: c.name, kind: 'Collection', sub: 'with ' + self.plural(c.others, 'person', 'people') }); });
        // The top-most shared places of yours (anything inside them is shared too).
        this.tree.filter(function (l) { return l.role === 'owner' && l.shared && !(l.parent_id && self.place(l.parent_id).shared); })
          .forEach(function (l) { out.push({ type: 'loc', id: l.id, name: l.name, kind: 'Location', sub: 'and everything inside it' }); });
        return out;
      },
      sharedWithYou() {
        var self = this, out = [];
        this.me.collections.filter(function (c) { return c.role !== 'owner'; }).forEach(function (c) { out.push({ type: 'col', id: c.id, name: c.name, kind: 'Collection', sub: 'from ' + (c.owner ? c.owner.split(' ')[0] : 'someone') }); });
        this.roots().filter(function (l) { return l.role !== 'owner'; }).forEach(function (l) { out.push({ type: 'loc', id: l.id, name: l.name, kind: 'Location', sub: 'from ' + self.firstName(l.owner) }); });
        return out;
      },
      async leaveShared(x) {
        if (x.type === 'col') {
          await this.loadMembers(x.id);
          var me = (this.members[x.id] || []).find(function (m) { return m.user_id === this.me.user.id; }, this);
          if (me) { this.lb = { type: 'col', id: x.id }; this.removeColMember(me); }
          return;
        }
        var d = await this.loadLocDetail(x.id);
        if (!d || !d.location.own_member_id) { this.toast('You have it through a place it’s in; leave that one instead.', 'error'); return; }
        this.removeLocMember(x.id, { member_id: d.location.own_member_id, email: this.me.user.email, name: this.me.user.name }, true);
      },
      async signOut() {
        if (this.camera.on) this.stopCamera();
        try { await apiPost('api/auth.php?action=logout', {}); } catch (e) { /* signed out either way */ }
        window.location.reload();
      },
      deleteAccount() {
        var owned = this.me.collections.filter(function (c) { return c.role === 'owner'; });
        var shared = owned.filter(function (c) { return c.others > 0; });
        var mine = this.tree.filter(function (l) { return l.role === 'owner'; });
        var self = this, list = [];
        if (owned.length) list.push('your ' + this.plural(owned.length, 'collection', 'collections') + ' and ' + this.plural(owned.reduce(function (n, c) { return n + c.item_count; }, 0), 'thing', 'things') + ' in them' + (shared.length ? ', including ' + shared.map(function (c) { return c.name; }).join(' and ') + ', which others use too' : ''));
        if (mine.length) list.push('your ' + this.plural(mine.length, 'location', 'locations'));
        if (this.sharedWithYou().length) list.push('your place in things others share with you (they stay theirs)');
        this.confirm({ title: 'Delete your account?', lines: ['This removes, for good:'], list: list,
          input: { label: 'Type ' + this.me.user.email + ' to confirm', expect: this.me.user.email }, confirm: 'Delete my account', danger: true,
          run: async function () {
            if (self.camera.on) self.stopCamera();
            await apiPost('api/account.php?action=delete', { confirm_email: self.modal.value.trim() });
            try { window.localStorage.clear(); } catch (e) { /* private mode */ }
            window.location.reload();
          } });
      },

      // ---------------------------------------------------------- scan panel
      toggleScan() {
        this.scanOpen = !this.scanOpen;
        if (this.scanOpen) {
          // Opened from a collection or a place, start there.
          if (this.page === 'collection' && this.colId) this.addTo = String(this.colId);
          if (this.page === 'location' && this.locId) this.putIn = String(this.locId);
          this.ensureBatches();
        } else if (this.camera.on) { this.stopCamera(); }
      },
      setPutIn(v) { this.putIn = v; lsSet(LS.putIn, v); },
      setAddTo(v) { this.addTo = v; lsSet(LS.addTo, v === 'match' ? null : v); this.clearAlbumSearch(); },
      addToCol() { return this.addTo === 'match' ? null : this.collection(+this.addTo); },
      addToDef() { var c = this.addToCol(); return c ? defOf(c.kind) : null; },
      async resumeBatches() {
        var self = this;
        for (var i = 0; i < this.me.collections.length; i++) {
          var c = this.me.collections[i], saved = parseInt(lsGet(LS.session + '_' + c.id) || '', 10);
          if (!(saved > 0)) continue;
          try {
            var d = await apiGet(col('api/session.php?action=items&session_id=' + saved, c.id));
            this.sessions[c.id] = saved;
            d.items.forEach(function (r) { self.queue.push(self.fromServer(r, c.id)); });
          } catch (e) { lsSet(LS.session + '_' + c.id, null); }
        }
      },
      ensureBatches() { /* batches start when something is scanned into a collection */ },
      async sessionFor(cid) {
        if (this.sessions[cid]) return this.sessions[cid];
        var d = await apiPost(col('api/session.php?action=start', cid), { device_label: navigator.userAgent.slice(0, 120) });
        this.sessions[cid] = d.session_id; lsSet(LS.session + '_' + cid, d.session_id);
        return d.session_id;
      },
      itemDef(it) { var c = this.collection(it.cid); return c ? defOf(c.kind) : BLANK_DEF; },
      colName(cid) { var c = this.collection(cid); return c ? c.name + (c.role === 'owner' ? '' : ' (' + (c.owner ? c.owner.split(' ')[0] : 'shared') + '’s)') : ''; },
      fromServer(r, cid) {
        var it = Object.assign({ clientId: ++clientSeq, cid: cid, key: r.item_key, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [], choose: '' }, r);
        // A lookup cut off by a reload is never going to answer: offer a retry instead.
        if (it.status === 'pending') { it.status = 'error'; it.message = 'Lookup was interrupted.'; }
        return it;
      },
      /** Which collection a capture goes to, or null to ask in its row. */
      targetFor(raw, source) {
        if (this.addTo !== 'match') return +this.addTo;
        var cols = this.writable(), kinds = guessKinds(raw, source);
        if (kinds) {
          var fit = cols.filter(function (c) { return kinds.indexOf(c.kind) >= 0; });
          return fit.length === 1 ? fit[0].id : null;
        }
        return cols.length === 1 ? cols[0].id : null;
      },
      startWorker() {
        try {
          worker = new Worker(window.TC_WORKER_URL);
          var self = this;
          worker.onmessage = function (ev) { self.onResult(ev.data); };
        } catch (e) { worker = null; }
      },
      capture(raw, source, qty, cid) {
        raw = String(raw || '').trim();
        if (!raw) return;
        if (cid === undefined) cid = this.targetFor(raw, source);
        var key = localKey(raw);
        var existing = this.queue.find(function (q) { return q.key === key && q.cid === cid && q.status !== 'error'; });
        if (existing) {
          if (source === 'scan') this.toast((existing.title || existing.display_id || raw) + ' is already in this batch. Use + for another copy.');
          return;
        }
        var item = { clientId: ++clientSeq, cid: cid, key: key, raw_value: raw, status: cid ? 'pending' : 'choose', source: source, qty: qty || 1, choose: '',
          title: '', display_id: '', image_url: '', details: {}, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [] };
        this.queue.unshift(item);
        if (cid) this.send(item);
        this.showBatch();
      },
      /** On a phone the batch sits below the camera: after a capture, scroll down to it and the Add button. */
      showBatch() {
        if (!window.matchMedia('(max-width: 760px)').matches) return;
        // After the new row is drawn (two frames), so the bottom really is the bottom.
        this.$nextTick(function () {
          requestAnimationFrame(function () { requestAnimationFrame(function () {
            var el = document.querySelector('.scanbody-in');
            if (el) el.scrollTo({ top: el.scrollHeight, behavior: 'smooth' });
          }); });
        });
      },
      /** A capture that could go to several collections: the person picked one. */
      chooseFor(it) {
        var cid = +it.choose; if (!cid) return;
        it.cid = cid; it.status = 'pending'; this.send(it);
      },
      async send(item) {
        var sid;
        try { sid = await this.sessionFor(item.cid); }
        catch (e) { item.status = 'error'; item.message = e.message; return; }
        var msg = { clientId: item.clientId, sessionId: sid, barcode: item.raw_value, source: item.source, qty: item.qty || 1,
          csrf: CSRF, endpoint: new URL(col('api/scan_handler.php', item.cid), document.baseURI).href };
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
          this.toast((d.title || d.display_id || item.raw_value) + ' is already in this batch. Use + for another copy.');
          return;
        }
        if (!d.item_id) {
          item.status = 'error'; item.message = d.error || 'Lookup failed.';
          if (m.httpStatus === 404) { delete this.sessions[item.cid]; lsSet(LS.session + '_' + item.cid, null); this.toast('That batch was closed. Try again.', 'error'); }
          return;
        }
        var keep = { clientId: item.clientId, cid: item.cid, fixing: false, fixNum: '', fixName: '', fixCreator: '', fixYear: '', needsName: false, choosing: false, releases: [], choose: '' };
        Object.assign(item, d, keep, { key: d.item_key || item.key });
        if (d.status === 'found') this.flashCamera();
        this.showBatch(); // the row grew with what the lookup found
      },
      submitTyped() {
        var v = this.typed.trim();
        if (!v) return;
        var def = this.addToDef();
        if (def && def.text_search && this.isWords(v)) { this.searchAlbums(v); return; }
        this.clearAlbumSearch();
        this.capture(v, 'typed', 1);
        this.typed = '';
      },
      /** Words to search by, rather than a barcode, code or link. */
      isWords(v) { return /\p{L}/u.test(v) && !/musicbrainz\.org|^[0-9a-f]{8}-[0-9a-f]{4}-/i.test(v); },
      async searchAlbums(q) {
        var s = this.albumSearch, cid = this.addTo;
        s.q = q; s.loading = true; s.done = false; s.albums = [];
        try {
          var d = await apiGet(col('api/session.php?action=search&q=' + encodeURIComponent(q), cid));
          if (s.q !== q) return;
          s.albums = d.albums; s.done = true;
        } catch (e) { this.toast(e.message, 'error'); }
        finally { if (s.q === q) s.loading = false; }
      },
      /** Add the album's likeliest release in this kind's format to the batch; its row offers the other releases. */
      pickAlbum(a) {
        this.capture('https://musicbrainz.org/release-group/' + a.id, 'typed', 1, +this.addTo);
        this.clearAlbumSearch();
        this.typed = '';
      },
      clearAlbumSearch() { this.albumSearch = { q: '', loading: false, done: false, albums: [] }; },
      albumLine(a) {
        return [a.creator, a.year, a.type, a.releases ? a.releases.toLocaleString() + (a.releases === 1 ? ' release' : ' releases') : ''].filter(Boolean).join(' · ');
      },
      async retry(it) {
        it.status = 'pending'; it.message = '';
        var oldId = it.item_id;
        it.clientId = ++clientSeq; it.item_id = undefined;
        // Drop the failed (or interrupted) row first, so the new attempt isn't seen as a repeat of it.
        if (oldId) { try { await apiPost(col('api/session.php?action=remove_item', it.cid), { item_id: oldId }); } catch (e) { /* gone already */ } }
        this.send(it);
      },
      async setQty(it, qty) {
        qty = Math.max(0, Math.min(99, qty));
        var prev = it.qty; it.qty = qty; // show first, confirm later
        try { await apiPost(col('api/session.php?action=set_qty', it.cid), { item_id: it.item_id, qty: qty }); }
        catch (e) { it.qty = prev; this.toast(e.message, 'error'); }
      },
      async removeItem(it) {
        var before = this.queue.slice();
        this.queue = this.queue.filter(function (q) { return q !== it; });
        if (!it.item_id) return;
        try { await apiPost(col('api/session.php?action=remove_item', it.cid), { item_id: it.item_id }); }
        catch (e) { this.queue = before; this.toast(e.message, 'error'); }
      },
      async assign(it, withName) {
        var body = { item_id: it.item_id, identifier: it.fixNum };
        if (withName) { body.name = it.fixName; body.creator = it.fixCreator; body.year = it.fixYear ? parseInt(it.fixYear, 10) : null; }
        try {
          var d = await apiPost(col('api/session.php?action=assign', it.cid), body);
          if (d.merged_into) {
            this.queue = this.queue.filter(function (q) { return q !== it; });
            var target = this.queue.find(function (q) { return q.item_id === d.merged_into; });
            if (target) Object.assign(target, d, { clientId: target.clientId, key: target.key, cid: target.cid });
            this.toast(this.itemDef(it).words.merged);
            return;
          }
          var keep = { clientId: it.clientId, cid: it.cid, key: it.key, fixNum: it.fixNum, fixName: it.fixName, fixCreator: it.fixCreator, fixYear: it.fixYear };
          Object.assign(it, d, keep, { needsName: !!d.needs_name, fixing: !!d.needs_name });
          if (d.status === 'found' && d.identifier && it.input_type === 'barcode') this.toast('Got it. That barcode will be recognised next time.');
        } catch (e) { this.toast(e.message, 'error'); }
      },
      /** Music: list the other releases that share this barcode (or album), to pick the right one. */
      async showReleases(it) {
        if (it.choosing) { it.choosing = false; return; }
        try {
          var d = await apiGet(col('api/session.php?action=releases&item_id=' + it.item_id, it.cid));
          it.releases = d.releases; it.choosing = true;
        } catch (e) { this.toast(e.message, 'error'); }
      },
      async pickRelease(it, r) {
        it.fixNum = r.identifier;
        await this.assign(it);
        it.choosing = false; it.fixNum = '';
      },
      /** A book scanned into another kind of collection: send it to a books collection instead. */
      booksCollection() { return this.writable().find(function (c) { return c.kind === 'books'; }) || null; },
      async toBooks(it) {
        var b = this.booksCollection(); if (!b) return;
        await this.removeItem(it);
        this.capture(it.raw_value, it.source, it.qty, b.id);
      },
      addManual() {
        var m = this.manual, c = this.addToCol(), self = this;
        if (!m.title.trim() || !c) return;
        this.sessionFor(c.id).then(function (sid) {
          return apiPost(col('api/session.php?action=add_manual', c.id), { session_id: sid, title: m.title.trim(), creator: m.creator.trim(), year: m.year ? parseInt(m.year, 10) : null, qty: 1 });
        }).then(function (d) {
          self.queue.unshift(self.fromServer(d, c.id));
          self.manual = { title: '', creator: '', year: '' };
          self.showBatch();
        }).catch(function (e) { self.toast(e.message, 'error'); });
      },
      /**
       * A photo of a label, shrunk on the phone, read on the server into a staged card. Kinds that
       * identify the thing itself (Anything else) take up to photo_max photos of one thing.
       */
      async readPhoto(ev) {
        var input = ev.target, files = Array.prototype.slice.call(input.files || []), c = this.addToCol(), self = this;
        input.value = '';
        if (!files.length || !c || this.photo.busy) return;
        var max = this.photoMax();
        if (files.length > max) {
          this.toast(max === 1 ? 'Choose one photo of the label.' : 'Choose up to ' + max + ' photos of one thing. The first ' + max + ' are used.', max === 1 ? 'error' : undefined);
          if (max === 1) return;
          files = files.slice(0, max);
        }
        this.photo.busy = true;
        try {
          var images = [];
          for (var i = 0; i < files.length; i++) images.push(await shrinkPhoto(files[i]));
          var sid = await this.sessionFor(c.id);
          var d = await apiPost(col('api/session.php?action=add_photo', c.id), { session_id: sid, images: images, keep: this.photo.keep && !!this.me.keep_photos });
          var row = this.fromServer(d, c.id);
          row.charged = d.charged_micros; row.paid_by = d.paid_by;
          if (d.photo) this.me.photo = d.photo;
          var at = this.queue.findIndex(function (q) { return q.item_id === d.item_id; });
          if (at >= 0) { row.clientId = this.queue[at].clientId; this.queue.splice(at, 1, row); } else { this.queue.unshift(row); }
          if (row.status === 'not_found') { row.fixName = ''; }
          this.showBatch();
          if (d.merged) this.toast('Filled in the label you scanned.');
          if (d.kept_note) this.toast(d.kept_note);
        } catch (e) {
          if (e.data && e.data.photo) self.me.photo = e.data.photo;
          self.toast(e.message || 'Couldn’t read that photo.', 'error');
        }
        this.photo.busy = false;
      },
      /** The photo button's words: "Read label from photo", or "Identify from photos" (kinds/*.php words). */
      photoAction() {
        var w = (this.addToDef() || {}).words || {};
        return this.photo.busy ? (w.photo_busy || 'Reading the label…') : (w.photo_action || 'Read label from photo');
      },
      /** "Keep photos on the card", remembered on this device. */
      setKeepPhotos(on) { this.photo.keep = !!on; lsSet('tc_keep_photos', on ? '1' : '0'); },
      /** How many photos of one thing the collection being added to reads at once. */
      photoMax() { var d = this.addToDef(); return (d && d.photo_max) || 1; },
      /** The collection being added to reads label photos, and this person could set it up. */
      photoOffered() { var d = this.addToDef(); return !!(d && d.photo_read && this.me.photo && this.me.photo.offered); },
      /** ... and it works for them right now. */
      photoReady() { return this.photoOffered() && this.me.photo.available; },
      /** ... and it's the main way to add this kind, so it replaces Start camera (kinds/*.php photo_first). */
      photoFirst() { return this.photoReady() && !!this.addToDef().photo_first; },
      photoHint() {
        var via = this.me.photo && this.me.photo.via;
        return via === 'credit' ? 'Paid from your photo credit, usually 3–4¢. Check the card before adding.'
          : via === 'own_key' ? 'Uses your own API key. Check the card before adding.'
          : this.photoMax() > 1 ? 'Up to ' + this.photoMax() + ' photos of one thing: the whole thing, plus any label or serial number. Check the card before adding.'
          : 'Fills in a card from the label. Check it before adding.';
      },
      // ---------------------------------------------------------- photo credit and keys
      /** 3.4¢ under a dollar, $4.21 from a dollar up. */
      money(micros) {
        var m = Math.abs(micros || 0);
        if (m < 1000000) return (Math.round(m / 1000) / 10).toString() + '¢';
        return '$' + (m / 1000000).toFixed(2);
      },
      async loadBilling() {
        try { Object.assign(this.billing, await apiGet('api/account.php?action=photo'), { loaded: true }); this.me.photo = this.billing.photo; }
        catch (e) { /* the panel stays hidden */ }
      },
      async saveKey() {
        var f = this.keyForm; f.busy = true; f.error = '';
        try {
          Object.assign(this.billing, await apiPost('api/account.php?action=save_key', { key: f.key.trim() }));
          this.me.photo = this.billing.photo; f.key = '';
          this.toast('Key saved. Photos you read now use it.');
        } catch (e) { f.error = e.message; }
        f.busy = false;
      },
      async removeKey() {
        if (!window.confirm('Remove your API key from this site? Photos will use your photo credit instead, if you have any.')) return;
        this.keyForm.busy = true;
        try { Object.assign(this.billing, await apiPost('api/account.php?action=remove_key', {})); this.me.photo = this.billing.photo; this.toast('Key removed.'); }
        catch (e) { this.toast(e.message, 'error'); }
        this.keyForm.busy = false;
      },
      async grantCredit() {
        var f = this.grantForm; f.busy = true;
        try {
          Object.assign(this.billing, await apiPost('api/account.php?action=grant_credit', { email: f.email.trim(), amount: f.amount, note: f.note.trim() }));
          this.toast('Added ' + (f.amount < 0 ? '−' : '') + this.money(Math.abs(f.amount) * 1000000) + ' for ' + f.email.trim() + '.');
          f.email = ''; f.amount = ''; f.note = '';
        } catch (e) { this.toast(e.message, 'error'); }
        f.busy = false;
      },
      usageTitle(h) {
        if (h.entry === 'photo') return 'Photo' + (h.collection ? ' · ' + h.collection : '');
        return h.amount_micros >= 0 ? 'Credit added' : 'Credit taken back';
      },
      usageLine(h) {
        var when = new Date(h.created_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });
        if (h.entry !== 'photo') return when + (h.note ? ' · ' + h.note : '');
        if (h.pending) return when + ' · reading…';
        var by = { own_key: 'your own key', credit: 'photo credit', site: 'the site’s key' }[h.paid_by] || '';
        var parts = [when, 'paid by ' + by];
        if (h.api_cost_micros !== null) parts.push('API cost ' + this.money(h.api_cost_micros));
        if (h.note) parts.push(h.note);
        return parts.join(' · ');
      },
      /** "Read from the photo: Color ID CMC26-944557 · Sheen Eggshell ..." for a batch row. */
      photoLine(it) {
        var d = it.details || {};
        var parts = (this.itemDef(it).fields || []).filter(function (f) { return f.type !== 'color' && d[f.key] !== undefined && d[f.key] !== ''; })
          .map(function (f) { return f.label + ': ' + d[f.key]; });
        if (this.swatchOf(it)) parts.unshift('Swatch from the paint on the label');
        if (d._notes) parts = parts.concat(String(d._notes).split('\n'));
        var cost = it.paid_by === 'credit' ? ' (' + (it.charged ? this.money(it.charged) + ' from your credit' : 'free') + ')' : '';
        var sure = { likely: ' Probably right, from its design.', guess: ' A guess from its design: check it.' }[d._confidence] || '';
        return (d._notes !== undefined || d._confidence ? 'From the photos' : 'Read from the photo') + cost
          + (parts.length ? ': ' + parts.join(' · ') : '') + '.' + sure + ' You can edit it after adding.';
      },
      statusLabel(it) {
        if (it.status === 'choose') return 'Which collection?';
        return { pending: 'Looking up', found: it.in_inventory ? 'In inventory' : 'New', not_found: 'Not found', error: 'Failed', duplicate: 'Duplicate' }[it.status] || it.status;
      },
      pendingCount() { return this.queue.filter(function (q) { return q.status === 'pending'; }).length; },
      commitItems() { var p = this.putIn; return this.queue.filter(function (q) { return q.status === 'found' && (q.qty > 0 || (q.in_inventory && p)); }); },
      putInName() { var l = this.place(+this.putIn); return l ? l.name : 'no location'; },
      async commit() {
        if (this.committing) return;
        var groups = {}, self = this;
        this.commitItems().forEach(function (q) { groups[q.cid] = true; });
        var cids = Object.keys(groups).map(Number);
        if (!cids.length) return;
        this.committing = true;
        var added = 0, updated = 0;
        try {
          for (var i = 0; i < cids.length; i++) {
            var cid = cids[i];
            var d = await apiPost(col('api/session.php?action=commit', cid), { session_id: this.sessions[cid], location_id: this.putIn ? parseInt(this.putIn, 10) : null });
            added += d.added; updated += d.updated;
            // Everything for that collection is done: rows that couldn't be added go with the batch.
            delete this.sessions[cid]; lsSet(LS.session + '_' + cid, null);
            this.queue = this.queue.filter(function (q) { return q.cid !== cid; });
          }
          var parts = [];
          if (added) parts.push(added + ' new');
          if (updated) parts.push(updated + ' updated');
          this.toast(parts.length ? 'Added to inventory: ' + parts.join(', ') + (this.putIn ? ', in ' + this.putInName() : '') + '.' : 'Nothing to add.', 'ok');
          this.afterItemChange();
        } catch (e) {
          this.toast(e.message, 'error');
        } finally { this.committing = false; }
      },
      discardBatch() {
        var self = this;
        this.confirm({ title: 'Clear this batch?', lines: ['Nothing in it has been added to the inventory yet.'], confirm: 'Clear batch', danger: true,
          run: async function () {
            var ids = Object.keys(self.sessions);
            for (var i = 0; i < ids.length; i++) {
              try { await apiPost(col('api/session.php?action=discard', ids[i]), { session_id: self.sessions[ids[i]] }); } catch (e) { /* already closed */ }
              lsSet(LS.session + '_' + ids[i], null);
            }
            self.sessions = {}; self.queue = [];
          } });
      },
      batchSummary() {
        var c = { found: 0, not_found: 0, error: 0, pending: 0, choose: 0 };
        this.queue.forEach(function (q) { if (c[q.status] !== undefined) c[q.status]++; });
        var out = [];
        if (c.found) out.push(c.found + ' found');
        if (c.pending) out.push(c.pending + ' looking up');
        if (c.choose) out.push(c.choose + ' need a collection');
        if (c.not_found) out.push(c.not_found + ' not found');
        if (c.error) out.push(c.error + ' failed');
        return out.join(' · ');
      },
      // ---------------------------------------------------------- import (lists of numbers, for kinds that offer it)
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
        var p = this.importParsed(), def = this.addToDef();
        if (!p.length || !def) return '';
        var copies = p.reduce(function (a, b) { return a + b.qty; }, 0);
        return this.plural(p.length, def.words.one, def.words.many) + (copies !== p.length ? ' (' + copies + ' ' + def.words.copies + ')' : '');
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
        var list = this.importParsed(), self = this, added = 0, cid = +this.addTo, def = this.addToDef();
        if (list.length + this.queue.length > 500) { this.toast('A batch holds 500 items. Split the list up.', 'error'); return; }
        list.forEach(function (x) {
          var before = self.queue.length;
          self.capture(x.raw, 'import', Math.min(99, x.qty), cid);
          if (self.queue.length > before) added++;
        });
        this.toast('Looking up ' + this.plural(added, def.words.one, def.words.many) + '…');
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
          var info = await cam.start(saved, function (code) { self.onDetected(code); }, this.kd.scan_codes);
          this.camera.on = true;
          this.camera.label = info.label || '';
          this.camera.count = info.count;
          this.camera.mirrored = info.facing === 'user';
          lsSet(LS.camera, JSON.stringify(info.pref));
        } catch (e) {
          this.camera.on = false;
          this.camera.error = (e && e.name === 'NotAllowedError') ? 'Camera permission was denied. Allow it in your browser settings, or type the barcode.'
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
      }
    };
  };
})();
