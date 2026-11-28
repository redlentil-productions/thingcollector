# Thing Collector design system

**Status:** adopted 2026-11-27. Replaces the skeuomorphic look (oak drawers, brass, ruled cards)
of the original `landing/index.html`.

**Visual reference:** option A, "Catalog, flattened", in `landing/mockups.html`. Open it and
choose A in the switcher at the bottom, or load `landing/mockups.html#a`. Its CSS (the `.a-*`
rules) is the source these tokens came from. Options B and C in that file were rejected.

**Tokens file:** `design/tokens.css`. Every screen should use these variables, never raw hex.

---

## The idea in one line

A card catalog, drawn flat. The app is a steel cabinet of **drawers** (collections) holding
white **cards** (items). The metaphor survives as structure, not as texture or wording:
no wood, brass, paper grain, ruled lines, shadows or gradients. "Drawer" and "card" name
the visual components in this document; the interface itself says **collection** and
**inventory** (see Voice).

## Principles

1. **Flat, always.** No box-shadows, gradients, textures or bevels. Depth comes only from
   color steps (steel 0 → 3 → navy) and from placing white cards on tinted ground.
2. **Drawers are blocks, cards are white.** A collection shows as a solid color block with a
   white label. An item shows as a white rectangle with a red rule along one edge.
3. **Red is a marker, not a color scheme.** Use `--tc-red` only as a thin rule (3–4 px) that
   says "this is a card", "this is a label" or "this is the current one", and for errors.
   Never use it for fills, large type or backgrounds. One red mark per element at most.
4. **Navy means "do this."** Primary buttons, the selected drawer, and strong bands use navy.
   Steel blues are structure and quiet information.
5. **Square corners, except what you press.** Drawers, cards, labels and panels have 0
   radius. Buttons and inputs get 4 px.
6. **Type does the hierarchy.** One family (Schibsted Grotesk). Big, tight, heavy headings;
   plain body text. No all-caps labels, no monospace.
7. **One motion that means something.** Opening an item slides its card out of the drawer
   (see Motion). Nothing else animates on its own.

## Color

| Token | Hex | Use |
|---|---|---|
| `--tc-steel-0` | `#eef1f4` | Page background |
| `--tc-steel-1` | `#c9d6e1` | Drawer fill (light), hairlines on white, disabled fills |
| `--tc-steel-2` | `#8fb0c8` | Drawer fill (mid), large decorative numerals |
| `--tc-steel-3` | `#4f7896` | Drawer fill (dark), icons, borders. **Not for small text on steel-0** (4.15:1) |
| `--tc-steel-text` | `#45698a` | Muted text: field labels, captions, metadata (5.1:1 on steel-0, 5.8:1 on white) |
| `--tc-navy` | `#1f3a52` | Primary buttons, selected drawer, dark bands, focus surfaces |
| `--tc-ink` | `#14202b` | Body text and headings (14.6:1 on steel-0) |
| `--tc-red` | `#d2453b` | Card and label rules, current-item marker, focus ring |
| `--tc-red-text` | `#c23b31` | Error and destructive text (4.7:1 on steel-0) |
| `--tc-white` | `#ffffff` | Cards, labels, inputs, light bands |

On navy, text is white; secondary text is `--tc-steel-1` (7.95:1).

**Drawer fills cycle** steel-3 → steel-2 → steel-1 in grid order, so a wall of drawers reads
as a cabinet. The selected or open drawer is navy.

## Typography

- Family: **Schibsted Grotesk** (Google Fonts, weights 400, 500, 700, 800), falling back to
  `system-ui, sans-serif`. Load it with one `<link>` in `index.php`.
- Base: 17 px, line-height 1.6. Line length under ~70 characters.

| Role | Size | Weight | Tracking | Line-height |
|---|---|---|---|---|
| Display (landing hero only) | `clamp(2.5rem, 5.4vw, 4.4rem)` | 800 | -0.025em | 1.02 |
| Page title (h1 in app) | `clamp(1.8rem, 3.4vw, 2.6rem)` | 800 | -0.02em | 1.1 |
| Section title (h2) | 1.5rem | 800 | -0.015em | 1.2 |
| Card title / item name | 1.05–1.15rem | 800 (card) / 700 (lists) | 0 | 1.3 |
| Body | 1rem (17 px) | 400 | 0 | 1.6 |
| Small / metadata | 0.9rem | 400 | 0 | 1.5 |
| Label on a drawer | 0.85rem | 700 | 0 | 1.3 |

Sentence case everywhere: headings, buttons, labels, tabs.

## Space, size, shape

- Spacing scale (rem): 0.25, 0.5, 0.75, 1, 1.5, 2, 3, 5. Sections on the landing page use
  5rem vertical padding; app screens use 1.5–2rem.
- Grid gaps: **8 px between drawers or cards in a grid** (tight, like a cabinet), 2rem between
  text columns.
- Content width: `min(70rem, 100% - 2.5rem)`.
- Radius: 0 for drawers, cards, labels, panels; 4 px for buttons, inputs, chips.
- Rules: 3 px red on labels (left edge), rows in a list such as the scan batch (left edge) and inventory tiles (top edge); 4 px red on a card's top
  edge when it's the open/detail card; 1 px `--tc-steel-1` hairlines on white.
- Touch targets at least 44 × 44 px.

## Components

**Drawer** (a collection). Solid block, 4:3, fill from the cycle above. Centered white
**label** with a 3 px red left edge containing the collection name (700, 0.85rem). Below
the label, a small "pull" bar: 26% wide, 5 px tall, `rgba(20,32,43,.28)`, 3 px radius. In the
app, add the item count under the name in the label (400, small). Selected/open = navy fill.

**Label.** White, 0 radius, 3 px red left border, 0.25rem × 0.7rem padding, 700 weight. Used on
drawers and anywhere a thing needs a name tag (location chips may reuse it at smaller size).

**Catalog card** (item detail). White, 4 px red top border, padding 1rem × 1.2rem. Title in
800. Fields as a two-column definition list: `dt` in `--tc-steel-text`, `dd` in ink,
gap 0.15rem × 1rem. Cover or photo, when present, sits left of the fields on wide screens and
above on narrow ones, flat with no border or shadow.

**Card in a list** (items inside a drawer). White tile with a 3 px red top border (a row in a list, like the scan batch, uses a left border instead), title
700, one line of metadata in `--tc-steel-text`. 8 px between cards.

**Kind tile** (choosing a collection type, or explaining kinds). White, 4 px top border in a
steel tone or navy, name in 700, one sentence in muted text.

**Buttons.** Primary: navy fill, white 700 text, 4 px radius, 0.9rem × 1.5rem padding; hover
goes to ink. Secondary: white fill, navy text, 1 px `--tc-steel-3` border. Destructive:
white fill, `--tc-red-text` text, 1 px red border; filled red only in a confirm dialog.
Quiet/link: underlined ink text. Buttons say exactly what happens ("Add to inventory",
"Share collection", "Remove from inventory").

**Inputs.** White, 1 px `--tc-steel-3` border, 4 px radius, 0.7rem padding. Focus: 3 px red
outline, 3 px offset (same as every focusable element). Labels above in 500 weight; help text
below in muted small text; errors below in `--tc-red-text`.

**Navigation.** Top bar on steel-0: wordmark left (small white card glyph with red top edge +
"Thing Collector" in 800), text links right in 500. In the app, the collection switcher replaces
marketing links.

**Bands.** Alternate steel-0 and white sections; navy for one emphasis band per page at most.

**Steps** (only for real sequences). Large numeral in steel-2 (800, 2.4rem), title 700,
3 px red left rule on the block.

## Applying it to the app

| Screen | Treatment |
|---|---|
| Home / your collections | Titled "Your collections". A grid of drawers (3–4 across on desktop, 2 on phones) on steel-0, with one more drawer, labelled "New collection", in steel-1. |
| Inside a collection | Page title = collection name; a link back to "All collections"; the item list is the "Inventory" tab; filters as quiet tabs/inputs; items as list cards or a cover grid of white tiles. The drawer's color shows as a thin band under the title. |
| Item detail | One large catalog card; it slides in from the drawer (see Motion). Edit fields in place on the card. |
| Scan | Camera view edge to edge, a flat white frame (no glow), and "This batch" as list cards: below the camera on narrow screens, beside it on wide ones. A found item gets a red left rule; not found gets a steel-1 rule plus a muted message and a "Type the number" action. |
| Sharing, settings | White panels on steel-0, plain forms, one primary button per panel. |
| Empty states | One sentence and one action, e.g. "This collection is empty. Scan something to add it to your inventory." |
| Errors | Say what happened and what to do, in `--tc-red-text`. No apologies. |

## Motion

- **The card slide.** When an item opens, its card moves down out of the drawer area:
  `translateY(-2.5rem) → 0` with opacity 0 → 1, 0.7s, `cubic-bezier(.2,.8,.2,1)`. Closing
  reverses it in 0.3s.
- Responses to actions (adding to batch, saving) may flash the red rule or slide a list card
  in, at 0.2–0.3s.
- No entrance animations on scroll, no hover lifts.
- Respect `prefers-reduced-motion`: turn all of it off.

## Voice

Plain and sentence case. The interface says **collection** for a drawer and **inventory** for
what's in it ("Your collections", "New collection", "All collections", the "Inventory" tab,
"Add to inventory"). Don't use "drawer" or "card" as labels; they are the names of visual
components only. Scanning is the fastest way in. Buttons and their confirmations use the same
verb ("Add to inventory" → "Added to inventory").

## Do and don't

- Do let white cards on steel ground carry the whole look.
- Do keep red thin and rare.
- Don't add shadows to lift cards; change the ground color instead.
- Don't round drawers or cards.
- Don't bring back wood, brass, paper texture, ruled lines or typewriter fonts.
- Don't use all-caps labels, monospace, or emoji as icons.
