# VAYUMA — Stakeholder Workspace Matrix

> Phase 1 deliverable. All 19 roles are represented. Staff Access is treated as a separate privileged system, not a 20th public role.

---

## 1. How to read this document

Each role entry defines:
1. Primary user objective
2. Key onboarding information
3. Main dashboard purpose
4. Primary actions
5. Important information
6. Required verification
7. Subscription relevance
8. Permissions
9. Shared components
10. Role-specific components

### Shared across all roles

**Shared components:** app shell (top bar, bottom navigation, sidebar), account menu, language selector, subscription banner, verification badge, empty/loading/error/offline states, notification centre, help/support entry, AI entry point (where permitted), profile hub, subscription page, marketplace shell, exchange/request primitives, table/list primitives, form primitives, document/produce card primitives.

**Shared constraints:**
- Every role has a mapped dashboard and profile route in `includes/role_routes.php`.
- Subscription enforcement applies by default; free and negotiated plans are handled by the same state machine.
- Public registration never grants admin or staff rights.
- Verification for non-farmer roles is stored in `stakeholder_profiles.verification_status` (`pending`, `verified`, `rejected`).
- Farmers do not have a `verification_status` in `farmer_profiles`; their readiness is profile completion plus staff onboarding/claim where enabled.

### Role index

| # | Role | Plan | Plan type |
| --- | --- | --- | --- |
| 1 | Farmer | 299 | paid |
| 2 | Buyer | 499 | paid |
| 3 | Consumer | 199 | paid |
| 4 | Transport Provider | 399 | paid |
| 5 | Researcher | 999 | paid |
| 6 | Extension Officer | — | free |
| 7 | Cooperative | 999 | paid |
| 8 | Financial Institution | 2999 | paid |
| 9 | Input Supplier | 999 | paid |
| 10 | Manufacturer | 999 | paid |
| 11 | Warehouse Provider | 799 | paid |
| 12 | Retailer | 499 | paid |
| 13 | Agribusiness / Trader | 699 | paid |
| 14 | Veterinary Officer | 499 | paid |
| 15 | Insurance Provider | 1999 | paid |
| 16 | Government Officer | — | free |
| 17 | NGO / Development Partner | 1499 | paid |
| 18 | Agricultural Service Provider | 799 | paid |
| 19 | Strategic Partner | — | negotiated |

---

## 2. Producers and producer organisations

### 2.1 Farmer

| Attribute | Definition |
| --- | --- |
| Primary objective | Plan, grow, monitor and sell produce profitably, with trustworthy local advice. |
| Key onboarding information | Full name, phone, county, sub-county, farm name, farm location, farm size + unit, farming experience, main crops, secondary crop, soil type, irrigation. |
| Main dashboard purpose | TRIX operating workspace: farm state, crops, today's tasks, weather, readiness, market access. |
| Primary actions | Add/update farm, add crop, record planting date, view today's tasks, check weather, list produce, view orders, ask AI, record soil result. |
| Important information | Farm readiness, active crops and stage, next task, weather implication, listing performance, order requests, subscription/access state. |
| Required verification | Farm profile complete. Optional staff onboarding/claim where enabled. No formal `verification_status`. |
| Subscription relevance | Paid 299/month; 30-day trial and 24-hour monthly dashboard window available; AI available to signed-in accounts. |
| Permissions | Farmer-only tools (climate, soil, score, opportunities, calendar, disease, budget, add/my produce, seller orders); may place produce requests; may not access admin/staff or other role dashboards. |
| Shared components | Shell, subscription banner, AI, marketplace, forms, cards, empty states. |
| Role-specific components | Farm readiness meter, crop journey, today's tasks, weather strip, crop hub, soil record card, farming score, budget planner. |

### 2.2 Cooperative

| Attribute | Definition |
| --- | --- |
| Primary objective | Manage members, aggregate produce and reach markets collectively. |
| Key onboarding information | Cooperative name, type, registration number, member count, contact person, county, location, description. |
| Main dashboard purpose | Collective operations: members, produce, market access, services. |
| Primary actions | Update cooperative profile, list collective produce, browse market, view orders, access climate/AI. |
| Important information | Member/produce summary, active listings, orders, verification status, subscription state. |
| Required verification | `stakeholder_profiles.verification_status`. |
| Subscription relevance | Paid 999/month. |
| Permissions | Cooperative dashboard and profile; produce listing; marketplace; AI; may place requests. |
| Shared components | Shell, marketplace, produce cards, requests, subscription banner. |
| Role-specific components | Member summary, collective produce board, cooperative profile form. |

---

## 3. Buying, consumption and trade

### 3.1 Buyer

| Attribute | Definition |
| --- | --- |
| Primary objective | Discover real produce and request quantities from farmers. |
| Key onboarding information | Business name, business type, buyer type, county, location, products interested, expected volume, delivery preference, preferred product, payment method, full name. |
| Main dashboard purpose | Sourcing: discover produce, saved items, orders, deliveries. |
| Primary actions | Search marketplace, save listing, request produce, track orders, request delivery, view farmer details. |
| Important information | Available listings, saved items, order status, delivery status, payment state (locked). |
| Required verification | `stakeholder_profiles.verification_status` where stored; buyer profile completion. |
| Subscription relevance | Paid 499/month. |
| Permissions | Buyer dashboard/profile, marketplace, place orders, saved items, deliveries; cannot sell produce. |
| Shared components | Marketplace, listing cards, order list, saved-items toggle, delivery request. |
| Role-specific components | Sourcing dashboard, saved items, buyer profile form. |

### 3.2 Consumer

| Attribute | Definition |
| --- | --- |
| Primary objective | Find trusted agricultural products and make informed purchases. |
| Key onboarding information | Full name, county, location, favourite products, preferred product, preferred delivery, shopping frequency, shopping preference. |
| Main dashboard purpose | Discovery: fresh produce, favourites, orders. |
| Primary actions | Browse produce, view details, request produce, view orders, manage preferences. |
| Important information | Available produce, favourites, order status, delivery options. |
| Required verification | Profile completion. |
| Subscription relevance | Paid 199/month. |
| Permissions | Consumer dashboard/profile, marketplace, orders. |
| Shared components | Marketplace, product cards, order list. |
| Role-specific components | Consumer discovery layout, preferences form. |

### 3.3 Retailer

| Attribute | Definition |
| --- | --- |
| Primary objective | Buy agricultural products for resale and serve customers. |
| Key onboarding information | Organisation name, type, county, location, contact phone, service focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Resale operations: products, orders, marketplace. |
| Primary actions | Source produce, manage orders, publish offers, browse directory. |
| Important information | Available produce, incoming/outgoing requests, verification, subscription. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 499/month. |
| Permissions | Generic stakeholder dashboard; marketplace orders; exchange; requests. |
| Shared components | Generic stakeholder dashboard, exchange, requests, directory. |
| Role-specific components | Retail catalogue concept (future), generic profile form. |

### 3.4 Agribusiness / Trader

| Attribute | Definition |
| --- | --- |
| Primary objective | Aggregate, trade and distribute agricultural produce. |
| Key onboarding information | Organisation name/type, county, location, contact, service focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Trading operations: supply network, marketplace, distribution. |
| Primary actions | Source produce, publish offers, manage requests, coordinate distribution. |
| Important information | Available produce, supplier network, orders, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 699/month. |
| Permissions | Generic stakeholder dashboard; marketplace; exchange; requests; directory. |
| Shared components | Generic dashboard, marketplace, exchange, requests. |
| Role-specific components | Supply-network view (future), distribution coordination (future). |

---

## 4. Inputs, logistics, processing and services

### 4.1 Input Supplier

| Attribute | Definition |
| --- | --- |
| Primary objective | Supply certified seeds, fertiliser, equipment and farm inputs. |
| Key onboarding information | Organisation name/type, county, location, contact, service focus, licence, registration, capacity, service area, description. |
| Main dashboard purpose | Supply operations: products/stock, farmer requests, delivery. |
| Primary actions | Publish offers, respond to requests, manage orders, update profile. |
| Important information | Offers, pending requests, verification, subscription. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 999/month. |
| Permissions | Generic stakeholder dashboard; exchange; requests; marketplace orders. |
| Shared components | Generic dashboard, exchange, requests. |
| Role-specific components | Product/stock catalogue (future), input request queue. |

### 4.2 Manufacturer

| Attribute | Definition |
| --- | --- |
| Primary objective | Source agricultural raw materials and manage production. |
| Key onboarding information | Organisation name/type, county, location, contact, focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Sourcing and production planning. |
| Primary actions | Browse produce, publish offers, manage orders. |
| Important information | Available raw materials, orders, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 999/month. |
| Permissions | Generic dashboard; marketplace; exchange; orders. |
| Shared components | Generic dashboard, marketplace, exchange. |
| Role-specific components | Production capacity panel (future). |

### 4.3 Warehouse Provider

| Attribute | Definition |
| --- | --- |
| Primary objective | Provide safe agricultural storage and handling. |
| Key onboarding information | Warehouse/storage business name, facility type, county, town/facility location, contact, storage services, capacity, coverage, description, licence/registration. |
| Main dashboard purpose | Storage capacity and storage requests. |
| Primary actions | Publish storage offer, respond to requests, update capacity. |
| Important information | Available capacity, requests, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 799/month. |
| Permissions | Generic dashboard; exchange; requests. |
| Shared components | Generic dashboard, exchange, requests. |
| Role-specific components | Capacity panel, storage request queue (future), warehouse-specific profile labels. |

### 4.4 Transport Provider

| Attribute | Definition |
| --- | --- |
| Primary objective | Move produce safely from farm to market. |
| Key onboarding information | Business name, county, operating area, phone, registration number, service type, vehicle type, vehicle capacity. |
| Main dashboard purpose | Delivery jobs and accepted orders. |
| Primary actions | View available delivery requests, accept/update delivery, update profile. |
| Important information | Open deliveries, active deliveries, route/area, verification. |
| Required verification | Profile completion; `verification_status` where stored. |
| Subscription relevance | Paid 399/month. |
| Permissions | Transport dashboard/profile; delivery queue; accepted orders view. |
| Shared components | Shell, order/delivery cards, status badges. |
| Role-specific components | Delivery job queue, vehicle/route panel. |

### 4.5 Agricultural Service Provider

| Attribute | Definition |
| --- | --- |
| Primary objective | Offer machinery, irrigation, spraying and other farm services. |
| Key onboarding information | Organisation name/type, county, location, contact, service focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Service catalogue and bookings. |
| Primary actions | Publish service offers, respond to requests, set service areas. |
| Important information | Offers, requests, coverage, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 799/month. |
| Permissions | Generic dashboard; exchange; requests; directory. |
| Shared components | Generic dashboard, exchange, requests, directory. |
| Role-specific components | Service catalogue (future), booking queue (future). |

---

## 5. Knowledge, advice and animal health

### 5.1 Researcher

| Attribute | Definition |
| --- | --- |
| Primary objective | Share agricultural research, innovation and knowledge. |
| Key onboarding information | Institution, qualification, research area, bio, location. |
| Main dashboard purpose | Research profile and knowledge contribution. |
| Primary actions | Update research profile, access climate/soil references, connect with stakeholders. |
| Important information | Research areas, profile completeness, verification, subscription. |
| Required verification | Profile completion; `verification_status` where stored. |
| Subscription relevance | Paid 999/month. |
| Permissions | Researcher dashboard/profile; climate; directory. |
| Shared components | Shell, profile form, climate tools, directory. |
| Role-specific components | Research areas panel, knowledge contribution (future). |

### 5.2 Extension Officer

| Attribute | Definition |
| --- | --- |
| Primary objective | Provide farmer training, advisory and field support. |
| Key onboarding information | Organisation, qualification, specialisation, experience years, county, sub-county, coverage area, location, bio. |
| Main dashboard purpose | Field extension operations: assigned farmers, visits, reports, resources, requests. |
| Primary actions | View assigned farmers, log a visit, file a report, respond to support requests, share resources. |
| Important information | Assigned farmers, upcoming/overdue visits, reports, support requests, coverage. |
| Required verification | Free plan; `verification_status` where stored. |
| Subscription relevance | Free. |
| Permissions | Extension dashboard/profile; farmers, visits, reports, resources; support requests; climate/disease tools; AI. |
| Shared components | Shell, farmer list, visit/report forms, request inbox. |
| Role-specific components | Field visit workflow, report form, farmer assignment guard (only farmers with an accepted/in-progress/completed request). |

### 5.3 Veterinary Officer

| Attribute | Definition |
| --- | --- |
| Primary objective | Provide animal-health services within professional scope. |
| Key onboarding information | Organisation name/type, registration number, licence number, service focus, service area, animals handled, county, location, description. |
| Main dashboard purpose | Animal-health requests and advisory. |
| Primary actions | Respond to veterinary support requests, publish advisories, update profile. |
| Important information | Incoming requests, service area, verification, subscription. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 499/month. |
| Permissions | Veterinary dashboard/profile; support requests; generic exchange/requests. |
| Shared components | Generic dashboard, request inbox. |
| Role-specific components | Animal-health request queue, licence/credential panel. |

---

## 6. Finance, risk, public institutions and partnerships

### 6.1 Financial Institution

| Attribute | Definition |
| --- | --- |
| Primary objective | Provide agricultural financing and financial services. |
| Key onboarding information | Institution name, institution type, registration number, services, contact person, location, description. |
| Main dashboard purpose | Agricultural finance services (currently planned) and stakeholder discovery. |
| Primary actions | Update profile, browse verified stakeholders, access market context. |
| Important information | Services offered, verification, subscription. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 2999/month. |
| Permissions | Finance dashboard/profile; directory; marketplace view; AI. |
| Shared components | Shell, directory, profile form. |
| Role-specific components | Services panel, finance product catalogue (future). |

### 6.2 Insurance Provider

| Attribute | Definition |
| --- | --- |
| Primary objective | Provide agricultural and livestock risk protection. |
| Key onboarding information | Organisation name/type, county, location, contact, focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Insurance products, applications and claims. |
| Primary actions | Publish insurance offers, respond to requests, update profile. |
| Important information | Products, applications, claims, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 1999/month. |
| Permissions | Generic dashboard; exchange; requests. |
| Shared components | Generic dashboard, exchange, requests. |
| Role-specific components | Policy/claim panels (future). |

### 6.3 Government Officer

| Attribute | Definition |
| --- | --- |
| Primary objective | Connect farmers with public agricultural programmes and services. |
| Key onboarding information | Organisation name/type, county, location, contact, focus, licence/registration, service area, description. |
| Main dashboard purpose | Programme publishing, registrations and public notices. |
| Primary actions | Create/manage programmes, publish notices, review registrations. |
| Important information | Programme registrations, publication status, jurisdiction, verification. |
| Required verification | `verification_status` **must be `verified`** to publish programmes. |
| Subscription relevance | Free. |
| Permissions | Generic dashboard; programme create/manage; public programme page; directory. |
| Shared components | Generic dashboard, programme form, registrations table. |
| Role-specific components | Programme composer, registration list, public-token link. |

### 6.4 NGO / Development Partner

| Attribute | Definition |
| --- | --- |
| Primary objective | Deliver agricultural development programmes, training and support. |
| Key onboarding information | Organisation name/type, county, location, contact, focus, licence/registration, capacity, service area, description. |
| Main dashboard purpose | Projects, training and grants/support. |
| Primary actions | Publish offers, respond to requests, update profile. |
| Important information | Projects, offers, requests, verification. |
| Required verification | `verification_status`. |
| Subscription relevance | Paid 1499/month. |
| Permissions | Generic dashboard; exchange; requests; directory. |
| Shared components | Generic dashboard, exchange, requests. |
| Role-specific components | Project/training panels (future). |

### 6.5 Strategic Partner

| Attribute | Definition |
| --- | --- |
| Primary objective | Collaborate with VAYUMA through a tailored partnership. |
| Key onboarding information | Organisation name/type, county, location, contact, focus, registration, service area, description. |
| Main dashboard purpose | Partnership coordination and ecosystem network (largely planned today). |
| Primary actions | Update profile, browse directory, explore collaboration areas. |
| Important information | Partnership status, network, verification. |
| Required verification | `verification_status`; negotiated plan approval. |
| Subscription relevance | Negotiated plan; manual approval. |
| Permissions | `stakeholder_dashboard.php`; directory; exchange view. |
| Shared components | Shell, directory, notice panels. |
| Role-specific components | Partnership summary (must be honest about planned capabilities). |

---

## 7. Cross-role comparison

### 7.1 Shared vs unique

| Capability | Farmer | Buyer/Consumer | Cooperative | Service providers | Institutions | Admin |
| --- | --- | --- | --- | --- | --- | --- |
| Farm record | Unique | — | Member-level (future) | — | — | View |
| Produce listing | Unique | — | Shared | Some roles | — | Moderate |
| Marketplace browse | Shared | Shared | Shared | Shared | Shared | View |
| Place produce request | Yes | Yes | Yes | Some | — | — |
| Delivery request | Yes | Yes | Yes | Transport unique | — | View |
| Exchange offers | — | — | Yes | Unique | Yes | View |
| Support requests | — | — | — | Vet/Extension unique | — | View |
| Programmes | View | View | View | View | Government unique | Moderate |
| Verification | Profile | Profile | Unique | Unique | Unique | Unique |
| Subscription | Unique | Unique | Unique | Unique | Unique | Manage |
| AI | Unique | Shared | Shared | Shared | Shared | — |
| Staff access | Separate | Separate | Separate | Separate | Separate | Separate |

### 7.2 Permissions summary

| Permission | Rule |
| --- | --- |
| View own dashboard | Role must match `role_routes.php` |
| Edit own profile | Owner only, CSRF required |
| Place produce request | `buyer`, `farmer`, `consumer`, `cooperative`, `manufacturer`, `retailer`, `agribusiness`, `input_supplier` |
| Manage produce listing | Owner only |
| Update order status | Seller/buyer as permitted by order state |
| View extension farmers | Only farmers with an accepted/in-progress/completed support request to that officer |
| Publish government programme | `government_officer` and `verification_status='verified'` |
| Admin pages | Allowlist (`VAYUMA_ADMIN_USER_IDS` / `config/admin.local.php`) |
| Staff onboarding | Separate phone allowlist + staff passphrase + per-account unlock |
| Payment activation | Hard-locked in code; no user or role can enable it |

### 7.3 Subscription relevance summary

| Plan type | Roles | Behaviour |
| --- | --- | --- |
| Paid | 15 roles | Access gated; trial and 24-hour dashboard window available; payment locked |
| Free | Extension officer, Government officer | Access active without payment |
| Negotiated | Strategic partner | Manual approval |

---

## 8. Staff Access (separate privileged system)

| Attribute | Definition |
| --- | --- |
| Primary objective | Onboard farmers and pre-register records without granting public admin rights. |
| Entry | `onboarding.php`, linked from the account menu and subscription page |
| Gates | Signed-in account + phone allowlist (`VAYUMA_ONBOARDING_PHONES`; legacy aliases remain supported) + staff passphrase (`VAYUMA_STAFF_ONBOARD_KEY`) + CSRF + rate limiting |
| Capabilities | Search records, create onboarding records, generate claim codes, update farmer ID, export CSV |
| Restrictions | Does not create accounts, does not grant admin, does not bypass verification |
| UX requirement | Visibly separate from public navigation; explain the privileged nature; lock session without signing out |

### Admin (separate allowlist)

| Attribute | Definition |
| --- | --- |
| Primary objective | Verify stakeholders, manage plans/pricing and categories. |
| Entry | `admin_dashboard.php`, `admin_verification.php`, `admin_subscriptions.php`, `admin_categories.php`, legacy `admin.php` |
| Gates | Signed-in account + admin allowlist |
| Capabilities | Verification decisions, pricing, negotiated memberships, category management, audit trail |
| Restrictions | No access to staff passphrase functions; no payment activation |

---

## 9. Workspace design rules

1. **Same shell, different content.** All 19 roles use the same top bar, bottom navigation, sidebar (desktop), typography and components.
2. **Role-specific home, not role-specific design.** The dashboard content and primary action change; the visual language does not.
3. **Five primary destinations maximum.** Everything else lives under "More".
4. **One primary action per workspace.** Farmer: add/record activity. Buyer: request produce. Service provider: respond to requests. Institution: publish/verify.
5. **Verification is visible but not blocking unless required.** Show status and explain restrictions; only government publishing and trust-sensitive actions are blocked.
6. **Subscription state is visible but not nagging.** One banner, one account-menu indicator, one subscription page. Do not repeat payment prompts on every card.
7. **Planned features are labelled.** Never render a planned capability as an active button.
8. **Admin and staff are separate products inside the same shell.** They get their own navigation and are not shown as stakeholder roles.
