# VAYUMA TRIX — New Client Welcome Video Tutorial

Production package for the welcome/onboarding tutorial video. The script walks a new
client through the actual product: the sliding-tiles welcome workflow, claiming a
staff-onboarded account, registering sign-in with email OTP, activating the 61-day
free plan, and a first look at using VAYUMA TRIX. All on-screen text quotes the live
app (English strings from `vayuma/includes/language.php`).

## 1. Video brief

| Item | Spec |
| --- | --- |
| Audience | New VAYUMA TRIX clients — farmers, buyers, cooperatives, agri-service providers |
| Goal | First-run onboarding: welcome → claim account → register sign-in → activate 61 free days → use the app |
| Length | ~2 min 15 s (≈300 words of narration) |
| Primary format | 9:16 vertical, 1080×1920, 30 fps (matches the phone-first tiles) |
| Alternate | 16:9, 1920×1080 for web/YouTube (keep key content in the central 9:16 safe area) |
| Language | English (Swahili variant: regenerate narration from the `SW` strings in `language.php`) |
| Tone | Warm, plain, professional — smallholder-friendly, no jargon, no emoji |

## 2. Visual style guide — VAYUMA dark theme

Use these exact values everywhere (taken from the app's own CSS):

| Role | Hex |
| --- | --- |
| Background (near-black green) | `#090D0B` |
| Surface / deep green | `#173D2A` |
| Brand green | `#087D42` (hover/accents `#0F5132`) |
| Gold accent (free-plan pill, highlights) | `#E2B93B` |
| Primary text | `#F4F8F5` / `#E7F2EA` |
| Secondary text | `#CFE0D4` / `#69786E` |
| Soft wash / hover | `#E5F5E9` |

- **Typeface:** Outfit / Poppins (the app's fonts), white/`#E7F2EA` on dark, gold `#E2B93B` for emphasis.
- **Brand mark:** the VAYUMA shield emblem (`assets/images/brand/shield-source.png`) with green leaf.
- **Motion language:** calm horizontal tile slides (like the app's tiles), gentle fades,
  soft gold glow on the key CTA, slow parallax on the hero. Nothing bouncy or fast.
- **Never:** emoji, rainbow palettes, neon, cluttered screens.

## 3. Master style prompt (AI text-to-video generators)

Prepend this to every scene prompt below (Sora / Veo / Runway / Luma / Pika):

> Dark premium agritech app promo, cinematic product-demo style. Deep near-black green
> studio background (#090D0B), brand green (#087D42, #173D2A) and gold accent (#E2B93B).
> A modern smartphone floats in soft studio light with subtle green bokeh; clean minimal
> sans-serif UI (Outfit/Poppins style), calm smooth motion — horizontal tile slides,
> gentle parallax, soft gold glow highlights. Elegant, minimal, professional. Sharp focus,
> high detail, no clutter, no gibberish text. 9:16 vertical, 1080x1920, 30 fps.

## 4. Full narration (copy-paste block for AI voice / voiceover)

> Welcome to VAYUMA TRIX — the agribusiness platform for farmers, buyers, cooperatives,
> and agricultural service providers. In the next two minutes, we'll get your account up
> and running.
>
> Open VAYUMA TRIX on your phone — or install it straight from your browser for one-tap
> access, using "Install app" or "Add to Home Screen". The welcome tiles walk you through
> the whole setup in under a minute.
>
> There are four tiles. Tile one welcomes you to the platform. Tile two is "Claim your
> account" — accounts are created through VAYUMA staff onboarding, and you verify with the
> National ID and phone number our staff recorded. Tile three is "Register your sign-in" —
> set the email and password you'll use to sign in, then confirm the six-digit code sent to
> your email. And tile four activates sixty-one free days — two full months of everything,
> no payment details needed.
>
> Tap "Getting Started" to open the choice screen. New members tap "Claim your account",
> enter their National ID and phone number exactly as recorded during staff onboarding,
> then register their sign-in and enter the email code. That's it — your account is
> activated. Already registered? Choose "Sign in" and pick up where you left off.
>
> Once you're in, open "Subscriptions & Billing" and claim your one-time sixty-one day free
> plan. All features stay unlocked for the full two months — then choose the plan that fits
> your farm or business.
>
> Now let's use VAYUMA TRIX. Create your stakeholder profile, list produce and services on
> the marketplace, manage orders and track sales, and follow practical agricultural advice —
> all from one dashboard, on your phone.
>
> VAYUMA TRIX. Smarter farming. Better markets. Stronger returns. Welcome aboard.

Narration audio (generated with the selected voice): `docs/audio/narration_s1.mp3` … `narration_s7.mp3`.

## 5. Scene-by-scene storyboard

| # | Time | Visual | On-screen text | Narration |
| --- | --- | --- | --- | --- |
| 1 | 0:00–0:12 | Brand open: shield emblem glowing on dark green, title rises | **VAYUMA TRIX** · "Smarter farming. Better markets. Stronger returns." | Scene 1 |
| 2 | 0:12–0:32 | Phone in hand; app installs from browser ("Install app"), splash shield, first tile slides in | "Install app" · "Add to Home Screen" | Scene 2 |
| 3 | 0:32–1:07 | The four welcome tiles slide one by one; step badges "Step 1 of 4"… "Step 4 of 4"; gold pill pulses | Tile titles + "2 MONTHS FREE · NEW MEMBERS" · "Next" · "Back" | Scene 3 |
| 4 | 1:07–1:37 | "Getting Started" tapped → choice screen → claim form (National ID + phone) → email + password → 6-digit code card | "Getting started" · "Claim your account" · "Sign in" · "Already have an account? Proceed to Login" | Scene 4 |
| 5 | 1:37–1:55 | Subscriptions & Billing screen; free plan card flips up; gold check | "Subscriptions & Billing" · "61 free days" | Scene 5 |
| 6 | 1:55–2:15 | Fast but calm dashboard tour: profile, marketplace listing, order card, advice article | "Profile" · "Marketplace" · "Orders" · "Advice" | Scene 6 |
| 7 | 2:15–2:25 | End card: shield, tagline, gold underline | **VAYUMA TRIX** · "Smarter farming. Better markets. Stronger returns." | Scene 7 |

## 6. Scene prompts for AI text-to-video generators

Each prompt below goes after the master style prompt (Section 3).

**Scene 1 — Brand open**
> The VAYUMA shield emblem (green leaf inside a silver-white shield) floats center on a
> deep near-black green background, lit by a soft gold rim light; particles drift slowly;
> a gold light sweep underlines the emblem. Slow push-in. Space at top for a title.

**Scene 2 — Install the app**
> A smartphone held in one hand shows a dark green website with a small green-gold "Install
> app" button; the button glows gold when tapped; the screen transitions to a dark app
> splash showing a shield logo with a loading bar. Shallow depth of field, soft bokeh.

**Scene 3 — The four welcome tiles**
> A phone screen on dark background shows a horizontal carousel of four rounded cards
> sliding smoothly right to left: a welcome card with a farm photo, a claim-account card
> with an ID card icon, an email-and-password card with an envelope icon, and a gold-accented
> free-plan card with "2 MONTHS FREE" pill. Small step badges in the corner of each card.
> Calm continuous slide with soft glow on the active card.

**Scene 4 — Claim, sign in, verify**
> Close-up of a phone screen: a clean dark-green form with two fields (ID card icon, phone
> icon) fills itself with masked dots; next screen shows email and password fields with an
> envelope icon; a floating card arrives with six blank digit boxes that fill one by one; a
> gold check mark confirms. Smooth step transitions, macro detail.

**Scene 5 — Activate the free plan**
> A phone screen shows a subscription page on dark green; a plan card labelled with a gold
> ribbon flips forward and a gold checkmark blooms; confetti of tiny soft gold leaves rises
> gently. Celebratory but calm.

**Scene 6 — Using VAYUMA TRIX**
> Split-layer montage on a phone screen: a farmer profile card, a marketplace produce
> listing with photos of maize and tomatoes, an order status card moving to "completed",
> and a short advice article with a leaf icon — layered cards sliding in over a dark green
> gradient. Fast but graceful pacing.

**Scene 7 — End card**
> The VAYUMA shield emblem centered on near-black green, a thin gold line drawing itself
> underneath, soft green light rays behind, slow zoom out. Room at bottom for the tagline.

### Presenter variant (HeyGen / Synthesia)

Use the master style as the background brief and this for the avatar:

> Professional East African presenter, smart casual, warm confident delivery, standing in a
> dark green studio with subtle gold rim lighting and a faint shield logo watermark behind.
> 9:16 framing, chest-up. Add screen overlays of the app UI beside the presenter during
> scenes 3–6.

## 7. Captions (burn-in / SRT text)

- S1: Welcome to VAYUMA TRIX — agriculture, connected.
- S2: Install the app: "Install app" or "Add to Home Screen".
- S3: 4 tiles: welcome · claim account (National ID + phone) · register sign-in (email code) · 61 free days.
- S4: Getting Started → Claim your account → National ID + phone → email + password → 6-digit code.
- S5: Subscriptions & Billing → claim your one-time 61-day free plan.
- S6: Profile · Marketplace · Orders · Advice — one dashboard.
- S7: Smarter farming. Better markets. Stronger returns.

## 8. Thumbnail / title card

Prompt (used for `docs/video/title_card.png`):

> 9:16 poster, dark near-black green background (#090D0B); a silver-white shield emblem with
> a glowing green leaf at the center, soft gold rim light; below it a modern smartphone
> showing a dark-green agri app with gold accents; thin gold horizontal line; premium,
> minimal, cinematic lighting; leave clear space at top and bottom for title text; no text
> in the image, no watermark.

Overlay in the edit (don't bake into AI images): **VAYUMA TRIX** / *Smarter farming. Better markets. Stronger returns.*

## 9. Production notes

- **Recommended path (most accurate):** record real screen-captures of `pwa_welcome.php`
  tiles, `join.php`, `claim_account.php`, `register.php`, `verify_otp.php`, and the
  dashboard on a device; overlay the generated narration `docs/audio/narration_s*.mp3`;
  color-grade to the dark theme; use the AI text-to-video scenes only for the brand open,
  transitions, and end card.
- **Full-AI path:** assemble Sections 6 prompts in the generator, 12–18 s per scene,
  then cut to the narration timings in Section 5.
- Copy discipline: quote the app's exact strings; "no self-signup" is a product rule — the
  video must say accounts are created through **VAYUMA staff onboarding**.
- Timing note: narration s1–s7 map 1:1 to scenes 1–7 and total ~2:10; allow ±5 s per scene.
