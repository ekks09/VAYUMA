# VAYUMA — Design Reference Research

> Phase 1 deliverable. This document records what was actually accessed, what was not, and how each reference informs the VAYUMA redesign.
> References are inspiration, not templates. No branding, proprietary illustration, layout or asset is copied.

---

## 0. Access log (honest record)

| Ref | Source | URL | Access result | Evidence used |
| --- | --- | --- | --- | --- |
| A | TERA — Farm Management SaaS (Behance) | `https://www.behance.net/gallery/251337883/Farm-Management-SaaS-Platform-UIUX-Design-TERA` | **Not accessible.** `curl` returned HTTP 403; browser navigation failed with `ERR_HTTP_RESPONSE_CODE_FAILURE`. | Title and URL only. No visual or textual project content was inspected. |
| B | AgriNext — Agriculture Management Mobile App (Dribbble) | `https://dribbble.com/shots/27509307-AgriNext-modern-agriculture-management-mobile-app` | **Accessed.** Page rendered in browser; description, palette and preview image visible. | Rendered screenshot and project description. |
| C | Cultiveq — Smart Farming AI Mobile App (Dribbble) | `https://dribbble.com/shots/27082697-Cultiveq-Smart-Farming-AI-Mobile-App-UI-UX-Design` | **Accessed.** Page rendered; description, palette and video still visible. | Rendered screenshot and project description. |
| D | AgriGrow — Precision Agriculture (Dribbble) | `https://dribbble.com/shots/27892167-AgriGrow-Precision-Agriculture-Smart-Farming-Mobile-App-UI` | **Partially accessed.** Page and written description loaded; the preview image/video did not render (blurred placeholder). | Written project description, palette and stated flow only. Visual detail is not claimed. |
| E | Farm Management SaaS — UX/UI Dashboard (Behance) | `https://www.behance.net/gallery/240599569/Farm-Management-SaaS-UX-UI-Dashboard-Agriculture-App-UI` | **Not accessible.** `curl` returned HTTP 403. Browser not retried after Behance's first block. | Title and URL only. No visual or textual project content was inspected. |
| F | GSMA AgriTech UX Design Guidebook (PDF) | `https://www.gsma.com/solutions-and-impact/connectivity-for-good/mobile-for-development/wp-content/uploads/2025/10/AgriTech-UX-Design-Guidebook.pdf` | **Fully accessed.** HTTP 200, 5.2 MB, 52 pages. Text extracted and read. | Full guidebook text (chapters 3–6, case studies, worksheets). |
| — | Dribbble agriculture dashboard search | `https://dribbble.com/search/agriculture-dashboard-ui` | **Not individually inspected.** Dribbble returns a JS challenge to non-browser clients; browser action budget was reserved for the named references. | Not used as evidence. |
| — | Dribbble farm management tag | `https://dribbble.com/tags/farm-management-dashboard` | **Not individually inspected.** Same limitation. | Not used as evidence. |
| — | Behance agriculture search | `https://www.behance.net/search/projects/agriculture%20dashboard` | **Not accessible.** Behance blocks non-authenticated automated access (403). | Not used as evidence. |

> Tavily search/extract was attempted for the Behance projects but the account had reached its plan limit, so no secondary description was available. Nothing is claimed about the inaccessible references beyond their titles.

---

## 1. Reference A — TERA, Farm Management SaaS (Behance)

### Access status
Not accessible. HTTP 403 from Behance; browser navigation failed. The only information available is the project title: a farm-management SaaS platform UI/UX design named TERA.

### What it likely does well (from title and category only — not verified)
A farm-management SaaS project typically unifies field, crop and operational data in a desktop dashboard. This is the exact problem VAYUMA's farmer and cooperative workspaces face.

### VAYUMA screen or workflow that could benefit
- Farmer desktop workspace (`farmer_dashboard.php` → future TRIX).
- Cooperative workspace (`cooperative_dashboard.php`).

### Characteristics that could be adapted (to be validated if access is later granted)
- A single farm workspace rather than a menu of disconnected tools.
- Crop/field records presented as operational objects.
- Clear separation between overview, records and actions.

### Characteristics not to copy
- Any branded visual identity, illustration or exact layout.
- Dense desktop-only composition that ignores narrow screens.
- Decorative dashboards whose charts do not drive a decision.

### Kenyan / low-bandwidth adjustment
If this reference is later reviewed, adapt only its **information architecture**, not its asset weight. VAYUMA must render the equivalent workspace with text, tables and a small icon set, and must remain usable when images fail to load.

> **Limitation:** No visual or interaction claim about TERA is made in this document.

---

## 2. Reference B — AgriNext, Agriculture Management Mobile App (Dribbble)

### Access status
Accessed. The page rendered with a three-screen preview and a written feature list. The visible preview is marketplace-oriented: an e-market home, a produce detail screen, and an all-products list.

### What the reference does well
- **Mobile-first e-commerce clarity.** A search field, category chips (Seeds, Vehicles, Fertilizers, Insecticide, Tools), product cards and a single prominent green "Add to cart" action.
- **Strong primary action per screen.** Each product screen has one obvious next step.
- **Warm, agricultural colour.** A light green canvas, deep green primary buttons and an amber promotional card.
- **Compact bottom navigation.** Home, E-Market, Cart, Profile — four destinations, recognisable icons.
- **Useful product metadata.** Ratings, pack size, price and a short benefit list ("Choose healthy seeds", "Prepare the soil", "Water regularly").
- **Promotional card that is clearly promotional**, not disguised as data.

### VAYUMA screens that benefit
- `market_connect.php`, `category.php`, `produce_details.php`, `buy_product.php` (marketplace).
- `add_produce.php` and `my_produce.php` (listing cards).
- Mobile bottom navigation for the farmer and buyer workspaces.

### Characteristics to adapt
- Four-item bottom navigation as the mobile default, with "More" for the rest.
- Category chips as a fast filter, with an "All" reset.
- One primary action per product/listing card.
- Compact product metadata: quantity, unit, price, location, seller.
- A separate, visually distinct promotional/notice card.

### Characteristics not to copy
- The e-commerce assumption that every listing is instantly purchasable. VAYUMA uses **produce requests**, not carts, and payments are locked.
- Ratings and review counts unless VAYUMA actually collects them.
- The yellow promotional card style as a general container; it should be reserved for genuine notices.
- Heavy product photography as the primary information carrier.

### Kenyan / low-bandwidth adjustment
- Replace photography-first cards with a text-first card: crop name, quantity, unit, price, county, seller, freshness. Use a single optional thumbnail.
- Keep chips to 5–7 visible options; use a "More filters" sheet.
- Use KES formatting and Kenyan units (bags, kg, tonnes, crates).
- Make the primary action "Request produce" and state that payment is arranged offline while payments are locked.
- Bottom nav labels must be translatable; icons must come from the VAYUMA sprite, not emoji.

---

## 3. Reference C — Cultiveq, Smart Farming AI Mobile App (Dribbble)

### Access status
Accessed. The page rendered a video still and written description. The visible still shows an immersive weather hero (temperature, rain probability, high/low), a "Today's AI Suggestion" stack (Plant Seeds, Fertilize Plant, Check Pest), and a "My Cultivation Hub" list of crop cards with planting dates and age in hours.

### What the reference does well
- **Weather as context, not decoration.** Temperature and rain probability sit at the top because they change the day's decisions.
- **AI suggestions are small, named actions**, not a wall of generated text.
- **Crop cards show a state**: crop, planting date, elapsed time, and an action.
- **A single "cultivation hub"** groups crops in one place.
- **Strong visual hierarchy**: one large number, then a short list of actions.

### VAYUMA screens that benefit
- TRIX farmer dashboard (weather, crop journey, today's tasks).
- `climate.php` (weather presentation).
- `crop_calendar.php` and future crop-instance screens.
- AI entry points (`ai_advisor.php`, AI drawer).

### Characteristics to adapt
- Weather summary at the top of the farmer workspace, with source and timestamp.
- AI suggestions as **discrete, labelled actions** ("Check for pests", "Review soil result") with a "Why am I seeing this?" link.
- Crop cards that show crop, planting date, stage and next task.
- A single "My crops" hub instead of scattering crop tools across the sidebar.

### Characteristics not to copy
- The glassmorphic, full-bleed photographic background. It is expensive on data and unreadable in sunlight.
- The very large type and immersive hero on every screen; it pushes operational content below the fold.
- Presenting AI suggestions as confident instructions. VAYUMA must label them as suggestions and offer a human escalation path.
- The green-on-green palette with low text contrast in places.

### Kenyan / low-bandwidth adjustment
- Replace the photo hero with a solid or lightly textured green header and a compact weather strip.
- Show temperature, rain probability and a one-line implication ("Rain likely — delay spraying"), not a full-bleed scene.
- Cache the last weather summary locally and mark it "Last updated 2 h ago" when offline.
- AI suggestions must be dismissible, explainable and never auto-scheduled.

---

## 4. Reference D — AgriGrow, Precision Agriculture (Dribbble)

### Access status
Partially accessed. The written project description and palette loaded; the preview image/video did not render, so no pixel-level layout claim is made. The description is specific and is used as the evidence base.

### What the reference does well (per description)
- **A clear operational flow:** monitor field map → explore field crop overview → analyse soil nutrients → apply urgent recommendations and schedule tasks.
- **Geospatial field mapping** with zones, boundaries, humidity and nutrient tags.
- **Soil nutrient status** shown as "Low / Optimal / Deficient" with action cards.
- **Urgent action cards** ("Apply Nitrogen (Urea)", "Potash Booster") paired with "Apply Now" and "Schedule".
- **Integrated application schedule** (monthly planner for fertilising and irrigation).
- **Earthy, organic palette** with structured cards.

### VAYUMA screens that benefit
- Future TRIX "Crop development journey" and "Smart calendar".
- `soil_analysis.php` and `soil_records.php`.
- `crop_calendar.php`.
- Future task scheduling.

### Characteristics to adapt
- The **flow order**: map/overview → crop → soil → action → schedule. This maps naturally onto the TRIX journey.
- Soil status as a small set of labelled states with a recommended next step.
- Action cards that connect a finding to a dated task.
- A compact monthly schedule view.

### Characteristics not to copy
- Satellite mapping, sensor diagnostics and precision-agriculture claims. VAYUMA has no field geometry, sensors or verified lab integration today.
- Prescriptive chemical rates ("Apply Urea", "Potash Booster") as if they were safe generic advice. VAYUMA must not invent application rates.
- Photo-heavy nutrient cards and high-resolution landscapes.
- The assumption that a farmer has multiple mapped fields; most VAYUMA farmers have one farm record.

### Kenyan / low-bandwidth adjustment
- Replace the map with a simple **farm summary** (name, county, size, soil type, irrigation) and a link to "Update location".
- Soil results remain user-entered and must be labelled "not independently verified".
- Recommendations link to an extension officer or verified guidance; no chemical rate is generated by the UI.
- The schedule is a text list grouped by week, not an image-based calendar.
- Any future map must be optional and lazy-loaded.

---

## 5. Reference E — Farm Management SaaS UX/UI Dashboard (Behance)

### Access status
Not accessible. HTTP 403 from Behance. Only the title is available.

### What it likely does well (from title only — not verified)
A desktop farm-management SaaS dashboard usually demonstrates navigation grouping, data density and a consistent card/grid system.

### VAYUMA screen or workflow that could benefit
- Desktop cooperative and institutional workspaces.
- Admin dashboard information grouping.

### Characteristics that could be adapted (if access is later granted)
- Sidebar grouping of related functions.
- Consistent card and table composition.
- A clear page header with title, context and primary action.

### Characteristics not to copy
- Branding, illustration or exact layout.
- Dense dashboards built for large monitors.
- Charts that are decorative rather than decision-supporting.

### Kenyan / low-bandwidth adjustment
Use only the **information grouping** lessons. VAYUMA's desktop layouts must degrade to a single column at 768 px and avoid image-heavy panels.

> **Limitation:** No visual claim about this project is made.

---

## 6. Reference F — GSMA AgriTech UX Design Guidebook (PDF)

### Access status
Fully accessed. 52 pages, text extracted and read. This is the most important reference because it is research-based and specific to low-income agricultural users.

### What the guidebook does well

**Chapter 3 — Get to know your users**
- Maps users' digital reality across device access, connectivity, digital literacy, app habits, and language/phone settings.
- Recommends mixing interviews with observation; short, focused sessions; meeting users in their environment; including diverse users.
- Turns findings into clustered insights, personas, journey maps, pain points and a value-vs-effort priority matrix.

**Chapter 4 — Make users feel at home**
- *Roll out the red carpet*: easy onboarding, rapid registration, an "unregistered user" option where possible, lightweight/offline-friendly formats, agents as a supported channel.
- *Create a familiar environment*: local language, personal touch, strong local visuals, familiar patterns from WhatsApp/Facebook/mobile money.
- *Mimic farm processes*: follow the seasonal workflow (land prep, planting, tending, harvest); right information at the right time; patience across seasons.
- *Design user-friendly interfaces*: less is more, limit noise, limit choice, and use architectural, visual and textual hierarchy.

**Chapter 5 — Keep users coming back**
- *Make data entry easy*: smart sequencing, less typing/more tapping, sensible defaults, timely prompts, polite reminders, clear field labels, "more info" help, flexible retroactive entry, mistake prevention.
- *Make it efficient*: prioritise key actions on the home screen, cut clutter, stay logged in, preserve drafts, design for offline use with explicit sync states, avoid decision fatigue.
- *Make it rewarding*: show progress, give insights not raw data, present data in the right time context, break insights into bite-sized pieces, celebrate consistency, offer incentives, let records work for the user.

**Chapter 6 — Grow your product, not your problems**
- *Keep it manageable*: group features by user segment, prioritise ruthlessly, phase out low-value features, pay design debt, think platform not products, build for sustainable growth.
- *Optimise where it matters*: focus on the most-used flows, fix small frequent frustrations, simplify critical screens, use field feedback and behavioural data.
- *Keep it consistent*: familiar mobile patterns, think in components, a clear visual language, a design system, consistent actions, test consistency, synchronise channels (app, web, SMS, USSD).

### Case studies with direct relevance
| Case | Lesson for VAYUMA |
| --- | --- |
| OKO (Mali) | Replace a long single form with a short multi-step flow; support group registration for agents; explain the product during onboarding. |
| Greenovator (Myanmar) | Voice input/output can unlock users uncomfortable with typing; simplify a content-heavy home screen. |
| MooMe (Tunisia) | Too many features and bold colour overwhelm; start with basic functionality and let users opt into depth; connect data entry directly to insight. |
| Jokalante (Senegal) | A crowded top menu and many grey buttons destroy confidence; simplify navigation and make the primary action obvious. |
| Esoko (Ghana) | Group registration thematically (personal, location, farm, crop); use dropdowns/selection; let users review and correct entries. |
| TDX (Ghana) | Task-oriented tools that work offline and show order status, payments and pending items in one view. |
| Farmspeak (Nigeria) | Remove excess features; make data entry easy and show immediate insights; support offline. |
| eProd (multi-country) | Keep the underlying information architecture; a UI redesign with fewer steps and clearer labels can rescue a mature product. |
| Winich Farms (Nigeria) | A focused operational dashboard (inventory/fulfilment) can be more valuable than broad feature coverage. |

### VAYUMA screens that benefit
This reference applies to the entire product, especially:
- registration and onboarding (`register.php`, `role.php`, `profile_setup.php`, `onboarding.php`);
- farmer dashboard and tools;
- marketplace and order flows;
- offline/PWA behaviour;
- admin and field-agent workflows.

### Characteristics to adapt
1. **Multi-step, resumable onboarding** with progress and review.
2. **Less typing, more tapping**: selects, chips, defaults, prefill from profile.
3. **One primary action per screen**, with secondary actions demoted.
4. **Group features by role segment** and hide irrelevant tools.
5. **Explicit offline and sync states**, with local drafts.
6. **Plain language and local terms**, with Kiswahili parity.
7. **Familiar mobile patterns**: bottom navigation, back behaviour, visible confirmation.
8. **A real design system** with consistent components and actions.
9. **Progress and insight framing** rather than raw numbers.
10. **Human channels** (agents, extension officers, SMS/USSD) kept aligned with the app.

### Characteristics not to copy
- The guidebook's worksheets and workshop formats are process tools, not UI.
- Its examples come from multiple countries; Kenyan crop, county and payment specifics must be supplied by VAYUMA, not assumed.
- It does not prescribe a visual style; VAYUMA must still define its own brand.

### Kenyan / low-bandwidth adjustment
The guidebook is already written for low-connectivity, low-literacy agricultural users, so its recommendations are adopted largely as-is. Additional VAYUMA-specific adjustments:
- Treat **data cost** as a first-class constraint: no autoplay video, no web-font blocking, no large hero images.
- Support **shared devices**: avoid long-lived sensitive sessions on shared phones; make sign-out obvious; do not cache account pages.
- Support **USSD/SMS continuity** for users who cannot use the app, while keeping terminology consistent.
- Support **field agents** with batch-friendly onboarding and printable/exportable records.

---

## 7. Cross-reference synthesis

### 7.1 Patterns worth adopting (with source)

| Pattern | Source | VAYUMA use |
| --- | --- | --- |
| Four-item bottom navigation | B, GSMA | Mobile shell for all roles |
| Category chips + "All" | B | Marketplace filters |
| One primary action per card | B, GSMA | Listings, tasks, requests |
| Weather as a compact context strip | C | TRIX, climate page |
| AI as named suggestions, not prose | C, GSMA | AI drawer and advisor |
| Crop card with planting date and stage | C, D | Future crop hub |
| Flow: overview → crop → soil → action → schedule | D | TRIX journey |
| Multi-step, resumable onboarding | GSMA | Registration and role setup |
| Less typing, more tapping | GSMA | All forms |
| Explicit offline/sync states | GSMA | PWA and forms |
| Progress and insight framing | GSMA | Dashboards |
| Group features by segment | GSMA | Navigation and sidebars |
| Design system and consistent actions | GSMA | Component library |
| Human escalation for advice | GSMA, VAYUMA principle | AI, disease, soil |

### 7.2 Patterns to reject

| Pattern | Source | Why rejected |
| --- | --- | --- |
| Glassmorphism and photo heroes | C | Bandwidth, sunlight legibility, distraction |
| Satellite maps and sensor dashboards | D | No VAYUMA data supports them |
| Prescriptive chemical advice | D | Safety and liability |
| Cart/checkout e-commerce model | B | VAYUMA uses produce requests; payments locked |
| Ratings without a rating system | B | Fabricated trust signal |
| Emoji navigation | Current VAYUMA | Inconsistent rendering, informal |
| Dense multi-column desktop dashboards | A/E (category) | Mobile and low-literacy users excluded |
| Decorative charts | A/E (category) | No operational decision |

### 7.3 The VAYUMA synthesis

VAYUMA should combine:
- **GSMA's inclusive, low-bandwidth discipline** as the foundation;
- **AgriNext's mobile marketplace clarity** for trade;
- **Cultiveq's weather-and-suggestion hierarchy** for the farmer workspace;
- **AgriGrow's operational flow** for the crop journey and calendar;
- **the desktop grouping discipline implied by TERA and the Behance SaaS references** (validated only when access is available).

It should not become any of them. The distinctive VAYUMA position is **a multi-stakeholder operating platform** — the marketplace, the advisory tools and the institutional workspaces must feel like one system.

---

## 8. Research limitations and next steps

### Limitations
- Two Behance references (A, E) could not be accessed. No visual conclusions are drawn.
- AgriGrow's preview did not render; only its written description informed the analysis.
- Dribbble/Behance search pages were not individually inspected.
- No primary user research (interviews, field observation) was conducted in this phase. Personas and journeys in the blueprint are grounded in the codebase and the GSMA guidebook, not in new field data.
- No analytics data was available to validate which flows are most used.

### Recommended next research
1. **Five farmer interviews** across two counties, at least two women, at least two low-literacy users, in English and Kiswahili.
2. **Three stakeholder interviews** (cooperative, transport provider, extension officer).
3. **Two staff interviews** (verification/admin, onboarding).
4. **Device and connectivity audit** in the target areas.
5. **Usability test** of the TRIX first-use flow and the marketplace request flow on a 360 px Android device.
6. **Accessibility review** with a screen reader and keyboard-only pass.

These should be completed before visual implementation is locked, but they do not block the design system and structural blueprint.
