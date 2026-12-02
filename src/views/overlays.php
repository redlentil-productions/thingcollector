<?php /* Everything that opens over the page: the "who has access" popover, settings lightboxes,
            the new-location dialog, confirmations and the item card. Included by index.php. */ ?>

  <!-- ============================== WHO HAS ACCESS ============================== -->
  <template x-if="pop">
    <div>
      <div class="scrim clear" @click="pop = null"></div>
      <div class="pop" role="dialog" :aria-label="'Who has access' + (pop.data ? ' to ' + pop.data.title : '')" :style="'left:' + pop.x + 'px;top:' + pop.y + 'px'">
        <button class="x" @click="pop = null" aria-label="Close">×</button>
        <h3>Who has access</h3>
        <p class="hint" x-show="!pop.data">Loading…</p>
        <template x-if="pop.data">
          <div>
            <div class="hint" x-text="pop.data.title"></div>
            <template x-for="g in pop.data.groups" :key="g.label">
              <div>
                <div class="grp" x-text="g.label"></div>
                <template x-for="p in g.people" :key="p.name + p.sub">
                  <div class="person"><span class="face" :class="{ pend: p.pending }" x-text="p.initial"></span>
                    <div class="grow"><b x-text="p.name"></b><small x-text="p.sub"></small></div></div>
                </template>
              </div>
            </template>
            <button class="manage link" x-show="pop.data.manage" @click="pop.type === 'col' ? openColSettings(pop.id) : openLocSettings(pop.id)"
                    x-text="'Manage people in ' + pop.data.title + ' settings →'"></button>
            <p class="hint foot" x-show="!pop.data.manage" x-text="'Only ' + pop.data.ownerName + ' can change who has access.'"></p>
          </div>
        </template>
      </div>
    </div>
  </template>

  <!-- ============================== LIGHTBOXES ============================== -->
  <div class="lb" x-show="lb" x-transition.opacity.duration.200ms @click.self="lb = null" role="dialog" aria-modal="true" :aria-label="lb && lb.type === 'newcol' ? 'New collection' : 'Settings'">
    <div class="lb-in" :class="{ narrow: lb && lb.type === 'newcol' }">

      <!-- new collection -->
      <template x-if="lb && lb.type === 'newcol'">
        <div>
          <div class="lb-head"><div><div class="hint">Collections</div><h2>New collection</h2></div><button class="x" @click="lb = null" aria-label="Close">×</button></div>
          <form class="lb-body" @submit.prevent="createCollection()">
            <section class="panel-white">
              <fieldset class="kind-pick">
                <legend>What goes in it?</legend>
                <div class="kind-tiles">
                  <template x-for="k in availableKinds()" :key="k.kind">
                    <label class="kind-tile" :class="{ chosen: newCol.kind === k.kind }">
                      <input type="radio" name="new-kind" :value="k.kind" x-model="newCol.kind">
                      <b x-text="k.name"></b>
                      <span x-show="k.blurb" x-text="k.blurb"></span>
                    </label>
                  </template>
                </div>
              </fieldset>
              <label class="field" x-show="newColNamed()">Name
                <input type="text" x-model="newCol.name" maxlength="60" placeholder="e.g. Board games">
              </label>
            </section>
            <div class="row lb-acts">
              <button class="btn primary" :disabled="!newCol.kind || (newColNamed() && !newCol.name.trim())">Add collection</button>
              <button type="button" class="btn" @click="lb = null">Cancel</button>
            </div>
          </form>
        </div>
      </template>

      <!-- collection settings -->
      <template x-if="lbCol()">
        <div>
          <div class="lb-head"><div><div class="hint">Collection</div><h2 x-text="lc().name + ' settings'"></h2></div><button class="x" @click="lb = null" aria-label="Close">×</button></div>
          <div class="lb-body sgrid">
            <section class="panel-white">
              <h2>People</h2>
              <p class="hint" x-text="'Everyone listed can add, edit and remove ' + lc().many + ' in ' + lc().name + '.'"></p>
              <ul class="plist">
                <template x-for="m in (members[lc().id] || [])" :key="m.id">
                  <li>
                    <img class="avatar" x-show="m.picture" :src="m.picture" alt="" referrerpolicy="no-referrer">
                    <span class="face" x-show="!m.picture" :class="{ pend: m.pending }" x-text="(m.name || m.email).charAt(0).toUpperCase()"></span>
                    <div class="grow"><b x-text="(m.name || m.email) + (m.user_id === me.user.id ? ' (you)' : '')"></b>
                      <small x-text="m.role === 'owner' ? 'Owner' : (m.pending ? 'Invited · hasn’t signed in yet' : m.email)"></small></div>
                    <button class="btn small danger" x-show="m.role !== 'owner' && (lc().role === 'owner' || m.user_id === me.user.id)" @click="removeColMember(m)"
                            x-text="m.user_id === me.user.id ? 'Leave' : (m.pending ? 'Cancel invite' : 'Remove')"></button>
                  </li>
                </template>
              </ul>
              <form class="row" x-show="lc().role === 'owner'" @submit.prevent="addColMember()">
                <input type="email" x-model="cset.email" placeholder="name@gmail.com" autocomplete="off" aria-label="Email to share with">
                <button class="btn primary" :disabled="!cset.email.trim()">Share collection</button>
              </form>
              <p class="hint" x-show="lc().role === 'owner'">Sharing doesn’t send an email. Tell them the address of this page and to sign in with that account. People who share a location with you can see the <span x-text="lc().many"></span> kept there, but only people listed here can change them.</p>
              <p class="hint" x-show="lc().role !== 'owner'" x-text="'Only ' + (lc().owner || 'its owner') + ' can change who has access.'"></p>
            </section>
            <div class="col">
              <section class="panel-white" x-show="lc().role === 'owner'">
                <h2>Name</h2>
                <form class="row" x-show="lc().named" @submit.prevent="renameCollection()">
                  <input type="text" x-model="cset.name" maxlength="60" aria-label="Collection name">
                  <button class="btn primary" :disabled="!cset.name.trim() || cset.name.trim() === lc().name">Rename collection</button>
                </form>
                <p x-show="!lc().named">Called <b x-text="lc().name"></b>, after its kind. Only “Anything else” collections have a name of their own.</p>
              </section>
              <section class="panel-white">
                <h2>Export</h2>
                <p class="hint" x-text="'A spreadsheet (CSV) of every ' + lc().one + ' in ' + lc().name + ', with its location.'"></p>
                <a class="btn" :href="'api/library.php?action=export&collection_id=' + lc().id">Export a CSV</a>
              </section>
              <section class="panel-white danger-zone" x-show="lc().role === 'owner'">
                <h2>Delete this collection</h2>
                <p class="hint" x-text="'Removes ' + lc().name + ' for good, with all ' + drawerCount(lc()) + ', for everyone it’s shared with. Your locations stay.'"></p>
                <button class="btn danger" @click="deleteCollection()">Delete collection…</button>
              </section>
            </div>
          </div>
        </div>
      </template>

      <!-- location settings -->
      <template x-if="lbLoc()">
        <div>
          <div class="lb-head"><div><div class="hint">Location</div><h2 x-text="ll().name + ' settings'"></h2></div><button class="x" @click="lb = null" aria-label="Close">×</button></div>
          <div class="lb-body">
            <p class="hint" x-show="!lset.d">Loading…</p>
            <template x-if="lset.d">
              <div>
                <template x-for="s in ld().suggestions" :key="s.id">
                  <div class="sug" :class="{ waiting: s.mine || s.status !== 'open' }">
                    <span class="face" x-text="initial(s.author)"></span>
                    <p class="grow"><b x-text="suggestionText(s)"></b><br>
                      <span class="hint" x-text="s.status === 'open' ? (s.mine ? 'Waiting for ' + firstName(ll().owner) : '') : (s.status === 'approved' ? firstName(ll().owner) + ' made the change.' : firstName(ll().owner) + ' dismissed it.')"></span></p>
                    <div class="acts">
                      <template x-if="lbOwner() && s.status === 'open'">
                        <span class="row"><button class="btn primary small" @click="decide(s, true)" x-text="approveLabel(s)"></button><button class="btn small" @click="decide(s, false)">Dismiss</button></span>
                      </template>
                      <button class="btn small" x-show="s.mine && s.status === 'open'" @click="withdraw(s)">Withdraw suggestion</button>
                    </div>
                  </div>
                </template>
                <p class="hint" x-show="lbOwner() && kids(ll().id).some(function (k) { return k.suggestions; })"
                   x-text="'Suggestions are waiting inside ' + ll().name + ' too: ' + kids(ll().id).filter(function (k) { return k.suggestions; }).map(function (k) { return k.name; }).join(', ') + '.'"></p>

                <div class="sgrid">
                  <section class="panel-white">
                    <h2>Name and note</h2>
                    <template x-if="lbOwner()">
                      <form @submit.prevent="saveLocName()">
                        <label class="field">Name <input type="text" x-model="lset.name" maxlength="60"></label>
                        <label class="field">Note <input type="text" x-model="lset.note" maxlength="120" placeholder="e.g. Left of the window"></label>
                        <button class="btn primary" :disabled="!lset.name.trim()">Save</button>
                      </form>
                    </template>
                    <template x-if="!lbOwner()">
                      <div>
                        <p class="hint">Name</p><p class="ro-val" x-text="ll().name"></p>
                        <p class="hint" x-show="ll().note">Note</p><p class="ro-val plain" x-show="ll().note" x-text="ll().note"></p>
                        <button class="btn" x-show="lset.suggest !== 'rename'" @click="lset.suggest = 'rename'; lset.sugName = ''">Suggest a new name…</button>
                        <form class="row" x-show="lset.suggest === 'rename'" @submit.prevent="suggest('rename')">
                          <input type="text" x-model="lset.sugName" maxlength="60" placeholder="New name" aria-label="Suggested name">
                          <button class="btn primary" :disabled="!lset.sugName.trim()">Suggest</button><button type="button" class="btn" @click="lset.suggest = ''">Cancel</button>
                        </form>
                      </div>
                    </template>
                  </section>

                  <section class="panel-white">
                    <h2>Where it is</h2>
                    <template x-if="lbOwner()">
                      <form @submit.prevent="moveLoc()">
                        <label class="field">Inside
                          <select x-model="lset.parent">
                            <option value="">Nothing: the top level</option>
                            <template x-for="o in moveOptions()" :key="o.id"><option :value="String(o.id)" :disabled="!!o.off" x-text="o.label + o.off" :selected="String(o.id) === lset.parent"></option></template>
                          </select>
                        </label>
                        <p class="hint" x-text="'Moving it takes everything inside it along.' + (moveWarning() ? ' ' + moveWarning().replace('Moving it takes everything inside along. ', '') : '')"></p>
                        <button class="btn primary" :disabled="lset.parent === String(ll().parent_id || '')">Move</button>
                      </form>
                    </template>
                    <template x-if="!lbOwner()">
                      <div>
                        <p class="hint">Inside</p><p class="ro-val" x-text="ll().parent_id ? place(ll().parent_id).name : (ld().path.length > 1 ? ld().path[ld().path.length - 2].name : 'The top level')"></p>
                        <button class="btn" x-show="lset.suggest !== 'move'" @click="lset.suggest = 'move'; lset.sugParent = ''">Suggest a move…</button>
                        <form class="row" x-show="lset.suggest === 'move'" @submit.prevent="suggest('move')">
                          <select x-model="lset.sugParent" aria-label="Suggested place">
                            <option value="">The top level</option>
                            <template x-for="o in moveOptions()" :key="o.id"><option :value="String(o.id)" :disabled="!!o.off" x-text="o.label + o.off"></option></template>
                          </select>
                          <button class="btn primary">Suggest</button><button type="button" class="btn" @click="lset.suggest = ''">Cancel</button>
                        </form>
                      </div>
                    </template>
                  </section>

                  <section class="panel-white">
                    <h2>People</h2>
                    <p class="hint" x-text="'Sharing ' + ll().name + ' shares everything in it' + (kids(ll().id).length ? ' and inside it: ' + kids(ll().id).map(function (k) { return k.name; }).join(', ') : '') + '. They see every thing kept here, but can change only what’s in collections they’re part of.'"></p>
                    <ul class="plist">
                      <li><span class="face" x-text="initial(ld().access.owner)"></span>
                        <div class="grow"><b x-text="personName(ld().access.owner) + (isMe(ld().access.owner) ? ' (you)' : '')"></b><small>Owner</small></div></li>
                      <template x-for="p in ld().access.direct" :key="'d' + p.member_id">
                        <li><span class="face" :class="{ pend: p.pending }" x-text="(p.name || p.email).charAt(0).toUpperCase()"></span>
                          <div class="grow"><b x-text="(p.name || p.email) + (p.user_id === me.user.id ? ' (you)' : '')"></b><small x-text="'Shared here' + (p.pending ? ' · invited, hasn’t signed in yet' : ' · ' + p.email)"></small></div>
                          <button class="btn small danger" x-show="lbOwner()" @click="removeLocMember(ll().id, p, false)" x-text="p.pending ? 'Cancel invite' : 'Stop sharing…'"></button>
                          <button class="btn small danger" x-show="!lbOwner() && p.user_id === me.user.id" @click="removeLocMember(ll().id, p, true)">Leave…</button></li>
                      </template>
                      <template x-for="p in ld().access.via" :key="'v' + p.member_id">
                        <li><span class="face" :class="{ pend: p.pending }" x-text="(p.name || p.email).charAt(0).toUpperCase()"></span>
                          <div class="grow"><b x-text="(p.name || p.email) + (p.user_id === me.user.id ? ' (you)' : '')"></b><small x-text="'Via ' + p.via.name + (p.pending ? ' · invited' : '')"></small></div>
                          <button class="btn small" x-show="lbOwner() || p.user_id === me.user.id" @click="openLocSettings(p.via.id)" x-text="'Manage in ' + p.via.name"></button></li>
                      </template>
                    </ul>
                    <form class="row" x-show="lbOwner()" @submit.prevent="shareLoc()">
                      <input type="email" x-model="lset.email" placeholder="name@gmail.com" autocomplete="off" aria-label="Email to share with">
                      <button class="btn primary" :disabled="!lset.email.trim()">Share location</button>
                    </form>
                    <p class="hint" x-show="!lbOwner()" x-text="'Only ' + firstName(ll().owner) + ' can share ' + ll().name + ' with more people.'"></p>
                  </section>

                  <section class="panel-white">
                    <h2>Places inside</h2>
                    <div class="kidtags" x-show="kids(ll().id).length">
                      <template x-for="k in kids(ll().id)" :key="k.id"><button type="button" class="kidtag" @click="openLocSettings(k.id)" x-text="k.name"></button></template>
                    </div>
                    <form class="row" x-show="depthOf(ll().id) < 3" @submit.prevent="addChild()">
                      <input type="text" x-model="lset.child" maxlength="60" placeholder="e.g. Top shelf" :aria-label="'New place inside ' + ll().name">
                      <button class="btn primary" :disabled="!lset.child.trim()">Add place</button>
                    </form>
                    <p class="hint" x-show="depthOf(ll().id) >= 3">Places can be 4 levels deep at most, so nothing more fits inside this one.</p>
                    <p class="hint" x-show="depthOf(ll().id) < 3" x-text="lbOwner() ? 'Anyone it’s shared with can add places inside it. They belong to you.' : 'A place you add here belongs to ' + firstName(ll().owner) + ', like the rest of it.'"></p>
                  </section>

                  <section class="panel-white danger-zone wide">
                    <h2 x-text="(lbOwner() ? 'Delete ' : 'Suggest deleting ') + ll().name"></h2>
                    <template x-if="lbOwner()">
                      <div><p class="hint" x-text="(kids(ll().id).length ? 'The places inside move up a level, with everything in them. ' : '') + 'Things directly in ' + ll().name + ' stay in their collections, with no location.'"></p>
                        <button class="btn danger" @click="deleteLoc()">Delete location…</button></div>
                    </template>
                    <template x-if="!lbOwner()">
                      <div><p class="hint" x-text="firstName(ll().owner) + ' decides. If they agree, the places inside move up a level.'"></p>
                        <button class="btn" @click="suggest('delete')">Suggest deleting</button></div>
                    </template>
                  </section>
                </div>
              </div>
            </template>
          </div>
        </div>
      </template>
    </div>
  </div>

  <!-- ============================== NEW LOCATION ============================== -->
  <template x-if="newLoc">
    <div class="lb" role="dialog" aria-modal="true" aria-labelledby="nl-title" @click.self="newLoc = null">
      <div class="lb-in narrow">
        <div class="lb-head"><div><div class="hint">Locations</div><h2 id="nl-title">New location</h2></div><button class="x" @click="newLoc = null" aria-label="Close">×</button></div>
        <form class="lb-body" @submit.prevent="createLoc()">
          <section class="panel-white">
            <label class="field">Name <input type="text" id="nl-name" maxlength="60" x-model="newLoc.name" placeholder="e.g. Garage, Hall closet, Box 4" :aria-invalid="newLocClash() ? 'true' : null"></label>
            <p class="err small" x-show="newLocClash()" x-text="newLocClash()"></p>
            <label class="field">Description <span class="opt">(optional)</span> <input type="text" maxlength="120" x-model="newLoc.note" placeholder="e.g. Top shelf, left of the window"></label>
            <label class="field">Put it inside
              <select x-model="newLoc.parent">
                <option value="">Nothing: a new top-level place</option>
                <template x-for="o in placeOptions()" :key="o.id"><option :value="String(o.id)" :disabled="o.depth >= 3" x-text="o.label + (o.depth >= 3 ? ' (4 levels deep already)' : '')"></option></template>
              </select>
            </label>
            <p class="who" x-text="newLocWho()"></p>
          </section>
          <div class="row lb-acts"><button class="btn primary" :disabled="!newLoc.name.trim() || !!newLocClash()">Add location</button><button type="button" class="btn" @click="newLoc = null">Cancel</button></div>
        </form>
      </div>
    </div>
  </template>

  <!-- ============================== CONFIRMATION ============================== -->
  <template x-if="modal">
    <div class="modal" role="dialog" aria-modal="true" :aria-label="modal.title" @click.self="modal = null">
      <form @submit.prevent="runModal()">
        <h2 x-text="modal.title"></h2>
        <template x-for="l in modal.lines"><p x-text="l"></p></template>
        <ul x-show="modal.list.length"><template x-for="l in modal.list"><li x-text="l"></li></template></ul>
        <label class="field" x-show="modal.input"><span x-text="modal.input && modal.input.label"></span> <input type="text" x-model="modal.value" autocomplete="off"></label>
        <div class="row"><button class="btn" :class="modal.danger ? 'fill-danger' : 'primary'" :disabled="!modalReady()" x-text="modal.busy ? 'Working…' : modal.confirm"></button>
          <button type="button" class="btn" @click="modal = null">Cancel</button></div>
      </form>
    </div>
  </template>

  <!-- ============================== CATALOG CARD (item detail) ============================== -->
  <div class="sheet-backdrop" x-show="detailOpen" x-transition:enter.opacity.duration.300ms x-transition:leave.opacity.duration.300ms
       @click.self="closeDetail()">
    <article class="catalog-card" x-show="detailOpen" role="dialog" aria-modal="true" aria-labelledby="card-title"
             x-transition:enter="card-in" x-transition:enter-start="card-out" x-transition:enter-end="card-rest"
             x-transition:leave="card-away" x-transition:leave-start="card-rest" x-transition:leave-end="card-out">
      <template x-if="detail">
        <div>
          <button class="x close" @click="closeDetail()" aria-label="Close">×</button>
          <div class="cc-top" :class="{ 'has-cover': detail.image_url || swatchOf(detail) }">
            <div class="cc-cover" x-show="detail.image_url"><img :src="detail.image_url" alt="" @error="$el.parentNode.style.display='none'"></div>
            <div class="cc-cover cc-swatch" x-show="!detail.image_url && swatchOf(detail)" :style="swatchStyle(detail)" role="img" :aria-label="'Color swatch ' + swatchOf(detail)"></div>
            <div class="cc-facts">
              <h2 id="card-title" x-text="detail.title"></h2>
              <dl class="cc-fields">
                <template x-for="r in detailRows(detail)" :key="r.label"><div><dt x-text="r.label"></dt><dd><span class="chip" x-show="r.color" :style="'background-color:' + r.color"></span><span x-text="r.value"></span></dd></div></template>
              </dl>
              <p class="links" x-show="detail.identifier && detail.def.links.length">
                <template x-for="l in detail.def.links" :key="l.label"><a :href="linkUrl(l, detail)" target="_blank" rel="noopener" x-text="l.label"></a></template>
              </p>
              <p class="hint" x-show="!detail.can_edit" x-text="'You can see this because it’s in a place shared with you. Only people in ' + (detail.collection_name || 'its collection') + ' can change it.'"></p>
            </div>
          </div>
          <!-- Photos kept from "Identify from photos" / "Read label from photo" (src/Photos.php). -->
          <ul class="cc-photos" x-show="(detail.photos || []).length" aria-label="Photos">
            <template x-for="(p, i) in detail.photos || []" :key="p.id">
              <li>
                <a :href="p.full_url" target="_blank" rel="noopener" :aria-label="'Photo ' + (i + 1) + ', full size'"><img :src="p.url" alt="" loading="lazy"></a>
                <button type="button" class="link" x-show="detail.can_edit" @click="removePhoto(p)" :aria-label="'Remove photo ' + (i + 1)">Remove</button>
              </li>
            </template>
          </ul>
          <form class="cc-edit" x-show="detail.can_edit" @submit.prevent="saveItem()">
            <template x-if="detail.def.manual && !detail.identifier">
              <div class="form-wide">
                <label class="wide"><span x-text="detail.def.words.title"></span> <input type="text" maxlength="200" x-model="detail.edit.title"></label>
                <label x-show="detail.def.words.creator"><span x-text="detail.def.words.creator"></span> <input type="text" maxlength="200" x-model="detail.edit.creator"></label>
                <label>Year <input type="number" :min="detail.def.year_min" max="2100" x-model="detail.edit.year"></label>
                <template x-for="f in detail.def.fields" :key="f.key">
                  <label :class="{ wide: f.type === 'color' }"><span x-text="f.label"></span>
                    <template x-if="f.type === 'color'">
                      <span class="row color-edit">
                        <input type="color" x-show="detail.edit.details[f.key]" x-model="detail.edit.details[f.key]" :aria-label="f.label">
                        <span class="hint" x-show="detail.edit.details[f.key]">Approximate, from the photo. For recognizing the can, not for matching paint.</span>
                        <button type="button" class="link" x-show="detail.edit.details[f.key]" @click="detail.edit.details[f.key] = ''">Clear</button>
                        <button type="button" class="btn small" x-show="!detail.edit.details[f.key]" @click="detail.edit.details[f.key] = '#9e9e9e'">Pick a color</button>
                      </span>
                    </template>
                    <template x-if="f.type !== 'color'">
                      <input :type="f.type === 'int' ? 'number' : 'text'" maxlength="200" x-model="detail.edit.details[f.key]">
                    </template>
                  </label>
                </template>
              </div>
            </template>
            <label>Quantity <input type="number" min="0" max="999" x-model.number="detail.edit.quantity"></label>
            <label>Location
              <select x-model="detail.edit.location_id">
                <option value="">(none)</option>
                <template x-for="o in detailPlaces()" :key="o.id"><option :value="String(o.id)" x-text="o.label" :selected="String(o.id) === detail.edit.location_id"></option></template>
              </select>
            </label>
            <label>Condition
              <select x-model="detail.edit.condition">
                <option value="" x-text="(detail.def.conditions[0] || {}).label || '—'"></option>
                <template x-for="c in detail.def.conditions.filter(function (c) { return c.value !== ''; })" :key="c.value"><option :value="c.value" x-text="c.label" :selected="c.value === detail.edit.condition"></option></template>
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
