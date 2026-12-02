<?php /* The scan panel pinned to the bottom of every page. Collapsed it's a bar; open it covers
            the screen. Included by index.php. */ ?>
  <section class="scanpanel" :class="{ open: scanOpen }" aria-label="Scan">
    <button type="button" class="scanbar" @click="toggleScan()" :aria-expanded="scanOpen ? 'true' : 'false'" aria-controls="scanbody">
      <?php include __DIR__ . '/../../assets/icons/barcode.svg'; ?><span>Scan</span>
      <span class="count" x-show="queue.length && !scanOpen" x-text="queue.length"></span>
      <span class="chev"><?php include __DIR__ . '/../../assets/icons/chevron.svg'; ?></span>
    </button>
    <div class="scanbody" id="scanbody"><div class="clip"><div class="scanbody-in">
      <div class="scan">
        <div class="scanleft">
          <div class="viewfinder" :class="{ on: camera.on, mirrored: camera.mirrored }">
            <video id="bs-video" playsinline muted></video>
            <div class="reticle" x-show="camera.on"><span></span></div>
            <div class="cam-off" x-show="!camera.on">
              <p class="err" x-show="camera.error" x-text="camera.error"></p>
              <!-- Kinds read from a label photo first (paint): the photo is the main action. -->
              <template x-if="photoFirst()">
                <div class="photo-first">
                  <label class="btn primary file" :class="{ busy: photo.busy }" :aria-busy="photo.busy ? 'true' : 'false'" :title="photoHint()">
                    <span x-text="photoAction()"></span>
                    <input type="file" accept="image/*" :capture="photoMax() > 1 ? null : 'environment'" :multiple="photoMax() > 1" @change="readPhoto($event)" :disabled="photo.busy">
                  </label>
                  <button type="button" class="link barcode-instead" @click="startCamera()">Scan a barcode instead</button>
                </div>
              </template>
              <button class="btn primary" x-show="!photoFirst()" @click="startCamera()">Start camera</button>
            </div>
            <div class="flash" x-show="camera.flash" x-transition.opacity.duration.300ms></div>
          </div>
          <div class="cam-controls" x-show="camera.on || (photoReady() && !photoFirst())">
            <button class="btn small" x-show="camera.on" @click="stopCamera()">Stop camera</button>
            <button class="btn small" x-show="camera.on && camera.count > 1" @click="nextCamera()">Switch camera</button>
            <label class="btn small file photo-read" x-show="photoReady()" :class="{ busy: photo.busy }" :aria-busy="photo.busy ? 'true' : 'false'" :title="photoHint()">
              <span x-text="photoAction()"></span>
              <input type="file" accept="image/*" :capture="photoMax() > 1 ? null : 'environment'" :multiple="photoMax() > 1" @change="readPhoto($event)" :disabled="photo.busy">
            </label>
          </div>
          <label class="keep-photos" x-show="photoReady() && me.keep_photos">
            <input type="checkbox" :checked="photo.keep" @change="setKeepPhotos($event.target.checked)">
            <span>Keep photos on the card</span>
          </label>
          <p class="hint photo-why" x-show="photoOffered() && !me.photo.available"><span x-text="me.photo ? me.photo.reason : ''"></span>
            <button type="button" class="link" @click="toggleScan(); go('account')">Go to Account</button></p>
          <div class="targets">
            <div class="pfx"><span aria-hidden="true">Put in:</span>
              <select aria-label="Put in" :value="putIn" @change="setPutIn($event.target.value)">
                <option value="">No location</option>
                <template x-for="o in placeOptions()" :key="o.id"><option :value="String(o.id)" x-text="o.label" :selected="String(o.id) === putIn"></option></template>
              </select></div>
            <div class="pfx"><span aria-hidden="true">Add to:</span>
              <select aria-label="Add to" :value="addTo" @change="setAddTo($event.target.value)">
                <option value="match">Match by barcode</option>
                <template x-for="c in writable()" :key="c.id"><option :value="String(c.id)" x-text="colName(c.id)" :selected="String(c.id) === addTo"></option></template>
              </select></div>
          </div>
        </div>

        <section class="panel batchpanel">
          <h2>This batch</h2>
          <p class="hint"><span x-text="'Going to ' + putInName() + '.'"></span> <span x-show="batchSummary()" x-text="batchSummary()"></span></p>

          <form class="row" @submit.prevent="submitTyped()">
            <input type="text" autocomplete="off" x-model="typed" @keydown.escape="clearAlbumSearch()"
                   :placeholder="addToDef() ? (addToDef().has_source ? addToDef().words.type_placeholder : 'Type a barcode') : 'Type a barcode, ISBN or set number'" aria-label="Type a barcode">
            <button class="btn" :disabled="!typed.trim()">Look up</button>
          </form>
          <div class="album-results" x-show="albumSearch.loading || albumSearch.done" aria-live="polite">
            <p class="hint" x-show="albumSearch.loading">Searching MusicBrainz…</p>
            <p class="hint" x-show="albumSearch.done && !albumSearch.albums.length">Nothing matched that.</p>
            <ul x-show="albumSearch.albums.length">
              <template x-for="a in albumSearch.albums" :key="a.id">
                <li><button type="button" @click="pickAlbum(a)"><b x-text="a.title"></b><span x-text="albumLine(a)"></span></button></li>
              </template>
            </ul>
            <button type="button" class="link" x-show="!albumSearch.loading" @click="clearAlbumSearch()">Close</button>
          </div>
          <form class="row manual-add" x-show="addToDef() && addToDef().manual" @submit.prevent="addManual()">
            <input type="text" x-model="manual.title" maxlength="200" :placeholder="addToDef() ? addToDef().words.title + ' (by hand)' : ''" :aria-label="addToDef() ? addToDef().words.title : ''">
            <input type="text" x-show="addToDef() && addToDef().words.creator" x-model="manual.creator" maxlength="200" :placeholder="addToDef() ? addToDef().words.creator : ''" :aria-label="addToDef() ? addToDef().words.creator : ''">
            <input type="number" x-model="manual.year" min="1000" max="2100" placeholder="Year" aria-label="Year" class="year">
            <button class="btn" :disabled="!manual.title.trim()">Add</button>
          </form>
          <details class="import" x-show="addToDef() && addToDef().words.import" :open="importOpen" @toggle="importOpen = $event.target.open">
            <summary x-text="addToDef() ? addToDef().words.import : ''"></summary>
            <p class="hint" x-text="addToDef() ? addToDef().words.import_hint : ''"></p>
            <textarea rows="5" x-model="importText" :placeholder="addToDef() ? addToDef().words.import_example : ''"></textarea>
            <div class="row">
              <label class="btn small file">Choose file…<input type="file" accept=".txt,.csv,text/plain,text/csv" @change="loadImportFile($event)"></label>
              <span class="hint" x-text="importSummary()"></span>
              <button class="btn small" @click="runImport()" :disabled="importParsed().length === 0">Add to batch</button>
            </div>
          </details>

          <ul class="batch">
            <template x-for="it in queue" :key="it.clientId">
              <li class="item" :class="'st-' + it.status">
                <div class="thumb" :style="swatchStyle(it)"><img x-show="it.image_url" :src="it.image_url" alt="" loading="lazy" @error="$el.style.visibility='hidden'"></div>
                <div class="body">
                  <div class="line1">
                    <span class="num" x-text="it.display_id || (it.input_type === 'barcode' || it.status !== 'found' ? it.raw_value : '')"></span>
                    <span class="status" x-text="statusLabel(it)"></span>
                    <button class="x" title="Remove from batch" @click="removeItem(it)">×</button>
                  </div>
                  <div class="name" x-text="it.title || (it.status === 'pending' ? 'Looking up…' : '')"></div>
                  <div class="meta" x-show="it.status === 'found'">
                    <span x-show="itemDef(it).words.creator && it.creator" x-text="it.creator"></span>
                    <span x-text="pathText(it, itemDef(it))"></span>
                    <span x-show="it.year" x-text="it.year"></span>
                    <span x-text="'to ' + colName(it.cid)"></span>
                  </div>
                  <div class="choose" x-show="it.status === 'choose'">
                    <span>This could go in more than one collection. Add to:</span>
                    <select x-model="it.choose" @change="chooseFor(it)" aria-label="Collection for this">
                      <option value="">Pick one…</option>
                      <template x-for="c in writable()" :key="c.id"><option :value="String(c.id)" x-text="colName(c.id)"></option></template>
                    </select>
                  </div>
                  <div class="via" x-show="it.match_source === 'photo'" x-text="photoLine(it)"></div>
                  <div class="via" x-show="it.match_source === 'upcitemdb' && it.upc_title">
                    Matched from listing “<span x-text="it.upc_title"></span>”.
                    <button class="link" @click="it.fixing = !it.fixing" x-text="itemDef(it).words.wrong_match"></button>
                  </div>
                  <div class="via" x-show="it.status === 'found' && it.match_source === 'musicbrainz_several'">
                    <span x-text="it.upc_title + '. This looks like the ' + [it.details.country, it.year, it.details.label, it.details.catalog_no].filter(Boolean).join(' · ') + ' one.'"></span>
                    <button class="link" @click="showReleases(it)" x-text="it.choosing ? 'Hide' : 'Change'"></button>
                  </div>
                  <div class="via" x-show="it.status === 'not_found' && it.match_source === 'musicbrainz_several'">
                    <span x-text="it.upc_title + '.'"></span>
                    <button class="link" @click="showReleases(it)" x-text="it.choosing ? 'Hide the list' : 'Show them'"></button>
                  </div>
                  <ul class="releases" x-show="it.choosing">
                    <template x-for="r in it.releases" :key="r.identifier">
                      <li><button class="link" @click="pickRelease(it, r)" :disabled="r.identifier === it.identifier"
                        x-text="(it.status === 'found' ? '' : [r.creator, r.title].filter(Boolean).join(' – ') + ': ') + [r.country || '?', r.date || 'no date', r.label, r.catalog_no, r.format, r.tracks ? r.tracks + ' tracks' : ''].filter(Boolean).join(' · ') + (r.identifier === it.identifier ? '  (chosen)' : '')"></button></li>
                    </template>
                  </ul>
                  <div class="msg" x-show="it.message && it.status !== 'found'" x-text="it.message"></div>
                  <div class="actions" x-show="it.match_source === 'bookland' && booksCollection()">
                    <button class="btn small" @click="toBooks(it)" x-text="'Add to ' + (booksCollection() || {}).name + ' instead'"></button>
                  </div>
                  <div class="owned" x-show="it.status === 'found' && it.in_inventory">
                    Already in <span x-text="colName(it.cid)"></span><span x-show="it.owned_qty > 1" x-text="' ×' + it.owned_qty"></span><span x-show="it.owned_location" x-text="' · ' + it.owned_location"></span>.
                    <span x-show="it.qty === 0">Add another copy?</span>
                  </div>
                  <div class="qty" x-show="it.status === 'found'">
                    <span x-text="it.in_inventory ? 'Extra copies' : 'Copies'"></span>
                    <button class="step" @click="setQty(it, it.qty - 1)" :disabled="it.qty <= 0" aria-label="Fewer">−</button>
                    <b x-text="it.qty"></b>
                    <button class="step" @click="setQty(it, it.qty + 1)" :disabled="it.qty >= 99" aria-label="More">+</button>
                  </div>
                  <div class="actions" x-show="it.status === 'error'"><button class="btn small" @click="retry(it)">Retry</button></div>
                  <form class="fix" x-show="(it.status === 'not_found' && it.match_source !== 'bookland') || it.fixing" @submit.prevent="itemDef(it).has_source ? assign(it) : assign(it, true)">
                    <span class="row" x-show="itemDef(it).has_source">
                      <input type="text" inputmode="numeric" x-model="it.fixNum" :placeholder="itemDef(it).words.fix_placeholder" :aria-label="itemDef(it).words.fix_placeholder">
                      <button class="btn small primary" :disabled="!it.fixNum">Look up</button>
                    </span>
                    <div class="manual-entry" x-show="it.needsName || !itemDef(it).has_source">
                      <input type="text" x-model="it.fixName" :placeholder="itemDef(it).words.name_placeholder" :aria-label="itemDef(it).words.name_placeholder">
                      <input type="text" x-show="itemDef(it).words.creator" x-model="it.fixCreator" :placeholder="itemDef(it).words.creator" :aria-label="itemDef(it).words.creator">
                      <input type="number" x-model="it.fixYear" placeholder="Year" min="1000" max="2100" aria-label="Year">
                      <button type="button" class="btn small" :disabled="!it.fixName" @click="assign(it, true)" x-text="itemDef(it).has_source ? 'Add anyway' : 'Add'"></button>
                    </div>
                  </form>
                </div>
              </li>
            </template>
          </ul>
          <p class="hint" x-show="!queue.length">Nothing scanned yet. Point the camera at a barcode, or type one. Nothing goes in the inventory until you add it.</p>
          <div class="row commit-row" x-show="queue.length">
            <button class="btn primary grow" @click="commit()" :disabled="committing || commitItems().length === 0 || pendingCount() > 0"
                    x-text="pendingCount() > 0 ? 'Waiting for lookups…' : ('Add ' + commitItems().length + ' to inventory')"></button>
            <button class="btn" @click="discardBatch()">Clear</button>
          </div>
        </section>
      </div>
    </div></div></div>
  </section>
