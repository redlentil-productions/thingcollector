/* Sends captures to the server off the main thread, a few at a time, so a burst
 * of scans (or a pasted list of 40 sets) doesn't flood a shared-hosting server
 * or the outside APIs. The endpoint arrives as an absolute URL: inside a worker,
 * a relative URL would resolve against this file, not the page. */

var MAX_IN_FLIGHT = 2;
var queue = [];
var inFlight = 0;

self.onmessage = function (ev) {
  queue.push(ev.data);
  pump();
};

function pump() {
  while (inFlight < MAX_IN_FLIGHT && queue.length) {
    run(queue.shift());
  }
}

function run(msg) {
  inFlight++;
  fetch(msg.endpoint, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-Token': msg.csrf || '' },
    body: JSON.stringify({ session_id: msg.sessionId, barcode: msg.barcode, source: msg.source, qty: msg.qty })
  })
    .then(function (res) {
      return res.json()
        .catch(function () { return { ok: false, error: 'The server sent an unreadable answer (HTTP ' + res.status + ').' }; })
        .then(function (data) { return { httpStatus: res.status, data: data }; });
    })
    .catch(function () { return { httpStatus: 0, data: { ok: false, error: 'Can’t reach the server.' } }; })
    .then(function (r) {
      self.postMessage({ clientId: msg.clientId, httpStatus: r.httpStatus, data: r.data });
      inFlight--;
      // Brief pause between calls keeps Rebrickable's ~1 request/second limit happy during imports.
      setTimeout(pump, 350);
    });
}
