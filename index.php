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

// /vinyl, /cds ... (see .htaccess; ?view= locally): the app showing one kind of collection.
$view = null;
if (isset($_GET['view']) && is_string($_GET['view']) && $_GET['view'] !== '') {
    $enabled = Kinds::enabled();
    if (!isset($enabled[$_GET['view']]) || $_GET['view'] === 'generic') { // "anything else" has no view of its own
        header('Location: ' . Accounts::basePath(), true, 302);
        exit;
    }
    $d = $enabled[$_GET['view']];
    $view = ['kind' => $d['kind'], 'name' => $d['name']];
}
$titleSuffix = 'Thing Collector' . ($view ? ' · ' . $view['name'] : '');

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
// Someone with no collection may still start one, unless they were only ever invited
// (not on the allowlist) and the sharing has since been taken away.
if ($auth === null || ($auth['collection_id'] === null && !Accounts::isAllowlisted($auth['email']))) {
    if ($auth !== null) {
        $problem = 'You don\'t have access to any collection right now. Ask its owner to share it with ' . $auth['email'] . '.';
    }
    $clientId = TC_GOOGLE_CLIENT_ID;
    $emailOn = EmailLinks::enabled();
    // Opened from a sign-in email: show whose link it is and a button that uses it.
    $linkToken = $emailOn && is_string($_GET['signin'] ?? null) ? $_GET['signin'] : '';
    $linkEmail = null;
    if ($linkToken !== '' && $problem === '') {
        $linkEmail = (new EmailLinks(Database::connection()))->peek($linkToken, time());
        if ($linkEmail === null) {
            $problem = 'That sign-in link has expired or was already used. Ask for a new one below.';
        }
    }
    $afterSignIn = Accounts::basePath() . ($view ? '?view=' . rawurlencode($view['kind']) : '');
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="theme-color" content="#eef1f4">
<meta name="referrer" content="strict-origin-when-cross-origin">
<base href="<?= h(Accounts::basePath()) ?>">
<title>Sign in · <?= h($titleSuffix) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Schibsted+Grotesk:wght@400;500;700;800&amp;display=swap">
<link rel="stylesheet" href="<?= tc_asset('design/tokens.css') ?>">
<link rel="stylesheet" href="<?= tc_asset('assets/css/app.css') ?>">
<?php if ($clientId !== '') : ?><script src="https://accounts.google.com/gsi/client" async></script><?php endif; ?>
</head>
<body>
<main class="signin">
  <div class="signin-card">
    <span class="mark big" aria-hidden="true"></span>
    <h1>Thing Collector</h1>
    <?php if ($view) : ?><p class="view-name"><?= h($view['name']) ?></p><?php endif; ?>
    <p>An inventory of everything you collect. Scan a barcode and the details fill in, or add things by hand.</p>
    <?php if ($problem !== '') : ?><p class="err"><?= h($problem) ?></p><?php endif; ?>
    <?php if ($linkEmail !== null) : ?>
      <p class="signin-as">Sign in as <b><?= h($linkEmail) ?></b>?</p>
      <button class="btn primary" id="link-signin" onclick="tcUseLink()">Sign in</button>
      <p class="err" id="signin-error" hidden></p>
    <?php elseif ($clientId === '' && !$emailOn) : ?>
      <p class="err">Sign-in isn’t set up yet. Add a Google client ID or turn on email sign-in, and add your email address, in <code>config.php</code>; the README explains how.</p>
    <?php else : ?>
      <?php if ($clientId !== '') : ?>
      <div id="g_id_onload" data-client_id="<?= h($clientId) ?>" data-callback="tcSignedIn"
           data-auto_prompt="false" data-context="signin" data-ux_mode="popup"></div>
      <div class="g_id_signin" data-type="standard" data-theme="outline" data-size="large"
           data-text="signin_with" data-shape="rectangular" data-logo_alignment="left"></div>
      <?php endif; ?>
      <?php if ($emailOn) : ?>
      <?php if ($clientId !== '') : ?><p class="signin-or">or</p><?php endif; ?>
      <form class="email-signin" id="email-form" onsubmit="tcEmailLink(event)">
        <label class="field" for="signin-email">Email address
          <input type="email" id="signin-email" name="email" autocomplete="email" inputmode="email" required maxlength="254">
        </label>
        <button class="btn primary" type="submit" id="email-send">Email me a sign-in link</button>
      </form>
      <p class="signin-sent" id="email-sent" hidden></p>
      <?php endif; ?>
      <p class="err" id="signin-error" hidden></p>
      <p class="hint"><a href="privacy.php">Privacy</a></p>
      <?php if ($auth !== null) : ?>
        <p><button class="link" onclick="tcSignOut()">Sign out of <?= h($auth['email']) ?></button></p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</main>
<script>
function tcPost(action, body) {
  return fetch('api/auth.php?action=' + action, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) })
    .then(function (r) { return r.json().catch(function () { return { ok: false, error: 'The server sent an unreadable answer.' }; }); },
          function () { return { ok: false, error: 'Can’t reach the server.' }; });
}
function tcError(msg) {
  var box = document.getElementById('signin-error');
  box.textContent = msg || ''; box.hidden = !msg;
}
function tcSignedIn(resp) {
  tcError('');
  tcPost('google', { credential: resp.credential }).then(function (d) {
    if (d.ok) { window.location.reload(); return; }
    tcError(d.error || 'Sign-in failed.');
  });
}
function tcEmailLink(ev) {
  ev.preventDefault();
  var btn = document.getElementById('email-send'), input = document.getElementById('signin-email');
  tcError(''); btn.disabled = true;
  tcPost('email_link', { email: input.value.trim(), view: <?= json_encode($view ? $view['kind'] : '') ?> }).then(function (d) {
    btn.disabled = false;
    if (!d.ok) { tcError(d.error || 'The link couldn’t be sent.'); return; }
    var sent = document.getElementById('email-sent');
    sent.textContent = d.message + ' Nothing there? Check spam, and that the address is the one your collection is shared with.';
    sent.hidden = false;
    document.getElementById('email-form').hidden = true;
  });
}
<?php if ($linkEmail !== null) : ?>
function tcUseLink() {
  var btn = document.getElementById('link-signin');
  tcError(''); btn.disabled = true;
  tcPost('email_signin', { token: <?= json_encode($linkToken) ?> }).then(function (d) {
    if (d.ok) { window.location.replace(<?= json_encode($afterSignIn) ?>); return; }
    btn.disabled = false;
    tcError(d.error || 'Sign-in failed.');
  });
}
<?php endif; ?>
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
$me = tc_me($auth, new Accounts(Database::connection())) + ['view' => $view];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#eef1f4">
<base href="<?= h(Accounts::basePath()) ?>">
<title><?= h($titleSuffix) ?></title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Schibsted+Grotesk:wght@400;500;700;800&amp;display=swap">
<link rel="stylesheet" href="<?= tc_asset('design/tokens.css') ?>">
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
    <a class="wordmark" href="#" @click.prevent="setTab('drawers')"><span class="mark" aria-hidden="true"></span>Thing Collector<span class="view-name" x-show="view" x-text="view ? view.name : ''"></span></a>
    <div class="account">
      <img class="avatar" x-show="me.user.picture" :src="me.user.picture" alt="" referrerpolicy="no-referrer" @error="$el.style.display='none'">
      <button class="link" @click="signOut()" :title="'Signed in as ' + me.user.email">Sign out</button>
    </div>
  </header>

  <!-- ============================== DRAWERS ============================== -->
  <main x-show="tab==='drawers'" class="drawers">
    <h1 class="page-title" x-text="view ? 'Your ' + view.name : 'Your collections'"></h1>
    <template x-if="view">
      <p class="lede"><span x-text="shownCollections().length ? 'Only your ' + view.name + ' collections are shown here.' : 'You have no ' + view.name + ' collection yet. Start one below.'"></span>
        <a href="./">All collections</a></p>
    </template>
    <template x-if="!view">
      <p class="lede" x-text="me.collections.length ? 'Each collection holds one kind of thing. Open one to see its inventory or scan something into it.' : 'Each collection holds one kind of thing. Start your first one: pick what goes in it and give it a name.'"></p>
    </template>
    <div class="cabinet">
      <template x-for="(c, i) in shownCollections()" :key="c.id">
        <button type="button" class="drawer" :class="'fill-' + (i % 3) + (c.id === me.collection_id ? ' current' : '')"
                :aria-current="c.id === me.collection_id ? 'true' : null" @click="openDrawer(c)">
          <span class="label">
            <b x-text="c.name"></b>
            <small x-text="drawerCount(c) + (c.role === 'owner' ? '' : ' · shared with you')"></small>
          </span>
        </button>
      </template>
      <button type="button" class="drawer new" x-show="me.kinds.length > 0" :aria-expanded="newDrawerOpen ? 'true' : 'false'"
              @click="newDrawerOpen = !newDrawerOpen; if (newDrawerOpen) $nextTick(function () { $refs.newDrawerName.focus(); })">
        <span class="label"><b>New collection</b></span>
      </button>
    </div>

    <section class="panel-white new-drawer" x-show="newDrawerOpen" x-transition.opacity.duration.200ms>
      <h2>New collection</h2>
      <form @submit.prevent="createDrawer()">
        <fieldset class="kind-pick">
          <legend>What goes in it?</legend>
          <div class="kind-tiles">
            <template x-for="k in me.kinds" :key="k.kind">
              <label class="kind-tile" :class="{ chosen: newDrawer.kind === k.kind }">
                <input type="radio" name="new-kind" :value="k.kind" x-model="newDrawer.kind">
                <b x-text="k.name"></b>
                <span x-show="k.blurb" x-text="k.blurb"></span>
              </label>
            </template>
          </div>
        </fieldset>
        <label class="field">Name
          <input type="text" x-ref="newDrawerName" x-model="newDrawer.name" maxlength="60" :placeholder="'e.g. ' + newDrawerExample()">
        </label>
        <div class="row">
          <button class="btn primary" :disabled="!newDrawer.name.trim()">Add collection</button>
          <button type="button" class="btn" x-show="shownCollections().length > 0" @click="newDrawerOpen = false">Cancel</button>
        </div>
      </form>
    </section>

    <section class="your-account" aria-labelledby="account-title">
      <h2 id="account-title">Your account</h2>
      <div class="share-card">
        <h3>Your data</h3>
        <p class="hint">Signed in as <b x-text="me.user.email"></b>. Download a ZIP with a spreadsheet for every collection you can open, your locations, and who your collections are shared with.</p>
        <div class="row"><a class="btn" href="api/account.php?action=export">Download all my data</a></div>
      </div>
      <div class="share-card danger-zone">
        <h3>Delete my account</h3>
        <p class="hint">Removes every collection you own and its whole inventory, even ones shared with other people, plus your locations. Collections others shared with you stay theirs. It can’t be undone.</p>
        <div class="row"><button class="btn danger" @click="deleteAccount()">Delete my account…</button></div>
      </div>
      <p class="hint"><a href="privacy.php">Privacy</a> · <a href="https://github.com/redlentil-productions/thingcollector" rel="noopener">Source code</a></p>
    </section>
  </main>

  <div class="drawer-head" x-show="tab!=='drawers'">
    <button class="link back" @click="setTab('drawers')" x-text="view ? 'All ' + view.name : 'All collections'"></button>
    <h1 class="page-title" x-text="collectionName()"></h1>
    <div class="drawer-band" :class="'fill-' + (drawerIndex() % 3)"></div>
  </div>
  <div class="totals" x-show="tab!=='drawers' && totals.items > 0">
    <span><b x-text="totals.items.toLocaleString()"></b> <span x-text="totals.items === 1 ? kd.words.one : kd.words.many"></span></span>
    <span x-show="totals.copies !== totals.items"><b x-text="totals.copies.toLocaleString()"></b> <span x-text="kd.words.copies"></span></span>
    <template x-for="f in kindFields('total')" :key="f.key">
      <span><b x-text="(totals[f.key] || 0).toLocaleString()"></b> <span x-text="f.total"></span></span>
    </template>
  </div>

  <nav class="tabs" role="tablist" x-show="tab!=='drawers'">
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
          <p x-show="!camera.error" x-text="kd.words.scan_hint"></p>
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
      <form @submit.prevent="submitTyped()" class="row" x-show="kd.has_source">
        <input type="text" :inputmode="kd.text_search ? 'text' : 'numeric'" autocomplete="off" x-model="typed"
               @keydown.escape="clearAlbumSearch()"
               :placeholder="kd.words.type_placeholder" :aria-label="kd.words.type_label">
        <button class="btn primary" :disabled="!typed.trim()">Add</button>
      </form>
      <p class="hint" x-show="kd.has_source && kd.words.type_hint" x-text="kd.words.type_hint"></p>

      <div class="album-results" x-show="albumSearch.loading || albumSearch.done" aria-live="polite">
        <p class="hint" x-show="albumSearch.loading">Searching MusicBrainz…</p>
        <p class="hint" x-show="albumSearch.done && !albumSearch.albums.length" x-text="kd.words.search_none"></p>
        <template x-if="albumSearch.albums.length">
          <div>
            <p class="hint"><span x-text="'Pick the album. Its likeliest ' + kd.words.one + ' goes in the batch, and you can change the release there.'"></span></p>
            <ul>
              <template x-for="a in albumSearch.albums" :key="a.id">
                <li><button type="button" @click="pickAlbum(a)"><b x-text="a.title"></b><span x-text="albumLine(a)"></span></button></li>
              </template>
            </ul>
          </div>
        </template>
        <button type="button" class="link" x-show="!albumSearch.loading" @click="clearAlbumSearch()">Close</button>
      </div>

      <form class="manual-add" x-show="kd.manual" @submit.prevent="addManual()">
        <p class="hint" x-text="kd.words.manual_hint"></p>
        <div class="row">
          <input type="text" x-model="manual.title" maxlength="200" :placeholder="kd.words.title" :aria-label="kd.words.title">
          <input type="text" x-show="kd.words.creator" x-model="manual.creator" maxlength="200" :placeholder="kd.words.creator" :aria-label="kd.words.creator">
          <input type="number" x-model="manual.year" :min="kd.year_min" max="2100" placeholder="Year" aria-label="Year" class="year">
          <button class="btn primary" :disabled="!manual.title.trim()">Add</button>
        </div>
      </form>

      <details class="import" x-show="kd.words.import" :open="importOpen" @toggle="importOpen = $event.target.open">
        <summary x-text="kd.words.import"></summary>
        <p class="hint" x-text="kd.words.import_hint"></p>
        <textarea rows="6" x-model="importText" :placeholder="kd.words.import_example"></textarea>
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
      <p class="empty" x-show="queue.length === 0" x-text="kd.words.empty_batch"></p>

      <template x-for="it in queue" :key="it.clientId">
        <article class="item" :class="'st-' + it.status">
          <div class="thumb">
            <img x-show="it.image_url" :src="it.image_url" alt="" loading="lazy" @error="$el.style.visibility='hidden'">
            <span x-show="!it.image_url" class="nothumb"></span>
          </div>
          <div class="body">
            <div class="line1">
              <span class="num" x-text="it.display_id || (it.input_type === 'barcode' || it.status !== 'found' ? it.raw_value : '')"></span>
              <span class="status" x-text="statusLabel(it)"></span>
              <button class="x" title="Remove from batch" @click="removeItem(it)">×</button>
            </div>
            <div class="name" x-text="it.title || (it.status==='pending' ? 'Looking up…' : '')"></div>
            <div class="meta" x-show="it.status==='found'">
              <span x-show="kd.words.creator && it.creator" x-text="it.creator"></span>
              <span x-text="pathText(it)"></span>
              <span x-show="it.year" x-text="it.year"></span>
              <template x-for="u in unitTexts(it, true)"><span x-text="u"></span></template>
            </div>
            <div class="via" x-show="it.match_source==='upcitemdb' && it.upc_title">
              Matched from listing “<span x-text="it.upc_title"></span>”.
              <button class="link" @click="it.fixing = !it.fixing" x-text="kd.words.wrong_match"></button>
            </div>
            <div class="via" x-show="it.status==='found' && it.match_source==='musicbrainz_several'">
              <span x-text="it.upc_title + '. This looks like the ' + [it.details.country, it.year, it.details.label, it.details.catalog_no].filter(Boolean).join(' · ') + ' one.'"></span>
              <button class="link" @click="showReleases(it)" x-text="it.choosing ? 'Hide' : 'Change'"></button>
            </div>
            <div class="via" x-show="it.status==='not_found' && it.match_source==='musicbrainz_several'">
              <span x-text="it.upc_title + '.'"></span>
              <button class="link" @click="showReleases(it)" x-text="it.choosing ? 'Hide the list' : 'Show them'"></button>
            </div>
            <ul class="releases" x-show="it.choosing">
              <template x-for="r in it.releases" :key="r.identifier">
                <li><button class="link" @click="pickRelease(it, r)" :disabled="r.identifier === it.identifier"
                  x-text="(it.status === 'found' ? '' : [r.creator, r.title].filter(Boolean).join(' – ') + ': ') + [r.country || '?', r.date || 'no date', r.label, r.catalog_no, r.format, r.tracks ? r.tracks + ' tracks' : ''].filter(Boolean).join(' · ') + (r.identifier === it.identifier ? '  (chosen)' : '')"></button></li>
              </template>
            </ul>
            <div class="msg" x-show="it.message && it.status!=='found'" x-text="it.message"></div>
            <div class="actions" x-show="it.match_source==='bookland'">
              <button class="btn small primary" @click="goToBooks()" x-text="booksCollection() ? 'Open ' + booksCollection().name : 'Start a books collection'"></button>
            </div>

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

            <form class="fix" x-show="(it.status==='not_found' && it.match_source!=='bookland') || it.fixing" @submit.prevent="kd.has_source ? assign(it) : assign(it, true)">
              <template x-if="kd.has_source">
                <span class="row">
                  <input type="text" inputmode="numeric" x-model="it.fixNum" :placeholder="kd.words.fix_placeholder" :aria-label="kd.words.fix_placeholder">
                  <button class="btn small primary" :disabled="!it.fixNum">Look up</button>
                </span>
              </template>
              <template x-if="it.needsName || !kd.has_source">
                <div class="manual-entry">
                  <input type="text" x-model="it.fixName" :placeholder="kd.words.name_placeholder" :aria-label="kd.words.name_placeholder">
                  <input type="text" x-show="kd.words.creator" x-model="it.fixCreator" :placeholder="kd.words.creator" :aria-label="kd.words.creator">
                  <input type="number" x-model="it.fixYear" placeholder="Year" :min="kd.year_min" max="2100" aria-label="Year">
                  <button type="button" class="btn small" :disabled="!it.fixName" @click="assign(it, true)" x-text="kd.has_source ? 'Add anyway' : 'Add'"></button>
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
          <option value="">(no location, or leave as is)</option>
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
      <input type="search" :placeholder="kd.words.search" x-model="inv.q" @input="searchSoon()">
      <select x-model="inv.location" @change="loadItems()" aria-label="Location">
        <option value="all">All locations</option>
        <option value="none">No location</option>
        <template x-for="l in locations" :key="l.id"><option :value="String(l.id)" x-text="l.name + ' (' + l.item_count + ')'"></option></template>
      </select>
      <template x-for="f in kindFields('filter')" :key="f.key">
        <select x-model="inv.f[f.key]" @change="loadItems()" :aria-label="f.label">
          <option value="" x-text="f.filter_all"></option>
          <template x-for="v in (filters[f.key] || [])" :key="v.value"><option :value="v.value" x-text="v.value + ' (' + v.item_count + ')'"></option></template>
        </select>
      </template>
      <select x-model="inv.sort" @change="loadItems()" aria-label="Sort">
        <template x-for="s in kd.sorts" :key="s.value"><option :value="s.value" x-text="s.label"></option></template>
      </select>
      <a class="btn" href="api/library.php?action=export">Export as CSV</a>
    </div>
    <p class="hint" x-text="countText(inv.total)"></p>
    <div class="empty" x-show="!inv.loading && inv.items.length === 0">
      <template x-if="totals.items === 0">
        <p>This collection is empty. Scan something to add it to your inventory. <button class="btn small primary" @click="setTab('scan')">Scan</button></p>
      </template>
      <template x-if="totals.items > 0"><p x-text="'No ' + kd.words.many + ' match. Try another search or filter.'"></p></template>
    </div>

    <div class="grid">
      <template x-for="s in inv.items" :key="s.id">
        <button class="card" @click="openItem(s)">
          <div class="img"><img x-show="s.image_url" :src="s.image_url" alt="" loading="lazy" @error="$el.style.visibility='hidden'"></div>
          <div class="num"><span x-text="s.display_id"></span><span class="q" x-show="s.quantity != 1" x-text="'×' + s.quantity"></span></div>
          <div class="name" x-text="s.title"></div>
          <div class="meta"><span x-text="cardText(s)"></span><span x-show="s.year" x-text="s.year"></span></div>
          <div class="loc" x-show="s.location" x-text="s.location"></div>
        </button>
      </template>
    </div>
    <div class="more" x-show="inv.hasMore"><button class="btn" @click="loadItems(true)" :disabled="inv.loading">Show more</button></div>
  </main>

  <!-- ============================== LOCATIONS ============================== -->
  <main x-show="tab==='locations'" class="panel locations">
    <p class="hint" x-text="kd.words.location_hint"></p>
    <p class="hint" x-show="me.role==='owner'">Locations are shared by all your collections, so a shelf you add here can hold books and sets alike.</p>
    <p class="hint" x-show="me.role!=='owner'">These are the owner’s locations, shared by their collections. You can add new ones; only the owner can rename or delete them.</p>
    <form class="row panel-white new-loc" @submit.prevent="createLocation()">
      <input type="text" x-model="newLoc.name" maxlength="60" placeholder="New location name">
      <input type="text" x-model="newLoc.note" maxlength="120" placeholder="Note (optional)">
      <button class="btn primary" :disabled="!newLoc.name.trim()">Add location</button>
    </form>
    <ul class="loclist">
      <template x-for="l in locations" :key="l.id">
        <li>
          <template x-if="editLoc.id !== l.id">
            <div class="row">
              <div class="grow"><b x-text="l.name"></b> <span class="hint" x-text="l.note || ''"></span></div>
              <span class="hint" x-text="countText(l.item_count) + (l.total_count !== l.item_count ? ' · ' + l.total_count.toLocaleString() + ' in all collections' : '')"></span>
              <button class="btn small" @click="viewLocation(l)">View</button>
              <button class="btn small" x-show="me.role==='owner'" @click="editLoc = { id: l.id, name: l.name, note: l.note || '' }">Rename</button>
              <button class="btn small danger" x-show="me.role==='owner'" @click="deleteLocation(l)">Delete</button>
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
    <p class="hint" x-show="totals.unassigned > 0" x-text="countText(totals.unassigned) + (totals.unassigned === 1 ? ' has' : ' have') + ' no location.'"></p>
  </main>

  <!-- ============================== SHARING ============================== -->
  <main x-show="tab==='sharing'" class="panel sharing">
    <section class="share-card">
      <h2>Collection name</h2>
      <form class="row" x-show="me.role==='owner'" @submit.prevent="renameCollection()">
        <input type="text" x-model="share.name" maxlength="60" aria-label="Collection name">
        <button class="btn primary" :disabled="!share.name.trim() || share.name.trim() === collectionName()">Rename collection</button>
      </form>
      <p x-show="me.role!=='owner'"><b x-text="collectionName()"></b> <span class="hint">(shared with you)</span></p>
    </section>

    <section class="share-card">
      <h2>Who can use this collection</h2>
      <p class="hint" x-text="kd.words.share_hint"></p>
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
        <button class="btn primary" :disabled="!share.email.trim()">Share collection</button>
      </form>
      <p class="hint" x-show="me.role==='owner'">Sharing doesn’t send an email. Tell them the address of this page and to sign in with that account.</p>
    </section>

    <section class="share-card danger-zone" x-show="me.role==='owner'">
      <h2>Delete this collection</h2>
      <p class="hint">Removes <b x-text="collectionName()"></b> for good: its whole inventory and any batch in progress, and everyone it’s shared with. Your locations stay. It can’t be undone. <a href="api/library.php?action=export">Export a CSV</a> first if you might want the list.</p>
      <button class="btn danger" @click="deleteCollection()">Delete collection…</button>
    </section>

  </main>


  <!-- ============================== CATALOG CARD (item detail) ============================== -->
  <div class="sheet-backdrop" x-show="detailOpen" x-transition:enter.opacity.duration.300ms x-transition:leave.opacity.duration.300ms
       @click.self="closeDetail()" @keydown.escape.window="closeDetail()">
    <article class="catalog-card" x-show="detailOpen" role="dialog" aria-modal="true" aria-labelledby="card-title"
             x-transition:enter="card-in" x-transition:enter-start="card-out" x-transition:enter-end="card-rest"
             x-transition:leave="card-away" x-transition:leave-start="card-rest" x-transition:leave-end="card-out">
      <template x-if="detail">
        <div>
          <button class="x close" @click="closeDetail()" aria-label="Close">×</button>
          <div class="cc-top" :class="{ 'has-cover': detail.image_url }">
            <div class="cc-cover" x-show="detail.image_url"><img :src="detail.image_url" alt="" @error="$el.parentNode.style.display='none'"></div>
            <div class="cc-facts">
              <h2 id="card-title" x-text="detail.title"></h2>
              <dl class="cc-fields">
                <template x-for="r in detailRows(detail)" :key="r.label"><div><dt x-text="r.label"></dt><dd x-text="r.value"></dd></div></template>
              </dl>
              <p class="links" x-show="detail.identifier && kd.links.length">
                <template x-for="l in kd.links" :key="l.label"><a :href="linkUrl(l, detail)" target="_blank" rel="noopener" x-text="l.label"></a></template>
              </p>
            </div>
          </div>
          <form class="cc-edit" @submit.prevent="saveItem()">
            <template x-if="kd.manual && !detail.identifier">
              <div class="form-wide">
                <label class="wide"><span x-text="kd.words.title"></span> <input type="text" maxlength="200" x-model="detail.edit.title"></label>
                <label x-show="kd.words.creator"><span x-text="kd.words.creator"></span> <input type="text" maxlength="200" x-model="detail.edit.creator"></label>
                <label>Year <input type="number" :min="kd.year_min" max="2100" x-model="detail.edit.year"></label>
              </div>
            </template>
            <label>Quantity <input type="number" min="0" max="999" x-model.number="detail.edit.quantity"></label>
            <label>Location
              <select x-model="detail.edit.location_id">
                <option value="">(none)</option>
                <template x-for="l in locations" :key="l.id"><option :value="String(l.id)" x-text="l.name" :selected="String(l.id) === detail.edit.location_id"></option></template>
              </select>
            </label>
            <label>Condition
              <select x-model="detail.edit.condition">
                <option value="" x-text="(kd.conditions[0] || {}).label || '—'"></option>
                <template x-for="c in kd.conditions.filter(function (c) { return c.value !== ''; })" :key="c.value"><option :value="c.value" x-text="c.label" :selected="c.value === detail.edit.condition"></option></template>
              </select>
            </label>
            <label class="wide">Notes <textarea rows="3" maxlength="1000" x-model="detail.edit.notes"></textarea></label>
            <div class="row cc-actions wide">
              <button type="button" class="btn danger" @click="deleteCatalogItem(detail)">Remove from inventory</button>
              <button class="btn primary">Save changes</button>
            </div>
          </form>
        </div>
      </template>
    </article>
  </div>
  <div class="toasts">
    <template x-for="t in toasts" :key="t.id">
      <div class="toast" :class="t.kind" x-text="t.text" @click="dismissToast(t.id)"></div>
    </template>
  </div>
</div>
</body>
</html>
