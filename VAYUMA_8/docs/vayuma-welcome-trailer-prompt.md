# VAYUMA — AI Video Generator Prompt: New-User Welcome Trailer

Prepared 2026-12-22. Everything marked **FACT** is read from this repository
(`assets/css/vayuma-tokens.css`, `includes/pwa.php`, `welcome.php`,
`pwa_welcome.php`, `join.php`, `register.php`, `verify_otp.php`,
`farm_setup.php`, the 15 seeded Community circles, the 19 role dashboards,
`storefront`/market code). Keep those details — they are what makes the trailer
sell the real product instead of a generic agritech app.

---

## 0. How to use this file

1. Paste **§1 Master prompt** into the generator as the base scene description.
2. Feed **§2 Storyboard** shot-by-shot (most tools do better with one shot per
   generation than with a 60-second ask).
3. Keep **§3 Visual bible** attached to every shot, and **§6 Negative prompt**
   as the guardrail block.
4. Render 16:9 first (hero), then re-render §5 cutdowns for 9:16 store listing,
   in-app onboarding and WhatsApp/social.
5. **Practical warning:** every current video model garbles dense UI text. For the
   screens where the words matter (registration form, OTP, circle list), generate
   the *device, hands, environment and motion*, then composite **real screen
   captures** of the app over the phone frame in your editor. §4 tells the model to
   leave a clean plate for exactly that.

---

## 1. Master prompt (paste this first)

> Create a 60-second cinematic welcome trailer for **VAYUMA TRIX**, a Kenyan
> agritech platform (tagline on screen: *Agriculture, Together*). A farmer in the
> Kenyan highlands opens the VAYUMA mobile app on an ordinary mid-range Android
> phone and is guided, step by step, from a blank phone to a working farm:
> sign-up with a phone number and an OTP, choosing their role, setting up their
> farm, then joining topic **circles** in the Community feed, asking a question,
> getting an answer from an agronomist, checking live weather and market prices,
> and selling produce in the Marketplace.
>
> Visual language: dark, calm, premium interface — near-black green-charcoal UI
> (#090D0B background, #111814 cards, #18221D raised surfaces) lit by emerald
> (#10B981) and one restrained gold accent (#F59E0B). Typography is a geometric
> humanist sans (Plus Jakarta Sans, 700–800 weight for headings), with monospaced
> numerals for prices and yields. Glass-blur floating dock and rounded 999px pills.
> The VAYUMA mark is a single-line leaf/sprout glyph.
>
> Live-action world: real Kenyan agriculture — small-scale maize and dairy farms,
> tea and coffee hillsides in mist, kale and tomato shambas with drip lines, a
> poultry unit, a cooperative aggregation shed, a warehouse, a matatu-stop market
> with phones in hand. Faces are Kenyan, 20s–60s, dressed in everyday farm clothes
> (not costumes), competent and unhurried. Golden-hour light, dust in the air,
> shallow depth of field, handheld but stable, 24–35mm lens. Weathered hands on a
> clean screen is the recurring image.
>
> Tone: hopeful, practical, dignified. No poverty framing, no charity music, no
> drone-only clichés, no talking logos. This is a tool professionals use every
> morning.
>
> Language: English voice-over with a light Kenyan accent; one or two on-screen
> words in Swahili (*Karibu*, *Shamba*, *Soko*) are welcome and should be correct.
> End on the VAYUMA mark with the line **"Your farm. Your circle. Your market."**

---

## 2. Storyboard (one prompt per shot)

Total 60s. Each block is self-contained so it can be generated independently.

| # | Time | Shot | Prompt for the generator | On-screen text / VO |
|---|---|---|---|---|
| 1 | 0:00–0:04 | Cold open, wide | Mist over terraced tea hills in Kericho at sunrise; push in slowly to a single farmer walking a maize row, phone in hand. | VO: "Farming in Kenya doesn't wait for anyone." |
| 2 | 0:04–0:09 | The problem, montage | Three quick cuts: a crop with yellowing leaves, a price board at a market, a handwritten notebook of expenses getting soaked. | VO: "Wrong advice. Wrong price. No records." |
| 3 | 0:09–0:14 | Reveal the app | Extreme close-up of a thumb tapping the VAYUMA icon; cut to the app's branded loading state — dark screen, single-line leaf glyph, wordmark **VAYUMA TRIX**, sub-label *AGRITECH INNOVATIONS KENYA*, status text *Loading…* / *Inapakia…* | TEXT: VAYUMA TRIX |
| 4 | 0:14–0:20 | Welcome + sign-up | Over-the-shoulder of the phone showing a clean dark registration card: full name, phone number in 07XX XXX XXX format, password and confirm, a terms checkbox, a big emerald primary button. Fingers type; the keyboard is a normal Android keyboard. | VO: "Start with your phone number. No email, no paperwork." |
| 5 | 0:20–0:24 | OTP trust beat | Six-digit code auto-fills into spaced boxes; a small green check slides in. | TEXT: *Verify your number* · VO: "One code, and it's yours." |
| 6 | 0:24–0:29 | Choose your path | A vertical list of role cards, each with a line icon and one-line label; the finger selects **Farmer**. Show that other roles exist (Cooperative, Buyer, Extension Officer, Input Supplier, Researcher, Transport, Finance, Agribusiness) as blurred cards behind. | VO: "However you make a living from the land, there's a place for you." |
| 7 | 0:29–0:34 | Farm setup wizard | A 3-step wizard card: county/ward pickers (Kenya map silhouette faint behind), acreage, and a grid of crop tiles — maize, beans, potatoes, kale, tomatoes, coffee, tea, dairy, poultry — the farmer taps maize and dairy, tiles glow emerald. | TEXT: *Set up your shamba* |
| 8 | 0:34–0:41 | Home dashboard | The four-zone dashboard coming alive: a weather block with rain probability, a task/"today" list with a checkbox being ticked, a market-price card with a KES figure in monospace, and a **Farming Score** ring. Camera slow-drifts; keep the UI legible. | VO: "Your day, planned. Weather, prices, tasks — one screen." |
| 9 | 0:41–0:48 | **Community circles** (the heart) | A horizontal row of circular chips scrolling past: Maize · Dairy · Poultry · Goats, Sheep, Pigs & Beef · Potatoes · Beans & Legumes · Vegetables · Fruits · Coffee, Tea & Cash Crops · Pests & Diseases · Soil & Fertilizer · Irrigation & Water · Weather & Seasons · Market & Prices · Fish & Bees. Cut to inside the Maize circle: a photo post of a maize field, an agronomist replying, a like count rising. Two people in different counties, same question. | TEXT: *15 circles. One for every crop and challenge.* · VO: "Ask the circle. An answer comes back — from people who grow it." |
| 10 | 0:48–0:52 | Expert help + AI | Split screen: left, a phone photo of a diseased leaf being uploaded; right, a plant close-up with an annotation overlay; a suggestion card slides up from the assistant drawer (**VAYUMA TRIX AI**). | VO: "Photograph a problem, get a diagnosis to act on." |
| 11 | 0:52–0:56 | Soko / marketplace | Produce cards for sale with prices in KES, a buyer tapping **Request to buy**, a mobile-money checkout sheet, then a crate of tomatoes being handed over and a phone showing *Order confirmed*. | TEXT: *Sell what you grow* |
| 12 | 0:56–1:00 | Close | Pull back: same farmer from shot 1, now standing in a healthy row at golden hour, phone down in the soil beside a small VAYUMA-branded marker; cut to black with the single-line leaf mark, wordmark and the closing line. | TEXT: **Your farm. Your circle. Your market.** · VAYUMA TRIX · *Agriculture, Together* |

### 61-day trial beat (optional insert, 0:24–0:27)
A quiet confirmation card with a countdown pill: **"61 days free — no card needed."**
This is a real product promise in the app's claim-trial flow; if you include it,
keep it understated, not a sales popup.

---

## 3. Visual bible (attach to every shot)

**Colour (FACT, from `assets/css/vayuma-tokens.css`)**
- Surfaces: `#090D0B` base · `#111814` card · `#18221D` raised · `#0D130F` sunken
- Glass: `rgba(17,24,20,0.74)` with ~14px blur, used only on floating dock/sheets
- Accents: emerald `#10B981`, deep emerald `#059669`, gold `#F59E0B` (sparingly —
  money/success moments only), danger `#EF4444`
- Brand legacy green for buttons in web screens: `#0F5132` / `#066A36`, gold `#e2b93b`
- Text on dark: `#f7fcf8`-ish warm white; secondary a desaturated sage

**Typography:** Plus Jakarta Sans (400 body, 600/700 headings, 800 for the wordmark);
JetBrains Mono for numbers/prices. All-caps micro-labels with wide tracking
(e.g. `MEMBER EXPERIENCE`, `AT A GLANCE`).

**UI shape language:** 14–20px corner radii, pill buttons (999px), generous 16–20px
padding, one-pixel low-contrast borders (`rgba` sage), soft 0 18px 48px shadows, a
bottom floating dock of round icons. Motion is transform/opacity only — micro, not
showy. Dark theme everywhere; `theme-color` is `#090D0B`.

**Camera & grade:** anamorphic-ish 2.0:1 feel inside a 16:9 frame, T2.0–2.8,
handheld micro-movement, slow pushes, no whip pans, no speed ramps. Grade: cool
shadows (green-leaning charcoal), warm highlights, lifted blacks, skin tones
natural and never orange. Avoid teal/orange blockbuster grading.

**Devices:** realistic mid-range Android phones, slightly worn, clear case,
readable brightness — not a flagship beauty shot. Screen is over-exposed by design
so UI reads against the dark environment.

**People (FACT-adjacent, be careful):** Kenyan farmers, extension officers, traders,
cooperative staff; ages 20–65; women and men both featured as *decision-makers*, not
background; phones used one-handed with gloves or soil-dusted thumbs. No uniforms
that imply a specific real company or government body.

---

## 4. Screen-plate instructions (for the composite pass)

For shots 3, 4, 5, 7, 8, 9, 11: generate the phone at a locked, slightly-off-axis
angle with the screen rendered as a **flat dark plate** (#111814) and no fake UI
text. Then drop in real captures of:
1. `welcome.php` / `pwa_welcome.php` welcome tiles
2. `register.php` (name, phone, password, confirm, terms)
3. `verify_otp.php` (six-digit boxes)
4. role selection + `farm_setup.php` wizard
5. `farmer_dashboard.php` (four zones, Farming Score ring)
6. `community.php` circle chips + a post thread
7. marketplace produce cards + the mobile-money sheet

Keep a 6% inset for the phone bezel, match the plate's 12% dark lift, and add the
glass-blur dock as a real layer so it reads as product, not mock-up.

---

## 5. Cutdowns and formats

| Deliverable | Length | Ratio | Cuts |
|---|---|---|---|
| Hero (site + YouTube) | 60s | 16:9 | full storyboard |
| In-app first-run | 25–30s | 9:16 | shots 3, 4, 5, 7, 8, 9, 12 (drop 2, 11) |
| Store listing | 15s | 9:16 | 3 → 4 → 9 → 12 |
| WhatsApp / social | 20s, muted-first | 1:1 or 9:16 | 1 → 8 → 9 → 11 → 12 with captions only |

Every cutdown must still contain the **circle row (shot 9)** — that is the
differentiator, and it is the one thing no competitor trailer has.

---

## 6. Negative prompt / do-not rules

> no invented UI text, no gibberish glyphs, no fake brand logos, no Apple iPhone
> hero shots, no futuristic HUD overlays, no holograms, no drone-swarm montages,
> no corporate stock handshake, no lab coats, no satellite dishes orbiting a phone,
> no money raining, no AI-glow eyes, no faces talking to camera, no subtitles
> burned into the plate, no Swahili misspellings, no Kenyan flag props, no political
> or religious symbols, no children labouring, no malnourished or destitute framing,
> no "third-world" grey grade, no fake price tickers or stock-market motifs,
> no text that contradicts: VAYUMA is metadata-and-advice first, not a bank and not
> an e-commerce giant.

Additional product-accuracy rules the model must not violate:
* Prices are shown in **KES**; payments are **mobile money / M-Pesa-style** sheets.
* The Community feed shows **attributed expert headlines** (FAO, CGIAR, ILRI, KALRO,
  MoALD, Strathmore SAFIC, ASARECA, KMD) — no fabricated breaking-news chyrons.
* Circles are **topic-based, not county-based** (the 15 names in shot 9 are the real
  seeded list — do not rename them).
* Weather and calendar live inside the app's own weather features; never show the
  Community feed as a weather widget.
* No claim of guaranteed yields, prices, or "get rich" outcomes.

---

## 7. Audio spec

* **VO:** warm Kenyan English, mid-low register, unhurried, ~95 wpm; one
  female read and one male read so the app can A/B it. Never a British
  documentary narrator.
* **Music:** Afro-acoustic instrumental — muted high-life guitar, kalimba/thumb
  piano, soft shaker, warm sub; builds at shot 9, drops out for the OTP beat
  (shot 5), resolves at shot 12. No choir, no epic trailer braams.
* **SFX:** subtle UI ticks on taps, a soft confirm chime on OTP success, ambient
  farm bed (birds, wind in maize, distant market) mixed 20 dB under music.
* **Loudness:** −14 LUFS integrated for web, −16 for store previews; dialogue
  peaks −6 dBFS.

---

## 8. Copy bank (approved strings — use verbatim)

- Wordmark: `VAYUMA TRIX`
- Descriptor: `AGRITECH INNOVATIONS KENYA`
- Tagline: `Agriculture, Together`
- Closing: `Your farm. Your circle. Your market.`
- Micro-labels seen in the UI: `AT A GLANCE`, `MEMBER EXPERIENCE`,
  `Onboarding records`, `Needs attention`
- Swahili touchpoints (verified spellings used in-app): `Karibu` (welcome),
  `Shamba` (farm), `Soko` (market), `Inapakia…` (loading…),
  `Sasisho jipya liko tayari` (a new update is ready)
- Trial line: `61 days free — no card needed`
- Circle names: Maize · Dairy · Poultry · Goats, Sheep, Pigs & Beef · Potatoes ·
  Beans & Legumes · Vegetables · Fruits · Coffee, Tea & Cash Crops ·
  Pests & Diseases · Soil & Fertilizer · Irrigation & Water · Weather & Seasons ·
  Market & Prices · Fish & Bees

---

## 9. Where the video goes once it exists (already built, 2026-12-22)

The in-app surface is live in the codebase now — you only supply the mp4:

- **Drop path:** `VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4`
  (optional `…-poster.jpg`), or set `VAYUMA_TRAILER_URL` to an HTTPS host
  (R2/Bucket/CDN, or a YouTube/Vimeo link which becomes a privacy embed).
- **Surface:** a transparent glass `?` tile, bottom-left on every screen, with a
  gold pulse dot until the member has opened it. Click → panel with the film plus
  quick-start links (circles, dashboard, Soko, weather). Esc, backdrop tap and the
  close button all dismiss it; `?help=trailer` deep-links straight to it.
- **First-run:** auto-opens once per device for a new member, ~1.8 s after load, and
  never while a form is submitting, on a background tab, or over a dead page.
  `localStorage.vayuma_help_trailer_seen` keeps it quiet afterwards; the panel's
  **Hide help button** removes the tile for that device.
- **Why bottom-left:** bottom-right is the AI assistant tile and the bottom centre is
  the toast stack + mobile dock, both with existing clearance rules.

Step-by-step generation, ffmpeg normalisation and troubleshooting:
**`VAYUMA_8/docs/VIDEO_TRAILER_HOWTO.md`**.
