/* Camera and barcode-detection wrapper. Uses the browser's BarcodeDetector,
 * or the barcode-detector polyfill (ZXing in WebAssembly) where it's missing,
 * e.g. Safari on iPhone. One stream only; the video keeps its natural shape. */

(function () {
  'use strict';

  var WANTED = ['ean_13', 'upc_a', 'ean_8', 'upc_e', 'qr_code'];
  var UNSEEN_MS = 2000;   // a code must leave view this long before it can fire again
  var TICK_MS = 120;

  function BrickCamera(video) {
    this.video = video;
    this.stream = null;
    this.detector = null;
    this.onCode = null;
    this.timer = null;
    this.busy = false;
    this.lastSeen = {};   // code -> last time it was in view
    this.devices = [];
    this.extra = '';      // extra formats the detector was built with, e.g. 'code_128'
    this.current = null;  // { deviceId, label, facing }
  }

  /** extra: store-label formats the kind also scans (kinds/*.php scan_codes). */
  BrickCamera.prototype.ensureDetector = async function (extra) {
    extra = (extra || []).filter(function (f) { return WANTED.indexOf(f) < 0; });
    if (this.detector && this.extra === extra.join()) return;
    this.detector = null;
    if (!('BarcodeDetector' in window)) throw new Error('This browser can’t read barcodes. Type the code below instead.');
    var formats = WANTED.concat(extra);
    try {
      var supported = await window.BarcodeDetector.getSupportedFormats();
      formats = formats.filter(function (f) { return supported.indexOf(f) >= 0; });
    } catch (e) { /* older polyfills: ask for all */ }
    if (!formats.length) throw new Error('This browser can’t read these barcodes. Type the code below instead.');
    this.detector = new window.BarcodeDetector({ formats: formats });
    this.extra = extra.join();
  };

  BrickCamera.prototype.listDevices = async function () {
    try {
      var all = await navigator.mediaDevices.enumerateDevices();
      this.devices = all.filter(function (d) { return d.kind === 'videoinput'; });
    } catch (e) { this.devices = []; }
  };

  /** pref: { deviceId } or { facingMode } from a previous run, or null. extra: see ensureDetector. */
  BrickCamera.prototype.start = async function (pref, onCode, extra) {
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia) {
      throw new Error('Camera access needs HTTPS and a modern browser.');
    }
    await this.ensureDetector(extra);
    this.onCode = onCode;
    var video = { width: { ideal: 1280 }, height: { ideal: 720 } };
    if (pref && pref.deviceId) video.deviceId = { exact: pref.deviceId };
    else video.facingMode = { ideal: (pref && pref.facingMode) || 'environment' };
    try {
      await this.open(video);
    } catch (e) {
      if (pref && pref.deviceId) { // that camera is gone; fall back to the back camera
        await this.open({ width: { ideal: 1280 }, height: { ideal: 720 }, facingMode: { ideal: 'environment' } });
      } else { throw e; }
    }
    await this.listDevices();
    return this.info();
  };

  BrickCamera.prototype.open = async function (videoConstraints) {
    this.stop(true);
    this.stream = await navigator.mediaDevices.getUserMedia({ video: videoConstraints, audio: false });
    var track = this.stream.getVideoTracks()[0];
    var s = track.getSettings ? track.getSettings() : {};
    this.current = { deviceId: s.deviceId || '', label: track.label || '', facing: s.facingMode || '' };
    try { await track.applyConstraints({ advanced: [{ focusMode: 'continuous' }] }); } catch (e) { /* not supported */ }
    this.video.srcObject = this.stream;
    this.video.setAttribute('playsinline', '');
    await this.video.play();
    this.loop();
  };

  BrickCamera.prototype.info = function () {
    var c = this.current || {};
    return {
      label: c.label, facing: c.facing, count: this.devices.length,
      pref: c.deviceId ? { deviceId: c.deviceId } : { facingMode: c.facing || 'environment' }
    };
  };

  BrickCamera.prototype.next = async function () {
    if (this.devices.length < 2) return this.info();
    var cur = this.current ? this.current.deviceId : '';
    var i = this.devices.findIndex(function (d) { return d.deviceId === cur; });
    var nextDev = this.devices[(i + 1) % this.devices.length];
    await this.open({ deviceId: { exact: nextDev.deviceId }, width: { ideal: 1280 }, height: { ideal: 720 } });
    return this.info();
  };

  BrickCamera.prototype.loop = function () {
    var self = this;
    clearInterval(this.timer);
    this.timer = setInterval(async function () {
      if (self.busy || !self.stream || self.video.readyState < 2) return;
      self.busy = true;
      try {
        var found = await self.detector.detect(self.video);
        var now = Date.now();
        for (var i = 0; i < found.length; i++) {
          var code = String(found[i].rawValue || '').trim();
          if (!code) continue;
          var prev = self.lastSeen[code] || 0;
          self.lastSeen[code] = now;
          if (now - prev > UNSEEN_MS && self.onCode) self.onCode(code, found[i].format);
        }
      } catch (e) { /* a frame that can't be read; keep going */ }
      self.busy = false;
    }, TICK_MS);
  };

  BrickCamera.prototype.stop = function (keepHandler) {
    clearInterval(this.timer); this.timer = null;
    if (this.stream) { this.stream.getTracks().forEach(function (t) { t.stop(); }); }
    this.stream = null;
    if (this.video) { this.video.srcObject = null; }
    if (!keepHandler) this.onCode = null;
  };

  window.BrickCamera = BrickCamera;
})();
