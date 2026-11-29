# VAYUMA — Design System Specification

> Phase 1 deliverable. A specification, not an implementation.
> It resolves the current token conflict, defines the component contract, and sets responsive and accessibility rules.

---

## 1. Purpose and principles

The design system exists so that 19 stakeholder roles, public pages, admin screens and future services share one visual and interaction language. It must be:
- **Small enough to learn** — a compact token set and a finite component list.
- **Strict enough to enforce** — pages consume components, not bespoke CSS.
- **Honest** — components have explicit empty, loading, error and unavailable states.
- **Accessible** — WCAG 2.2 AA as the baseline.
- **Low-bandwidth** — usable without images or web fonts.

### Token tiers

1. **Primitive tokens** — raw values (`--vy-green-600`).
2. **Semantic tokens** — meaning (`--vy-color-action`, `--vy-color-text-secondary`).
3. **Component tokens** — local overrides (`--vy-button-primary-bg`).

Pages must consume semantic or component tokens. Raw hex values in page CSS are prohibited.

---

## 2. Colour system

### 2.1 Resolution of the current conflict

| Existing value | Where | Verdict |
| --- | --- | --- |
| `#087d42` | Brief, `design-tokens.css` | **Adopt as the action green.** 5.22:1 on white, AA pass |
| `#0F5132` | Active `tokens.css` | Keep only as a **dark brand surface** (headers, hero), not the default action colour |
| `#144e32` | `manifest.json` | Align to the dark brand surface |
| `#063b24` / `#0b9b54` | `style.css` gradient | Retire; replace with a flat dark brand surface |

### 2.2 Core palette

| Token | Value | Use | Contrast check |
| --- | --- | --- | --- |
| `--vy-green-700` | `#066A36` | Action hover/pressed | 6.6:1 on white |
| `--vy-green-600` | `#087D42` | Primary action, links, active state | 5.22:1 on white; white on it 5.22:1 |
| `--vy-green-500` | `#0B9350` | Charts, highlights (not text on white) | 3.9:1 — non-text only |
| `--vy-green-100` | `#E5F5E9` | Selected/positive surface | Text `#0B6B3A` = 5.87:1 |
| `--vy-green-050` | `#F0FAF3` | Subtle tint | — |
| `--vy-forest-900` | `#0B3B24` | Dark brand surface | White text 11.6:1 |
| `--vy-forest-800` | `#0F5132` | Dark surface / hero | White text 9.36:1 |
| `--vy-gold-500` | `#E2B93B` | Attention fill, focus ring on dark | `#173D2A` text = 6.47:1 |
| `--vy-gold-100` | `#FDF3D6` | Notice surface | `#6B4E00` text = 6.99:1 |

### 2.3 Neutrals

| Token | Value | Use | Contrast |
| --- | --- | --- | --- |
| `--vy-bg` | `#F4F8F5` | App background | — |
| `--vy-surface` | `#FFFFFF` | Cards, sheets | — |
| `--vy-surface-subtle` | `#FAFCFA` | Zebra rows, inset panels | — |
| `--vy-border` | `#DCE8DD` | Dividers, inputs | — |
| `--vy-border-strong` | `#C3D6C7` | Emphasis border | — |
| `--vy-text-primary` | `#173D2A` | Headings, body | 12.09:1 white; 11.28:1 on bg |
| `--vy-text-secondary` | `#52645A` | Supporting copy | 6.31:1 white; 5.88:1 on bg |
| `--vy-text-muted` | `#5A6B60` | Captions, metadata | 5.67:1 white; 5.29:1 on bg |
| `--vy-text-inverse` | `#FFFFFF` | On dark surfaces | — |

> The existing `#8c958e` muted text fails AA (3.09:1) and must be replaced by `#5A6B60` wherever it carries information. `#8c958e` may remain only for non-informational ornament, which the system otherwise avoids.

### 2.4 Semantic colours

| Token | Text | Surface | Example use | Contrast |
| --- | --- | --- | --- | --- |
| Success | `#0B6B3A` | `#E4F6E9` | Verified, saved, active | 5.87:1 |
| Warning | `#8A5200` | `#FFF4D6` | Payment due, pending review | 5.83:1 |
| Danger | `#B3261E` | `#FDE7E7` | Failed, rejected, destructive | 5.53:1 |
| Info | `#1F4E85` | `#E5EEFC` | Neutral notice, offline | 7.23:1 |
| Accent | `#6B4E00` | `#FDF3D6` | Promotional/notice (use sparingly) | 6.99:1 |

Status must never be conveyed by colour alone. Every status includes a text label and, where useful, an icon.

### 2.5 Prohibited colour behaviour

- No gradients for text or primary buttons.
- No colour as the only signal (pair with label/icon).
- No hard-coded hex values in page-level CSS.
- No pure black (`#000`) or pure grey text on tinted backgrounds.

---

## 3. Typography

### 3.1 Font strategy

The code declares `Inter` but never loads it, so most Android devices fall back to Roboto. Choose one of two options in implementation:

**Option A (recommended for low bandwidth):** system font stack only.
```
font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Noto Sans", "Helvetica Neue", Arial, sans-serif;
```
This costs zero bytes and matches user familiarity.

**Option B (desktop enhancement):** self-host a subset of Inter (Latin + Latin Extended) as WOFF2 with `font-display: swap`, loaded only at ≥768 px and only if the connection is not `saveData`. Do **not** use Google Fonts.

Either way, the design must not depend on a specific font for layout.

### 3.2 Type scale

| Token | Size / line height | Weight | Use |
| --- | --- | --- | --- |
| `--vy-text-xs` | 12 / 16 px | 500 | Captions, badges |
| `--vy-text-sm` | 14 / 20 px | 400 | Secondary body, table cells |
| `--vy-text-base` | 16 / 24 px | 400 | Body, inputs (never smaller on mobile) |
| `--vy-text-lg` | 18 / 26 px | 500 | Lead paragraph, card titles |
| `--vy-text-xl` | 20 / 28 px | 600 | Section headings |
| `--vy-text-2xl` | 24 / 32 px | 700 | Page titles |
| `--vy-text-3xl` | 30 / 36 px | 700 | Dashboard hero (max one per page) |
| `--vy-text-4xl` | 36 / 42 px | 700 | Public landing only |

### 3.3 Rules

- Body text is 16 px minimum on screens <768 px.
- Line length is 60–75 characters; reading containers cap at 680 px.
- Headings use sentence case, not ALL CAPS, except small eyebrow labels.
- Maximum two font weights per screen (regular + bold).
- Numbers in tables use tabular figures (`font-variant-numeric: tabular-nums`).
- Do not use more than three heading levels on a single mobile screen.

---

## 4. Spacing, radius, elevation, motion

### 4.1 Spacing scale (4 px base)

| Token | Value |
| --- | --- |
| `--vy-space-1` | 4 px |
| `--vy-space-2` | 8 px |
| `--vy-space-3` | 12 px |
| `--vy-space-4` | 16 px |
| `--vy-space-5` | 20 px |
| `--vy-space-6` | 24 px |
| `--vy-space-8` | 32 px |
| `--vy-space-10` | 40 px |
| `--vy-space-12` | 48 px |
| `--vy-space-16` | 64 px |

Use only these values. No arbitrary margins.

### 4.2 Radius

| Token | Value | Use |
| --- | --- | --- |
| `--vy-radius-sm` | 6 px | Inputs, badges |
| `--vy-radius-md` | 10 px | Buttons, small cards |
| `--vy-radius-lg` | 14 px | Panels, sheets |
| `--vy-radius-full` | 9999 px | Pills, avatars |

Cap card radius at 14 px. Avoid the current mix of 10/12/14/16/20 px.

### 4.3 Elevation

| Token | Value | Use |
| --- | --- | --- |
| `--vy-shadow-none` | none | Default; prefer borders |
| `--vy-shadow-sm` | `0 1px 2px rgb(23 61 42 / .06)` | Sticky header, raised card |
| `--vy-shadow-md` | `0 6px 18px rgb(23 61 42 / .10)` | Popover, dropdown |
| `--vy-shadow-lg` | `0 16px 40px rgb(23 61 42 / .16)` | Modal, bottom sheet |

Use **one** elevation level per surface. Borders (`1px solid var(--vy-border)`) are the default separation.

### 4.4 Motion

- Duration: 120 ms (micro), 200 ms (standard), 280 ms (sheet).
- Easing: `cubic-bezier(.2, .8, .2, 1)`.
- Respect `prefers-reduced-motion: reduce`; disable transforms and non-essential animation.
- Never animate content that conveys status without a static alternative.

---

## 5. Layout system

### 5.1 Breakpoints (mobile-first)

| Token | Min width | Layout |
| --- | --- | --- |
| `--vy-bp-xs` | 0 | Single column, 16 px gutter |
| `--vy-bp-sm` | 480 px | Single column, 16 px gutter |
| `--vy-bp-md` | 768 px | 8-column grid, 24 px gutter, sidebar optional |
| `--vy-bp-lg` | 1024 px | 12-column grid, 24 px gutter, persistent sidebar |
| `--vy-bp-xl` | 1280 px | 12-column grid, max content 1280 px |

Retire the current ad-hoc 390/420/430/500/520/550/600/640/650/700/767/800/850 breakpoints.

### 5.2 Containers

| Token | Value | Use |
| --- | --- | --- |
| `--vy-container-reading` | 680 px | Forms, articles, AI chat |
| `--vy-container-content` | 1120 px | Standard pages |
| `--vy-container-wide` | 1280 px | Dashboards, tables |
| `--vy-container-padding` | 16 px mobile / 24 px tablet / 32 px desktop | Horizontal padding |

### 5.3 Grid

- Mobile: 4 columns, 16 px gutter.
- Tablet: 8 columns, 24 px gutter.
- Desktop: 12 columns, 24 px gutter.
- Use CSS Grid with `minmax(0, 1fr)` to prevent overflow.
- Cards should span 4/8/12 columns; avoid fixed pixel widths.

### 5.4 App shell dimensions

| Element | Mobile | Desktop |
| --- | --- | --- |
| Top bar | 56 px | 64 px |
| Bottom navigation | 64 px + safe area | hidden |
| Sidebar | drawer, 288 px | 264 px fixed |
| Content max | 100% | 1280 px |
| Sticky action bar | 72 px + safe area | optional |

### 5.5 Safe areas

Use `env(safe-area-inset-*)` for bottom navigation and sticky actions. Never place a primary action under the Android/iOS gesture bar.

---

## 6. Navigation

### 6.1 Desktop

- Persistent left sidebar, 264 px, grouped into max three sections.
- Section labels are small uppercase eyebrows.
- The current role's home is first; primary task second; everything else under "More".
- A top bar holds the farm/account switcher, language selector, notifications and account menu.
- Maximum 7 visible sidebar items; overflow goes to "More".

### 6.2 Mobile

- Bottom navigation with **4 destinations + More** (5 maximum).
- 64 px height, icon + 11 px label, active state uses green fill and a 2 px top indicator.
- "More" opens a bottom sheet with grouped links.
- A back control appears in the top bar on any non-root screen.
- Sidebar drawers are retired on mobile; bottom navigation is the primary pattern.

### 6.3 Role-aware navigation sets

| Workspace | Primary (bottom nav) |
| --- | --- |
| Farmer | Home · Crops · Market · Advisory · More |
| Buyer / Consumer | Home · Market · Orders · Saved · More |
| Transport | Home · Jobs · Deliveries · Profile · More |
| Extension / Vet | Home · Farmers · Visits · Requests · More |
| Cooperative | Home · Produce · Market · Members · More |
| Institution / Partner | Home · Exchange · Requests · Directory · More |
| Admin | Overview · Verification · Subscriptions · Categories · More |

> The exact item sets are proposals for approval; the constraint is **5 maximum**, with role-specific items first.

### 6.4 Navigation rules

- Never use emoji as a navigation icon.
- Icons come from the VAYUMA sprite at 20 or 24 px.
- Active item has both colour and a visible indicator (not colour alone).
- Every page has a title in the top bar and a clear back destination.
- Breadcrumbs are used only on admin detail pages, not on farmer screens.

---

## 7. Buttons and actions

### 7.1 Variants

| Variant | Use | Style |
| --- | --- | --- |
| Primary | The single main action | Green fill, white text |
| Secondary | Supporting action | White fill, green border/text |
| Tertiary | Low-emphasis action | Text only |
| Destructive | Delete/reject | Danger text, danger border; solid only after confirmation |
| Link | Inline navigation | Green underlined text |

### 7.2 Sizes

| Size | Height | Padding | Text |
| --- | --- | --- | --- |
| Small | 36 px | 12 px | 14 px |
| Medium (default) | 44 px | 16 px | 16 px |
| Large | 52 px | 20 px | 16 px |

Minimum touch target is 44 × 44 px. Icon-only buttons are 44 × 44 px and require an `aria-label`.

### 7.3 Rules

- One primary button per screen region.
- Buttons use verbs: "Request produce", "Save profile", "Add crop".
- Disabled buttons explain why nearby; do not rely on opacity alone.
- Loading state replaces the label with a spinner and keeps the button width stable.
- Destructive actions require confirmation and name the object ("Delete listing 'Maize — 20 bags'?").
- Payment-locked actions must not render as disabled primary buttons with no explanation; use a clear notice and a support path.

---

## 8. Forms

### 8.1 Structure

- One column on mobile, two columns on desktop for short paired fields.
- Label above the field; never placeholder-as-label.
- Required fields marked with "(required)" text, not only an asterisk.
- Help text below the field, 14 px secondary.
- Errors below the field, danger text, with `aria-describedby`.
- Group related fields into fieldsets with a legend ("Farm details", "Contact").

### 8.2 Input rules

- Input height 44 px minimum; font size 16 px to prevent mobile zoom.
- Use the correct input type (`tel`, `email`, `number`, `date`).
- Use selects/chips for known lists (counties, units, roles).
- Prefill from the profile wherever possible.
- Show units next to numeric fields ("bags", "acres", "KES").
- Validate on blur and on submit; never clear the form on error.
- Preserve drafts in `localStorage` for forms longer than one screen, with a visible "Draft saved" state.

### 8.3 Multi-step forms

- Show "Step 1 of 4" with a progress bar.
- Each step is one topic (personal → farm → crops → review).
- Allow back navigation without data loss.
- Show a review screen before final submit.
- Save progress server-side or locally between steps.

### 8.4 Error messages

Plain language, specific, and actionable:
- Good: "Enter a phone number like 0712 345 678."
- Bad: "Invalid input."
- Good: "That phone number is already registered. Sign in instead."
- Bad: "Duplicate entry."

---

## 9. Tables and lists

### 9.1 Desktop tables

- Header row with 14 px semibold secondary text.
- Row height 52 px; zebra striping using `--vy-surface-subtle`.
- Numeric columns right-aligned with tabular figures.
- Sticky header for tables longer than one viewport.
- Row actions in a trailing menu, not a wall of buttons.

### 9.2 Mobile

- Tables collapse into **stacked record cards**.
- Each card shows the primary field, two or three secondary fields, status and one action.
- No horizontal scrolling for core data.
- Filters open in a bottom sheet.

### 9.3 Lists

- Each row: leading icon/avatar, title, supporting line, status, trailing action.
- Maximum two lines of text before truncation with an accessible full value.
- Empty lists use the empty-state component, not a blank area.

---

## 10. Cards and panels

### 10.1 Card anatomy

```
[ optional eyebrow ]
[ title ]
[ supporting text ]
[ status / metadata ]
[ primary action ] [ secondary action ]
```

- Background: surface; border: 1 px; radius: 14 px; no shadow by default.
- Padding: 16 px mobile, 24 px desktop.
- One primary action per card.
- Cards are for grouping related content, not for decoration.

### 10.2 Stat card

- Label, value, unit, and a short provenance line ("as of today", "last 30 days", "not available").
- Never show a number without its source or timeframe.
- If the value is unavailable, show "Unavailable" and a retry link, not a dash or a fake zero.

### 10.3 Panel vs card

- **Panel**: a full-width section with a heading and content.
- **Card**: a discrete object (listing, request, programme, crop).
- Do not nest more than one card level.

---

## 11. Modals, sheets and drawers

| Pattern | Use | Mobile | Desktop |
| --- | --- | --- | --- |
| Dialog | Confirmation, short form | Full-screen or large sheet | Centered 480 px |
| Bottom sheet | Filters, actions, "More" | Native sheet from bottom | Popover |
| Drawer | Secondary navigation | Retired in favour of bottom nav | Optional right panel |

Rules:
- Focus trap while open; restore focus on close.
- `Escape` closes.
- Title is announced.
- Destructive confirmation names the object and the consequence.
- Never open a modal automatically on page load.

---

## 12. Notifications, alerts and status

### 12.1 Inline alert

- Variants: info, success, warning, danger.
- Icon + title + message + optional action.
- `role="status"` for non-critical, `role="alert"` for errors.
- Dismissible only when the message is not critical.

### 12.2 Toast

- Bottom of screen on mobile, top-right on desktop.
- Auto-dismiss after 5 s; pause on hover/focus.
- Maximum one toast at a time; queue the rest.
- Never use a toast as the only record of a destructive action.

### 12.3 Status badge

- Text label always present.
- Variants: active (green), pending (warning), expired/rejected (danger), free (info), negotiated (accent).
- No badge without a legend on first use.

### 12.4 Notification centre

- Bell icon with unread count.
- Grouped by type and date.
- Mark-all-read and per-item read.
- Offline: show cached notifications with a "last synced" label.

---

## 13. Data visualisation

- Use charts only when a decision depends on the trend.
- Preferred forms: horizontal bar, simple line/sparkline, progress meter.
- No 3D, no gradients, no decorative animation.
- Always include: title, unit, timeframe, source, and a text summary.
- Colour-blind safe: pair colour with pattern or label.
- Provide a table alternative for screen readers.
- If data is insufficient, show "Not enough data yet" instead of a chart.

---

## 14. Icons and imagery

### 14.1 Icons

- Use `frontend/images/icons.svg` (60 symbols) as the single source.
- Sizes: 20 px inline, 24 px navigation, 32 px empty states.
- Stroke-based, 1.75–2 px, rounded caps.
- Every icon-only control has an accessible name.
- Retire emoji from navigation, status and headings.
- Add new symbols to the sprite rather than importing another icon library.

### 14.2 Imagery

- Produce images: optional, lazy-loaded, `loading="lazy"`, responsive `srcset`, max 80 KB thumbnail.
- Never use full-bleed photography behind text.
- Provide meaningful `alt` text or empty `alt` for decoration.
- Brand icon: PNG with a WebP alternative where supported.
- No autoplay video in the product.

---

## 15. Empty, loading, error and offline states

### 15.1 Empty state

Every empty state answers three questions:
1. Why is this empty?
2. Is that expected?
3. What can I do next?

Anatomy: icon, title, one-sentence explanation, primary action, optional secondary link.

Examples:
- "No crops yet — Add your first crop to start the season." [Add crop]
- "No listings yet — List produce to reach buyers." [Add produce]
- "No requests — Requests from buyers will appear here."

### 15.2 Loading

- Skeletons for lists and cards, not spinners, where layout is known.
- Spinner only for short indeterminate actions.
- Never show a blank white screen.
- After 8 s, show "Still loading…" with a retry.

### 15.3 Error

- Say what failed, what was preserved, and what to do.
- Never expose database or stack details.
- Include a retry and a support path.
- Distinguish "temporarily unavailable" from "not allowed" and "not found".

### 15.4 Offline

- Persistent, non-blocking banner: "You're offline. Showing saved information."
- Mark cached data with "Last updated …".
- Disable actions that require the server, with an explanation.
- Preserve form drafts locally and show "Saved on this device — will sync when online".
- Never claim an action succeeded while offline.

### 15.5 Unavailable / planned

- Use a neutral info panel, not a disabled button.
- State the reason and the alternative ("Online payments are currently unavailable. Contact support to arrange payment.").
- Never present a planned feature as working.

---

## 16. Accessibility (WCAG 2.2 AA)

### 16.1 Requirements

- **Contrast:** 4.5:1 for normal text, 3:1 for large text and UI components. The proposed palette meets this; the current muted and danger values do not.
- **Keyboard:** every action reachable and operable by keyboard; visible focus ring (`2 px` gold or green, `2 px` offset).
- **Focus order:** logical; focus trapped in dialogs; restored on close.
- **Labels:** every input has a programmatic label; errors linked via `aria-describedby`.
- **Target size:** 24 × 24 px minimum, 44 × 44 px recommended.
- **Motion:** honour `prefers-reduced-motion`.
- **Language:** `<html lang>` reflects the selected language; language changes are announced.
- **Headings:** one `h1` per page; no skipped levels.
- **Images:** meaningful alt text; decorative images empty alt.
- **Live regions:** status changes announced with `aria-live="polite"`; errors with `role="alert"`.
- **Skip link:** present on every page.
- **Zoom:** usable at 200% without loss of content.
- **No colour-only meaning.**
- **Forms:** do not disable submit without explaining why.

### 16.2 Testing

- Automated: axe-core or equivalent in CI.
- Manual: keyboard-only pass, screen reader pass (TalkBack/VoiceOver), 200% zoom, high-contrast mode.
- Include at least one low-literacy usability session per release.

---

## 17. Content, language and tone

- Plain language, active voice, short sentences.
- Use everyday agricultural terms; avoid technical jargon.
- Use "you" and "your farm".
- Numbers: `KSh 1,250`, `20 bags`, `2.5 acres`, dates `29 Nov 2026`.
- Phone: `0712 345 678` display; store normalised.
- English and Kiswahili parity for all navigation, buttons, errors, empty states and help.
- Do not translate proper nouns or official programme names.
- AI copy must say "suggestion", "estimate" or "guidance", never "instruction" or "diagnosis".
- Verification copy must state what is verified and by whom.

---

## 18. CSS architecture and implementation rules

### 18.1 Naming

- Prefix all custom properties with `--vy-`.
- Component classes: `.vy-button`, `.vy-card`, `.vy-field`, `.vy-badge`.
- State classes: `.is-active`, `.is-loading`, `.is-error`.
- Avoid element selectors for styling; scope to components.

### 18.2 File structure (future)

```
frontend/css/
  vy-tokens.css        # primitives + semantic tokens
  vy-base.css          # reset, typography, utilities
  vy-layout.css        # shell, grid, containers
  vy-components.css    # buttons, forms, cards, tables, alerts
  vy-patterns.css      # navigation, dashboard patterns, states
```

### 18.3 Migration rules

1. Introduce `vy-tokens.css` as the single source; map old `--va-*` names to `--vy-*` during a transition.
2. Replace page-level `<style>` blocks one screen family at a time.
3. Delete unused CSS/JS only after a reference audit.
4. Keep the existing sprite; add symbols rather than a second library.
5. Do not add a CSS framework or build step unless a written technical assessment justifies it.

### 18.4 Performance budget

| Budget | Target |
| --- | --- |
| CSS per page | ≤ 60 KB uncompressed |
| JS per page | ≤ 40 KB uncompressed |
| Fonts | 0 KB by default; ≤ 60 KB optional |
| Images above the fold | ≤ 1, ≤ 80 KB |
| Time to useful content on Slow 3G | ≤ 5 s |
| Layout shift (CLS) | < 0.1 |

---

## 19. Component inventory to build (minimum)

| Component | Variants |
| --- | --- |
| Button | primary, secondary, tertiary, destructive, link; sm/md/lg; loading |
| Icon button | default, ghost |
| Field | text, phone, email, number, date, select, textarea, checkbox, radio, toggle |
| Field group / fieldset | 1–2 columns |
| Search | inline, with filters |
| Chip / filter chip | default, selected, removable |
| Card | object, stat, action, notice |
| Panel | section, with header/action |
| Table | standard, compact, responsive cards |
| List row | default, with avatar, with status |
| Badge | success, warning, danger, info, neutral |
| Alert | info, success, warning, danger |
| Toast | success, error, info |
| Modal / dialog | confirmation, form |
| Bottom sheet | filters, actions, more |
| Tabs | underline, segmented |
| Pagination | numbered, load-more |
| Progress | bar, meter, stepper |
| Empty state | default, error, offline |
| Skeleton | text, card, list, table |
| Avatar | image, initials, sizes |
| Breadcrumb | admin only |
| Tooltip / help | inline help, info popover |
| Upload | avatar, document (with preview and limits) |
| Map placeholder | optional, lazy |

---

## 20. Governance

- Every new screen must use documented components and tokens.
- Any new colour, spacing value or font size requires a design-system change, not a page override.
- Pull requests that add inline `<style>` blocks to pages are rejected once the system is adopted.
- A visual regression suite (screenshots at 360/768/1280) runs on the component library.
- The design system is versioned; breaking changes are documented.
