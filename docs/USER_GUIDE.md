# Dialvora User Guide and Verification Record

Written for: the project owner (plain Roman Urdu/Hinglish, English technical terms).
Date: 2026-12-11. State: everything below is **local only**. Nothing is pushed or deployed.

Is guide mein likha hai ke har cheez kya hai, kaise kaam karti hai, kya asli data par chalti hai, aur kya abhi nahi bana. Credentials is file mein nahi hain.

---

## 1. Dialvora kya hai

Ek independent management application jo VICIdial/Asterisk environment ke liye bani hai.

- Backend: Laravel 13, Sanctum session login, API `/api/v1`, PostgreSQL.
- Frontend: React 19 + TypeScript + Vite.
- Telephony: abhi sirf **mock provider**. Koi real call nahi hoti, production VICIdial/Asterisk ko kuch nahi bheja jata.
- Data ki hadd: local lab mein bohat kam data hai (1 user, 3 softphone calls, koi campaign/list nahi). Is liye kai screens khali dikhti hain. Yeh bug nahi, data ki kami hai.

## 2. Do modes (header ke switch se)

Header mein **Software mode** aur **VICIdial mode** ka switch hai (sirf unko dikhta hai jo VICIdial page khol sakte hain).

| Mode | Kya dikhta hai |
| --- | --- |
| Software mode | Normal app: left sidebar, dashboard, saare pages. |
| VICIdial mode | VICIdial 2.14 jaisi admin frame (neela rail, sub-menus, listing tables). Sidebar chhup jata hai. |

- Choice browser storage (`dialer.mode`) mein yaad rehti hai aur reload par wapas aati hai.
- VICIdial mode sirf **dikhne ka tareeqa** hai. Yeh isi app ki API, permissions aur policies use karta hai. VICIdial server se kuch parha ya bheja nahi jata.

## 3. Roles aur levels

- Platform roles (database mein): `operator` (screen par **Admin**), `admin` (**Super Admin**), `auditor`, `agent`, `custom`.
- Organization roles: `owner`, `manager`, `viewer`.
- Permissions domain ke hisab se `*.read` / `*.manage` (jaise `leads.read`, `agents.read`, `monitoring.read`).
- Sidebar ka link tabhi dikhta hai jab user ko us page ki permission ho.
- **Level (1 se 9)** database mein stored hai (Super Admin 9, Admin 8, Agent 1; set na ho to role se default). Level sirf label aur authority ki hadd hai, **koi permission nahi deta**. Sirf Super Admin level set karta hai.
- **Suspend / Resume:** suspend karne par sessions aur API keys dono band ho jati hain, login nahi hota; record aur history rehti hai. Super Admin ko suspend nahi kiya ja sakta.
- **Active sessions:** har user apne sessions dekh kar ek-ek ya baaki sab sign out kar sakta hai (Security page / agent "My account"). Admin kisi user ke sessions dekh aur khatam kar sakta hai.
- **Super Admin role** sirf Super Admin de sakta hai, aur kam az kam ek active Super Admin hamesha rehna chahiye.
- **Compliance:** consent, suppression aur state call time Super Admin par bhi lagte hain. Sirf campaign ka scoping (kaunsi campaign dikhe) Super Admin par nahi lagta.
- **Audit:** role aur level badalne par pehle aur baad ki value (`from` / `to`) audit mein likhi jati hai. Password ya secret kabhi nahi.
- Organization scope hamesha verified membership se aata hai, user ke bheje hue value se nahi.

## 4. Software mode sidebar (60 links, sab browser mein khol kar check hue)

Groups `frontend/src/management-navigation.ts` se hain (asli naam):

| Group | Pages |
| --- | --- |
| Dashboard, AI Assistant | Dashboard, AI Assistant |
| Reports | Reports, Real-Time, System Summary, User Stats, Calls by Day, Calls by Hour, Dispositions, Recordings, Server Health |
| Call History | Call History |
| Campaigns | Campaigns, Dialing |
| Lists & DNC | Lead Lists, Do Not Call, Blacklist, Callbacks, Compliance |
| Bots | Bots, Bot Settings |
| VICIdial, Search Lead, Lead Vendors | VICIdial, Search Lead, Lead Vendors |
| Outbound | Caller ID Sources, Transfer Destinations, Remote Agents, SIP Trunks, Extensions, Servers, Provider |
| Inbound | Numbers, IVR, Queues, Conferences, Voicemail, Routing |
| Access | Users, Agents, Roles, API Keys, User Groups, Organizations, Org Structure, Time Clock, Security |
| Settings | Dial Patterns, Audio Library, Soundboards, Time Conditions, Scripts, Dispositions, Pause Codes, Custom Fields, Lead Filters, Softphone, Global Settings |
| Administration | Billing, Integrations, System |

Dialing, Compliance, Provider, Routing, Organizations, Org Structure, Billing, Integrations aur System pehle maujood the lekin sidebar mein nahi the; ab hain. Gap audit: [SOFTWARE_MODE_AUDIT.md](SOFTWARE_MODE_AUDIT.md).

## 5. VICIdial mode ke sections

Rail ke sections: Reports, Users, Campaigns, Lists, Scripts, Filters, Inbound, User Groups, Remote Agents, Admin. Har section ke sub-menu aur grey top bar VICIdial ke public `admin_header.php` ki structure se liye gaye (sirf menu ka structure, code copy nahi).

Har link teen tarah ka hota hai:

1. **Native listing**: VICIdial jaisi table (black header, alternate blue rows) jo is app ki API se data parhti hai. Users, Campaigns, Lists, Scripts, Filters, User Groups, Remote Agents.
2. **App page**: isi app ka maujooda page frame ke andar khulta hai (MODIFY/Add links yahi karte hain).
3. **Notice**: is cheez ka app mein data/page nahi hai, to saaf notice aata hai. Koi data bana kar nahi dikhaya jata.

Browser run (70 items): sab khule, koi console error ya HTTP 5xx nahi. 20 items par notice hai (Time Sheet, Group Hourly Report aur Shifts ab asli page kholte hain):

- Campaigns: Lead Recycle, Auto-Alt Dial, List Mix, Presets, AC-CID
- Inbound: Filter Phone Groups, Add Filter Phone Group, Add-Delete FPG Number
- Remote Agents: Show Extension Groups, Add Extension Group
- Admin: Templates, Screen Labels, Screen Colors, Status Groups, CID Groups, Music On Hold, VM Message Groups, Settings Containers, IP Lists, Queue Groups

## 6. Reports

- Engine: `POST /api/v1/organizations/{org}/reports/operations` (key `report`, `from`/`to`/`timezone`, max 31 din, `filter`, paging).
- VICIdial Reports home par **43 links** hain: **24 asli workspace data par chalte hain**, **19 ka data source nahi hai** (Fronter-Closer, DID/IVR, Forecasting, VERM, Whiteboard waghera) aur unpar notice aata hai.
- Koi report "COMPLETE" mark nahi, kyunke live telephony se reconcile nahi ho sakta. Tafseel: [REPORTS_AUDIT.md](REPORTS_AUDIT.md), definitions: [REPORT_METRICS.md](REPORT_METRICS.md).
- Server Performance sirf database, queue aur freshness dikhata hai. CPU, memory, disk, Redis, channels **"Not collected"** hain.
- Sample/mock data (`mock-report-replay`, `local-synthetic`) ka label saaf lagta hai, asli data ke saath mix nahi hota.

## 7. Call se QA tak ka flow

Call (softphone / call records) → lead → disposition → recording → QA evaluation.

QA scoring:

- Template mein criteria ke optional **weights** hote hain (jama 100) aur optional **critical** criteria.
- Evaluation `weighted_score` (0 se 100) deti hai; weights na hon to barabar weight.
- Critical criterion par 0 aaye to `critical_failed` flag lagta hai chahe total accha ho.
- Naya migration `2026_12_11_000200` (do nullable jsonb columns `qa_templates` mein, forward-only) **live server par abhi apply nahi hua**; deploy ke waqt `--migrate` chahiye.
- QA workflow states (ticket 2) abhi khule hain.

## 8. Data: asli kya, mock kya

| Cheez | Asli (is app ka) | Mock/synthetic |
| --- | --- | --- |
| Users, teams, campaigns, lists, scripts, filters | Haan (PostgreSQL) | - |
| Softphone calls, agent observation, sessions | Haan, jitna record hua | Lab mein bohat kam |
| Telephony provider | - | Sirf mock |
| ReportRehearsal (17 reports) | - | Mock, label ke saath |
| VICIdial server ka data | Nahi parha jata | - |

## 9. Security aur compliance (qawaid)

- Consent, revocation, suppression, privacy aur fail-closed eligibility M06 ke under.
- Provider secrets sirf server par; logs mein allowlisted fields.
- Production telephony ko contact nahi, live call nahi, native dialplan change nahi.
- Har read/write/export par Laravel Policy; CSRF har write par.
- Credentials ko docs, logs ya samples mein nahi likhna. Lab login `%LOCALAPPDATA%\DialerLab\lab-user.txt` mein hai.

## 10. Jo abhi NAHI bana

- Real telephony / live dialing, provider writes.
- 23 reports ke data sources, Server CPU/memory/disk/Redis metrics.
- Aliases, state call times, QC codes, MOH, shifts, templates, status groups, queue groups waghera ke data models.
- QA workflow states, Redis-specific verification, hosted CI, linked PRs (release gates).
- Mobile layout ka test.

## 11. Verification record (2026-12-11, local lab, kuch deploy nahi hua)

| Check | Command | Nateeja (executed) |
| --- | --- | --- |
| Backend unit | `php vendor/bin/phpunit` (backend/) | OK: 128 tests, 333 assertions |
| Backend integration (isolated `dialer_test`) | `php vendor/bin/phpunit tests/Integration` | OK: 169 tests, 3870 assertions |
| OpenAPI | `node tests/validate-openapi.mjs`, `node tests/compose-openapi.mjs --write` | Valid 3.1.0, 233 paths |
| Route parity | `node tests/verify-route-contract.mjs routes.tmp.json` | 339 operations, 233 paths |
| Route security | `node tests/verify-route-security.mjs` | 339 operations: 7 public, 223 cookie, 109 key, 132 CSRF writes |
| Contract tests | `npm test` (tests/) | 4/4 |
| Frontend types | `npx tsc --noEmit -p .` | OK |
| Frontend tests | `npm run test` | 43 pass |
| Build | `npx vite build` | OK |
| Browser smoke (Playwright, Chrome) | login + sab sidebar links + har VICIdial rail item | Software 60/60 (latest run), VICIdial 70/70 (20 notices), koi console error / 5xx nahi |

Na-chalaye gaye checks: live server par migration, asli telephony data par koi report, mobile layout, populated rows (lab mein data kam), Redis, hosted CI.

## 12. Local chalane ke commands

- API: `php artisan serve --host=127.0.0.1 --port=8000` (backend/)
- UI: `npx vite --host 127.0.0.1 --port 5173` (frontend/) ya Desktop ka `Start Dialer.cmd`
- Tests: upar table 11 ke commands. Naye migration ke baad `php artisan migrate --env=testing --force`.
- Integration suite ~2.5 minute leti hai.

## 13. Deployment state

Local branch `deploy-click-to-call` par 10 commits **unpushed aur undeployed** hain (VICIdial frame, sub-menus/listings, QA weights, real reports, sidebar reports, mode switch, sub-nav bars, missing sidebar pages). Push aur deploy sirf aapki saaf ijazat par; QA migration ke liye `--migrate` lagega.
