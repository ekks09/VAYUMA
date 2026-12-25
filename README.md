<p align="center">
  <img src="VAYUMA_8/vayuma/frontend/images/pwa/icon-192.png" alt="VAYUMA logo" width="112">
</p>

<h1 align="center">VAYUMA</h1>
<p align="center"><strong>Connecting agriculture. Empowering every harvest.</strong></p>
<p align="center">A PHP-powered agricultural ecosystem connecting farmers, buyers and the people who support them.</p>

![VAYUMA welcome page](docs/images/welcome.png)

## About VAYUMA

VAYUMA brings together agricultural stakeholders in one place: farmers, consumers, buyers, cooperatives, transport providers, extension officers, researchers and institutional partners. The platform combines role-based dashboards with marketplace, advisory and subscription experiences.

- **Agricultural marketplace** — explore produce listings, orders and delivery workflows.
- **19 stakeholder roles** — dedicated navigation and profiles for different participants.
- **Farm tools** — climate, soil, crop planning, disease and advisory pages.
- **Subscription management** — role-based plans and administrator-managed pricing.
- **English and Kiswahili** — language choices across the user experience.
- **Installable web app** — PWA manifest, install guidance and an offline fallback, while retaining the PHP backend.

![VAYUMA sign-in page](docs/images/sign-in.png)

*Screenshots show the local public preview. They do not demonstrate a live database or authenticated account.*

## PWA experience

On a supported browser over HTTPS, open VAYUMA and use the browser's install option or the in-app install prompt. On iPhone and iPad, use Safari's **Share → Add to Home Screen**. An initial online visit is required. Offline mode displays a fallback and reuses selected public static assets; account pages, API responses, uploads, payments and POST requests are not stored for offline use.

Automated Chromium tests cover manifest/installability, worker caching, offline fallback and simulated mobile install prompts. Physical Android/iOS installation, authenticated navigation and deployed HTTPS behavior still need verification. Several dashboards have known horizontal overflow on narrow screens.

## Repository guide

| Path | Purpose |
| --- | --- |
| [`VAYUMA_8/vayuma/`](VAYUMA_8/vayuma/) | PHP application, assets and database migrations |
| [`VAYUMA_8/tests/`](VAYUMA_8/tests/) | PWA, navigation, security and schema checks |
| [`VAYUMA_8/staging/sql/`](VAYUMA_8/staging/sql/) | Reference schema, audit queries and manual migration candidates |
| [`render.yaml`](render.yaml) | Render staging Blueprint |
| [`VAYUMA_8/README.md`](VAYUMA_8/README.md) | Local setup, deployment notes and integration guides |

## Current deployment status

This repository is **not yet verified for production**. Test in an isolated staging environment first. Real Render–TiDB TLS, account and role flows, schema compatibility, backups, durable uploads and sessions require verification. Sub-counties and wards require verified data. The TiDB identity migration candidate requires an end-to-end integration test.

**Paystack is opt-in per environment and fails closed.** New checkout starts only when `PAYMENTS_ENABLED=1` *and* the full mode-matched configuration is present (`APP_ENV=production` with `PAYSTACK_ENV=live` and a live key in production; test keys everywhere else; KES; confirmed merchant capabilities; HTTPS callback/webhook URLs; a valid fee). `PAYMENTS_ENABLED=0` is the emergency stop — verification/webhooks for already-charged transactions keep working so they can reconcile. Production credentials are supplied only through the deployment environment; none are in this repository. The operator's live-activation checklist (merchant capabilities, seller settlement accounts, reconciliation drills) lives in `VAYUMA_8/vayuma/PAYSTACK_PRODUCTION_READINESS.md`; implementation and migration details are in `VAYUMA_8/vayuma/PAYSTACK_SETUP.md`.

## Technology

PHP · MySQL-compatible databases, including TiDB under evaluation · Apache · HTML, CSS and JavaScript · Progressive Web App

See the [application README](VAYUMA_8/README.md) for setup details. Keep credentials, local configuration, uploads and backups out of the repository. No license is currently specified.
