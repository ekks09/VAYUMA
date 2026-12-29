# Community external image sources: assessment (2026-12-28)

Status of every source is recorded here so that nothing is enabled without documented
evidence. Enabling a source or an image needs a reviewed terms record and, for each
image, a per-image grant in `scripts/community_seed_pipeline/sources.json`
(`image_grants`). No image source is enabled by this document.

Classes: **A** eligible for controlled testing (text, or images with per-image grant),
**B** needs clarification, **C** not eligible.

| Source | Class | Evidence | Decision |
|---|---|---|---|
| FAO newsroom (fao.org/news) | A (text only) | FAO terms: news releases may be reproduced with acknowledgement. | Text cards with attribution. **No images.** FAO photographs need permission for commercial use and must not be modified. |
| OpenAlex (metadata) | A (metadata only) | OpenAlex data is CC0 (help.openalex.org pricing; openalex-docs licence). | Not an image source. Connector remains disabled in sources.json. |
| Crossref (metadata) | A (metadata only) | Crossref metadata are facts; abstracts are copyrighted. | Titles and links only. Abstracts are never stored. |
| CGIAR | B | Homepage loaded; `cgiar.org/terms-of-use/` returned a fetch error. No terms page found. | Needs written terms before any use. Disabled. |
| ILRI | B | `ilri.org/terms-and-conditions` unreachable. | Needs written terms. Disabled. |
| KALRO | B | Homepage returned HTTP 500 during review. No reuse terms found. | Needs terms and an official access route. Disabled. |
| KAMIS (prices) | C for now | No documented public API or reuse terms found. Secondary sources only. | Disabled. Prices are never invented or inferred. |
| County agricultural announcements | B | Per-county terms not reviewed. | Needs per-county review. Disabled. |

## Result

- Class A (controlled testing): FAO newsroom **text** only. Already `reviewed_allowed` in sources.json.
- Images: **no source has verified per-image reuse rights.** The image pipeline is built and
  tested, but cannot publish a single image until a grant exists.
- Enabled sources are unchanged by this review.

## What would move a source to class A for images

1. A written licence or permission for the specific image (CC licence stated on the image
   page, or written permission from the rights holder).
2. The image URL, its creator, institution, licence URL, commercial-use status, modification
   status, verification process, verifier and date, recorded as a per-image grant.
3. An HTTPS host on the source's allowlist (the grant alone never extends the allowlist).
