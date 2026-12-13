# VAYUMA COMMUNITY — AGENT BUILD SPECIFICATION (v2)

**Product:** A Reddit-style farmer community inside the Vayuma PWA (`/community`).
**Stack (confirm in Phase 0):** PHP 8.x on Render, MySQL-compatible DB (TiDB Cloud in production, MariaDB/MySQL locally), vanilla JS (ES modules), hand-written CSS, S3-compatible object storage (Cloudflare R2) for images.
**Primary device:** low-end Android, Chrome, 360x800 (must also work 320x568 and 412x915), 3G/4G, intermittent connectivity.
**Scope of this file:** everything the agent needs to build the community end to end: UI, components, data model, feed engine, API, content pipeline for 50,000+ posts, moderation, PWA/offline, tests.

---

## 0. AGENT BRIEF AND OPERATING RULES (READ FIRST)

You are replacing a broken community screen. The previous build failed because requirements were vague, the work was done in one pass, and nobody could verify the result. Do not repeat that.

**You cannot see screenshots.** Every visual requirement below is given as numbers, tokens and ASCII wireframes. You will prove the UI is correct with automated geometry tests (Section 13), not by eye.

**Rules**
1. Read this entire file before touching code.
2. Work in the phases in Section 12. Do not start a phase until the previous phase's gate passes. Commit after each phase.
3. **Inspect before assuming.** Table names, column types, file paths, session handling and the bottom-nav component must be read from the repo (Phase 0), not guessed. If the repo differs from this spec on plumbing, follow the repo; on product behaviour, follow this spec. Record every deviation in `docs/COMMUNITY_BUILD_LOG.md`.
4. **Do not alter the existing `users` table.** Community identity lives in new tables (Section 6).
5. **No destructive SQL on production data.** Migrations go in `migrations/community/NNN_name.sql`, are idempotent (`CREATE TABLE IF NOT EXISTS`), and are reviewed before running. Take a backup/export first.
6. **Never fabricate social proof.** No fake users, fake votes, fake comments, fake "12m ago" timestamps on seeded posts. Seeded posts show `Field Guide` instead of a time. Vote and comment counts shown are always real.
7. **Never fabricate agronomy.** Every number, dose, spacing, schedule or chemical name in a seeded post must come from a cited source chunk (Section 9). If it cannot be grounded, the post is not published.
8. No frontend frameworks. Vanilla JS ES modules. Allowed Composer dependency: `aws/aws-sdk-php` (R2). Tooling that does not ship to users (Playwright, sharp, Python scripts) is allowed.
9. If you are blocked, stop and report. Any stub must be listed under "Known stubs" in the build log. Do not silently fake an integration.
10. Do not touch unrelated pages (dashboard, ledger, etc.) except the two integration points: the bottom-nav height variable and the floating AI shield button (Section 4.12).

**Budgets (hard)**
- Community JS <= 60 KB gzipped, CSS <= 20 KB gzipped, no web fonts.
- First feed response (server time) p95 <= 250 ms; <= 3 DB round trips per feed request.
- Card image <= 55 KB (640x400 WebP). Farmer upload after client compression <= 150 KB.
- No layout shift from images (reserve space with aspect ratio and dominant colour).

---

## 1. PHASE 0 RECON AND KNOWN DEFECTS

### 1.1 Recon checklist (write results to the build log)
Run/inspect and record:
1. `SELECT VERSION();` (contains `TiDB`? then FULLTEXT is unavailable, use Section 6 `search_text` + `LIKE`).
2. `SHOW CREATE TABLE users;` (exact id type, e.g. `INT UNSIGNED` vs `BIGINT UNSIGNED`; match it in `community_profiles.user_id`).
3. Locate: auth/session helper, CSRF helper (create one if absent), PDO connection file, env/config loader, `render.yaml`/Dockerfile, existing PWA `manifest.json` and service worker.
4. Locate the existing **community files to delete/replace** and list them.
5. Locate the **bottom navigation** component and its rendered height; locate the **floating Vayuma shield (AI assistant) button**.
6. Measure DB round-trip: run `SELECT 1` 20 times from the app server; record median. If > 80 ms, the DB and app are in distant regions; flag to the owner and enforce the "<= 3 round trips" budget strictly.
7. Check the Render plan: free instances sleep and cold-start slowly. If free tier, implement the stale-while-revalidate feed cache (Section 11) and tell the owner.
8. Check `php -m` for `pdo_mysql`, `gd` or `imagick` (WebP support), `fileinfo`, `curl`.

### 1.2 Defects in the current screen (each is a testable requirement)
| # | Defect | Test that must pass |
|---|---|---|
| D1 | Circle pill bar clipped, "Hot" stacked over "New", last pill cut ("r/Weathe") | All pills share the same `getBoundingClientRect().top`; strip `scrollWidth > clientWidth`; no pill is clipped except by horizontal scroll |
| D2 | Empty state "No posts yet" | First render shows >= 8 cards or skeletons; never the empty message unless the DB has zero published posts |
| D3 | > 55% of viewport spent on headers/composer | Distance from viewport top to top of first post card <= 150 px at 360x800 |
| D4 | Bottom nav and floating shield overlap post actions | No post action button's bounding box intersects the bottom nav or the shield (Section 13) |

---

## 2. PRODUCT MODEL (WHAT "REDDIT-LIKE" MEANS HERE)

| Reddit concept | Vayuma Community equivalent | Notes |
|---|---|---|
| Subreddit | **Circle** (`r/maize`, `r/dairy` ...) | 15 official circles, Section 2.1 |
| Account / username | **Handle** (`@kenneth_nakuru`) | Chosen at first write action |
| Official/mod account | **@Vayuma_VC** (verified, gold badge) | A `community_profiles` row with `user_id = NULL`; never a fake `users` row |
| Post | Photo post, question, field guide, alert | Flairs, Section 2.2 |
| Upvote/downvote | Same, net score shown | Optimistic UI |
| Comments | Threaded, max visual depth 4 | Sorted Best/New/Top |
| Karma | Post karma + comment karma on profile | Display only |
| Flair | Coloured chip on post | Question / Guide / Alert / Success / Market / Tip |
| Home feed | **For You** | Section 7 engine |
| Following feed | **Following** | Followed farmers + @Vayuma_VC |
| Saved | **Playbook** (saved posts, available offline) | IndexedDB |
| Inbox | Notifications bell | Replies, follows, mod actions |
| Report/block/mute | Same | Section 10 |
| Search | Posts, circles, people | Section 4.17 |

### 2.1 Circles (slug, display name, accent colour)
| slug | Name | Accent |
|---|---|---|
| maize | Maize | #FBBF24 |
| dairy | Dairy | #60A5FA |
| poultry | Poultry | #FB923C |
| livestock | Goats, Sheep, Pigs & Beef | #F59E0B |
| potatoes | Potatoes | #C4B5FD |
| legumes | Beans & Legumes | #F9A8D4 |
| vegetables | Vegetables | #4ADE80 |
| fruits | Fruits | #FDA4AF |
| cash-crops | Coffee, Tea & Cash Crops | #A3E635 |
| pests | Pests & Diseases | #F87171 |
| soil | Soil & Fertilizer | #D6A67A |
| irrigation | Irrigation & Water | #22D3EE |
| weather | Weather & Seasons | #38BDF8 |
| market | Market & Prices | #FACC15 |
| fish-bees | Fish & Bees | #2DD4BF |

Use these exact slugs everywhere (DB, API, URLs, seed pipeline). The old spec mixed `pests`/`PestsAndDiseases`/`MarketPrices`; that is removed.

### 2.2 Flairs
`question` (info blue `#60A5FA`), `guide` (emerald `#34D399`), `alert` (amber `#FBBF24`), `success` (gold `#F5C451`), `market` (yellow `#FACC15`), `tip` (mint `#6EE7B7`, farmer tips carry the label "Farmer tip, not verified"). Chip style: height 20px, padding 0 8px, radius 6px, 11px/600, text = colour, background = colour at 14% alpha.

---

## 3. DESIGN SYSTEM

### 3.1 Tokens (put at top of `community.css`; use only these)
```css
:root{
  --bg:#05110B; --surface:#0B1F17; --surface-2:#112D21; --surface-3:#163828;
  --line:rgba(255,255,255,.08); --line-accent:rgba(52,211,153,.18);
  --accent:#10B981; --accent-ink:#052E16; --mint:#34D399; --gold:#F5C451;
  --text:#F9FAFB; --text-2:#D1D5DB; --text-3:#9CA3AF;       /* never go darker than --text-3 on dark surfaces */
  --up:#10B981; --down:#F87171; --warn:#FBBF24; --info:#60A5FA;
  --r-sm:8px; --r-md:12px; --r-lg:16px; --r-pill:999px;
  --s1:4px; --s2:8px; --s3:12px; --s4:16px; --s5:20px; --s6:24px;
  --hdr-h:52px; --strip-h:44px;
  --nav-h:var(--bottom-nav-h,64px);                          /* set by JS from the real nav, see 4.12 */
  --safe-t:env(safe-area-inset-top,0px); --safe-b:env(safe-area-inset-bottom,0px);
  --font:system-ui,-apple-system,"Segoe UI",Roboto,"Noto Sans",sans-serif;
  --z-hdr:40; --z-nav:50; --z-scrim:90; --z-sheet:100; --z-full:110; --z-lightbox:120; --z-toast:130;
  --ease:cubic-bezier(.2,.8,.2,1); --t-fast:160ms; --t-sheet:240ms;
}
@media (prefers-reduced-motion:reduce){*{animation-duration:.01ms!important;transition-duration:.01ms!important}}
```

### 3.2 Typography (system fonts only; no webfont download)
| Role | Size/line | Weight | Colour |
|---|---|---|---|
| Header title | 17/22 | 700 | --text |
| Post title | 16/22 (max 2 lines) | 650 | --text |
| Body | 14/20 | 400 | --text-2 |
| Meta (circle, handle, time) | 12/16 | 500 | --text-3 (circle name uses --mint) |
| Pill/chip | 13/16 | 600 | see components |
| Button | 14/20 | 700 | |
Minimum body size is 14px (older farmers, outdoor sunlight). Never use text below 11px.

### 3.3 Touch targets and accessibility
- Every interactive element has a **44x44 px minimum hit area**. Visible controls may be smaller (36px) if a pseudo-element extends the hit area: `.hit::after{content:"";position:absolute;inset:-4px}`.
- All icon buttons have `aria-label`. Sheets and full-screen views set `role="dialog"` `aria-modal="true"`, trap focus, restore focus on close.
- Colour is never the only signal (flairs have text; active pills also get weight 700).
- Contrast: text >= 4.5:1 on its surface (the token set above passes; do not introduce dimmer greys).
- `lang` attribute follows UI language (`en` / `sw`).

### 3.4 Icons
Use **Lucide** (ISC licence) as one inline SVG sprite (`<symbol>` set, `<use href="#i-name">`), 20px default, stroke 2, `currentColor`. No emoji anywhere in the UI (they render differently on low-end Android).
Fetch SVGs from `https://raw.githubusercontent.com/lucide-icons/lucide/main/icons/<name>.svg` at build time and assemble `assets/icons.svg`. Required names:
`arrow-left, search, plus, bell, arrow-big-up, arrow-big-down, message-square, bookmark, bookmark-check, share-2, more-horizontal, badge-check, camera, image, x, flag, user, users, wifi-off, chevron-down, chevron-right, link, eye-off, ban, check, refresh-cw, sparkles, map-pin, trash-2, edit-3, send, trending-up, clock`.
Vote arrows use `arrow-big-up` / `arrow-big-down`; active = filled (`fill:currentColor`).

### 3.5 Avatars
No uploads in v1. Deterministic initials avatar: background hue = `crc32(handle) % 360` at `hsl(h 45% 28%)`, initials from display name/handle (max 2 letters, 700 weight, --text). Sizes 20 / 32 / 56. @Vayuma_VC uses the Vayuma shield logo from the app's existing assets on an `--accent-ink` disc.

### 3.6 VC Verified badge
16px `badge-check` icon, fill `--gold`, stroke `--accent-ink`, placed 4px right of `@Vayuma_VC`. `aria-label="Verified Vayuma agronomy account"`.

### 3.7 Design reference library
Your job is **not** to copy these sites; use them to resolve ambiguity. All essential measurements are already in this spec. (The owner can open these on a phone to compare.)

| Need | Reference URL | Take from it |
|---|---|---|
| Overall Reddit mobile-web feel | https://www.reddit.com/r/farming/ and https://www.reddit.com/r/Kenya/ (open on a phone) | Card rhythm, vote pill, comment indentation lines, sticky comment bar |
| Bottom sheets | https://m3.material.io/components/bottom-sheets/overview | Drag handle 32x4, scrim, dismissal, max height |
| Chips (circle strip) | https://m3.material.io/components/chips/overview | Filter chip states, 32px height visual, 48dp target |
| Snackbar/toast | https://m3.material.io/components/snackbar/overview | Placement, duration, single action |
| Search | https://m3.material.io/components/search/overview | Full-screen search pattern |
| Touch target size | https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html | Minimum target rule |
| PWA basics | https://web.dev/learn/pwa | Manifest, service worker, offline |
| Offline strategies | https://web.dev/articles/offline-cookbook | Stale-while-revalidate, cache-first |
| Safe areas | https://developer.mozilla.org/en-US/docs/Web/CSS/env | `env(safe-area-inset-*)` |
| IntersectionObserver | https://developer.mozilla.org/en-US/docs/Web/API/Intersection_Observer_API | Seen tracking |
| sendBeacon | https://developer.mozilla.org/en-US/docs/Web/API/Navigator/sendBeacon | Reliable flush on exit |
| Web Share | https://developer.mozilla.org/en-US/docs/Web/API/Web_Share_API | Share button |
| History API | https://developer.mozilla.org/en-US/docs/Web/API/History_API | Back-button handling |
| Icons | https://lucide.dev/icons/ | Icon set |
| Perf budgets | https://web.dev/articles/performance-budgets-101 | LCP/CLS targets |

Reddit's own behaviour docs (vote/karma semantics): https://support.reddithelp.com/hc/en-us/articles/204511829-What-is-karma

---

## 4. SCREENS AND COMPONENTS (EXACT SPEC)

All widths below assume a 360px viewport; layouts are fluid (use `%`, `flex`, `min()`), never fixed widths. Page side padding is `14px`.

### 4.0 Routing model
One page, `/community/` (PHP renders the shell and embeds the first feed page as JSON in `<script type="application/json" id="boot">`). Client-side routes use the History API with these URLs (all served by the same PHP file via a rewrite):

| URL | View | Chrome |
|---|---|---|
| `/community/` | Feed (For You / Following / circle tabs) | header + strip + app bottom nav |
| `/community/r/{slug}` | Circle page | header + circle hero + app bottom nav |
| `/community/p/{id}` | Post detail | full-screen (covers bottom nav) |
| `/community/u/{handle}` | Profile | header + app bottom nav |
| `/community/search` | Search | full-screen |
| `/community/inbox` | Notifications | header + app bottom nav |
| `/community/circles` | Circle directory | header + app bottom nav |

**Overlays** (bottom sheets, composer, lightbox) push a history entry so the Android back button closes them. See 5.1.

### 4.1 AppHeader (compact, auto-hiding)
```
┌──────────────────────────────────────────┐ 52px (+ safe-top)
│ [<]  Community        [search] [bell•] [+ Post] │
└──────────────────────────────────────────┘
```
- `position:sticky; top:0; z-index:var(--z-hdr); height:calc(var(--hdr-h) + var(--safe-t)); padding:var(--safe-t) 10px 0 6px; background:rgba(5,17,11,.96); backdrop-filter:blur(8px); border-bottom:1px solid var(--line); display:flex; align-items:center; gap:4px`.
- Back button: 40x40, `arrow-left`, goes to the app dashboard on the feed view, otherwise `history.back()`.
- Title: `flex:1; min-width:0; font:700 17px/22px var(--font); white-space:nowrap; overflow:hidden; text-overflow:ellipsis`. Title text per view: Community / `r/Maize` / Post / `@handle` / Notifications.
- Search: 40x40 `search` icon, background `--surface-2`, radius 999.
- Bell: 40x40; unread badge = 8px `--accent` dot (or count pill if > 0 and <= 9, `9+` above) at top-right; hidden when 0.
- **+ Post**: height 36, padding `0 14px`, radius 999, background `--accent`, colour `--accent-ink`, 14px/700, leading `plus` icon 16px. At viewport width <= 340px it becomes a 40x40 icon-only circle.
- The language selector and "Free Trial" chip that previously sat above the community are **removed from this screen**. Language and data-saver live in the Me sheet (4.4).
- **Auto-hide:** on scroll down > 24px, header and circle strip translate up out of view (`transform:translateY(-100%)`, 200ms `--ease`); on any scroll up > 8px they return. Never hide while a sheet is open or the user is within 80px of the top.

### 4.2 CircleStrip
```
┌──────────────────────────────────────────┐ 44px
│ (For You) (Following) Maize  Dairy  Poul… →│  horizontal scroll, right edge fades
└──────────────────────────────────────────┘
```
- Container: `position:sticky; top:calc(var(--hdr-h) + var(--safe-t)); height:44px; display:flex; flex-wrap:nowrap; align-items:center; gap:8px; padding:0 14px; overflow-x:auto; overflow-y:hidden; scrollbar-width:none; -webkit-overflow-scrolling:touch; scroll-snap-type:x proximity; background:var(--bg); mask-image:linear-gradient(90deg,#000 92%,transparent)`; `::-webkit-scrollbar{display:none}`.
- Pill: `flex:0 0 auto; height:32px; padding:0 14px; border-radius:999px; font:600 13px/32px var(--font); white-space:nowrap; background:var(--surface-2); color:var(--text-2); border:1px solid var(--line)`; hit area extended to 44px.
- Active pill: `background:var(--accent); color:var(--accent-ink); font-weight:700; border-color:transparent`. On activation call `scrollIntoView({inline:'center',behavior:'smooth'})`.
- Order: `For You`, `Following`, then the user's joined circles (alphabetical), then remaining circles, last pill `All circles` (chevron-right) which routes to `/community/circles`.
- Pill labels are plain circle names ("Maize"); the `r/` prefix appears on cards and circle pages.
- **Must never wrap, stack, clip text, or be inside an `overflow:hidden` ancestor with a fixed height smaller than 44px** (this was defect D1).
- Switching pill: swap feed contents without a full reload; show skeletons immediately; cache each tab's last page in memory for instant return; restore scroll per tab.

### 4.3 FeedToolbar (composer trigger + sort)
```
┌──────────────────────────────────────────┐ 48px
│ (JK) [ camera  Ask or share a farm photo… ] [Best ▾] │
└──────────────────────────────────────────┘
```
- Row: `display:flex; align-items:center; gap:8px; padding:6px 14px; height:48px`.
- Left avatar 32px (the user's initials avatar). Tap opens the **Me sheet** (4.4).
- Fake input: `flex:1; height:38px; border-radius:10px; background:#0D281D; border:1px solid var(--line-accent); padding:0 12px; display:flex; align-items:center; gap:8px; color:var(--text-3); font:400 14px/20px var(--font)`; `camera` icon 18px + text `Ask or share a farm photo…` (1 line, ellipsis). Tap opens the Composer (4.9).
- Sort button: `height:38px; padding:0 10px; radius:10px; background:var(--surface-2); 13px/600`; label `Best ▾` / `New ▾` / `Top ▾`; opens a small bottom sheet with 3 radio rows: **Best** (engine), **New** (fresh farmer posts first), **Top** (by score; secondary choices Today / Week / Month / All time).

### 4.4 Me sheet (bottom sheet)
Rows (each 52px): My profile, Saved posts (Playbook), My circles, Language (English / Kiswahili), Data saver (toggle), Community rules, Help. Header row shows avatar 56, display name, `@handle` (or "Choose your handle" button if none).

### 4.5 PostCard
The card is one component with variants chosen by data: `guide` (image, official), `farmer-photo`, `farmer-text` (no image), `alert`, `market`. Skeleton variant has identical dimensions.

```
┌──────────────────────────────────────────┐ padding 12px 14px
│ r/Dairy · @Vayuma_VC [badge] · Field Guide      [⋯] │ meta row (min-height 24)
│ [Guide]  Nakuru                                      │ chip row (omit if no flair/county)
│ Why your cow's milk drops after calving: 4 fixes     │ title 16/22, 2 lines
│ Feed 2 kg of dairy meal per extra 2 litres of milk…  │ body 14/20, 3 lines, "…more"
│ ┌──────────────────────────────────────────────┐   │
│ │                16:10 image                    │   │
│ │ [Source: ILRI · CC BY]                        │   │
│ └──────────────────────────────────────────────┘   │
│ [▲ 12 | ▼]  [comment 4]            [bookmark][share]│ action bar 44px
└──────────────────────────────────────────┘ border-bottom 1px var(--line)
```
**Container:** `background:var(--surface); padding:12px 14px 4px; border-bottom:1px solid var(--line); content-visibility:auto; contain-intrinsic-size:auto 420px`. Tapping anywhere on the card except buttons/links opens post detail (`/community/p/{id}`).

**Meta row:** `display:flex; align-items:center; gap:6px; font:500 12px/16px var(--font); color:var(--text-3)`.
- `r/Dairy` = link to circle, `color:var(--mint); font-weight:700`.
- `@handle` = link to profile, `color:var(--text-2)`; VC badge after it for official accounts.
- Time: relative (`just now`, `12m`, `3h`, `2d`, then `12 Mar`) for farmer posts; the literal text `Field Guide` for `vc_guide`; `Alert` for alerts; `Prices` for market.
- Right: **Follow** text button (`color:var(--accent); font:700 12px`) only on farmer posts by non-followed authors; then `more-horizontal` icon button (40x40) opening the Post menu sheet (4.7).
- Recap badge (from the recycle engine): chip `refresh-cw` + `Seasonal recap`.

**Chip row:** flair chip (2.2) + county chip (`map-pin` 12px + county name, colour `--text-3`). Omit the row if neither exists.

**Title:** `font:650 16px/22px var(--font); color:var(--text); margin:6px 0 4px; display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden`.

**Body preview:** `font:400 14px/20px var(--font); color:var(--text-2); -webkit-line-clamp:3`. If the body is longer than 3 lines, append an inline `…more` (colour `--mint`) that expands in place without navigation (sets `-webkit-line-clamp:unset`). Preserve line breaks. Render `- ` lines as a real bulleted list in expanded mode.

**Image frame:** `position:relative; width:100%; aspect-ratio:16/10; margin:8px 0; border-radius:12px; overflow:hidden; background:<image_color or var(--surface-2)>`; `<img loading="lazy" decoding="async" width="640" height="400" alt="{title}" style="width:100%;height:100%;object-fit:cover">`; the first image on the page uses `loading="eager" fetchpriority="high"`. Use `srcset` only if two sizes exist. In **Data saver** mode the image is not loaded; show a `--surface-2` block with `image` icon and the text `Tap to load photo (about 50 KB)`.
- Attribution pill: `position:absolute; left:8px; bottom:8px; max-width:calc(100% - 16px); padding:3px 8px; border-radius:6px; background:rgba(5,17,11,.78); color:#A7F3D0; font:500 10px/14px var(--font); overflow:hidden; text-overflow:ellipsis; white-space:nowrap`. Text from `source.name` or `image.credit` (e.g. `Source: ILRI · CC BY`, `Photo: Nakuru farmer`). Tap opens the credit/licence sheet (name, licence, original link).
- Tap on the image (not the pill) opens the Lightbox (4.10).

**Action bar:** `display:flex; align-items:center; gap:8px; height:44px; margin-top:2px`.
- *VoteControl* (4.6) | *Comment pill*: `height:36px; padding:0 12px; radius:999px; background:var(--surface-2); gap:6px; 13px/600`; `message-square` icon + count (hide the number when 0; show `Comment`). Opens post detail scrolled to comments.
- Right group (`margin-left:auto`): Save (`bookmark`, becomes `bookmark-check` filled `--accent` when saved) and Share (`share-2`), each 40x40 icon-only.
- Counts abbreviate: 999, 1.2k, 12k.

### 4.6 VoteControl
- Pill: `display:inline-flex; align-items:center; height:36px; border-radius:999px; background:var(--surface-2)`; `[up button 40w] [score] [down button 40w]`, score min-width 28px, centred, `13px/700`; the score shows the net score, or the word `Vote` when the net score is 0.
- States: neutral (`--text-3`), upvoted (`--up`, up arrow filled, pill background `rgba(16,185,129,.14)`), downvoted (`--down`, down arrow filled, pill background `rgba(248,113,113,.14)`).
- Interaction: tap toggles (tap active vote again = remove). **Optimistic**: update UI instantly, send `POST vote.php`, on failure revert and show toast `Couldn't save your vote`. Offline: queue (5.4). 120ms scale pulse (`transform:scale(1.15)`) on the arrow.
- Requires a handle: if none, open the Handle sheet first, then apply the vote after setup.
- Same component (smaller, 32px) is used on comments.

### 4.7 Post menu (bottom sheet from the card's `⋯`)
Rows (52px): Save/Unsave, Share, Copy link, Follow @handle / Unfollow, Mute r/{circle}, Hide this post (adds to hidden set, toast with Undo), Report (opens reason list), Block @handle (farmer posts only), Ask Vayuma AI about this (opens the existing AI assistant with the post title + body as context). Destructive items (Report, Block) use `--down`. Own posts show Delete instead of Report/Block.

### 4.8 Handle sheet (onboarding; bottom sheet)
Trigger: auto-opens once, 1.5s after first entry when `handle IS NULL` (the feed is already visible behind the scrim); has a `Not now` link. Dismissals up to 3; afterwards only opens when a write action is attempted (post, comment, vote, follow).
Content, top to bottom:
1. Drag handle, title `Choose your community name` (18/700), subtitle `Other farmers will see this. You can change it once.`
2. Handle input: prefix `@`, 48px high, auto-suggested from first name + county (e.g. `kenneth_nakuru`) or `farmer_{4 digits}` if unknown. Rules: lowercase `a-z0-9_`, 3-20 chars, must start with a letter, no consecutive `__`, not in the reserved list (10.6). Debounced (350ms) live check `GET check_handle.php?h=`; show `check` + `Available` (--up), or reason text (--down). Disable Save until valid and available.
3. County selector: native `<select>` of the 47 counties (optional but used for the feed).
4. `What do you farm?` multi-select pills (circles 2.1), minimum 1, suggest from the farm profile already in Vayuma if available.
5. Primary button `Join the community` (full width, 48px, `--accent`). On success: create/update profile, auto-follow @Vayuma_VC, join selected circles, dismiss sheet, re-fetch the For You feed, toast `Welcome, @handle`.
6. **Registered usernames are joinable (2026-12-13).** A community username that is already registered can be joined with: the user's own row is adopted (rejoin), and a registered name not linked to any account (`user_id` NULL/0) is claimed by the joining user and linked to them. Official accounts (`is_official=1`, incl. @Vayuma_VC) can never be claimed. `check_handle` reports these as available (with a "join with it" hint); only names genuinely owned by another account answer `Already taken`.
Keyboard: the sheet uses `visualViewport` to stay above the on-screen keyboard (`max-height: calc(var(--vvh) * .92)`).

### 4.9 Composer — "Image + Tweet" (full-screen view, not a small modal)
```
┌──────────────────────────────────────────┐
│ [x]   New post                  [Post]   │ 52px; Post disabled until valid
├──────────────────────────────────────────┤
│ What's happening on your farm?           │
│ [ hero text box, 0-1500 chars, 4 rows ]  │ tweet-first: any text OR any photo
│ [ camera ] [ gallery ] paste / drop here  │ photo optional; preview 16:10 with x
│ [ upload progress bar ]                  │ XHR progress, every post (text too)
│ Circle  (Maize)(Dairy)(Poultry)(Pests)…→ │ required, single select
│ [+ Add a title or flair (optional)]      │ toggle reveals title + flair pills
│ County  [Uasin Gishu ▾] (defaults to profile) │
└──────────────────────────────────────────┘
```
- **Image + Tweet:** the title is optional and auto-derived from the first line/sentence of the text (first 120 chars, stripped from the body; `Photo update` for image-only posts). Any non-empty text OR any photo is valid — `Rain finally!` publishes. The old 10-180 title gate is gone (2026-12-12).
- Photo is **optional** for farmers (a text question is valid; the card renders as `farmer-text`). Attach by tap (camera/gallery), **paste (Ctrl+V)**, or **drag & drop** onto the composer.
- Camera: `<input type="file" accept="image/*" capture="environment">`; gallery: same without `capture`.
- **Client compression (mandatory):** read with `createImageBitmap` (fallback `Image`), draw to canvas (long edge <= 1000px), `canvas.toBlob(cb,'image/webp',0.78)`; if WebP is unsupported use `image/jpeg` 0.75. Re-encoding strips EXIF/GPS. Show compressed size next to the preview.
- Upload via `multipart/form-data` with an `XMLHttpRequest` progress bar (fetch has no upload progress), visible for text-only posts too. On failure keep the draft and show `Retry`.
- **Draft autosave** to `localStorage` every 2s; restore on reopen; clear on success.
- Safety hint under Details when text matches chemical/medicine words: `Always read the label. Use only products registered by PCPB. Wear protective gear.`
- Link/phone guard: new accounts (< 3 days) cannot post URLs or phone numbers; inline message `For safety, links and phone numbers unlock after 3 days.` Always show a one-line reminder on market-flair posts: `Never send money before you see the produce.`
- On success: close, prepend the new card to the user's For You and Following tabs with a `Just now` time and `Posting…` state until the server confirms; deep-link nothing (stay on the feed).

### 4.10 Lightbox
Full-screen `--z-lightbox`, background `#000`, `<img>` `object-fit:contain`. Gestures (Pointer Events): pinch to zoom 1x-4x, double-tap toggles 1x/2.5x, drag to pan when zoomed, swipe down (scale = 1) to dismiss, tap `x` (44x44, top-left, below safe-top). Caption bar at bottom: title + credit line. Push a history entry (back closes).

### 4.11 Post detail view
```
┌──────────────────────────────────────────┐
│ [<]  r/Dairy                       [⋯]  │ header (full-screen route)
├──────────────────────────────────────────┤
│ meta row, flair chips                    │
│ Title (18/26, no clamp)                  │
│ Full body (14/22)                        │
│ Image (16:10 or original aspect up to 4:5) │
│ Source / credit rows (12px, linked)      │
│ action bar (vote, comment count, save, share) │
│ ── Comments (4)            Sort: Best ▾ ── │
│ comment tree …                           │
│ [Ask Vayuma AI about this post] (outlined button) │
├──────────────────────────────────────────┤
│ [ Add a comment…                  ] [send] │ sticky bottom bar, safe-bottom aware
└──────────────────────────────────────────┘
```
- Source row (guides only): `Adapted from {source.name}, {year}. Licence: {licence}.` with link `Read the original` (opens in a new tab, `rel="noopener noreferrer"`).
- Risk-tier B posts append an always-visible info box: `Check the product label and use only PCPB-registered products. When unsure, ask your county extension officer.`
- Sticky comment bar: `position:fixed; left:0; right:0; bottom:0; padding:8px 12px calc(8px + var(--safe-b)); background:var(--surface); border-top:1px solid var(--line)`; input 40px min, grows to 4 lines; send button 40x40 `--accent`. The view's scroll container gets `padding-bottom: calc(72px + var(--safe-b))`.
- The post detail covers the app bottom nav (`position:fixed; inset:0; z-index:var(--z-full)`), so no overlap is possible.
- Opening animation: 200ms slide-from-right; closing returns to the feed with **exact scroll restoration** (5.2).

### 4.12 Integration with the existing app chrome (fixes defect D4)
- **Bottom nav:** do not restyle it. Measure it once and on resize: `const nav=document.querySelector('<REAL_NAV_SELECTOR>'); new ResizeObserver(()=>document.documentElement.style.setProperty('--bottom-nav-h', nav.offsetHeight+'px')).observe(nav)`. Replace `<REAL_NAV_SELECTOR>` with what Phase 0 finds. The community scroll area uses `padding-bottom: calc(var(--nav-h) + var(--safe-b) + 24px)`. Remove the old hard-coded `110px`.
- **Layer-stack contract (2026-12-13):** the shared dock is `position:fixed; z-index:1200` (`html body .m-nav`, brand-system.css). Every community overlay token must sit **above** it — `--z-hdr:1240 … --z-toast:1290` (community.css). Buttons and sheets below the dock's z-index get covered ("hidden behind the bottom navigation panel"). Regression-pinned in `tests/value_chain_community.test.cjs` ("community layer stack floats above the shared bottom dock").
- **Floating Vayuma AI shield button:** **hide it on every `/community` view** (add `body.community-route .vayuma-fab{display:none}`). Access to the assistant is provided inside the Post menu and the post detail page (`Ask Vayuma AI about this post`). This removes the overlap permanently instead of nudging it.
- Toasts appear above the bottom nav: `bottom: calc(var(--nav-h) + var(--safe-b) + 12px)`.

### 4.13 CommentTree and CommentItem
```
│ [avatar20] @wanjiku_dairy · 2h · Nyeri        │
│ │ Body text 14/20 …                            │
│ │ [▲ 3 ▼] [Reply] [⋯]                          │
│ │ ┌ [avatar20] @mutua_ke · 1h                  │
│ │ │ Reply text …                               │
```
- Indent: 12px per level, a 2px left guide line `rgba(52,211,153,.18)` per level (tap the line to collapse the thread; collapsed shows `@handle · {n} replies hidden`). Maximum visual depth 4; deeper replies show `Continue this thread` which opens a focused sub-thread view.
- Sort: Best (score desc, then oldest), New, Top. Default Best.
- Load: the first 20 top-level comments with up to 2 replies each; `View {n} more replies` and `Load more comments` buttons (not infinite scroll in comments).
- Official @Vayuma_VC or post author comments get an `Author` or VC-badge tag.
- Body max 1000 chars. Deleted comments render `[deleted]` and keep children.

### 4.14 Circle directory and Circle page
- Directory: single column list, row height 72: 40px coloured circle icon (circle accent at 18% alpha with initials), name, one-line description, member count, `Join`/`Joined` pill button (36px).
- Circle page header block (below app header): 64px icon, `r/Maize`, `{members} members`, Join/Joined button, expandable `About & rules` (3-5 rules, see 10.5). Then the same SortRow and PostCard feed in circle mode. If the circle has no farmer posts yet the first item is an invite card `Be the first to share from your shamba in r/Maize` with `+ Post` button, and field-guide posts still fill the feed beneath.

### 4.15 Profile view
Header: avatar 56, display name, `@handle` (+ badge), county, bio (160 chars), stats row (`Posts`, `Comments`, `Karma`, `Followers`, `Following`), buttons: `Follow`/`Following` or `Edit profile`. Tabs: Posts, Comments, (own only) Saved. Posts tab uses PostCard. Edit profile: display name, bio, county, circles.

### 4.16 Notifications (inbox)
List rows 64px: avatar, text (`@mutua replied to your post "Yellow leaves…"`), relative time, unread rows have a 3px left accent bar and `--surface-2` background. Tap navigates to the post/comment and marks read. Header action `Mark all read`. Types: reply to post, reply to comment, new follower, post removed by moderators (with reason), upvote milestones (10/50/100 on your post). Poll every 60s while the tab is visible (`GET bootstrap.php?unread=1`, 1 small query); no websockets in v1.

### 4.17 Search
Full-screen view. Input auto-focused, 48px, `search` icon, clear `x`. Under the input: recent searches (local, 8 max), then trending circles. Results tabs: Posts | Circles | People. Debounce 250ms, minimum 2 chars. Posts are matched with `search_text LIKE ?` on lowercased tokens (every token must match), restricted by `status='published'`, ordered by `quality_score DESC, score DESC`, 20 per page. Empty result: `No matches for "{q}". Try a simpler word, or ask the community.` with an `Ask in Community` button (opens Composer prefilled).

### 4.18 System components
- **Skeleton card:** same box model as PostCard; shimmer = linear-gradient sweep 1.2s, disabled under reduced motion.
- **Toast:** max one at a time, 3s, radius 12, background `--surface-3`, optional action text button (Undo/Retry).
- **Offline banner:** below header when `navigator.onLine===false`: `You're offline. Showing saved posts.` with `wifi-off` icon.
- **Error card:** `Couldn't load posts` + `Try again` button (no blank screens).
- **End of feed:** never a dead end; after the pool is exhausted the engine serves recaps (7.5).
- **Pull-to-refresh:** at scrollTop 0, pull > 70px shows `refresh-cw` spinner and refetches page 1 (new session seed; does not clear seen history).
- **Follow button:** text button on cards; outlined pill (`Follow`/`Following`, 32px) on profile and circle pages. Optimistic.

### 4.19 Language
UI strings come from `assets/i18n/en.json` and `sw.json` (Appendix B has the keys). Default from the app's existing language setting. Posts remain in English with natural Swahili farming terms in v1.

---

## 5. INTERACTION CONTRACTS

### 5.1 History and back-button contract (critical on Android PWAs)
- Every overlay (sheet, composer, lightbox, search) calls `history.pushState({overlay:id},'')` on open and closes on `popstate`. Closing via UI calls `history.back()`.
- Route changes use `pushState`; feed-to-detail and detail-to-feed must be symmetric.
- Never trap the user: from the feed root, the back button leaves to the dashboard.

### 5.2 Scroll and state restoration
- Keep each feed tab's rendered items + `scrollTop` in memory; when returning from detail, re-render from memory and set `scrollTop` before first paint.
- Persist the last page of the For You feed to IndexedDB (`feed:foryou`, 15 posts) so next open paints cached cards instantly, then revalidate in the background (replace only if the first 3 ids changed; never yank the list while the user is scrolling).
- Keep at most 60 cards in the DOM: when more than 60 exist, replace cards that are > 3 viewports above the viewport with fixed-height spacer elements (store measured heights).

### 5.3 Infinite scroll
Sentinel `<div>` 600px before the bottom observed by IntersectionObserver (`rootMargin:'600px'`). One in-flight request at a time. On error, show the inline retry card and stop auto-loading until tapped.

### 5.4 Optimistic writes and offline queue
Votes, saves, follows, comments and posts update the UI first. If the request fails because the network is down, push `{id, endpoint, body, ts}` to an IndexedDB `outbox`; flush on `online` and via Background Sync (`sync` event tag `community-outbox`) where supported. Show a small `Waiting for network` marker on queued items. Server endpoints must be idempotent (vote sets an absolute value; comments carry a client `request_id` that the server de-duplicates).

### 5.5 Seen tracking (zero-repeat)
Do **not** mark posts seen when fetched. Attach one `IntersectionObserver` (`threshold:.65`) to cards; when a card has stayed >= 65% visible for >= 1.2s, add its id to a `Set`. Flush the set every 4s, on `visibilitychange:hidden` and on `pagehide` using `navigator.sendBeacon('/api/community/mark_seen.php', blob)` (JSON, include CSRF token in the body since beacons cannot set headers). Also keep a session-level `Set` of all rendered ids so an in-session refetch never renders a duplicate.

### 5.6 Share
`navigator.share({title, text:'{title} on Vayuma', url})`; fallback `https://wa.me/?text=` + encoded text and URL. URL is `https://{host}/community/p/{id}`. Public post URLs render read-only previews with Open Graph tags (title, first 120 chars, image) for logged-out visitors, and a `Join Vayuma` button.

---

## 6. DATA MODEL (TiDB AND MySQL/MariaDB COMPATIBLE)

Rules: InnoDB, `utf8mb4`, **no FOREIGN KEY constraints** (TiDB compatibility; enforce relationships in code and with the orphan-check script in Section 13), **no FULLTEXT index** (not available on TiDB; use `search_text` + `LIKE`), no stored procedures/triggers. Split DDL into one change per `ALTER` statement. Match `<USERS_ID_TYPE>` to the real `users.id` type found in Phase 0.

Why a separate profile table: the old plan inserted a fake row as `users.id = 1` and used `ON DUPLICATE KEY UPDATE`, which would have **overwritten your real user #1**. Community identity is now a separate entity; the official account is a profile with no login.

```sql
-- migrations/community/001_core.sql  (idempotent)

CREATE TABLE IF NOT EXISTS community_profiles (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id <USERS_ID_TYPE> NULL,                    -- NULL for the official @Vayuma_VC profile
  handle VARCHAR(20) NULL,                         -- as displayed
  handle_lc VARCHAR(20) NULL,                      -- lowercase, uniqueness key
  display_name VARCHAR(60) NOT NULL DEFAULT '',
  bio VARCHAR(160) NOT NULL DEFAULT '',
  county VARCHAR(48) NULL,
  is_official TINYINT(1) NOT NULL DEFAULT 0,
  is_banned TINYINT(1) NOT NULL DEFAULT 0,
  handle_changes TINYINT UNSIGNED NOT NULL DEFAULT 0,
  handle_dismissals TINYINT UNSIGNED NOT NULL DEFAULT 0,
  data_saver TINYINT(1) NOT NULL DEFAULT 0,
  lang CHAR(2) NOT NULL DEFAULT 'en',
  post_karma INT NOT NULL DEFAULT 0,
  comment_karma INT NOT NULL DEFAULT 0,
  followers_count INT UNSIGNED NOT NULL DEFAULT 0,
  following_count INT UNSIGNED NOT NULL DEFAULT 0,
  onboarded_at TIMESTAMP NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_user (user_id),
  UNIQUE KEY uq_handle (handle_lc)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circles (
  slug VARCHAR(32) NOT NULL PRIMARY KEY,
  name VARCHAR(48) NOT NULL,
  description VARCHAR(160) NOT NULL DEFAULT '',
  accent CHAR(7) NOT NULL DEFAULT '#34D399',
  rules_json TEXT NULL,
  member_count INT UNSIGNED NOT NULL DEFAULT 0,
  sort_order SMALLINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_circle_members (
  profile_id BIGINT UNSIGNED NOT NULL,
  circle_slug VARCHAR(32) NOT NULL,
  muted TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, circle_slug),
  KEY idx_circle (circle_slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_posts (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  author_id BIGINT UNSIGNED NOT NULL,              -- community_profiles.id
  post_type ENUM('vc_guide','vc_alert','vc_market','farmer_live') NOT NULL DEFAULT 'vc_guide',
  circle_slug VARCHAR(32) NOT NULL,
  flair ENUM('question','guide','alert','success','market','tip') NOT NULL DEFAULT 'guide',
  county_tag VARCHAR(48) NULL,                     -- NULL or 'All Kenya' = national
  title VARCHAR(220) NOT NULL,
  body TEXT NOT NULL,
  search_text VARCHAR(1200) NOT NULL DEFAULT '',   -- lowercased title + first 900 chars of body + tags
  image_url VARCHAR(512) NULL,                     -- NULL allowed for farmer text posts only
  image_w SMALLINT UNSIGNED NULL,
  image_h SMALLINT UNSIGNED NULL,
  image_color CHAR(7) NULL,                        -- dominant colour for placeholder
  image_kind ENUM('photo','card') NULL,
  image_credit VARCHAR(160) NULL,                  -- 'Photo: Jane Doe / ILRI, CC BY 2.0'
  image_license VARCHAR(40) NULL,
  source_name VARCHAR(120) NULL,                   -- 'ILRI'
  source_title VARCHAR(220) NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,                 -- 'CC BY 4.0'
  source_year SMALLINT UNSIGNED NULL,
  content_hash CHAR(40) NULL,                      -- sha1(normalized title+body); dedupe
  seed_key VARCHAR(64) NULL,                       -- idempotency key from the pipeline
  risk_tier CHAR(1) NOT NULL DEFAULT 'A',          -- A safe, B has doses/chemicals/drugs, C health claims (never auto-publish)
  quality_score FLOAT NOT NULL DEFAULT 0.5,        -- 0..1 from QA, never displayed
  shuffle_bucket TINYINT UNSIGNED NOT NULL DEFAULT 0, -- 0..63, random at insert
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,                    -- upvotes - downvotes
  comment_count INT NOT NULL DEFAULT 0,
  report_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  status ENUM('published','pending_review','hidden','removed') NOT NULL DEFAULT 'pending_review',
  valid_until DATE NULL,                           -- alerts/market cards expire
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_hash (content_hash),
  UNIQUE KEY uq_seed (seed_key),
  KEY idx_pool (post_type, circle_slug, status, shuffle_bucket, id),
  KEY idx_pool_county (post_type, county_tag, status, shuffle_bucket, id),
  KEY idx_fresh (post_type, status, created_at),
  KEY idx_circle_new (circle_slug, status, id),
  KEY idx_top (status, score, quality_score, id),
  KEY idx_author (author_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_post_views (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  viewed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recycle (profile_id, viewed_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_votes (
  profile_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  vote TINYINT NOT NULL,                           -- 1 or -1 (row deleted when cleared)
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, target_type, target_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_bookmarks (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (profile_id, post_id),
  KEY idx_recent (profile_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_follows (
  follower_id BIGINT UNSIGNED NOT NULL,
  following_id BIGINT UNSIGNED NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (follower_id, following_id),
  KEY idx_following (following_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_comments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  post_id BIGINT UNSIGNED NOT NULL,
  author_id BIGINT UNSIGNED NOT NULL,
  parent_id BIGINT UNSIGNED NULL,
  depth TINYINT UNSIGNED NOT NULL DEFAULT 0,
  body VARCHAR(1000) NOT NULL,
  upvotes INT NOT NULL DEFAULT 0,
  downvotes INT NOT NULL DEFAULT 0,
  score INT NOT NULL DEFAULT 0,
  reply_count INT NOT NULL DEFAULT 0,
  request_id CHAR(26) NULL,                        -- client idempotency key
  status ENUM('published','hidden','removed','deleted') NOT NULL DEFAULT 'published',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_req (author_id, request_id),
  KEY idx_post (post_id, parent_id, id),
  KEY idx_post_top (post_id, score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_notifications (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  profile_id BIGINT UNSIGNED NOT NULL,
  type ENUM('reply_post','reply_comment','follow','milestone','mod_action') NOT NULL,
  actor_id BIGINT UNSIGNED NULL,
  post_id BIGINT UNSIGNED NULL,
  comment_id BIGINT UNSIGNED NULL,
  meta VARCHAR(255) NULL,
  is_read TINYINT(1) NOT NULL DEFAULT 0,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_inbox (profile_id, is_read, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_reports (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  reporter_id BIGINT UNSIGNED NOT NULL,
  target_type ENUM('post','comment','profile') NOT NULL,
  target_id BIGINT UNSIGNED NOT NULL,
  reason ENUM('spam','scam','harmful_advice','abuse','wrong_info','other') NOT NULL,
  note VARCHAR(255) NULL,
  status ENUM('open','actioned','dismissed') NOT NULL DEFAULT 'open',
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_once (reporter_id, target_type, target_id),
  KEY idx_open (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS community_blocks (
  blocker_id BIGINT UNSIGNED NOT NULL,
  blocked_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (blocker_id, blocked_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_hidden_posts (
  profile_id BIGINT UNSIGNED NOT NULL,
  post_id BIGINT UNSIGNED NOT NULL,
  PRIMARY KEY (profile_id, post_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_rate (
  profile_id BIGINT UNSIGNED NOT NULL,
  action VARCHAR(24) NOT NULL,
  window_start INT UNSIGNED NOT NULL,              -- unix time floored to the window
  n SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (profile_id, action, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_seed_log (   -- provenance + idempotency for the content pipeline
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  seed_key VARCHAR(64) NOT NULL,
  source_url VARCHAR(512) NULL,
  source_license VARCHAR(40) NULL,
  outcome ENUM('published','pending_review','rejected') NOT NULL,
  reject_reason VARCHAR(120) NULL,
  post_id BIGINT UNSIGNED NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_seed (seed_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
```

**Seed data (migration 002):** insert the 15 circles from Section 2.1 (with 3-5 plain-language rules each, Section 10.5) and the official profile:
```sql
INSERT INTO community_profiles (user_id, handle, handle_lc, display_name, bio, county, is_official, onboarded_at)
SELECT NULL,'Vayuma_VC','vayuma_vc','Vayuma Agronomist',
 'Practical Kenyan farming guides adapted from open research by KALRO, ILRI, CIMMYT and icipe. Always check your county extension officer for local advice.',
 'Nairobi',1,NOW()
WHERE NOT EXISTS (SELECT 1 FROM community_profiles WHERE handle_lc='vayuma_vc');
```
Cache the official profile id in app config (`VC_PROFILE_ID`) by looking up `handle_lc='vayuma_vc'`; never hard-code `1`.

**Counters:** update `upvotes/downvotes/score` in the same transaction as the vote row change, using the delta between the old and new vote. TiDB IDs are not contiguous: never rely on `id` gaps or `COUNT = MAX(id)`.

---

## 7. THE FEED ENGINE (`lib/community/Feed.php`, `GET /api/community/feed.php`)

Goals: (1) no farmer sees the same post twice until the pool is exhausted, (2) fresh farmer posts surface immediately, (3) different farmers get different orders, (4) feed assembly costs <= 3 DB round trips with **index range scans only** (no `ORDER BY RAND()`, no per-request sort of 50,000 rows, no `CRC32()` over the whole table).

### 7.1 Inputs
`tab` (`foryou` | `following` | `circle`), `circle` (slug), `sort` (`best` | `new` | `top`), `range` (`day|week|month|all`, for top), `cursor` (opaque), `limit` (default 15, max 20).

### 7.2 Pool mechanics (the zero-repeat trick)
- Every seeded post gets a random `shuffle_bucket` 0-63 at insert, and the seeding script inserts rows in **globally shuffled order**, so within a bucket ascending `id` order is random with respect to topic and quality.
- Each profile has a deterministic start bucket `b0 = crc32(profile_id) % 64` and walks buckets `b0, b0+1, ...` (mod 64). Different farmers start in different buckets and therefore see different sequences.
- A per-circle cursor `{b, a}` means: bucket `b`, last served id `a`. Next page query: `shuffle_bucket = b AND id > a`.
- The `NOT EXISTS (post_views)` filter guarantees no repeats across sessions even if cursors reset.

### 7.3 For You page assembly (limit 15)
1. **Snapshot** (cached in the PHP session for 5 minutes, else 1 query): profile (county), joined circles with `muted`, followed ids, blocked ids.
2. **Slot plan**
   - `A` = up to 1 active official alert/market card unseen (`post_type IN ('vc_alert','vc_market')`, `valid_until >= CURDATE()`), only on page 1, shown at position 1, label `Today`.
   - `F` = up to 3 fresh farmer posts: `post_type='farmer_live'`, `status='published'`, `created_at >= NOW() - INTERVAL 72 HOUR`, unseen, not hidden/blocked, not in muted circles; order: authors the user follows first, then `created_at DESC`.
   - `D` = 1 discovery post from a circle the user has not joined: `quality_score >= 0.85`, unseen, same bucket walk.
   - `P` = remaining slots (`15 - A - F - D`) from the **VC pool**.
3. **Allocate P across circles** with largest-remainder rounding. Weights: joined and unmuted circle = 4, any other unmuted circle = 1; muted = 0; cap 4 posts per circle per page. Reserve 2 of the P slots for county matches (`county_tag = user.county`) when the profile has a county.
4. **One UNION ALL query** returns everything, each branch tagged with `src` (`A|F|D|P|C`) and `LIMIT quota+2`:
```sql
(SELECT 'P' AS src, p.*, <hydrate cols> FROM community_posts p
   <LEFT JOINs: community_profiles a ON a.id=p.author_id,
                community_votes v ON v.profile_id=:pid AND v.target_type='post' AND v.target_id=p.id,
                community_bookmarks bm ON bm.profile_id=:pid AND bm.post_id=p.id,
                community_follows f ON f.follower_id=:pid AND f.following_id=p.author_id>
 WHERE p.post_type='vc_guide' AND p.circle_slug=:c1 AND p.status='published'
   AND p.shuffle_bucket=:b1 AND p.id>:a1
   AND NOT EXISTS (SELECT 1 FROM community_post_views x WHERE x.profile_id=:pid AND x.post_id=p.id)
   AND NOT EXISTS (SELECT 1 FROM community_hidden_posts h WHERE h.profile_id=:pid AND h.post_id=p.id)
 ORDER BY p.id LIMIT :q1plus2)
UNION ALL
(... same for the next bucket (b1+1) % 64, id > 0 ...)   -- overflow if the current bucket runs dry
UNION ALL (... other circles ...)
UNION ALL (... F branch ...) UNION ALL (... A branch ...) UNION ALL (... D branch ...);
```
   Fetch each branch's author, my vote, saved flag and follow flag in the same statement (hydration joins above) so no second round trip is needed.
5. **Assemble in PHP:** take quota rows per circle (current bucket first, overflow second); if the total is short, fill from the extra rows by weight; if still short, run the recycle query (7.5) once.
6. **Order the page:** `A` first, then `F` rows, then P rows interleaved so **no two consecutive posts share a circle**, with `D` inserted at position 9. Stable order (do not reshuffle on the client).
7. **Cursor out:** `{"v":1,"c":{"maize":{"b":12,"a":9120},...},"fa":<last fresh id>,"n":<page number>}` base64url. Pull-to-refresh sends no cursor (new pass, same unseen filter).

### 7.4 Other tabs
- **Following:** farmer posts where `author_id IN (followed)`, newest first, keyset on `id` (`id < :cursor`), interleaved 1:2 with unseen `@Vayuma_VC` pool posts (so the tab is never empty and never shows an empty message).
- **Circle tab / circle page**
  - `best`: same engine restricted to the one circle (all P slots from this circle; fresh farmer posts from this circle first).
  - `new`: farmer posts in the circle by `id DESC`; if fewer than 5 exist, append unseen pool posts.
  - `top`: `ORDER BY score DESC, quality_score DESC, id DESC` with keyset cursor on `(score, quality_score, id)`; for `range` filters use `created_at >= :since` (seeded guides are exempt from the time window and ranked by `quality_score` when scores are equal).
- **Search:** Section 4.17, separate endpoint.

### 7.5 Recycling when the pool is exhausted
If a profile has fewer than 20 unseen eligible posts, serve previously seen guides: join `community_post_views v` with `v.viewed_at < NOW() - INTERVAL 30 DAY`, `ORDER BY v.viewed_at ASC`, `quality_score >= 0.6`. Mark returned posts `badges:["recap"]` (rendered as the `Seasonal recap` chip). Recap views update `viewed_at` (use `INSERT ... ON DUPLICATE KEY UPDATE viewed_at=NOW()` in `mark_seen.php` for recaps only).

### 7.6 Seen endpoint
`POST mark_seen.php` body `{ids:[...], csrf}`: validate ids (max 50 per call), single statement `INSERT IGNORE INTO community_post_views (profile_id, post_id) VALUES (...),(...)`. Return 204.

### 7.7 Performance expectations
Run `EXPLAIN` on every branch in Phase 2 and record that each uses `idx_pool`, `idx_fresh` or `idx_pool_county` with `type=range/ref`, never `ALL`. Load test with the 50,000-row fixture (`scripts/dev_fixture_posts.php`, synthetic **dev-only** rows flagged `status='hidden'` when imported to production) and 5,000 simulated profiles each with 500 views: server time p95 <= 250 ms.

---

## 8. API CONTRACT

All endpoints live under `/api/community/`, return `application/json; charset=utf-8`, use the existing session cookie, and require header `X-CSRF-Token` on `POST`. Envelope: `{"ok":true,"data":{...}}` or `{"ok":false,"error":{"code":"...","message":"..."}}`. Error codes: `auth_required` (401), `handle_required` (403), `banned` (403), `validation` (422), `not_found` (404), `rate_limited` (429, include `retry_after`), `server` (500). Use PDO prepared statements only.

**Envelope guarantee (2026-12-13):** every response is the JSON envelope — never an HTML 500. Missing optional tables (partial migrations) degrade the feature, not the request: `vayuma_cm_table_exists()` drops the affected fragments (A3 `community_post_views`, `community_hidden_posts`, `community_blocks`, votes/bookmarks/follows hydration joins) and the feed serves what exists. The client's `res.json()` therefore always parses; "offline" is only ever shown for true network failures.

### 8.1 Canonical Post object (identical everywhere)
```json
{
  "id": 48211, "type": "vc_guide", "flair": "guide",
  "circle": {"slug": "dairy", "name": "Dairy", "accent": "#60A5FA"},
  "author": {"id": 1, "handle": "Vayuma_VC", "display_name": "Vayuma Agronomist",
             "is_official": true, "is_following": true},
  "county": "Nakuru",
  "title": "Why milk drops after calving: 4 feeding fixes",
  "body": "- Feed dairy meal ...",
  "image": {"url": "https://CDN/vc/dairy/2026/ab/ab12.webp", "w": 640, "h": 400,
            "color": "#143d2b", "kind": "photo", "credit": "Photo: ILRI / CC BY 2.0"},
  "source": {"name": "ILRI", "title": "Dairy feeding guide", "url": "https://...", "license": "CC BY 4.0", "year": 2021},
  "score": 12, "my_vote": 1, "comment_count": 4, "saved": false,
  "display_time": "Field Guide", "created_at": "2026-12-01T08:00:00Z",
  "risk_tier": "B", "badges": []
}
```
`body` is plain text with `- ` bullet lines; the client builds DOM nodes (no `innerHTML` with user text).

### 8.2 Endpoints
| Method | Path | Request | Response `data` |
|---|---|---|---|
| GET | `bootstrap.php` | `unread=1` optional (lightweight) | `{profile, circles, joined, unread, flags, csrf}` |
| GET | `feed.php` | `tab, circle, sort, range, cursor, limit` | `{posts:[Post], next_cursor, tab}` |
| GET | `post.php` | `id` | `{post}` |
| POST | `create_post.php` | multipart: `circle, flair, title(optional), body, county, image(optional), request_id` — title derived from body first 120 chars when empty | `{post}` |
| POST | `delete_post.php` | `{id}` (author or moderator) | `{ok}` |
| GET | `comments.php` | `post_id, sort(best/new/top), parent_id?, cursor` | `{comments:[{id,author,body,score,my_vote,depth,reply_count,created_at,children:[...]}], next_cursor}` |
| POST | `comment_create.php` | `{post_id, parent_id?, body, request_id}` | `{comment}` |
| POST | `comment_delete.php` | `{id}` | `{ok}` |
| POST | `vote.php` | `{target_type:'post'/'comment', target_id, vote: -1/0/1}` | `{score, my_vote}` |
| POST | `bookmark.php` | `{post_id, saved:true/false}` | `{saved}` |
| POST | `follow.php` | `{handle, follow:true/false}` | `{following, followers_count}` |
| POST | `mark_seen.php` | `{ids:[...]}` (beacon) | 204 |
| GET | `check_handle.php` | `h` | `{available, reason?}` |
| POST | `set_handle.php` | `{handle, county, circles:[slug]}` | `{profile}` (also auto-follows @Vayuma_VC, joins circles) |
| POST | `profile_update.php` | `{display_name, bio, county, lang, data_saver}` | `{profile}` |
| GET | `profile.php` | `handle, tab(posts/comments/saved), cursor` | `{profile, items, next_cursor}` |
| GET | `circles.php` | none | `{circles:[{slug,name,description,accent,members,joined,muted}]}` |
| POST | `circle_join.php` | `{slug, action:'join'/'leave'/'mute'/'unmute'}` | `{joined, muted, members}` |
| GET | `search.php` | `q, type(posts/circles/people), cursor` | `{items, next_cursor}` |
| GET | `notifications.php` | `cursor` | `{items, unread}` |
| POST | `notifications_read.php` | `{ids?:[...], all?:true}` | `{unread}` |
| POST | `report.php` | `{target_type, target_id, reason, note?}` | `{ok}` |
| POST | `block.php` | `{handle, block:true/false}` | `{ok}` |
| POST | `hide_post.php` | `{post_id, hide:true/false}` | `{ok}` |

### 8.3 Behaviour details
- **vote.php:** one transaction: read old vote, upsert/delete the vote row, apply `delta_up/delta_down` to the target row, update `score`, update author karma (`post_karma`/`comment_karma` += change in net score; the official profile is excluded). Idempotent for repeated identical requests.
- **comment_create.php:** depth = parent depth + 1, reject depth > 6; increment `comment_count` on the post and `reply_count` on the parent; create notification for the post author or parent comment author (not for self-replies); de-duplicate by `(author_id, request_id)`.
- **create_post.php:** rate limit (8/hour, 30/day), validate (any text OR any photo; title derived from body first 120 chars when empty, `Photo update` fallback), strip/limit text, run profanity and link/phone guards, **correct EXIF orientation 2-8** (mirrors + corner rotations, `imagerotate` CCW convention) then decode and **re-encode** the image server-side (GD/Imagick) to WebP <= 1000px long edge (this strips EXIF/GPS), upload to R2, compute `image_color` (average colour of a 1x1 downsample), insert with `status='published'` — including risk-tier B (chemical/drug dosing), which goes live with the always-visible caution box (9.6) — and `status='pending_review'` only for risk-tier C (poison/illness/treatment/cure health claims), telling the user `Your post will appear after a quick safety check`.
- Feed and post endpoints must exclude `hidden/removed/pending_review` posts and posts by blocked authors, except the author's own posts (show those with a `Pending review` chip).

---

## 9. CONTENT PIPELINE: 50,000+ POSTS OF REAL KENYAN FARMING PRACTICE

### 9.1 Principles
1. **Practice, not promotion.** Posts read like an experienced extension officer talking to a farmer on the shamba: what to do, when, how much, what mistake to avoid. No organisation marketing, project announcements, donor language, "we are pleased", or brand pushing.
2. **Grounded.** Every post is generated from retrieved source text (chunks) with a stored citation. No source chunk, no post.
3. **Licence-safe.** Vayuma has a paid tier, so treat it as **commercial use**. Only reuse text/images whose licence permits that (9.2). Everything else is *verification-only* (the agent may read it to fact-check, never copy or paraphrase closely from it).
4. **Safe.** Posts containing doses, chemicals, drugs, vaccine schedules or health claims are risk-tiered and gated (9.6).
5. **Honest scale.** 50,000 is the **target**, not a licence to pad. The agent must not generate near-duplicates or ungrounded filler to reach it. If the harvest supports fewer unique grounded posts, stop, publish what passed QA, and report the shortfall per circle (9.9). The feed engine (Section 7) works at any size.

### 9.2 Source registry and licence policy
**Text allowlist (may be adapted into posts, attribution required):** CC0, Public Domain, CC BY (any version). **Exclude** CC BY-NC, CC BY-SA, any ND, "all rights reserved", and anything with unclear terms.
**Image allowlist:** CC0, PDM, CC BY, CC BY-SA (crop/resize only; show author + licence + link; do not overlay text on SA images).

Store `licence`, `licence_url`, `author`, `source_url`, `retrieved_at` for every harvested item in `storage/harvest/*.jsonl`. Respect `robots.txt`, send a descriptive `User-Agent` (`VayumaBot/1.0 (+contact email)`), max 1 request/second per host, cache responses.

| Source | URL | Content | Access (probe first; endpoints vary by version) | Policy |
|---|---|---|---|---|
| **CGSpace** (ILRI, CIAT/Alliance, IITA, ICRAF, IFPRI ...) | https://cgspace.cgiar.org | Briefs, extension material, manuals, training material on Kenyan dairy, feeds, poultry, maize, beans, soils, agroforestry | DSpace 7: `/server/api/discover/search/objects?query=kenya%20dairy&dsoType=ITEM&size=50&page=0` and OAI `/server/oai/request?verb=ListRecords&metadataPrefix=oai_dc`; DSpace 6 fallback: `/rest/items` and `/oai/request`. Filter: language `en`, type in (Brief, Extension Material, Manual, Training Material, Journal Article), country Kenya, licence CC BY/CC0 | **Text: use** if licence allowlisted. Download the PDF bitstream, `pdftotext -layout` |
| **CIMMYT repository** | https://repository.cimmyt.org | Maize (MLN, fall armyworm, hermetic storage, varieties), conservation agriculture | Same DSpace patterns | Use if licence allowlisted |
| **icipe** | https://www.icipe.org and its institutional repository | Push-pull, fall armyworm, tomato pests, beekeeping, insects as feed | Probe for OAI/DSpace; otherwise item pages | Use only items with explicit CC BY; others verification-only |
| **Wikimedia Commons** | https://commons.wikimedia.org | Images: categories `Agriculture in Kenya`, `Dairy farming in Kenya`, `Maize in Kenya`, `Tea production in Kenya`, `Poultry farming in Kenya`, etc. | `https://commons.wikimedia.org/w/api.php?action=query&generator=categorymembers&gcmtitle=Category:Agriculture_in_Kenya&gcmtype=file&gcmlimit=50&prop=imageinfo&iiprop=url|size|mime|extmetadata&iiurlwidth=800&format=json` (walk subcategories; descriptive User-Agent required) | **Images only**, licence from `extmetadata.LicenseShortName` must be allowlisted |
| **Openverse** | https://api.openverse.org | CC-licensed images aggregated from many sources | `GET /v1/images/?q=zero+grazing+dairy+kenya&license_type=commercial&page_size=20` (register for a client id for higher limits) | **Images only**; keep `creator`, `license`, `foreign_landing_url` |
| **KALRO** | https://www.kalro.org | Authoritative Kenyan technical briefs and variety information | Public web pages/PDFs | **Verification-only** unless KALRO grants written permission. Ask the owner to request an MoU; until then do not copy |
| **KEPHIS** | https://www.kephis.go.ke | Certified seed rules, variety lists, label checks | Web | Verification-only (variety names, seed-label facts) |
| **PCPB** (Pest Control Products Board) | https://www.pcpb.go.ke | Registered pesticide products | Downloadable product lists | **Required check** for every risk-tier B post naming a chemical (9.6) |
| **Kenya Dairy Board** | https://www.kdb.co.ke | Dairy standards, hygiene | Web | Verification-only |
| **KAMIS** (market prices) | https://kamis.kilimo.go.ke | Weekly wholesale/retail prices | Check terms of use and any API/CSV | Use only if terms allow; otherwise link out. Powers `vc_market` cards, refreshed weekly, always shows `Source: KAMIS` and the date |
| **Kenya Meteorological Department** | https://meteo.go.ke | Seasonal outlooks (long rains MAM, short rains OND) | Web | Alert cards must cite it and link out; do not restate forecasts beyond what is published |
| **PlantwisePlus Knowledge Bank** | https://plantwiseplusknowledgebank.org | Pest/disease factsheets | Web | Many items are non-commercial licences: **verification-only** unless the item's licence is allowlisted |
| **FAO publications** | https://www.fao.org/publications | General husbandry | Web | Mostly CC BY-NC-SA IGO: **verification-only** |

The agent must write `docs/CONTENT_SOURCES.md` listing every source actually used, the probe results (which endpoint worked), the count of items harvested per licence, and the count excluded for licence reasons.

### 9.3 Target mix (50,000)
| Stream | Target | What it is | Rule |
|---|---|---|---|
| S1 Research-to-practice guides | 20,000 | 8-15 posts from each qualifying open document: one practice per post | Must cite document + page/section |
| S2 Value-chain x county x stage Q&A | 15,000 | Matrix of 47 counties x value chains x stages, e.g. "Fall armyworm scouting in Trans Nzoia: what to check each week" | **Create a matrix cell only if retrieved chunks support it.** Use agro-ecological zone evidence for county tagging; otherwise tag `All Kenya` |
| S3 Seasonal calendars and checklists | 7,000 | Long-rains (Mar-May) and short-rains (Oct-Dec) checklists, post-harvest and storage routines | Dates from cited material or KMD |
| S4 Visual explainer cards | 8,000 | Spacing, calibration, feed ratios, brooder temperatures, vaccination calendars rendered as image cards | Numbers come only from verified rows in `storage/facts.csv` (agent builds it from cited chunks; every row has a source and chunk id) |

Example post angles (illustrations of the desired voice, still require grounding):
- "Make 1 tonne of maize silage in a pit without spoilage: 6 steps"
- "Why your cow's milk drops after calving and what to feed"
- "Spotting fall armyworm window-pane damage before week 3"
- "How much DAP vs CAN per acre: read your soil test first"
- "Kienyeji chickens: Newcastle and Gumboro vaccination calendar"
- "Drip vs furrow for 1/4 acre of onions: what it costs to set up"

### 9.4 Stages (scripts live in `tools/content/`, run on a developer machine, never on the Render web service)
1. **Harvest** (`harvest_*.py|js`): query each source, store metadata + licence, download only allowlisted items. Output `storage/harvest/{source}.jsonl`.
2. **Extract:** PDF to text, split into chunks by heading (300-700 words), keep `doc_id, chunk_id, page, heading, text`. Drop references, acknowledgements, abstracts about "the project".
3. **Candidate topics:** for each chunk ask the LLM to list 0-3 *practical actions a smallholder can take* with a one-line summary. Drop chunks about institutions, funding, policy, or lab methods.
4. **Generate** one post per candidate using the prompt in 9.5, temperature 0.4, JSON output.
5. **Automated QA gates** (9.7).
6. **Risk tiering and verification** (9.6).
7. **Image plan** (9.8).
8. **Load** with `php scripts/seed_vc_posts.php` (9.10).

### 9.5 Generation prompt (store at `tools/content/prompts/vayuma_voice.md` and use verbatim)
```
SYSTEM
You write short, practical farming posts for Kenyan smallholder farmers, in the voice of an
experienced county extension officer talking to a farmer on the shamba. Plain English with
at most three natural Swahili farming words (shamba, kienyeji, gunia, mahindi, maziwa, dawa...).
You may use ONLY facts that appear in SOURCE_CHUNKS. Never add numbers, doses, product names,
dates or place claims that are not in the chunks. If the chunks do not contain a practical,
actionable tip for a farmer, return {"refuse": true, "reason": "..."}.

STYLE RULES
- Title: 45-90 characters, specific, starts with the farmer's problem or action. No clickbait, no emoji.
- Body: 60-140 words. One short opening sentence, then 3-6 lines that each start with "- ".
  End with one line "Try this week: ..." containing one concrete action.
- Mention units farmers use (acres, kg, litres, 50 kg gunia, debe).
- Do not mention organisations, projects, donors, "our programme", "partners", workshops, or
  reports. Do not say "according to the study".
- Do not recommend commercial brands unless the chunk names the product.
- No links, no phone numbers, no hashtags, no emoji.
- If the practice depends on altitude, rainfall or soil, say so in one line.

OUTPUT (JSON only)
{
 "refuse": false,
 "title": "...",
 "body": "...",
 "circle": "<one of: maize,dairy,poultry,livestock,potatoes,legumes,vegetables,fruits,cash-crops,pests,soil,irrigation,weather,market,fish-bees>",
 "flair": "guide|alert|market",
 "county_tag": "<county ONLY if chunks are explicitly about it or its agro-ecological zone; else 'All Kenya'>",
 "tags": ["..."],
 "risk_tier": "A|B|C",
 "claims": [{"text": "...", "chunk_id": "..."}],
 "card_facts": [{"label": "...", "value": "..."}],     // max 3, values copied from chunks
 "image_query": "short English phrase for a matching photo (crop/animal/practice/setting)"
}

USER
SOURCE_CHUNKS:
<chunk id="...">...</chunk>
TARGET: circle hint = {circle}; stage/angle hint = {angle}; county hint = {county or none}
```
Risk tier rule used inside the prompt: `B` if the post contains any dose, rate per area/animal, dilution, withdrawal period, vaccine/drug name or schedule, or a named pesticide/herbicide; `C` if it makes human-health claims (aflatoxin illness, poisoning treatment) or recommends a banned/unregistered product; otherwise `A`.

### 9.6 Risk tiers and verification
| Tier | Handling |
|---|---|
| A | Publish if QA gates pass |
| B | Auto-check: (1) every number in the post appears verbatim in a cited chunk, (2) every product name appears in the PCPB registered list (or is a veterinary product named in the source), (3) no banned/restricted active ingredient. Failures go to `pending_review`. Passing B posts publish **with the standard label-check note** (4.11). Additionally, sample 10% of passing B posts for human review |
| C | Always `pending_review`; never auto-publish. The owner decides |
Moderators review `pending_review` in the admin queue (10.4).

### 9.7 Automated QA gates (reject with a reason code written to `community_seed_log`)
- Length: title 45-90 chars (hard 30-110), body 60-140 words, 3+ bullet lines.
- Numeric grounding: extract every number/unit with a regex from title+body; each must appear in a cited chunk (allow trivial numbers 1-5 used as counts). Else `reject:ungrounded_number`.
- No URLs, emails, phone numbers, hashtags, emoji.
- Promotional/organisational language blocklist (donor, programme/program, stakeholders, partnership, workshop, launched, funded by, "we are", "our project", "capacity building", "value chain actors", "sensitization").
- Reading level: average sentence <= 18 words.
- Language: English with <= 3 Swahili words.
- **Near-duplicate removal:** normalize (lowercase, strip stopwords/numbers), compute MinHash/SimHash on title+body, reject if similarity >= 0.85 to any accepted post; additionally embed (any embedding model) and reject cosine >= 0.92. Enforce `UNIQUE(content_hash)`.
- **Diversity caps:** per (circle, county, angle) max 3 posts; per source document max 15 posts; per circle floor/ceiling reported in coverage.
- `quality_score` = weighted: grounding coverage (claims vs sentences), specificity (has number+unit), actionable verb present, readability, source authority (peer-reviewed brief or manual > blog). Range 0-1; publish only >= 0.55.

### 9.8 Images (every `vc_guide` needs one; farmer text posts do not)
Hosting: **never in the database and never on the Render disk (it is ephemeral)**. Upload WebP to R2 (S3-compatible): `vc/{circle}/{yyyy}/{hash[0:2]}/{sha1}.webp`, headers `Cache-Control: public, max-age=31536000, immutable`, `Content-Type: image/webp`. Public base URL from env `CDN_BASE_URL` (never hard-code a domain).

Choose per post, in order:
1. **Real photo** (target >= 35% of posts): search Wikimedia Commons / Openverse / harvested CGSpace figures with `image_query` + circle keywords. Accept only if licence allowlisted **and** the candidate's title/description/categories contain >= 2 matching topic keywords (crop/animal/practice) **and** it is not a logo, map, chart screenshot, or portrait of a person. If a vision-capable model is available, ask it one yes/no question: "Does this image show {image_query}? Answer yes or no." and require `yes`. Reuse limit: one photo may be used by at most 3 posts, and never twice in the same circle within 200 posts.
2. **Extracted figure** from a CC BY document (diagram/photo with caption) when the caption matches the topic.
3. **Visual Tip Card** (generated, unique per post). Render HTML to PNG with headless Chromium (Playwright) at 640x400, convert to WebP q78 (<= 55 KB):
```
┌────────────────────────────────────────┐ 640x400, background: linear-gradient(135deg, accent@22% over #0B1F17, #05110B)
│ [Circle chip: accent bg, ink text]  Nakuru │ top row, 20px margins
│                                        │
│  Title (max 3 lines, 34px/40px, 800)   │ colour #F9FAFB
│                                        │
│  [fact 1]  [fact 2]  [fact 3]          │ 3 rounded boxes (#112D21), label 14px grey, value 28px mint (from card_facts)
│                                        │
│ Source: ILRI · CC BY        [shield]   │ bottom row 14px #A7F3D0, small Vayuma shield 28px
└────────────────────────────────────────┘
```
Embed fonts locally in the card template (cards are images, so no runtime cost). Use circle accent for chip and border-left 6px bar.

For every image store `image_w/h`, `image_color` (average colour via 1x1 resize), `image_kind`, `image_credit` (`Photo: {creator} / {licence}`), `image_license`.

**Shipped (2026-12-12, T28) — generated field-note card art (`image_kind='card'`):** the 81-photo library alone made 50k posts look dead, so the seed now mixes real photos (~1/3) with a generated card pool (~2/3): 471 cards = 118 crops x 3 layouts + 15 circles x 4 + 19 hero topics x 3, built by `scripts/build_post_cards.py` (Pillow, 8 VAYUMA palettes, CC0 hedgerow crop icons rasterized by `scripts/rasterize_crop_icons.js`) into `vayuma/assets/images/community_seed/card-*.jpg` + `cards_manifest.json`. Card credit = `VAYUMA TRIX art` / `CC0`. Result: 446 distinct visuals across 50,617 seeded posts; crop cards preferred per post, then hero topic cards, then circle cards.

### 9.9 Waves, coverage and reporting
- **Wave 0 (pilot): 300 posts.** The owner reviews a random 100 (Section 13.5 gives a review sheet CSV). Proceed only if >= 95% are accurate, practical, and in the right voice. Adjust prompt/gates and repeat until true.
- **Wave 1: 3,000** across all 15 circles (minimum 100 per circle). **Wave 2: +12,000. Wave 3: +20,000. Wave 4: remainder to 50,000+.** After each wave run the coverage report.
- `scripts/content_coverage.php` prints: posts per circle, per county tag, per flair, per risk tier, % photos vs cards, top 20 source documents by post count, duplicates rejected, licence exclusions. Save the output to `docs/CONTENT_COVERAGE.md`.
- If any circle is below 1,000 posts after harvest, list it as a shortfall with the suggested additional sources. Do not pad with generic content.

### 9.10 Loader: `php scripts/seed_vc_posts.php --file=storage/seed_ready.jsonl --wave=1 --batch=500 [--dry-run]`
1. Read validated JSONL (one post per line, same fields as the table plus `image_local_path`).
2. Shuffle the whole file with a fixed seed (`--shuffle-seed`) **before** inserting; assign `shuffle_bucket = random_int(0,63)` per row.
3. For each batch of 500: upload images not yet in R2 (HEAD first), then one transaction: `INSERT IGNORE` posts with `author_id = VC_PROFILE_ID`, `post_type='vc_guide'` (or `vc_alert`/`vc_market`), `status` per tier, `search_text = lowercase(title + ' ' + substr(body,1,900) + ' ' + tags)`, `content_hash = sha1(normalized title+body)`, `seed_key = '{doc_id}:{chunk_id}:{n}'`, `quality_score`. Write `community_seed_log`.
4. **Do not set fake votes, comments or timestamps.** `upvotes=downvotes=score=comment_count=0`.
5. Idempotent: re-running skips existing `seed_key/content_hash`.
6. Print inserted / skipped / failed counts and run the verification SQL in 13.3.

### 9.11 Recurring dynamic cards (keep the feed fresh with real information)
- **Market cards (`vc_market`)** weekly from KAMIS (if terms allow): `Maize 90 kg bag: Eldoret KES {price}` style data cards with the source and date, `valid_until = +7 days`.
- **Season alerts (`vc_alert`)** at the start of each season from KMD outlook; **pest alerts** only when a source (KALRO/FAO/icipe advisory) is cited. Generated by `scripts/refresh_dynamic_cards.php` on a Render Cron Job.

### 9.12 Real farmer content after launch (what makes it a community, not a library)
The 50,000 posts are the library; real farmers' posts are the life of it. Build the moderation queue early and recruit **Field Reporters** (county extension officers, farmer group leaders, agrovet staff) who consent to post photos/tips under their own handles. Their posts are `farmer_live`, credited and moderated. The owner handles recruitment; the agent only builds `Field Reporter` as a flag on `community_profiles` (`is_trusted` column in a later migration) that skips `pending_review` for non-risky text.

---

## 10. SECURITY, MODERATION AND PRIVACY

### 10.1 Baseline
- Authenticate with the existing session; derive `profile_id` server-side from the session, never from request bodies.
- CSRF token (per session) required on every `POST`; beacons include it in the body.
- PDO prepared statements only. Escape on output; the client builds DOM with `textContent`/`createElement`, never `innerHTML` with user-supplied text.
- Response headers on `/community*`: `Content-Security-Policy: default-src 'self'; img-src 'self' data: blob: {CDN_HOST}; script-src 'self'; style-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: strict-origin-when-cross-origin`. No inline event handlers. (The `application/json` boot script is not executed, so it is allowed.)
- Authorisation: only the author or a moderator may delete; banned profiles can read but not write.

### 10.2 Rate limits (`community_rate` table; return 429 with `retry_after`)
| Action | Limit |
|---|---|
| create_post | 8 per hour, 30 per day |
| comment_create | 8 per minute, 60 per hour |
| vote | 300 per hour |
| follow | 100 per day |
| report | 30 per day |
| check_handle | 30 per minute |
| image upload | 12 per day |

### 10.3 Uploads
Accept only decodable JPEG/PNG/WebP (use `finfo` MIME sniffing and a real decode with GD/Imagick); max 2 MB incoming, max 4000x4000 decoded; re-encode to WebP (strips EXIF/GPS, which protects farm locations); max 1000px long edge, quality 78; random filename; upload to R2 under `u/{yyyy}/{mm}/{sha1}.webp`; never serve user uploads from the app disk.

### 10.4 Moderation
- **Reports:** 3 distinct reports on a post or comment auto-sets `status='hidden'` and creates a queue item; the author sees `Under review`.
- **Admin queue** `/admin/community_moderation.php` (admin-only, mobile-friendly list): tabs `Reports`, `Pending review` (risk B/C posts and reported farmer posts), `Banned`. Actions: Approve, Hide, Remove (with reason code), Ban profile, Dismiss report. Each action writes a `mod_action` notification to the author with the reason.
- **Harmful advice** is the top moderation category: wrong pesticide/vet-drug advice from a farmer post can be removed immediately and replaced by a pinned @Vayuma_VC comment pointing to the label/extension officer.
- **Automatic blocks:** profanity/abuse list in English, Kiswahili and common Sheng terms (compile a modest list from reputable open lists; keep it in `config/community_blocklist.txt`), repeated identical text, > 2 links in a comment.
- **Scam protection (M-Pesa era):** accounts < 3 days old cannot post links or phone numbers; any post with `market` flair shows `Never send money before you see the produce.`

### 10.5 Community rules (shown on circle pages and in the Me sheet; each circle may add 1-2 of its own)
1. Be respectful. No abuse, hate or harassment.
2. Share what you have actually tried; say if you are not sure.
3. Read the label before using any chemical or medicine, and use PCPB-registered products only.
4. No selling, no asking for money, no phone numbers in posts or comments until your account is 3 days old.
5. Do not post photos of other people without their permission.

### 10.6 Handles
`^[a-z][a-z0-9_]{2,19}$`, no `__`, one change allowed after setup. Reserved (case-insensitive): `admin, administrator, vayuma, vayuma_vc, official, support, help, moderator, mod, staff, team, kalro, ilri, cimmyt, kephis, pcpb, govt, government, ministry, null, undefined, root, system`.

### 10.7 Privacy
Only county is shown publicly (never ward/GPS/phone/email). Handles are public; the real name is not shown unless the farmer sets a display name. Account deletion in the app replaces the profile with `[deleted]`, removes bookmarks/follows/views/notifications, and keeps posts and comments anonymised.

---

## 11. PWA, OFFLINE AND PERFORMANCE

**Feed freshness (2026-12-13):** the feed auto-refreshes on tab refocus/visibility, on a 60s interval, and by pull-to-refresh at scroll top — never mid-scroll and never while a load is in flight. Errors say what is wrong (offline vs server) with three escalating auto-retries; every tab has an engaging empty state.

### 11.1 Service worker (`/community/sw.js`, scope `/community/`, versioned cache names)
| Resource | Strategy |
|---|---|
| `/community/` shell, `community.css`, `community.js`, `icons.svg`, `offline.html`, i18n JSON | Precache; update on new version, activate with `skipWaiting` only after the page confirms |
| `/api/community/feed.php` (GET) | **Never intercepted or cached** (privacy pin 2026-12-12) — always fetched live; the client's error states handle failure |
| Images from `CDN_BASE_URL` | Cache-first, `community-images` cache capped at 200 entries (LRU), 30 days |
| Other API GETs | Network-first, 3s timeout |
| API POST | Never cached; failures go to the outbox (5.4) |
- `manifest.json` must already exist for the app; verify `start_url`, `display:standalone`, `theme_color:#05110B`, `background_color:#05110B`, 192/512/maskable icons.
- Playbook (saved posts): store the full Post JSON and the image blob (WebP) in IndexedDB `playbook` (max 150 items); the Saved view reads only from IndexedDB when offline.
- First paint: inline the first feed page in the HTML (`#boot`), render cards before any extra fetch, then hydrate.

### 11.2 Render-specific
- Free web instances sleep after idle and cold-start slowly. Mitigations: (a) the stale-while-revalidate IndexedDB feed (5.2) so the screen is populated instantly; (b) tell the owner a paid always-on instance or a keep-alive cron is recommended for the community launch.
- Render's disk is ephemeral: no uploads, caches or generated files may rely on local disk.
- Put the app and TiDB in the nearest regions; log the DB round-trip measurement from Phase 0.

### 11.3 Assets
Hash-version static assets (`community.4f3a.css`), `Cache-Control: public, max-age=31536000, immutable`; enable gzip/brotli; ES modules loaded with `<script type="module">`; split rarely used code (composer, lightbox, search, profile) into lazily imported modules.

### 11.4 Targets (mobile Lighthouse, Slow 4G, 4x CPU slowdown)
Performance >= 85, LCP <= 2.5s, CLS <= 0.05, TBT <= 300ms, accessibility >= 95, PWA installable.

---

## 12. BUILD PHASES (EACH ENDS WITH A GATE; COMMIT AND LOG AFTER EACH)

| Phase | Build | Gate (must pass before continuing) |
|---|---|---|
| 0 | Recon (Section 1.1) and delete plan for old community files | Build log has all 8 recon answers |
| 1 | Migrations 001-002, circles + official profile seeded, R2 client + env, `lib/community/*` scaffolding | Tables exist; `SELECT COUNT(*) FROM community_circles` = 15; official profile exists; R2 test upload succeeds |
| 2 | Feed engine + `mark_seen.php` + `vote.php` + dev fixture (`scripts/dev_fixture_posts.php`, 20k synthetic rows) | `EXPLAIN` shows range scans; zero-repeat test passes (13.2); server p95 <= 250 ms |
| 3 | UI shell: header, strip, toolbar, PostCard, skeleton, image frame, vote/save/share UI, bottom-nav variable, hide AI shield on community routes | Geometry tests D1-D4 + budget checks pass (13.1) at 3 viewports |
| 4 | Post detail, comments (tree, sort, reply bar), lightbox, Me sheet, post menu | Comment tree tests; back-button/scroll-restoration test |
| 5 | Handle sheet, composer + upload, follow, circles join/mute, notifications | Create a farmer post as user A; user B sees it in the top 3 of For You |
| 6 | Circle page + directory, profile, search, reports/block/hide, admin moderation queue | Reported post auto-hides at 3 reports; search returns results with `LIKE` on TiDB |
| 7 | Service worker, offline playbook, outbox, data saver, i18n (EN/SW) | Offline test: airplane mode shows cached feed + saved posts; queued vote syncs when online |
| 8 | Content pipeline + **Wave 0 pilot (300)** | Owner approves the pilot review sheet (13.5) |
| 9 | Waves 1-4, coverage report, final regression, Lighthouse | Definition of Done (Section 14) |

---

## 13. VERIFICATION (THE AGENT CANNOT SEE; THESE TESTS ARE THE EYES)

### 13.1 Class-name contract and geometry tests
Use exactly these class names so tests and CSS agree: `.cm-header`, `.cm-strip`, `.cm-pill`, `.cm-toolbar`, `.cm-card`, `.cm-actions`, `.cm-vote`, `.cm-sheet`, `.cm-skeleton`, `.cm-fab-hidden`. Replace `NAV` with the real nav selector from Phase 0.

`tests/community_geometry.js` (Playwright; run at 360x800, 320x568, 412x915):
```js
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://localhost:8080';
const NAV = process.env.NAV_SELECTOR || '.bottom-nav';
(async () => {
  const browser = await chromium.launch();
  let failed = 0;
  const check = (ok, msg) => { if (!ok) { failed++; console.error('FAIL:', msg); } else console.log('ok  :', msg); };
  for (const [w, h] of [[360, 800], [320, 568], [412, 915]]) {
    const ctx = await browser.newContext({ viewport: { width: w, height: h }, isMobile: true, hasTouch: true, deviceScaleFactor: 2, storageState: 'tests/auth.json' });
    const page = await ctx.newPage();
    const errors = []; page.on('console', m => m.type() === 'error' && errors.push(m.text())); page.on('pageerror', e => errors.push(String(e)));
    await page.goto(BASE + '/community/'); await page.waitForSelector('.cm-card, .cm-skeleton');
    await page.waitForSelector('.cm-card', { timeout: 4000 });
    const r = await page.evaluate((NAV) => {
      const rect = e => e.getBoundingClientRect();
      const pills = [...document.querySelectorAll('.cm-pill')];
      const strip = document.querySelector('.cm-strip');
      const card = document.querySelector('.cm-card');
      const tops = pills.map(p => Math.round(rect(p).top));
      const hits = [...document.querySelectorAll('.cm-card .cm-actions button')].map(b => ({ w: rect(b).width, h: rect(b).height }));
      const nav = document.querySelector(NAV);
      const cardRect = rect(card);
      return {
        noHScroll: document.documentElement.scrollWidth <= innerWidth,
        pillCount: pills.length, sameRow: Math.max(...tops) - Math.min(...tops) <= 1,
        stripScrolls: strip.scrollWidth > strip.clientWidth, stripOverflowY: getComputedStyle(strip).overflowY,
        firstCardTop: cardRect.top, emptyMsg: /no posts yet/i.test(document.body.innerText),
        smallTargets: hits.filter(x => x.w < 36 || x.h < 36).length,
        imgNoDims: [...document.querySelectorAll('.cm-card img')].filter(i => !i.getAttribute('width') || !i.getAttribute('height')).length,
        fabVisible: [...document.querySelectorAll('.vayuma-fab, [data-vayuma-fab]')].some(e => getComputedStyle(e).display !== 'none' && rect(e).width > 0),
        navTop: nav ? rect(nav).top : null,
      };
    }, NAV);
    check(r.noHScroll, `${w}x${h} no horizontal page scroll`);
    check(r.pillCount >= 8 && r.sameRow, `${w}x${h} circle pills on one row (${r.pillCount})`);
    check(r.stripScrolls && r.stripOverflowY !== 'visible', `${w}x${h} strip scrolls horizontally`);
    check(r.firstCardTop <= 150, `${w}x${h} first card top <= 150 (is ${Math.round(r.firstCardTop)})`);
    check(!r.emptyMsg, `${w}x${h} no empty-state message`);
    check(r.smallTargets === 0, `${w}x${h} action buttons >= 36px`);
    check(r.imgNoDims === 0, `${w}x${h} all images have width/height`);
    check(!r.fabVisible, `${w}x${h} AI shield hidden on community`);
    await page.evaluate(() => window.scrollTo(0, 1800)); await page.waitForTimeout(500);
    // a button is allowed to scroll *under* the nav, but the end-of-list padding must clear it:
    await page.evaluate(() => window.scrollTo(0, document.body.scrollHeight)); await page.waitForTimeout(800);
    const lastClear = await page.evaluate((NAV) => { const nav = document.querySelector(NAV); const cards = document.querySelectorAll('.cm-card');
      const last = cards[cards.length - 1].querySelector('.cm-actions').getBoundingClientRect(); return !nav || last.bottom <= nav.getBoundingClientRect().top; }, NAV);
    check(lastClear, `${w}x${h} last card actions clear the bottom nav`);
    check(errors.length === 0, `${w}x${h} no console errors ${errors.join(' | ')}`);
    await ctx.close();
  }
  await browser.close(); process.exit(failed ? 1 : 0);
})();
```
Add equivalent tests for: handle sheet fits above the keyboard (emulate `visualViewport` height 400), composer fields visible without horizontal scroll, comment bar not covering the last comment, lightbox opens/closes with the back button.

### 13.2 Zero-repeat and personalisation test (`tests/feed_zero_repeat.php`)
Create two test profiles A and B (different counties/circles). For each: request 12 consecutive pages (limit 15) while calling `mark_seen` for every returned id after each page. Assert: (1) no id appears twice within a profile; (2) A's first page and B's first page share <= 2 ids; (3) a new farmer post inserted by C appears in the top 3 of A's next page; (4) after muting `r/pests`, no `pests` posts appear; (5) every page returns >= 12 posts; (6) response time p95 <= 250 ms.

### 13.3 SQL checks (run after every wave)
```sql
SELECT COUNT(*) FROM community_posts WHERE post_type='vc_guide' AND status='published';           -- target >= 50000 at the end
SELECT circle_slug, COUNT(*) FROM community_posts WHERE post_type='vc_guide' AND status='published' GROUP BY circle_slug;
SELECT COUNT(*) FROM community_posts WHERE post_type='vc_guide' AND (image_url IS NULL OR image_url='');   -- must be 0
SELECT content_hash, COUNT(*) c FROM community_posts GROUP BY content_hash HAVING c>1;                      -- must be empty
SELECT COUNT(*) FROM community_posts p WHERE p.author_id=:vc AND (p.upvotes <> (SELECT COUNT(*) FROM community_votes v WHERE v.target_type='post' AND v.target_id=p.id AND v.vote=1) OR p.comment_count <> (SELECT COUNT(*) FROM community_comments c WHERE c.post_id=p.id AND c.status='published'));  -- must be 0: counts equal real rows only (no fake social proof)
SELECT shuffle_bucket, COUNT(*) FROM community_posts WHERE post_type='vc_guide' GROUP BY shuffle_bucket; -- roughly even across 0..63
SELECT COUNT(*) FROM community_posts WHERE risk_tier IN ('B','C') AND status='published';          -- B only, with verification logged
```
**Orphan check** (`scripts/community_orphans.php`): comments without posts, votes without targets, follows to missing profiles, views for missing posts must all be 0.

### 13.4 Lighthouse and a11y
`npx lighthouse https://{host}/community/ --form-factor=mobile --throttling-method=simulate --output=json` meets 11.4. Run `axe-core` through Playwright on feed, detail, composer and handle sheet: zero serious/critical violations.

### 13.5 Pilot review sheet
Export Wave 0 as `docs/pilot_review.csv` with columns: `id, circle, title, body, source_name, source_url, image_url, risk_tier, accurate(Y/N), practical(Y/N), voice_ok(Y/N), image_ok(Y/N), notes` for the owner to fill. Do not proceed to Wave 1 until >= 95% are `Y` on accurate, practical, voice_ok.

---

## 14. DEFINITION OF DONE

- [ ] Opening `/community` on a 360x800 phone shows >= 8 real image-backed cards or skeletons within one second of the cached shell; the empty-state message never appears while published posts exist.
- [ ] Circle strip is one scrollable row with no clipped text (D1), first card starts <= 150 px from the top (D3), and nothing overlaps the bottom nav (D4); the floating AI shield is hidden on community routes.
- [ ] Handle onboarding works; new profiles auto-follow `@Vayuma_VC` and join chosen circles; the official profile is a separate row and no existing user was modified.
- [ ] `community_posts` contains >= 50,000 published `vc_guide` posts with valid WebP images, all licence/attribution fields filled, zero duplicate hashes, zero fabricated votes/comments/timestamps, and a coverage report in `docs/CONTENT_COVERAGE.md` (or an explicit shortfall report).
- [ ] Zero-repeat, fresh-farmer-first and personalisation tests (13.2) pass.
- [ ] Post detail, threaded comments, voting, saving, sharing, following, reporting, blocking, hiding, search, circles, profiles and notifications all function.
- [ ] Composer compresses images client-side, re-encodes server-side, uploads to R2, and the farmer's post appears at the top for others.
- [ ] Offline: cached feed and saved posts open in airplane mode; queued actions sync.
- [ ] Android back button closes sheets/overlays and returns to the exact feed scroll position.
- [ ] Lighthouse/a11y targets met; JS <= 60 KB gz, CSS <= 20 KB gz.
- [ ] `docs/COMMUNITY_BUILD_LOG.md` lists phases, deviations, test results and "Known stubs" (should be empty).

---

## APPENDIX A: THE 47 COUNTIES (use in selects and `county_tag`)
Baringo, Bomet, Bungoma, Busia, Elgeyo-Marakwet, Embu, Garissa, Homa Bay, Isiolo, Kajiado, Kakamega, Kericho, Kiambu, Kilifi, Kirinyaga, Kisii, Kisumu, Kitui, Kwale, Laikipia, Lamu, Machakos, Makueni, Mandera, Marsabit, Meru, Migori, Mombasa, Murang'a, Nairobi, Nakuru, Nandi, Narok, Nyamira, Nyandarua, Nyeri, Samburu, Siaya, Taita-Taveta, Tana River, Tharaka-Nithi, Trans Nzoia, Turkana, Uasin Gishu, Vihiga, Wajir, West Pokot. Plus `All Kenya`.

## APPENDIX B: UI STRINGS (`assets/i18n/en.json` and `sw.json`; have a native Kiswahili speaker review)
| Key | English | Kiswahili |
|---|---|---|
| community | Community | Jamii |
| post | Post | Chapisha |
| for_you | For You | Kwako |
| following | Following | Unaowafuata |
| follow | Follow | Fuata |
| save | Save | Hifadhi |
| share | Share | Shiriki |
| comment | Comment | Toa maoni |
| reply | Reply | Jibu |
| search | Search | Tafuta |
| circles | Circles | Vikundi |
| join | Join | Jiunge |
| joined | Joined | Umejiunga |
| notifications | Notifications | Arifa |
| best / new / top | Best / New / Top | Zinazofaa / Mpya / Maarufu |
| question | Question | Swali |
| guide | Guide | Mwongozo |
| alert | Alert | Tahadhari |
| report | Report | Ripoti |
| offline | You're offline | Huna mtandao |
| field_guide | Field Guide | Mwongozo wa Shamba |
| seasonal_recap | Seasonal recap | Muhtasari wa msimu |
| choose_handle | Choose your community name | Chagua jina lako la jamii |
| join_community | Join the community | Jiunge na jamii |
| ask_composer | Ask or share a farm photo… | Uliza au shiriki picha ya shamba… |

## APPENDIX C: ENVIRONMENT VARIABLES
`DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS, DB_SSL_CA` (TiDB requires TLS), `APP_BASE_URL`, `R2_ACCOUNT_ID, R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_BUCKET, CDN_BASE_URL`, tooling only (not on Render web): `LLM_API_KEY, OPENVERSE_CLIENT_ID, OPENVERSE_CLIENT_SECRET`. Never commit secrets; add `.env.example`.

## APPENDIX D: V2 BACKLOG (do not build now)
Polls, avatar uploads, push notifications, Kiswahili post translation, Field Reporter verification flow, moderator roles beyond admin, crop-calendar reminders tied to the farm profile, voice questions, county leaderboards, light theme.
