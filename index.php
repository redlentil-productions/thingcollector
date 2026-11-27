<?php
require __DIR__ . '/api/bootstrap.php';

/** ?v=<file modified time> so an upload always reaches visitors. */
function tc_asset(string $path): string
{
    $full = __DIR__ . '/' . $path;
    $v = is_file($full) ? filemtime($full) : 0;
    return htmlspecialchars($path . '?v=' . $v, ENT_QUOTES, 'UTF-8');
}
function h($s): string
{
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');

$auth = null;
$problem = '';
try {
    $auth = tc_load_auth();
} catch (Throwable $e) {
    error_log('[ThingCollector] ' . $e->getMessage());
    $problem = 'The database couldn\'t be opened. Check that the data folder is writable.';
}

// ------------------------------------------------------------------ sign-in page
if ($auth === null || $auth['collection_id'] === null) {
    if ($auth !== null) {
        $problem = 'You don\'t have access to any collection right now. Ask its owner to share it with ' . $auth['email'] . '.';
    }
    $clientId = TC_GOOGLE_CLIENT_ID;
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#c8102e">
<meta name="referrer" content="strict-origin-when-cross-origin">
<title>Sign in · Thing Collector</title>
<link rel="stylesheet" href="<?= tc_asset('assets/css/app.css') ?>">
<?php if ($clientId !== '') : ?><script src="https://accounts.google.com/gsi/client" async></script><?php endif; ?>
</head>
<body>
<main class="signin">
  <div class="signin-card">
    <span class="logo big" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
    <h1>Thing Collector</h1>
    <p>A card catalog for everything you collect. For now it catalogs LEGO sets: scan a box and the details fill in.</p>
    <?php if ($problem !== '') : ?><p class="err"><?= h($problem) ?></p><?php endif; ?>
    <?php if ($clientId === '') : ?>
      <p class="err">Sign-in isn’t set up yet. Add a Google client ID and your email address to <code>config.php</code>; the README explains how.</p>
    <?php else : ?>
      <div id="g_id_onload" data-client_id="<?= h($clientId) ?>" data-callback="tcSignedIn"
           data-auto_prompt="false" data-context="signin" data-ux_mode="popup"></div>
      <div class="g_id_signin" data-type="standard" data-theme="outline" data-size="large"
           data-text="signin_with" data-shape="pill" data-logo_alignment="left"></div>
      <p class="err" id="signin-error" hidden></p>
      <?php if ($auth !== null) : ?>
        <p><button class="link" onclick="tcSignOut()">Sign out of <?= h($auth['email']) ?></button></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
<script>
function tcSignedIn(resp) {
  var box = document.getElementById('signin-error');
  box.hidden = true;
  fetch('api/auth.php?action=google', { method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ credential: resp.credential }) })
    .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an unreadable answer.' }; }); })
    .then(function (d) {
      if (d.ok) { window.location.reload(); return; }
      box.textContent = d.error || 'Sign-in failed.'; box.hidden = false;
    })
    .catch(function () { box.textContent = 'Can’t reach the server.'; box.hidden = false; });
}
<?php if ($auth !== null) : ?>
function tcSignOut() {
  fetch('api/auth.php?action=logout', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': <?= json_encode($auth['csrf']) ?> }, body: '{}' })
    .then(function () { window.location.reload(); });
}
<?php endif; ?>
</script>
</body>
</html>
<?php
    exit;
}

// ------------------------------------------------------------------ the app
$me = tc_me($auth, new Accounts(Database::connection()));
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#c8102e">
<title>Thing Collector</title>
<link rel="stylesheet" href="<?= tc_asset('assets/css/app.css') ?>">
<meta name="csrf-token" content="<?= h($auth['csrf']) ?>">
<script>window.TC_ME = <?= json_encode($me, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>;</script>
<script>window.TC_WORKER_URL = new URL(<?= json_encode(tc_asset('assets/js/scan-worker.js')) ?>, document.baseURI).href;</script>
<script src="https://cdn.jsdelivr.net/npm/barcode-detector@3.2.2/dist/iife/polyfill.js"
        integrity="sha384-vnyacRmU2vsrAVZSkRrkNi+ruxC8JqFkALPWT/XPSZOqkbU2cEPy2Y/D2DXcLDnw"
        crossorigin="anonymous"></script>
<script src="<?= tc_asset('assets/js/scanner.js') ?>"></script>
<script src="<?= tc_asset('assets/js/app.js') ?>"></script>
<script defer src="https://cdnjs.cloudflare.com/ajax/libs/alpinejs/3.14.1/cdn.min.js"></script>
</head>
<body>
<div class="app" x-data="tcApp()" x-cloak>

  <header class="top">
    <div class="brand">
      <span class="logo" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
      <h1>Thing Collector</h1>
    </div>
    <div class="account">
      <select class="collection-pick" x-show="me.collections.length > 1" :value="String(me.collection_id)"
              @change="switchCollection($event.target.value)" aria-label="Collection">
        <template x-for="c in me.collections" :key="c.id"><option :value="String(c.id)" x-text="c.name" :selected="c.id === me.collection_id"></option></template>
      </select>
      <span class="collection-name" x-show="me.collections.length <= 1" x-text="collectionName()"></span>
      <img class="avatar" x-show="me.user.picture" :src="me.user.picture" alt="" referrerpolicy="no-referrer" @error="$el.style.display='none'">
      <button class="btn small" @click="signOut()" :title="'Signed in as ' + me.user.email">Sign out</button>
    </div>
  </header>
  <div class="totals" x-show="totals.items > 0">
    <span><b x-text="totals.items.toLocaleString()"></b> sets</span>
    <span x-show="totals.copies !== totals.items"><b x-text="totals.copies.toLocaleString()"></b> boxes</span>
    <span><b x-text="totals.pieces.toLocaleString()"></b> pieces</span>
  </div>

  <nav class="tabs" role="tablist">
    <button role="tab" :aria-selected="tab==='scan'" @click="setTab('scan')">Scan
      <span class="pill" x-show="batchCount() > 0" x-text="batchCount()"></span></button>
    <button role="tab" :aria-selected="tab==='inventory'" @click="setTab('inventory')">Inventory</button>
    <button role="tab" :aria-selected="tab==='locations'" @click="setTab('locations')">Locations</button>
    <button role="tab" :aria-selected="tab==='sharing'" @click="setTab('sharing')">Sharing</button>
  </nav>

  <!-- ============================== SCAN ============================== -->
  <main x-show="tab==='scan'" class="panel scan">
    <section class="camera-card">
      <div class="viewfinder" :class="{ on: camera.on, mirrored: camera.mirrored }">
        <video id="bs-video" playsinline muted></video>
        <div class="reticle" x-show="camera.on"><span></span></div>
        <div class="cam-off" x-show="!camera.on">
          <p x-show="!camera.error">Point the camera at the barcode on the bottom or side of the box.</p>
          <p class="err" x-show="camera.error" x-text="camera.error"></p>
          <button class="btn primary" @click="startCamera()">Start camera</button>
        </div>
        <div class="flash" x-show="camera.flash" x-transition.opacity.duration.300ms></div>
      </div>
      <div class="cam-controls" x-show="camera.on">
        <button class="btn" @click="stopCamera()">Stop</button>
        <button class="btn" x-show="camera.count > 1" @click="nextCamera()">Switch camera</button>
        <span class="hint" x-text="camera.label"></span>
      </div>
    </section>

    <section class="manual">
      <form @submit.prevent="submitTyped()" class="row">
        <input type="text" inputmode="numeric" autocomplete="off" x-model="typed"
               placeholder="Type a set number (e.g. 6086) or barcode" aria-label="Set number or barcode">
        <button class="btn primary" :disabled="!typed.trim()">Add</button>
      </form>
      <p class="hint">Older boxes without barcodes: type the set number printed on the box or instructions.</p>

      <details class="import" :open="importOpen" @toggle="importOpen = $event.target.open">
        <summary>Paste or upload a list of set numbers</summary>
        <p class="hint">One set per line. Anything after the number is ignored, and a number listed twice counts as two copies.</p>
        <textarea rows="6" x-model="importText" placeholder="31159  Wild Animals: Surprising Spider&#10;76323&#10;10325-1"></textarea>
        <div class="row">
          <label class="btn file">Choose file…<input type="file" accept=".txt,.csv,text/plain,text/csv" @change="loadImportFile($event)"></label>
          <span class="hint" x-text="importSummary()"></span>
          <button class="btn primary" @click="runImport()" :disabled="importParsed().length === 0">Add to batch</button>
        </div>
      </details>
    </section>

    <section class="batch">
      <div class="batch-head">
        <h2>This batch</h2>
        <span class="hint" x-text="batchSummary()"></span>
      </div>
      <p class="empty" x-show="queue.length === 0">Nothing scanned yet. Scanned sets wait here until you add them to the inventory, so mistakes are easy to undo.</p>

      <template x-for="it in queue" :key="it.clientId">
        <article class="item" :class="'st-' + it.status">
          <div class="thumb">
            <img x-show="it.image_url" :src="it.image_url" alt="" loading="lazy">
            <span x-show="!it.image_url" class="nothumb"></span>
          </div>
          <div class="body">
            <div class="line1">
              <span class="num" x-text="it.display_id || it.raw_value"></span>
              <span class="status" x-text="statusLabel(it)"></span>
              <button class="x" title="Remove from batch" @click="removeItem(it)">×</button>
            </div>
            <div class="name" x-text="it.title || (it.status==='pending' ? 'Looking up…' : '')"></div>
            <div class="meta" x-show="it.status==='found'">
              <span x-text="[it.details.theme, it.details.subtheme].filter(Boolean).join(' › ')"></span>
              <span x-show="it.year" x-text="it.year"></span>
              <span x-show="it.details.num_parts" x-text="(it.details.num_parts||0).toLocaleString() + ' pcs'"></span>
            </div>
            <div class="via" x-show="it.match_source==='upcitemdb' && it.upc_title">
              Matched from listing “<span x-text="it.upc_title"></span>”.
              <button class="link" @click="it.fixing = !it.fixing">Wrong set?</button>
            </div>
            <div class="msg" x-show="it.message && it.status!=='found'" x-text="it.message"></div>

            <div class="owned" x-show="it.status==='found' && it.in_inventory">
              Already in inventory<span x-show="it.owned_qty > 1" x-text="' ×' + it.owned_qty"></span><span x-show="it.owned_location" x-text="' · ' + it.owned_location"></span>.
              <span x-show="it.qty === 0">Add another copy?</span>
            </div>

            <div class="qty" x-show="it.status==='found'">
              <span x-text="it.in_inventory ? 'Extra copies' : 'Copies'"></span>
              <button class="step" @click="setQty(it, it.qty - 1)" :disabled="it.qty <= 0" aria-label="Fewer">−</button>
              <b x-text="it.qty"></b>
              <button class="step" @click="setQty(it, it.qty + 1)" :disabled="it.qty >= 99" aria-label="More">+</button>
            </div>

            <div class="actions" x-show="it.status==='error'">
              <button class="btn small" @click="retry(it)">Retry</button>
            </div>

            <form class="fix" x-show="it.status==='not_found' || it.fixing" @submit.prevent="assign(it)">
              <input type="text" inputmode="numeric" x-model="it.fixNum" placeholder="Set number" aria-label="Set number">
              <button class="btn small primary" :disabled="!it.fixNum">Look up</button>
              <template x-if="it.needsName">
                <div class="manual-entry">
                  <input type="text" x-model="it.fixName" placeholder="Set name" aria-label="Set name">
                  <input type="number" x-model="it.fixYear" placeholder="Year" min="1949" max="2100" aria-label="Year">
                  <button type="button" class="btn small" :disabled="!it.fixName" @click="assign(it, true)">Add anyway</button>
                </div>
              </template>
            </form>
          </div>
        </article>
      </template>
    </section>

    <div class="commit-bar" x-show="queue.length > 0">
      <label>Put in
        <select x-model="commitLocation">
          <option value="">(no location / leave as is)</option>
          <template x-for="l in locations" :key="l.id"><option :value="String(l.id)" x-text="l.name"></option></template>
        </select>
      </label>
      <button class="btn" @click="discardBatch()">Discard</button>
      <button class="btn primary" @click="commit()" :disabled="committing || commitCount() === 0 || pendingCount() > 0"
              x-text="pendingCount() > 0 ? 'Waiting for lookups…' : ('Add ' + commitCount() + ' to inventory')"></button>
    </div>
  </main>

  <!-- ============================== INVENTORY ============================== -->
  <main x-show="tab==='inventory'" class="panel inventory">
    <div class="filters">
      <input type="search" placeholder="Search name, number, theme, notes" x-model="inv.q" @input="searchSoon()">
      <select x-model="inv.location" @change="loadItems()">
        <option value="all">All locations</option>
        <option value="none">No location</option>
        <template x-for="l in locations" :key="l.id"><option :value="String(l.id)" x-text="l.name + ' (' + l.item_count + ')'"></option></template>
      </select>
      <select x-model="inv.theme" @change="loadItems()">
        <option value="">All themes</option>
        <template x-for="t in themes" :key="t.theme"><option :value="t.theme" x-text="t.theme + ' (' + t.item_count + ')'"></option></template>
      </select>
      <select x-model="inv.sort" @change="loadItems()">
        <option value="recent">Recently added</option>
        <option value="number">Set number</option>
        <option value="name">Name</option>
        <option value="theme">Theme</option>
        <option value="year">Year (newest)</option>
        <option value="pieces">Pieces (most)</option>
      </select>
      <a class="btn" href="api/library.php?action=export">Export CSV</a>
    </div>
    <p class="hint" x-text="inv.total === 1 ? '1 set' : (inv.total.toLocaleString() + ' sets')"></p>
    <p class="empty" x-show="!inv.loading && inv.items.length === 0">No sets here yet.</p>

    <div class="grid">
      <template x-for="s in inv.items" :key="s.id">
        <button class="card" @click="openItem(s)">
          <div class="img"><img x-show="s.image_url" :src="s.image_url" alt="" loading="lazy"></div>
          <div class="num"><span x-text="s.display_id"></span><span class="q" x-show="s.quantity != 1" x-text="'×' + s.quantity"></span></div>
          <div class="name" x-text="s.title"></div>
          <div class="meta"><span x-text="s.details.theme || ''"></span><span x-show="s.year" x-text="s.year"></span></div>
          <div class="loc" x-show="s.location" x-text="s.location"></div>
        </button>
      </template>
    </div>
    <div class="more" x-show="inv.hasMore"><button class="btn" @click="loadItems(true)" :disabled="inv.loading">Show more</button></div>
  </main>

  <!-- ============================== LOCATIONS ============================== -->
  <main x-show="tab==='locations'" class="panel locations">
    <p class="hint">Locations group sets by room, bin, shelf or person, e.g. “Elliott’s room” or “Basement bin 3”.</p>
    <form class="row" @submit.prevent="createLocation()">
      <input type="text" x-model="newLoc.name" maxlength="60" placeholder="New location name">
      <input type="text" x-model="newLoc.note" maxlength="120" placeholder="Note (optional)">
      <button class="btn primary" :disabled="!newLoc.name.trim()">Add</button>
    </form>
    <ul class="loclist">
      <template x-for="l in locations" :key="l.id">
        <li>
          <template x-if="editLoc.id !== l.id">
            <div class="row">
              <div class="grow"><b x-text="l.name"></b> <span class="hint" x-text="l.note || ''"></span></div>
              <span class="hint" x-text="l.item_count + (l.item_count == 1 ? ' set' : ' sets')"></span>
              <button class="btn small" @click="viewLocation(l)">View</button>
              <button class="btn small" @click="editLoc = { id: l.id, name: l.name, note: l.note || '' }">Rename</button>
              <button class="btn small danger" @click="deleteLocation(l)">Delete</button>
            </div>
          </template>
          <template x-if="editLoc.id === l.id">
            <form class="row" @submit.prevent="saveLocation()">
              <input type="text" x-model="editLoc.name" maxlength="60">
              <input type="text" x-model="editLoc.note" maxlength="120" placeholder="Note">
              <button class="btn small primary">Save</button>
              <button type="button" class="btn small" @click="editLoc = { id: 0 }">Cancel</button>
            </form>
          </template>
        </li>
      </template>
    </ul>
    <p class="hint" x-show="totals.unassigned > 0" x-text="totals.unassigned + ' set(s) have no location.'"></p>
  </main>

  <!-- ============================== SHARING ============================== -->
  <main x-show="tab==='sharing'" class="panel sharing">
    <section class="share-card">
      <h2>Collection name</h2>
      <form class="row" x-show="me.role==='owner'" @submit.prevent="renameCollection()">
        <input type="text" x-model="share.name" maxlength="60" aria-label="Collection name">
        <button class="btn primary" :disabled="!share.name.trim() || share.name.trim() === collectionName()">Rename</button>
      </form>
      <p x-show="me.role!=='owner'"><b x-text="collectionName()"></b> <span class="hint">(shared with you)</span></p>
    </section>

    <section class="share-card">
      <h2>Who can use this collection</h2>
      <p class="hint">Everyone listed can scan, edit and remove sets. They sign in with the Google account for that email address.</p>
      <ul class="members">
        <template x-for="m in share.members" :key="m.id">
          <li class="row">
            <img class="avatar" x-show="m.picture" :src="m.picture" alt="" referrerpolicy="no-referrer" @error="$el.style.display='none'">
            <span class="avatar blank" x-show="!m.picture"></span>
            <div class="grow">
              <b x-text="m.name || m.email"></b>
              <div class="hint" x-text="m.name ? m.email : ''"></div>
            </div>
            <span class="tag" x-text="m.role === 'owner' ? 'Owner' : (m.pending ? 'Invited' : 'Member')"></span>
            <button class="btn small danger" x-show="m.role !== 'owner' && (me.role === 'owner' || m.email.toLowerCase() === me.user.email.toLowerCase())"
                    @click="removeMember(m)" x-text="m.email.toLowerCase() === me.user.email.toLowerCase() ? 'Leave' : 'Remove'"></button>
          </li>
        </template>
      </ul>
      <form class="row" x-show="me.role==='owner'" @submit.prevent="addMember()">
        <input type="email" x-model="share.email" placeholder="name@gmail.com" autocomplete="off" aria-label="Email to share with">
        <button class="btn primary" :disabled="!share.email.trim()">Share</button>
      </form>
      <p class="hint" x-show="me.role==='owner'">Sharing doesn’t send an email. Tell them the address of this page and to sign in with that account.</p>
    </section>
  </main>

  <!-- ============================== SET DETAIL ============================== -->
  <div class="sheet-backdrop" x-show="detail" x-transition.opacity @click.self="detail = null" @keydown.escape.window="detail = null">
    <div class="sheet" x-show="detail" role="dialog" aria-modal="true">
      <template x-if="detail">
        <div>
          <button class="x close" @click="detail = null" aria-label="Close">×</button>
          <div class="sheet-img"><img x-show="detail.image_url" :src="detail.image_url" alt=""></div>
          <h2><span class="num" x-text="detail.display_id"></span> <span x-text="detail.title"></span></h2>
          <p class="meta">
            <span x-text="[detail.details.theme, detail.details.subtheme].filter(Boolean).join(' › ')"></span>
            <span x-show="detail.year" x-text="detail.year"></span>
            <span x-show="detail.details.num_parts" x-text="(detail.details.num_parts||0).toLocaleString() + ' pieces'"></span>
          </p>
          <p class="links">
            <a :href="'https://rebrickable.com/sets/' + encodeURIComponent(detail.identifier) + '/'" target="_blank" rel="noopener">Rebrickable</a>
            <a :href="'https://brickset.com/sets/' + encodeURIComponent(detail.identifier)" target="_blank" rel="noopener">Brickset</a>
            <a :href="'https://www.lego.com/en-us/service/building-instructions/' + encodeURIComponent(detail.display_id)" target="_blank" rel="noopener">Instructions</a>
          </p>
          <div class="form">
            <label>Quantity <input type="number" min="0" max="999" x-model.number="detail.edit.quantity"></label>
            <label>Location
              <select x-model="detail.edit.location_id">
                <option value="">(none)</option>
                <template x-for="l in locations" :key="l.id"><option :value="String(l.id)" x-text="l.name" :selected="String(l.id) === detail.edit.location_id"></option></template>
              </select>
            </label>
            <label>Condition
              <select x-model="detail.edit.condition">
                <option value="">—</option>
                <option value="sealed">Sealed / new in box</option>
                <option value="built">Built</option>
                <option value="in_bin">Taken apart, all together</option>
                <option value="partial">Partly complete</option>
                <option value="missing">Can’t find it</option>
              </select>
            </label>
            <label class="wide">Notes <textarea rows="3" maxlength="1000" x-model="detail.edit.notes"></textarea></label>
          </div>
          <p class="hint" x-show="detail.barcode" x-text="'Barcode ' + detail.barcode"></p>
          <div class="row end">
            <button class="btn danger" @click="deleteCatalogItem(detail)">Remove from inventory</button>
            <button class="btn primary" @click="saveItem()">Save</button>
          </div>
        </div>
      </template>
    </div>
  </div>

  <div class="toasts">
    <template x-for="t in toasts" :key="t.id">
      <div class="toast" :class="t.kind" x-text="t.text" @click="dismissToast(t.id)"></div>
    </template>
  </div>
</div>
</body>
</html>
