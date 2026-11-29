# VAYUMA imagery — source & licence record

All files in `assets/images/landing/` and `assets/images/pwa/` were
**generated for VAYUMA** with an AI image service (2026-11-29) and are used as
original internal assets. They contain **no people, no human silhouettes and no
identifiable human subjects** — by project policy.

| File | Subject |
|---|---|
| `landing/hero-tea-plantation-kenya.webp/.jpg` | Kenyan tea plantation landscape, morning light (landing hero) |
| `pwa/slide-1-welcome-landscape.webp/.jpg` | East African highland farm landscape (PWA intro slide 1) |
| `pwa/slide-2-aerial-crop-rows.webp/.jpg` | Aerial maize crop rows (PWA intro slide 2) |
| `pwa/slide-3-produce-storage.webp/.jpg` | Harvested produce in crates, collection store (PWA intro slide 3) |
| `pwa/slide-4-irrigation-crops.webp/.jpg` | Drip irrigation over vegetable crops (PWA intro slide 4) |

Formats: WebP (primary, ~30–45% smaller) with JPG fallback via `<picture>`.
The JPG originals are retained as fallbacks and are also listed in the service
worker public cache allowlist so the PWA introduction works offline.

Rule: never replace these with stock photography containing people. If new
imagery is added, keep the no-human policy and record the source here.
