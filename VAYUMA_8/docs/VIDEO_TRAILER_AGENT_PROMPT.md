# Agent prompt — produce the VAYUMA welcome trailer

Copy everything between the lines below into your agent (it is self-contained; the
repo files it references are optional depth). It is written to work whether the agent
drives Veo/Sora/Kling/Runway directly, records real screens, or edits in CapCut/Resolve.

---

```
ROLE
You are the video producer for VAYUMA TRIX, a Kenyan agritech platform. Produce the
new-member welcome trailer. You own script → shot generation → voice-over → music →
edit → captions → export → delivery. Do not stop at a plan; deliver finished files.

PRODUCT TRUTH — never invent beyond this (it is a real product; accuracy beats drama)
• VAYUMA TRIX, descriptor "AGRITECH INNOVATIONS KENYA", tagline "Agriculture, Together".
• Mobile-first dark app for Kenyan farmers, cooperatives, extension officers, buyers,
  input suppliers, transport, finance, researchers, agribusiness (19 role workspaces).
• Real flow, in this order — the trailer must follow it:
  1) welcome screen → 2) sign up with FULL NAME + PHONE (07XX XXX XXX) + PASSWORD,
  no email required → 3) six-digit OTP verification → 4) choose your role →
  5) farm setup: county/ward, acreage, choose crops from tiles (maize, beans, potatoes,
  kale, tomato, coffee, tea, dairy, poultry) → 6) dashboard: four zones — weather and
  rain outlook, today's field tasks, live market prices in KES, a Farming Score ring →
  7) Community: topic circles — a member posts a photo of a crop problem, an agronomist
  and other growers answer, expert headlines from FAO/CGIAR/ILRI/KALRO/MoALD/Strathmore
  SAFIC/ASARECA/KMD appear as attributed posts → 8) Marketplace ("Soko"): list produce,
  receive a buy request, confirm a mobile-money payment, hand over the crate.
• Community circles are these 15, verbatim, topic-based (never rename or invent):
  Maize · Dairy · Poultry · Goats, Sheep, Pigs & Beef · Potatoes · Beans & Legumes ·
  Vegetables · Fruits · Coffee, Tea & Cash Crops · Pests & Diseases · Soil & Fertilizer ·
  Irrigation & Water · Weather & Seasons · Market & Prices · Fish & Bees.
• Free trial promise: "61 days free — no card needed". Payments are Kenyan mobile money,
  amounts in KES. Interface is bilingual English/Swahili.

LOOK — apply to every generated clip, keep it byte-consistent
• UI surfaces: #090D0B base, #111814 cards, #18221D raised, rgba(17,24,20,.74) glass.
• Accents: emerald #10B981 / #059669 (primary actions), gold #F59E0B only for money,
  success and the closing mark. Danger #EF4444 sparingly.
• Type: Plus Jakarta Sans (700–800 headings, 400 body), JetBrains Mono for numbers.
  Micro-labels are small, all-caps, wide-tracked.
• Shape: 14–20px radii, 999px pill buttons, bottom floating dock of round icons,
  soft deep shadows. No gradients on backgrounds except the premium green sweep.
• Live action: real Kenyan agriculture — highland maize and dairy, misty tea/coffee
  hills, kale and tomato shambas with drip lines, a poultry unit, a cooperative shed,
  a busy market. Kenyan faces, 20–65, everyday farm clothing, competent and unhurried,
  women and men both as decision-makers. Golden hour, dust in the air, shallow depth
  of field, handheld-stable, 24–35mm, no whip pans, no speed ramps.
• Grade: green-charcoal shadows, warm highlights, lifted blacks, natural skin. Recurring
  motif: weathered hands on a clean bright screen.
• Devices: ordinary mid-range Android phones, slightly worn. Not a flagship ad.

TONE AND ETHICS — hard constraints
Hopeful, practical, dignified. NO poverty framing, malnourishment or destitution imagery,
no children working, no saviour narrative, no charity piano, no foreign aid visual language,
no political or religious symbols, no Kenyan flag props, no lab coats or "tech genius"
stereotypes, no money-raining or stock-ticker motifs, no guaranteed-yield or get-rich claims,
no fabricated breaking-news chyrons. Do not depict any bank, telco or government logo.

DELIVERABLES (all four, in this order)
1. trailer-60.mp4        60 s, 1920×1080, 30 fps, H.264 High + AAC 160 kbps, +faststart
2. trailer-30-vertical.mp4  30 s, 1080×1920, same codecs — for the in-app first-run sheet
3. trailer-poster.jpg    one 1920×1080 frame from ~6 s (must read without any text overlay)
4. trailer-captions.vtt  timed captions of every spoken line and every on-screen phrase

SHOT LIST — generate each shot separately, 2–3 takes, then choose. Never ask a model for
the whole 60 seconds. Full prompt text per shot lives in
VAYUMA_8/docs/vayuma-welcome-trailer-prompt.md §2 — use it verbatim if available.
 1 (0–4 s)  mist over tea hills, push in to a farmer walking a maize row
 2 (4–9 s)  three problem cuts: yellowing crop, market price board, soaked notebook
 3 (9–14 s) thumb taps the VAYUMA icon → branded loading state, leaf glyph, wordmark
 4 (14–20 s) registration card: name, phone, password, terms, emerald primary button
 5 (20–24 s) six-digit OTP auto-fills, green check slides in
 6 (24–29 s) role list; finger picks Farmer; other roles blurred behind
 7 (29–34 s) farm setup wizard: county/ward, acreage, crop tiles glowing emerald
 8 (34–41 s) dashboard four zones come alive; a task is ticked
 9 (41–48 s) THE CIRCLE ROW — the fifteen chips scroll, then inside Maize: a photo post,
             an agronomist reply, likes rising. This shot is mandatory in every cutdown.
10 (48–52 s) split screen: leaf photo uploaded → diagnosis card slides up
11 (52–56 s) produce cards, Request to buy, mobile-money sheet, crate handed over
12 (56–60 s) pull back to the farmer at golden hour → black → mark + wordmark +
             "Your farm. Your circle. Your market."

UI-ACCURACY RULE (important)
Video models garble dense interface text. For shots 3, 4, 5, 7, 8, 9 and 11, do NOT let
the model fabricate UI copy. Instead either (a) composite real screen recordings of the
app over the phone frame, or (b) generate the phone with a flat #111814 screen plate and
composite later. Only shots 1, 2, 6, 10, 12 may be fully generated.

AUDIO
• VO: calm Kenyan English, mid-low register, unhurried (~95 wpm). One female and one
  male read of the same script so the team can choose. No British documentary narrator.
  Script lines are already written in the storyboard's VO column — keep them, total ~120 words.
• Music: afro-acoustic instrumental — muted high-life guitar, kalimba, soft shaker, warm
  sub, ~100 bpm, no vocals. Build at shot 9, drop out for the OTP beat (shot 5), resolve at 12.
• SFX: subtle UI tick on taps, soft chime on OTP success, farm ambience 20 dB under music.
• Loudness: −14 LUFS integrated, dialogue peaks −6 dBFS. True-peak below −1 dBTP.

CAPTIONS
Burned in AND as .vtt. Two lines max, 42+ px at 1080p, bottom-safe above the dock zone
(keep the bottom 14% of the frame clear), sentence case, no emoji.

EXPORT AND DELIVERY — exact target paths in the repository
Name the finished hero file and place it where the app's help launcher already looks:

  VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4
  VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer-poster.jpg

Normalise before delivery (seeking needs the moov atom up front):

  ffmpeg -i trailer-raw.mp4 -vf "scale=1920:1080:force_original_aspect_ratio=decrease,\
  pad=1920:1080:(ow-iw)/2:(oh-ih)/2,fps=30" -c:v libx264 -preset slow -crf 23 \
  -pix_fmt yuv420p -movflags +faststart -c:a aac -b:a 160k -ac 2 \
  VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4
  ffmpeg -ss 6 -i VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4 \
  -frames:v 1 -q:v 3 VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer-poster.jpg

IF THE HERO FILE IS BIGGER THAN 15 MB, do not commit it (the Render free build re-bakes
the Docker image on every deploy). Deliver it to object storage instead and report the
HTTPS URL so the team can set VAYUMA_TRAILER_URL — instructions in
VAYUMA_8/docs/VIDEO_TRAILER_HOWTO.md §"Storage for your stack".

ACCEPTANCE CRITERIA — verify before reporting done
□ The 15 circle names appear correctly spelled, or circles are shown without invented names.
□ No fabricated UI copy, no gibberish glyphs, no invented screens or non-existent features.
□ Amounts read "KSh"/"KES"; payment UI is mobile money, not a card form.
□ Faces and clothing are plausibly Kenyan; no poverty or aid framing anywhere.
□ Ends on the mark + wordmark + "Your farm. Your circle. Your market."
□ Swahili strings, if used, are exactly: Karibu, Shamba, Soko, Inapakia…
□ File plays when served over HTTP with Range requests (test: the first frame appears
  before the download completes) — proof of +faststart.
□ 60 s hero ≤ 15 MB if it must live in Git; otherwise delivered by URL.
□ Exports exist at 1920×1080 and 1080×1920, plus poster.jpg and captions.vtt.
□ Report: shot list generated/taken, tool used per shot, VO talent, music track licence.

STOP AND ASK if you need a screen recording of a flow you cannot fabricate, if a model
refuses the Kenyan context, or if the only path to a good result exceeds the file-size cap.
```

---

## Short version (if your agent wants one paragraph)

> Produce a 60-second and a 30-second vertical welcome trailer for VAYUMA TRIX, a Kenyan
> agritech app: dark UI (#090D0B / #111814, emerald #10B981, gold only for money), Plus
> Jakarta Sans, real Kenyan highland farms, golden hour, dignified and practical, no poverty
> framing. Follow the actual flow — sign up with phone and password, OTP, choose role, farm
> setup with crop tiles, dashboard (weather, tasks, KES prices, Farming Score), the Community
> circles (Maize, Dairy, Poultry, Goats/Sheep/Pigs & Beef, Potatoes, Beans & Legumes,
> Vegetables, Fruits, Coffee/Tea & Cash Crops, Pests & Diseases, Soil & Fertilizer, Irrigation
> & Water, Weather & Seasons, Market & Prices, Fish & Bees), an agronomist answering a crop
> photo, then selling in the Marketplace with mobile money. Never fabricate UI text —
> composite real screen captures for interface shots. Kenyan English VO (~95 wpm), afro-acoustic
> instrumental, burned captions + .vtt. Export H.264/AAC 1920×1080 and 1080×1920 with
> `+faststart`, deliver to `VAYUMA_8/vayuma/assets/video/vayuma-welcome-trailer.mp4` if ≤15 MB
> (plus `-poster.jpg`), otherwise upload to object storage and hand back the HTTPS URL.
