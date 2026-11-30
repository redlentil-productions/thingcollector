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
if ($auth === null || ($auth['collection_id'] === null && !Accounts::isAllowlisted($auth['email'])
        && !(new Accounts(Database::connection()))->hasSharedLocation((int)$auth['user_id']))) {
    if ($auth !== null) {
        $problem = 'You don\'t have access to any collection right now. Ask its owner to share it with ' . $auth['email'] . '.';
    }
    $clientId = TC_GOOGLE_CLIENT_ID;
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
    <?php if ($clientId === '') : ?>
      <p class="err">Sign-in isn’t set up yet. Add a Google client ID and your email address to <code>config.php</code>; the README explains how.</p>
    <?php else : ?>
      <div id="g_id_onload" data-client_id="<?= h($clientId) ?>" data-callback="tcSignedIn"
           data-auto_prompt="false" data-context="signin" data-ux_mode="popup"></div>
      <div class="g_id_signin" data-type="standard" data-theme="outline" data-size="large"
           data-text="signin_with" data-shape="rectangular" data-logo_alignment="left"></div>
      <p class="err" id="signin-error" hidden></p>
      <p class="hint"><a href="privacy.php">Privacy</a></p>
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
<div class="app" x-data="tcApp()" x-cloak :class="{ 'is-locked': locked() }">

  <header class="top">
    <a class="wordmark" href="#collections"><span class="mark" aria-hidden="true"></span><span class="wm">Thing Collector</span><span class="view-name" x-show="view" x-text="view ? view.name : ''"></span></a>
    <nav class="toptabs" aria-label="Main">
      <a href="#collections" :aria-current="tabOf()==='collections' ? 'page' : null">Collections</a>
      <a href="#locations" :aria-current="tabOf()==='locations' ? 'page' : null">Locations</a>
      <a href="#account" class="acct" :aria-current="tabOf()==='account' ? 'page' : null" :aria-label="'Your account: ' + (me.user.name || me.user.email)" :title="me.user.name || me.user.email">
        <img class="avatar" x-show="me.user.picture" :src="me.user.picture" alt="" referrerpolicy="no-referrer" @error="$el.style.display='none'">
        <span class="badge" x-show="!me.user.picture" x-text="initial(me.user)"></span>
      </a>
    </nav>
  </header>

  <!-- ============================== COLLECTIONS ============================== -->
  <main x-show="page==='collections'" class="home">
    <div class="cabinet">
      <template x-for="(c, i) in shownCollections()" :key="c.id">
        <div class="drawer" :class="'fill-' + (i % 3)">
          <a class="open" :href="'#c/' + c.id" :aria-label="'Open ' + c.name"></a>
          <div class="label tag-row">
            <button type="button" class="ic shared" x-show="c.others > 0 || c.role !== 'owner'" :class="{ on: pop && pop.key === 'col:' + c.id }"
                    @click="openPop($event, 'col', c.id)" :aria-label="'Shared: who has access to ' + c.name" title="Shared"><?php include __DIR__ . '/assets/icons/people.svg'; ?></button>
            <span class="ltext"><b x-text="c.name"></b><small x-text="drawerCount(c)"></small></span>
            <button type="button" class="ic gear" @click="openColSettings(c.id)" :aria-label="c.name + ' settings'"><?php include __DIR__ . '/assets/icons/gear.svg'; ?></button>
          </div>
        </div>
      </template>
    </div>
    <div class="hometext">
      <h1 class="page-title" x-text="view ? 'Your ' + view.name : 'Your collections'"></h1>
      <p class="hint" x-show="!view" x-text="me.collections.length ? 'Each collection holds one kind of thing. Open one to see its inventory.' : 'Each collection holds one kind of thing. Start your first one.'"></p>
      <p class="hint" x-show="view">Only your <span x-text="view && view.name"></span> collections are shown here. <a href="./">All collections</a></p>
    </div>
    <div class="center-row" x-show="availableKinds().length"><button class="btn" @click="openNewCollection()">New collection</button></div>
  </main>

  <!-- ============================== LOCATIONS ============================== -->
  <main x-show="page==='locations'" class="home">
    <ul class="ltree" x-show="tree.length">
      <template x-for="r in treeRows()" :key="r.l.id">
        <li class="lrow" :class="{ root: r.root, first: r.first }" :style="'--d:' + r.d + ';' + rules(r.d)">
          <button type="button" class="caret" :class="{ none: !kids(r.l.id).length }" @click="toggle(r.l.id)"
                  :aria-label="(open[r.l.id] ? 'Collapse ' : 'Expand ') + r.l.name" :aria-expanded="open[r.l.id] ? 'true' : 'false'"
                  x-text="open[r.l.id] ? '▼' : '▶'"></button>
          <div class="lmain">
            <span class="lline">
              <a class="lname" :href="'#l/' + r.l.id" x-text="r.l.name"></a>
              <button type="button" class="ic shared" x-show="r.l.shared" :class="{ on: pop && pop.key === 'loc:' + r.l.id }"
                      @click="openPop($event, 'loc', r.l.id)" :aria-label="'Shared: who has access to ' + r.l.name" title="Shared"><?php include __DIR__ . '/assets/icons/people.svg'; ?></button>
            </span>
            <a class="lsub" :href="'#l/' + r.l.id" tabindex="-1" x-text="(r.l.note ? r.l.note + ' · ' : '') + plural(total(r.l.id), 'thing', 'things')"></a>
          </div>
          <button type="button" class="ic gear" @click="openLocSettings(r.l.id)" :aria-label="r.l.name + ' settings' + (r.l.suggestions ? ', suggestions waiting' : '')">
            <?php include __DIR__ . '/assets/icons/gear.svg'; ?><span class="pill" x-show="r.l.suggestions" x-text="r.l.suggestions"></span></button>
        </li>
      </template>
    </ul>
    <p class="empty" x-show="treeLoaded && !tree.length">No locations yet. Add rooms, shelves or boxes, then put things in them as you scan.</p>
    <div class="hometext">
      <h1 class="page-title">Your locations</h1>
      <p class="hint">Rooms, shelves and boxes, inside one another. Sharing a location shares everything in it and everything inside it. Counts include the places inside.</p>
    </div>
    <div class="center-row"><button class="btn" @click="openNewLoc()">New location</button></div>
  </main>

  <!-- ============================== ACCOUNT ============================== -->
  <main x-show="page==='account'" class="home">
    <div class="acctgrid">
      <section class="panel-white profile">
        <div class="row">
          <img class="avatar big" x-show="me.user.picture" :src="me.user.picture" alt="" referrerpolicy="no-referrer">
          <span class="badge big" x-show="!me.user.picture" x-text="initial(me.user)"></span>
          <div><h2 x-text="me.user.name || me.user.email"></h2><p class="hint" x-text="me.user.email + ' · signed in with Google'"></p></div>
        </div>
        <button class="btn" @click="signOut()">Sign out</button>
      </section>
      <section class="panel-white wide photo-billing" x-show="billing.loaded && (billing.site_key || billing.own_keys_allowed)">
        <h2>Reading labels from photos</h2>
        <p class="hint">“Read label from photo” in the scan panel fills in a card from a picture of a label, such as a paint can’s lid. The photo is read by Anthropic’s Claude API.</p>

        <div x-show="billing.site_key && billing.billing">
          <p class="balance"><b x-text="money(billing.balance_micros)"></b> photo credit</p>
          <p class="hint">A photo costs what the API charges for it plus <span x-text="billing.markup_percent"></span>% for hosting and development, usually 3–4¢. Photos that can’t be read are free. Each photo needs <span x-text="money(billing.reserve_micros)"></span> of credit to start; you’re charged only what it really cost.</p>
          <p class="hint">Buying credit isn’t available yet. Ask the site’s owner to add some, or use your own key.</p>
        </div>

        <div class="ownkey" x-show="billing.own_keys_allowed">
          <h3>Your own API key</h3>
          <template x-if="billing.key_hint">
            <div class="row">
              <span>Photos you read use your key <b x-text="billing.key_hint"></b>. This site doesn’t charge for them.</span>
              <button class="btn small danger" @click="removeKey()" :disabled="keyForm.busy">Remove key</button>
            </div>
          </template>
          <form class="row" x-show="!billing.key_hint" @submit.prevent="saveKey()">
            <input type="password" autocomplete="off" spellcheck="false" x-model="keyForm.key" placeholder="sk-ant-…" aria-label="Your Anthropic API key">
            <button class="btn" :disabled="keyForm.busy || !keyForm.key.trim()" x-text="keyForm.busy ? 'Checking…' : 'Save key'"></button>
          </form>
          <p class="err" x-show="keyForm.error" x-text="keyForm.error"></p>
          <p class="hint">With your own key, Anthropic bills your account for each photo and this site charges nothing. Make a separate key with a monthly spending limit in the <a href="https://console.anthropic.com/" target="_blank" rel="noopener">Anthropic Console</a>. The key is stored encrypted, but whoever runs this site could still use it, so only save one here if you trust them.</p>
        </div>

        <h3>Recent photos and credit</h3>
        <ul class="plist">
          <template x-for="h in billing.history" :key="h.id">
            <li><div class="grow"><b x-text="usageTitle(h)"></b><small x-text="usageLine(h)"></small></div>
              <span class="amount" x-text="h.amount_micros ? (h.amount_micros > 0 ? '+' : '−') + money(Math.abs(h.amount_micros)) : 'Free'"></span></li>
          </template>
        </ul>
        <p class="hint" x-show="!billing.history.length">No photos read yet.</p>
      </section>
      <section class="panel-white" x-show="billing.admin">
        <h2>Add credit</h2>
        <p class="hint">For people you’re giving photo credit to by hand. A negative amount takes credit back.</p>
        <form @submit.prevent="grantCredit()">
          <label class="field">Their email address<input type="email" x-model="grantForm.email" required></label>
          <label class="field">Amount in US dollars<input type="number" step="0.01" x-model="grantForm.amount" required></label>
          <label class="field">Note <span class="opt">(optional, they’ll see it)</span><input type="text" x-model="grantForm.note" maxlength="200"></label>
          <button class="btn primary" :disabled="grantForm.busy">Add credit</button>
        </form>
      </section>
      <section class="panel-white">
        <h2>Your data</h2>
        <p class="hint">A ZIP with a spreadsheet for every collection you can open, your locations, and who your collections are shared with.</p>
        <a class="btn" href="api/account.php?action=export">Download all my data</a>
      </section>
      <section class="panel-white wide">
        <h2>Sharing</h2>
        <div class="sharecols">
          <div>
            <h3>You share</h3>
            <ul class="plist">
              <template x-for="x in sharedByYou()" :key="x.type + x.id">
                <li><div class="grow"><b x-text="x.name"></b><small x-text="x.kind + ' · ' + x.sub"></small></div>
                  <button class="btn small" @click="x.type === 'col' ? openColSettings(x.id) : openLocSettings(x.id)">Manage</button></li>
              </template>
            </ul>
            <p class="hint" x-show="!sharedByYou().length">Nothing yet. Share a collection or a location from its settings.</p>
          </div>
          <div>
            <h3>Shared with you</h3>
            <ul class="plist">
              <template x-for="x in sharedWithYou()" :key="x.type + x.id">
                <li><div class="grow"><b x-text="x.name"></b><small x-text="x.kind + ' · ' + x.sub"></small></div>
                  <button class="btn small" @click="leaveShared(x)">Leave</button></li>
              </template>
            </ul>
            <p class="hint" x-show="!sharedWithYou().length">Nothing is shared with you.</p>
          </div>
        </div>
      </section>
      <section class="panel-white wide danger-zone">
        <h2>Delete my account</h2>
        <p class="hint">Removes every collection and location you own, even ones shared with other people. Things others share with you stay theirs. It can’t be undone.</p>
        <button class="btn danger" @click="deleteAccount()">Delete my account…</button>
      </section>
    </div>
    <div class="hometext">
      <h1 class="page-title">Your account</h1>
      <p class="hint">Settings for everything you collect. Each collection and location has its own settings too: use the gear beside it.
        <a href="privacy.php">Privacy</a> · <a href="https://github.com/redlentil-productions/thingcollector" rel="noopener">Source code</a></p>
    </div>
  </main>

  <!-- ============================== A COLLECTION ============================== -->
  <main x-show="page==='collection'" class="inventory">
    <template x-if="currentCol()">
      <div>
        <div class="backrow">
          <a class="back" href="#collections">All collections</a>
          <div class="acts-top">
            <span class="hint" x-text="drawerCount(currentCol()) + ' · ' + ownerName(currentCol())"></span>
            <button type="button" class="stack" x-show="colOthers(currentCol()).length" @click="openPop($event, 'col', colId)" aria-label="Who has access">
              <template x-for="m in colOthers(currentCol()).slice(0, 4)" :key="m.id"><span class="face" :class="{ pend: m.pending }" x-text="(m.name || m.email).charAt(0).toUpperCase()"></span></template>
            </button>
            <button type="button" class="ic gear hdgear" @click="openColSettings(colId)" :aria-label="currentCol().name + ' settings'" title="Settings"><?php include __DIR__ . '/assets/icons/gear.svg'; ?></button>
          </div>
        </div>
        <h1 class="page-title" x-text="currentCol().name"></h1>
        <div class="band"></div>
        <div class="filters">
          <input type="search" :placeholder="kd.words.search || 'Search'" aria-label="Search" x-model="inv.q" @input="searchSoon('loadItems')">
          <select x-model="inv.location" @change="loadItems()" aria-label="Location" class="wide-sel">
            <option value="all">All locations</option>
            <option value="none">No location</option>
            <template x-for="o in placeOptions()" :key="o.id"><option :value="String(o.id)" x-text="o.label"></option></template>
          </select>
          <template x-for="f in kindFields(kd, 'filter')" :key="f.key">
            <select x-model="inv.f[f.key]" @change="loadItems()" :aria-label="f.label">
              <option value="" x-text="f.filter_all"></option>
              <template x-for="v in (colMeta.filters[f.key] || [])" :key="v.value"><option :value="v.value" x-text="v.value + ' (' + v.item_count + ')'"></option></template>
            </select>
          </template>
          <select x-model="inv.sort" @change="loadItems()" aria-label="Sort">
            <template x-for="s in kd.sorts" :key="s.value"><option :value="s.value" x-text="s.label"></option></template>
          </select>
        </div>
        <div class="totals" x-show="colMeta.totals.items > 0">
          <span><b x-text="inv.total.toLocaleString()"></b> shown</span>
          <span x-show="colMeta.totals.copies !== colMeta.totals.items"><b x-text="colMeta.totals.copies.toLocaleString()"></b> <span x-text="kd.words.copies"></span> in all</span>
          <template x-for="f in kindFields(kd, 'total')" :key="f.key">
            <span><b x-text="(colMeta.totals[f.key] || 0).toLocaleString()"></b> <span x-text="f.total"></span></span>
          </template>
          <span x-show="colMeta.totals.unassigned > 0" x-text="colMeta.totals.unassigned.toLocaleString() + ' with no location'"></span>
        </div>
        <div class="empty" x-show="!inv.loading && inv.items.length === 0">
          <p x-show="colMeta.totals.items === 0">This collection is empty. Scan something to add it to your inventory. <button class="btn small primary" @click="toggleScan()">Scan</button></p>
          <p x-show="colMeta.totals.items > 0" x-text="'No ' + kd.words.many + ' match. Try another search or filter.'"></p>
        </div>
        <div class="grid">
          <template x-for="s in inv.items" :key="s.id">
            <button class="card" @click="openItem(s)">
              <div class="img" :style="swatchStyle(s)"><img x-show="s.image_url" :src="s.image_url" alt="" loading="lazy" @error="$el.style.visibility='hidden'"></div>
              <div class="num"><span x-text="s.display_id"></span><span class="q" x-show="s.quantity != 1" x-text="'×' + s.quantity"></span></div>
              <div class="name" x-text="s.title"></div>
              <div class="meta"><span x-text="cardText(s, kd)"></span><span x-show="s.year" x-text="s.year"></span></div>
              <div class="loc" x-show="s.location" x-text="s.location"></div>
              <div class="loc none" x-show="!s.location">No location</div>
            </button>
          </template>
        </div>
        <div class="more" x-show="inv.hasMore"><button class="btn" @click="loadItems(true)" :disabled="inv.loading">Show more</button></div>
      </div>
    </template>
  </main>

  <!-- ============================== A LOCATION ============================== -->
  <main x-show="page==='location'" class="inventory">
    <template x-if="currentLoc()">
      <div>
        <div class="backrow">
          <a class="back" href="#locations">All locations</a>
          <span class="crumbs" x-show="ldet && ldet.path.length > 1">
            <template x-for="(p, i) in (ldet ? ldet.path : [])" :key="p.id">
              <span><a x-show="i < ldet.path.length - 1" :href="'#l/' + p.id" x-text="p.name"></a><span x-show="i === ldet.path.length - 1" x-text="p.name"></span><span x-show="i < ldet.path.length - 1"> › </span></span>
            </template>
          </span>
          <div class="acts-top">
            <span class="hint" x-text="plural(total(locId), 'thing', 'things') + ' · ' + (currentLoc().role === 'owner' ? 'yours' : firstName(currentLoc().owner) + '’s')"></span>
            <button type="button" class="stack" x-show="locOthers().length" @click="openPop($event, 'loc', locId)" aria-label="Who has access">
              <template x-for="p in locOthers().slice(0, 4)" :key="p.email"><span class="face" :class="{ pend: p.pending }" x-text="(p.name || p.email).charAt(0).toUpperCase()"></span></template>
            </button>
            <button type="button" class="ic gear hdgear" @click="openLocSettings(locId)" :aria-label="currentLoc().name + ' settings'" title="Settings">
              <?php include __DIR__ . '/assets/icons/gear.svg'; ?><span class="pill" x-show="currentLoc().suggestions" x-text="currentLoc().suggestions"></span></button>
          </div>
        </div>
        <h1 class="page-title" x-text="currentLoc().name"></h1>
        <div class="band"></div>
        <div class="filters">
          <input type="search" placeholder="Search everything here" aria-label="Search" x-model="linv.q" @input="searchSoon('loadLocItems')">
          <select x-model="linv.scope" @change="loadLocItems()" aria-label="Where" class="wide-sel">
            <option value="all" x-text="currentLoc().name + (kids(locId).length ? ' and places inside' : '')"></option>
            <option value="here" x-show="kids(locId).length" x-text="currentLoc().name + ' only'"></option>
            <template x-for="o in placeOptions(function (p) { return p.id !== locId && subtreeIds(locId).indexOf(p.id) >= 0; })" :key="o.id">
              <option :value="String(o.id)" x-text="' '.repeat(o.depth - depthOf(locId)) + o.l.name"></option>
            </template>
          </select>
          <select :value="linv.kind" @change="setLocKind($event.target.value)" aria-label="Kind">
            <option value="">All kinds</option>
            <template x-for="k in linv.kinds" :key="k.kind"><option :value="k.kind" x-text="k.name + ' (' + k.item_count + ')'" :selected="k.kind === linv.kind"></option></template>
          </select>
          <template x-for="f in (linv.kind ? kindFields(defOf_(linv.kind), 'filter') : [])" :key="f.key">
            <select x-model="linv.f[f.key]" @change="loadLocItems()" :aria-label="f.label">
              <option value="" x-text="f.filter_all"></option>
              <template x-for="v in (linv.filters[f.key] || [])" :key="v.value"><option :value="v.value" x-text="v.value + ' (' + v.item_count + ')'"></option></template>
            </select>
          </template>
          <select x-model="linv.owner" @change="loadLocItems()" aria-label="Owner" x-show="linv.owners.length > 1 || linv.owner">
            <option value="">Everyone’s</option>
            <template x-for="o in linv.owners" :key="o.id"><option :value="String(o.id)" x-text="(o.id === me.user.id ? 'Yours' : (o.name || '').split(' ')[0] + '’s') + ' (' + o.item_count + ')'"></option></template>
          </select>
          <select x-model="linv.sort" @change="loadLocItems()" aria-label="Sort">
            <template x-for="s in locSorts()" :key="s.value"><option :value="s.value" x-text="s.label"></option></template>
          </select>
        </div>
        <div class="totals"><span><b x-text="linv.total.toLocaleString()"></b> shown</span>
          <span x-show="linv.kinds.length > 1"><b x-text="linv.kinds.length"></b> kinds</span>
          <span x-show="linv.owners.length > 1"><b x-text="linv.owners.length"></b> owners</span></div>
        <div class="empty" x-show="!linv.loading && linv.items.length === 0">
          <p x-show="!linv.q && !linv.kind && !linv.owner && linv.scope === 'all'">Nothing here yet. <button class="btn small primary" @click="toggleScan()">Scan</button> things in, or move them here from their card.</p>
          <p x-show="linv.q || linv.kind || linv.owner || linv.scope !== 'all'">Nothing here matches. Try another search or filter.</p>
        </div>
        <template x-for="g in locGroups()" :key="g.kind">
          <section>
            <div class="group"><h2 x-text="g.name"></h2><span class="hint" x-text="g.items.length"></span></div>
            <div class="grid">
              <template x-for="s in g.items" :key="s.id">
                <button class="card" :class="{ ro: !s.can_edit }" @click="openItem(s)">
                  <div class="img" :style="swatchStyle(s)"><img x-show="s.image_url" :src="s.image_url" alt="" loading="lazy" @error="$el.style.visibility='hidden'"></div>
                  <div class="num"><span x-text="s.display_id"></span><span class="q" x-show="s.quantity != 1" x-text="'×' + s.quantity"></span></div>
                  <div class="name" x-text="s.title"></div>
                  <div class="meta"><span x-text="cardText(s)"></span><span x-show="s.year" x-text="s.year"></span></div>
                  <div class="tags">
                    <span class="tag owner" x-text="itemOwner(s)"></span>
                    <span class="tag" x-show="s.location_id !== locId" x-text="s.location"></span>
                    <span class="tag ro" x-show="!s.can_edit">View only</span>
                  </div>
                </button>
              </template>
            </div>
          </section>
        </template>
        <div class="more" x-show="linv.hasMore"><button class="btn" @click="loadLocItems(true)" :disabled="linv.loading">Show more</button></div>
        <p class="hint" x-show="linv.items.some(function (i) { return !i.can_edit; })">A card with a grey edge is in a collection you’re not part of: you see it because it’s in a shared location, but only its collection’s people can change it.</p>
      </div>
    </template>
  </main>

  <?php include __DIR__ . '/src/views/overlays.php'; ?>
  <?php include __DIR__ . '/src/views/scan.php'; ?>

  <div class="toasts">
    <template x-for="t in toasts" :key="t.id">
      <div class="toast" :class="t.kind" x-text="t.text" @click="dismissToast(t.id)"></div>
    </template>
  </div>
</div>
</body>
</html>
