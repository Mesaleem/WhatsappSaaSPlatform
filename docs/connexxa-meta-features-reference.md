# Connexxa (reference product) — Meta features captured 2026-10-18

Captured from the Connexxa web app (client login, Business plan) to build the same for WapHub's
**Meta plans only** (official Meta API; not the QR / CRM plans). Read-only, plus one unsaved test
journey (never reached their server) and one live API test (GET to a public test URL, not saved).

## 1. Client → Application → Channel

- Every client has **Applications** (created with just a name, max 50 chars; the default one is
  "<client> Default Application"). Each channel belongs to one application.
- **Channels** (limit shown: "1 of 5"): Meta WhatsApp, Telegram, Web chat, Mobile App.
- **Meta WhatsApp channel** — a 5-step wizard:
  1. Connect to Meta: embedded signup popup; phone verification and Cloud API registration handled
     inline; the user only types the 6-digit two-step verification PIN. (Tips: have the WABA and number
     ready, 2-step PIN enabled in Meta Business Manager, disable ad blockers.)
  2. Name the channel (internal label).
  3. Pick application.
  4. Companion channels (optional): bundle Web chat / Mobile App with this setup.
  5. Review & save.
- Templates, Flows, Catalog, Knowledge Base and Broadcast all pick the channel they belong to.

## 2. Journeys

### List page
Live / Drafts / Widget-ready counters, "Copy widget link" (web chat embed), search, platform filter,
archived toggle, per-journey Edit (opens a summary → "Open in Studio") and More actions.
Extras on the page: **Chatbot playground** and **AI journey chat**.

### Create Journey (dialog)
- Journey name * (with "Suggest another name"), optional description.
- Application * → **Channels (up to 2) *** from that application.
- Compliance: **Purpose of journey** (optional, multi): Service Delivery, Customer Support,
  Transaction & Payment, Identity & KYC Verification (SENSITIVE), Marketing & Promotions,
  Analytics & Improvement, Legal & Regulatory Obligation, Security & Fraud Prevention.
- **Take user consent**: adds a Consent node between Start and End (Yes continues, No ends).
- Stored metadata: journey_name, description, journey_type, application_id, channel_config_id,
  channel_id, primary_channel_id, journey_short_code (e.g. "9MD"), purpose_ids, needs_consent.

### Journey template gallery (shown when a new journey opens)
20 ready journeys with categories (All, Favourites, Marketing, Sales, Support, AI Agents, Utilities,
…), search, favourite (heart), "Use this template", or **Create Blank Journey**.
Examples: "Product Catalog Purchase" (catalog + payment), "HRMS Leave Bot".

### Studio (builder)
- Canvas with Start → … → End; minimap; zoom / fit / auto-layout toolbar; Draft/Publish button
  (drafts autosave, publish makes it live); **Snapshots** (versions, Ctrl+Shift+S); **Validation
  issues** panel; **Emulator** (test chat); **Template Gallery**; **Tour** (9-step product tour).
- **Generate with AI**: "Describe your flow, AI builds it"; select a node + **Ctrl+K** to edit it
  inline with AI.
- **Start node** — Select Event: *No Event* (default) or *User Input* (keyword, e.g. "hi") +
  "User Input Config". **End node** — End Message (max 1024).

### Variables (Manage Variables)
Local (this journey) or Global (all journeys); name; data type String, Number, Boolean, Date, JSON,
List, Dictionary; default value; file import. Used as `{{var_loc.name}}` in conditions.

### APIs (Manage All APIs — also opened from the API node)
Postman-like, saved globally per client:
- Saved list with search (name, URL, method), New, import / export.
- Method: GET, POST, PUT, DELETE, PATCH, HEAD, OPTIONS; URL; tabs Params (key/value rows, each
  can be switched off), Headers, Auth (None, Bearer Token, Basic, API Key Authentication);
  POST/PUT add a body.
- **Send** runs it live and shows: Status, Time, Size; Body (Pretty / Raw JSON), Headers, Cookies;
  copy and download. **Save** stores it for the API node.
  (Tested: GET https://jsonplaceholder.typicode.com/todos/1 → 200, 307 ms, 83 bytes.)

### Nodes — 27 in 4 groups, with their forms
Most nodes end with **Store Response In** (variable name, max 30).

**Message nodes (7)**
| Node | Form |
|---|---|
| Prompt | Prompt message * (1024), Failure message (1024), Store response in |
| Text | Message * (4096) |
| Image | Upload .jpeg/.png ≤ 5 MB, Caption (1024) |
| Video | Upload .mp4/.3gp ≤ 16 MB, Caption |
| Document | Upload .txt .pdf .doc(x) .xls(x) .ppt(x) ≤ 100 MB, File name (240), Caption |
| Audio | Upload .mp3 .wav .ogg .m4a .aac .amr ≤ 16 MB |
| Sticker | Upload .webp ≤ 500 KB |

**Interactive nodes (6)**
| Node | Form |
|---|---|
| List | Header (60), Body * (1024), Footer (60), Button text * (20), Store in variable; **Manage List**: up to 10 sections / 10 rows total, section title * (24), rows: title * (24) + description (72), Mode: Static |
| External URL | Header (60), Body * (1024), Button text * (34), Action type URL, URL * (2048), Footer, Store response in |
| Reply Button | Header (Text, 60), Body * (1024), Footer (60), Store response in, reply buttons (Add Button) |
| Location | "Find on Map", Latitude *, Longitude *, Location name * (255), Address (1024) |
| Location Request | Request message * (1024), Store response in |
| Address Request | Request message * (1024), Prefill address from variable, Saved addresses from variable, Validation errors from variable, Store user response in |

**Advanced nodes (10)**
| Node | Form |
|---|---|
| Flow | Header, Body *, Footer, Button text * (30), Variable name; **Flow Config**: Flow ID * (select), First screen type *, live preview |
| API | API name (select a saved API), Store response in; **Manage API** (the API manager above) |
| Payment | Header, Body *, Footer, Store response in; **Manage Payments**: step 1 of 3 — "Use existing link" (from an earlier step) or "Generate new link" (from amount + customer details), then amount and customer details |
| Template | **Template Config**: select template *, preview, map its variables |
| Conditional | **Condition Config**: IF variable * + operator * + value (type String / Number / Boolean); operators: equal to, not equal to, contains, starts with, ends with, greater than, less than, ≥, ≤, is empty, is not empty; Add Conjunction (AND/OR), Add Condition Group, Reset |
| Catalog | Message * (4096), Footer, Store response in |
| Product | Single product / Multi product, Body (1024), Footer, Store response in; **Manage products**: choose catalog → pick products, preview |
| Agent | Model provider * (OpenAI), OpenAI API key *, Agent instructions (4096), User input (4096), Response format (512), Store response in |
| RAG | Same as Agent + Files * (knowledge-base files of the journey) |
| Human Intervention | Handover message (1024, default "One moment please, connecting you to a human agent..."), Human agent instruction (4096), Information variable passed to the agent |

**Utility nodes (4)**
| Node | Form |
|---|---|
| Code | Code editor (TypeScript/JavaScript, e.g. `const { name, age } = variables;`) |
| Email | Select email template, Store response in |
| Journey | Use an existing published journey (static) |
| Delay | Delay duration, up to 10 seconds |

## 3. Templates (Meta)
- Channel; Template name * (512); Category * Utility / Marketing / Authentication; Language *;
  Header (None / Text / Media); Body * (1024) with Add Variable (`{{1}}`); Footer; Buttons up to 10:
  Quick Reply, Phone number (max 1), Website URL (max 2), Copy code (max 1), button text 25;
  live WhatsApp preview; Submit Template (to Meta).
- **Use AI**: channel + category * + "Describe your template" * (structure, variables, buttons) →
  **Generate Template** fills the form; "Back to Form" to review, then Submit.

## 4. WhatsApp Flows (Meta Flows — forms inside WhatsApp)
- Per channel list; **Add Flow** opens the Flow builder:
  - **Flow Assistant (AI)**: describe the goal → auto-synced Flow JSON draft. Starter prompts:
    Customer Support Ticket, Course Enrollment, Purchase Intent, Legal Consultation Request, more.
  - Editor (JSON), **Preview** (live), **Flow Details** (Flow name * 50, Category *, API endpoint
    optional — "enable if flow needs backend submission or data fetch"), **Validation**.
  - Save Flow.

## 5. Knowledge Base
Upload: Type (File), Channel *, Voice toggle, Journey * (of that channel), Category, Year,
Document type * (PDF, DOC, TXT, Excel, Image, Video), Description. List with **Re-index**.
Used by the RAG node.

## 6. Catalog (Meta commerce)
Per channel. Create catalog: name * (lowercase, numbers, underscores), Category *. Needs the Meta
commerce account linked to the WhatsApp channel. Used by the Catalog and Product nodes.

## 7. Broadcast
Type WhatsApp / Email; Broadcast name * (100); "Marketing bulk messages" (guidelines);
Sender channel *; Template *; Recipients: country code + 10-digit numbers (comma separated) or
CSV / Excel bulk upload (sample file); Schedule (optional); template preview.

## 8. How Connexxa stores journeys (from the owner, 2026-10-18)

- A journey is **Draft** (autosaved in Studio) or **Published** (live).
- Channel types decide where a journey runs: **Meta** = WhatsApp, **Telegram** = Telegram,
  **Web** = only the website widget, **Mobile** = only inside the client's mobile app.
- Creating a journey creates **three tables named by its short code** (e.g. `tbl_101_*`,
  `tbl_11222_*`):
  - `tbl_<code>_botconfig` — one row per node: id, node_id (`start`, `node_1`, …, `end`),
    journey_id, type (`start`, `image`, `ctaurl`, `end`, …), canvas `{"x_pos","y_pos"}`,
    payload (node settings JSON), next_nodes (JSON array of node ids), settings, node_title,
    node_description.
  - `tbl_<code>_messages` — every inbound/outbound message: messageId, conversationid, sessionId,
    conversationtype, subType, channelto, channelNumberId, username, userChatId, timeStampEpoch,
    channel, payloadstring, payloadJson, context, statusesSent, …
  - `tbl_<code>_replymessages` — the user's replies per node: repliedpmessageId, sessionId,
    messageId, userChatNo, PreviousNodeId, repliedNodeId, payload, IsReplied, repliedDatetime,
    isvalidmessage, isproperinput, IsSent, SentDateTime, Description, SentStatus, SentStatusTime,
    Delivered…

**WapHub equivalent (shared tables, one row set per journey):** `whatsapp_flows` (journey,
`graph_data` JSON with nodes/edges/positions), `whatsapp_flow_versions` (draft → publish),
`whatsapp_flow_numbers` (which numbers/channels run it), `whatsapp_flow_sessions` (a contact's run
through a journey, current node, temporal state), `journey_execution_events` (per-node execution
log), `journey_api_connections`, and the message logs. Recommendation: keep shared tables keyed by
journey/account rather than creating tables per journey (see the decision note in chat,
2026-10-18) — the same data, with indexes and, if messages grow very large, monthly partitions.

## 9. WapHub today (2026-10-18) vs this

| Area | WapHub |
|---|---|
| Journey nodes | Nearly all exist (nodeRegistry) — check each form against the tables above |
| Variables manager (local/global, typed) | Missing |
| Live API tester (Send + response) | Missing — saved API connections exist |
| Journey create: channel pick, purpose, consent node | Missing |
| Journey template gallery | Missing |
| Generate journey with AI / Ctrl+K node edit | Check — journey AI nodes exist |
| Meta template AI | Exists (`/message-templates/ai-generate`) |
| **Meta WhatsApp Flows + AI** | **Missing** (WapHub "flows" are journeys) |
| Knowledge Base | Exists |
| Meta catalog (commerce) | Missing — CRM products only |
| Broadcast | Exists (WhatsApp); no Email broadcast |
| Applications (client → app → channels) | Not modelled — numbers map to the account |

All of it belongs to the **Meta plans** only.

## 10. Re-verification against WapHub (2026-10-19)

**Matches Connexxa now:** Create Journey dialog (name, description, up to 2 channels — required, purposes,
consent step) + template gallery; Studio tool rail with live validation issues; Variables (local + global; String,
Number, Boolean, Date, JSON, List, Dictionary; import/export); live API tester (methods, params, headers, Bearer /
Basic / API key, body, status / time / size / pretty-raw / headers); WhatsApp Flows with AI (starters, JSON editor,
preview, details, validation, publish); Template AI; Knowledge Base; Broadcast (WhatsApp); Channels with the Meta
embedded-signup wizard; Meta-only sidebar.

**Gaps still open (priority order):**
1. **11 palette nodes cannot run** (cannot be published): API, Human Handover, External URL, Location, Location
   Request, Address Request, Sticker, Email, Sub-journey, Payment, Classifier. In Connexxa all 27 run.
   (Runtime list: backend `JourneyNodeCatalog::RUNTIME_EXECUTABLE_TYPES`.)
2. **Ask-a-question node**: Connexxa's "Prompt" (prompt + failure message + store in variable). WapHub's palette
   "Prompt" is an AI prompt; its ask-question node (`question`) exists and runs but is hidden as legacy.
   Interactive nodes lack header / footer / store-in-variable (List, Reply Buttons, External URL).
3. **Meta template**: Connexxa has Header none / text / media, Footer and Buttons (Quick reply, Phone ×1, URL ×2,
   Copy code ×1). WapHub's request form is body (+ text header) only; MetaTemplateSubmitter sends no footer/buttons.
4. **Studio**: no in-browser Emulator (WapHub's Test sends to a real number), no Snapshots panel (versions exist in
   the API), no in-Studio template gallery, no per-node "Ctrl+K edit with AI".
5. **Meta Catalog** management (create catalog, products) — WapHub has CRM products only.
6. Gallery: 6 templates vs Connexxa's 20, no favourites.
Not applicable to WapHub: Applications, Telegram / Web chat / Mobile App channels, Email broadcast.

## 11. Ads — Connexxa vs WapHub (analysed 2026-10-19, read-only; no Connexxa data created)

### What Connexxa has ("Click To Whatsapp Ads" → Ads Manager)

- **Only Click-to-WhatsApp ads.** No Lead Ads (instant form), no Traffic/Messages objective, **no CRM** — a "lead" is
  just a WhatsApp chat that started from the ad (Analytics shows "Leads Generated per day: Total / New / Existing").
- **Setup (3 steps, `/ads-manager/setup`)**: 1) Continue with Facebook (FB SDK, "opt into all" businesses/pages);
  2) choose ad account + Facebook page + business → Save configuration; 3) **link the WhatsApp number to the page**
  (verified name, country code, phone → Get OTP → Enter OTP; `/facebook/register-whatsapp`). Create Ad stays locked
  until all 3 are done.
- **Create Ad** (3 sections + live FB/IG preview): **Creative** — new or *use existing creative*, Single or
  **Carousel** (cards: media, headline, description), IMAGE / VIDEO, ad name, primary text, headline, optional
  headline, **Welcome greeting** (first message after the click) and **Customer autofill message** (pre-filled text
  the customer sends); **Targeting** — new or *use existing ad set*, places (cities/regions/countries), radius 1–80 km,
  gender, age group, detailed targeting (demographics / interests / behaviours), placement controls; **Budget** —
  daily budget (INR) + duration (from–to).
- **List** — search, Publish (status modal), **Edit creative & ad set**, Delete, View analytics.
- **Analytics / Insights** — ad account, gender, daily budget, age, dates, preview, status, total budget used, CPC,
  leads per day (new vs existing contacts); insights page: CTR, CPC, CPM, impressions vs clicks, user actions by type.
- Separate: **WhatsApp Call Campaigns** (AI voice calls to a target list) — not ads.

### What WapHub already has (Social → Meta Ads, Ads dashboard)

- Objectives: **LEAD_GENERATION (instant form), CLICK_TO_WHATSAPP, MESSAGES, TRAFFIC** (Connexxa: CTWA only).
- Connect via Social Accounts (OAuth) + guided setup; **create a Meta ad account from WapHub**; payment-due banners.
- Targeting: countries/regions/cities with radius, current-location pin, gender, age, interests, placements, audience
  estimate. Budget: daily **or lifetime**, start/end schedule, edit budget, pause/resume, run again, CPL auto-pause.
- Dashboard: spend, funnel (referrals → conversations → leads → journeys → conversions), CPL, ROAS, conversion value.
- **Lead → CRM (stays exactly as it is)**: Lead Ads form → `MetaLeadWebhookHandler` → `leads` (provider `meta`) →
  `CaptureLeadLinker` → CRM lead source `meta_ad`; CTWA click → `MetaWebhookController::captureCtwaLead()` →
  `leads` (provider `whatsapp_ctwa`) → CRM source `meta_ad`; referral → `ad_attributions` → journey link → CRM
  conversion credit. Idempotent, entitlement-gated, never breaks the webhook.

### Gaps worth copying (none touches the lead → CRM path)

| Connexxa feature | WapHub today | Effort |
|---|---|---|
| Carousel creative (multiple cards) | single image only | medium |
| Video creative | not built (needs `/act_X/advideos` upload) | medium |
| Welcome greeting + customer autofill message for CTWA | **built 2026-10-19** | — |
| Use existing creative / existing ad set | always creates new | medium |
| Edit creative & ad set after launch | budget only | medium |
| Link WhatsApp number to the FB page with OTP inside the app | relies on the number already linked in Meta | medium |
| Live FB/IG ad preview while creating | FB / IG preview existed; **WhatsApp chat tab added 2026-10-19** | — |
| Insights: CTR, CPM, impressions vs clicks, user actions | **clicks, CTR, CPM, CPC built 2026-10-19** (user actions not) | — |
| "New vs existing contact" split of ad leads | **built 2026-10-19** | — |

Where WapHub is ahead: Lead Ads forms, CRM with conversion + ROAS, lifetime budget/schedule, auto-pause rules,
creating the ad account, audience estimate, attribution of a click to a journey and a converted CRM lead.
