# 1. System Architecture

**System:** PMQTS — Preventive Management Quality Tracking System
**Purpose:** a web application that manages a school's property and assets: inventory, requisition and approval, delivery and return, preventive maintenance, procurement, gate passes, reports, and notifications.

This document explains how the system is organised, how a request travels through it, and how its parts depend on each other. The other documents in this folder go deeper into [languages and frameworks](02-programming-languages-and-frameworks.md), [the database](03-database-structure.md), [algorithms and AI](04-algorithms-and-ai-integration.md), [functionality](05-system-functionalities.md), [security](06-security-and-data-privacy.md), [testing](07-testing-and-validation.md), [limitations](08-technical-limitations.md), and [the actual implementation](09-actual-implementation.md).

---

## 1.1 Architectural style

PMQTS is a **server-rendered, multi-page web application** written in plain PHP. It has these defining characteristics:

| Characteristic | What it means in PMQTS |
|---|---|
| **Monolith** | One deployable codebase and one database. There are no microservices, queues, or background workers. |
| **Page-controller pattern** | Each file in `pages/` is both the *controller* (handles the form submission) and the *view* (renders the HTML). There is no central router or front controller; the URL maps directly to a file. |
| **Post/Redirect/Get (PRG)** | Every form posts to the page, which validates, writes to the database, stores a one-time "flash" message in the session, and redirects. A refresh therefore never resubmits a form. |
| **Shared procedural modules** | Reusable logic lives in `config/*.php` (authorisation, notifications, e-mail, gate passes, Gemini search, supplier cache, school hours). |
| **No framework, no ORM** | Database access uses PHP's `mysqli` with prepared statements. There is no Composer, no npm build step, and no template engine. |
| **Progressive enhancement** | Pages work as ordinary HTML forms; small vanilla-JavaScript modules add searching, sorting, pagination, modals, QR scanning, and charts. |
| **Stateless application tier** | All durable state is in MariaDB. The only server-side state outside the database is the PHP session (identity, CSRF token, one-time flash message, search throttle timestamp). |

### Why this style was used

- It runs on a stock XAMPP installation (Apache, PHP, MariaDB) with no build tooling, which matches a school IT environment.
- A single codebase is easy to deploy, back up, and hand over.
- Transactions in a single relational database give the strong consistency that stock reservations and approvals need.

The trade-offs of this choice (large page files, limited horizontal scaling) are discussed in [08-technical-limitations.md](08-technical-limitations.md).

---

## 1.2 High-level view

```mermaid
flowchart LR
    subgraph Client["Client (browser)"]
        UI["HTML + Bootstrap 5<br/>vanilla JS modules<br/>Chart.js, QR libraries"]
    end

    subgraph Server["Application server (Apache + PHP 8.0)"]
        Pages["pages/*.php<br/>controller + view"]
        Config["config/*.php<br/>auth, notifications, mailer,<br/>gate pass, Gemini, supplier cache,<br/>school hours"]
        Includes["includes/*.php<br/>header, sidebar, shared cards"]
    end

    DB[("MariaDB 10.4<br/>database: pmqts<br/>16 tables, InnoDB")]

    subgraph External["External services"]
        Gemini["Google Gemini API<br/>(Google Search grounding)"]
        SMTP["SMTP server<br/>(e.g. Gmail)"]
        Fonts["Google Fonts"]
        Images["Supplier image hosts"]
    end

    UI -- "HTTP GET / POST (HTML, JSON)" --> Pages
    Pages --> Config
    Pages --> Includes
    Config --> DB
    Pages --> DB
    Config -- "HTTPS (cURL)" --> Gemini
    Config -- "SMTP + STARTTLS" --> SMTP
    UI -- "HTTPS" --> Fonts
    UI -- "HTTPS (image links)" --> Images
```

### Tiers

| Tier | Components | Responsibility |
|---|---|---|
| **Presentation** | `pages/*.php` (HTML output), `includes/*.php`, `assets/css`, `assets/js`, `assets/vendor` | Render screens, collect input, client-side convenience features |
| **Application / domain** | Page-level handlers and `config/*.php` modules | Authorisation, validation, workflow rules, stock allocation, notifications, integration calls |
| **Data** | MariaDB (`pmqts`) | Persistent state, referential integrity, transactions, row locking |
| **Integration** | Gemini (cURL), SMTP (raw socket), Google Fonts, external image links | Supplier discovery and e-mail notification |

---

## 1.3 Repository layout

```
pmqts/
├── assets/
│   ├── css/            style.css (NiceAdmin-based theme + shared form styling), responsive.css,
│   │                   animations.css, procurement.css, supplier-search.css
│   ├── js/             Custom modules (see section 1.7) + main.js (template)
│   ├── img/            Logos, avatar, template images
│   └── vendor/         Third-party libraries (Bootstrap, Chart.js, QR libraries, ...)
├── config/
│   ├── app.php             Bootstrap: timezone, session, roles, access matrix, SQL fragments
│   ├── db.php              mysqli connection (environment-variable overrides)
│   ├── notifications.php   In-app notifications + e-mail queueing
│   ├── mailer.php          Minimal SMTP client + e-mail templates
│   ├── gate-pass.php       Gate pass schema + issue/lookup helpers
│   ├── school-hours.php    Configurable opening/closing time + validation
│   ├── gemini-search.php   Gemini request, response validation, price/URL parsing
│   ├── supplier-cache.php  Persisted supplier findings and price estimates
│   ├── mail.local.php      Local SMTP credentials (git-ignored, never committed)
│   └── mail.local.example.php  Template for the file above
├── database/
│   ├── schema.sql          Full schema for a fresh install
│   ├── migrations/         Idempotent upgrade scripts (dated file names)
│   ├── sample-data.sql     Optional demo assets
│   └── README.md           Setup and upgrade guide
├── includes/               header.php, navbar.php, footer.php, supplier card partials
├── pages/                  29 page scripts (one per screen/endpoint)
├── tests/                  PHP and JavaScript test scripts
└── docs/                   This documentation
```

---

## 1.4 Request lifecycle

Every page follows the same sequence. Understanding it explains most of the system's behaviour.

```mermaid
sequenceDiagram
    autonumber
    participant B as Browser
    participant P as pages/example.php
    participant A as config/app.php
    participant D as MariaDB

    B->>P: GET or POST
    P->>A: require app.php
    Note over A: Set timezone to Asia/Manila, start the session,<br/>derive APP_BASE_URL, define roles and access matrix
    P->>A: require_login()
    A->>D: SELECT role, is_active FROM tbl_users
    Note over A: Session role is refreshed on every request
    P->>A: require_access('area')
    alt role not permitted
        A-->>B: HTTP 403 - Your role does not have access to this page
    end
    alt request is POST
        P->>P: verify_csrf_token()
        P->>D: BEGIN, validate, SELECT ... FOR UPDATE, write
        D-->>P: COMMIT (or ROLLBACK on error)
        P->>P: set_flash(message)
        P-->>B: HTTP 302 redirect (Post/Redirect/Get)
    else request is GET
        P->>D: SELECT data for the screen
        P-->>B: HTML (Bootstrap) and page script
    end
```

Key points:

1. **Bootstrap (`config/app.php`)** sets the timezone to `Asia/Manila`, starts the session, computes `APP_BASE_URL` from the script path (so the app can live in any sub-folder), and defines roles, the access matrix, and reusable SQL fragments.
2. **`require_login()`** redirects anonymous users to `pages/login.php` and remembers the requested URL so the user returns to it after sign-in. It then calls `refresh_session_user()`, which re-reads the account on every request. A role change or deactivation therefore takes effect immediately, without waiting for the user to sign out.
3. **`require_access('area')`** consults the `ROLE_ACCESS` matrix (section 1.5). Administrators always pass.
4. **POST handlers** verify a CSRF token, run inside a transaction when they change several rows, lock the rows they depend on (`SELECT ... FOR UPDATE`), then roll back and show a friendly flash message on error.
5. **`<base href>`**: each page sets `<base href="<APP_BASE_URL>/">`, so links such as `pages/inventory.php` and `assets/css/style.css` resolve correctly from any page.

---

## 1.5 Access-control architecture

Authorisation is **role based** and enforced on the server at three levels.

| Level | Mechanism | Example |
|---|---|---|
| **Page** | `require_access('area')` against `ROLE_ACCESS` | Only the property custodian (and admin) can open `pages/inventory.php`. |
| **Action** | `has_role(...)`, `current_role()`, `can_deliver_asset()` inside the POST handler | Only the assigned delivery person can confirm delivery of an asset. |
| **Row / data** | SQL fragments `ASSIGNED_SQL`, `LINE_APPROVER_SQL`, `WHERE delivery_personnel_id = ?` | An approver only sees the requested items assigned to them. |

### Roles

`admin`, `property_custodian`, `teacher`, `department_head`, `approver`, `maintenance_personnel`, `edp_personnel`, `procurement_personnel`, `security_personnel`.

The administrator role passes every `has_role()` check (`has_role()` returns `true` whenever the current role is `admin`). Where a rule must exclude administrators (for example the teacher-only repair-report path), the code uses `current_role() === 'teacher'` instead.

### Access matrix (`ROLE_ACCESS`)

| Area | Roles (administrator is always allowed) |
|---|---|
| `inventory` (Inventory, Locations, Disposal, QR Labels) | property custodian |
| `maintenance` | property custodian, maintenance, EDP |
| `joborders` | property custodian, maintenance, EDP, teacher |
| `assigned_assets` (My Assigned Items) | maintenance, EDP |
| `procurement` | property custodian, procurement personnel, approver |
| `reports` | property custodian |
| `requisitions` | teacher, department head, approver, property custodian, maintenance, EDP |
| `gatepass` | property custodian, security personnel |
| `stock` (Item Stock) | teacher, department head, approver, property custodian |
| `users` | administrator only |

Pages without a named area (Dashboard, Profile, Notifications, QR Scanner, equipment record) require only a signed-in user.

---

## 1.6 Module responsibilities (`config/`)

| File | Responsibility | Used by |
|---|---|---|
| `app.php` | Session and timezone bootstrap; `USER_ROLES`; `ROLE_ACCESS`; `has_role`, `can_access`, `require_access`, `can_deliver_asset`; CSRF helpers; flash messages; `refresh_session_user`; availability SQL (`AVAILABLE_EXPR`, `STOCK_DISPLAY_EXPR`); assignment SQL (`ASSIGNED_SQL`, `LINE_APPROVER_SQL`); asset tag and icon helpers | Every page |
| `db.php` | Opens the `mysqli` connection with strict error reporting; configuration through `PMQTS_DB_*` environment variables | Every page that uses the database |
| `notifications.php` | Create, list, and mark notifications; role and assignment fan-out; queue the e-mail copy of each notification | Requisitions, Inventory, Maintenance, Procurement, Gate pass |
| `mailer.php` | Reads SMTP settings; speaks SMTP directly (EHLO, STARTTLS, AUTH LOGIN, MAIL FROM, RCPT TO, DATA); builds the HTML and plain-text e-mail | `notifications.php` |
| `gate-pass.php` | Ensures the gate-pass table and the off-campus columns exist; issues, finds, and describes passes | Requisitions, Gate pass pages |
| `school-hours.php` | Stores and validates the opening and closing time; checks whether a moment is inside school hours | Requisitions, Users |
| `gemini-search.php` | Builds the Gemini request; validates the response; parses supplier cards; validates URLs and prices | Procurement search |
| `supplier-cache.php` | Persists supplier findings, loads them, and computes the price estimate | Procurement pages |

---

## 1.7 Front-end architecture

| Layer | Detail |
|---|---|
| **Theme** | A Bootstrap 5.3.1 admin theme derived from *NiceAdmin*, customised in `assets/css/style.css`. A shared form-styling block gives every input, select, input-group, and modal header the same look. |
| **Responsive behaviour** | `assets/css/responsive.css` turns tables into stacked cards on narrow screens and modals into full-screen sheets on phones; `assets/js/responsive.js` supplies the table cell labels. |
| **Custom JavaScript** | `app-dialogs.js` (confirmation dialogs), `table-sort.js`, `table-pagination.js`, `purchase-item-search.js` (accessible combobox), `procurement-actions.js`, `supplier-offers.js`, `supplier-search-progress.js`, `supplier-search-results.js`, `responsive.js`. |
| **Inline page scripts** | Page-specific behaviour (cart, review step, QR scanning, report charts) is embedded in the page that uses it. |
| **Live notifications** | `includes/header.php` polls `pages/notifications-feed.php` every 45 seconds with `fetch` and renders the bell menu. |
| **Printing** | Job orders, gate passes (slip-sized, 5.5 × 8.5 in), QR stickers, quotations, and report summaries are print-optimised HTML using `@media print` and `@page`; the browser's *Save as PDF* produces PDFs. |

---

## 1.8 Workflow state machines

The business workflow is implemented as status columns. The database stores them as `VARCHAR`; the application enforces legal transitions.

### Requisition

```mermaid
stateDiagram-v2
    [*] --> PendingApproval: created (some items need an approver)
    [*] --> PendingCustodian: created (every item auto-approved)
    PendingApproval --> PendingCustodian: all items decided, at least one approved
    PendingApproval --> Rejected: every item rejected
    PendingApproval --> Cancelled: requester or admin cancels
    PendingCustodian --> Cancelled: requester or admin cancels
    PendingCustodian --> ReadyForFulfillment: custodian processes, stock sufficient
    PendingCustodian --> AwaitingProcurement: custodian processes, shortage found
    AwaitingProcurement --> PendingCustodian: all linked purchase requests approved
    AwaitingProcurement --> Rejected: a linked purchase request is rejected
    ReadyForFulfillment --> Fulfilled: last item delivered
    Fulfilled --> Returned: returned after the active period ends
```

*Names are shown without spaces for diagram syntax; the stored values are, for example, `Pending Approval` and `Ready for Fulfillment`.*

### Other workflows

| Entity | States |
|---|---|
| Requisition line (item) | `Pending` → `Approved` or `Rejected` |
| Requisition item (allocated asset) | not delivered → delivered (`fulfilled_at` set) |
| Purchase request | `Pending Approval` → `Approved` or `Rejected` |
| Maintenance record | `Scheduled` → `Pulled Out` → `Completed` (or `Scheduled` → `Completed`) |
| Inventory asset | `Active`, `Under Maintenance`, `For Replacement`, `Retired` |
| Gate pass | `Issued` → `Out` → `Returned` |

---

## 1.9 Key cross-module data flows

### Requisition to procurement to inventory

```mermaid
flowchart TD
    A[Requester submits requisition<br/>cart of items + location + period + purpose] --> B{Every item approved?}
    B -- per item --> C[Assigned approver approves or rejects each item]
    C --> D[Property custodian processes]
    D --> E{Enough stock for every item?}
    E -- yes --> F[Allocate asset rows, create job order<br/>status = Ready for Fulfillment]
    E -- no --> G[Create one purchase request per short item<br/>status = Awaiting Procurement]
    G --> H[Purchase request approved:<br/>stock added to inventory]
    H --> D
    F --> I[Assigned delivery personnel confirm each item]
    I --> J{All items delivered?}
    J -- no --> I
    J -- yes --> K[Status = Fulfilled<br/>gate pass issued if off campus]
    K --> L[Returned after the period ends<br/>stock and locations restored]
```

### Notification fan-out

1. A workflow step calls `notify_user()`, `notify_users()`, `notify_role()`, or `notify_assigned_or_role()`.
2. A row is inserted into `tbl_notifications` inside the same transaction as the business change. If the transaction rolls back, the notification disappears with it.
3. `queue_notification_email()` remembers the notification id. A PHP *shutdown function* sends the e-mails **after the response has been produced**, so a slow SMTP server never holds database locks and a rolled-back change is never e-mailed.
4. The browser bell menu shows the same notifications by polling the feed.

---

## 1.10 Deployment architecture

| Item | Value in the current implementation |
|---|---|
| Host | A single Windows machine running XAMPP |
| Web server | Apache (PHP runs as a module in a thread-safe build) |
| PHP | 8.0.30 (extensions used: `mysqli`, `curl`, `dom`, `mbstring`, `openssl`, `fileinfo`, `json`) |
| Database | MariaDB 10.4.32, database `pmqts`, InnoDB, `utf8mb4_unicode_ci` |
| URL | `http://localhost/pmqts/` (the base path is auto-detected) |
| Configuration | Environment variables (`PMQTS_DB_*`, `GEMINI_API_KEY`, `GEMINI_MODEL`, `PMQTS_SMTP_*`, `PMQTS_MAIL_*`, `PMQTS_APP_URL`) with a git-ignored `config/mail.local.php` fallback for SMTP |
| Alternative target | Shared hosting (the database README documents an InfinityFree setup) |

Outbound connections from the server: Gemini (`generativelanguage.googleapis.com`, HTTPS) and the configured SMTP host (port 587 with STARTTLS, or 465 with SSL). Outbound connections from the browser: Google Fonts and any supplier image URLs shown on the supplier-search pages.

---

## 1.11 Cross-cutting concerns

| Concern | Approach |
|---|---|
| **Schema evolution** | `database/schema.sql` for new installs; idempotent dated migrations for upgrades. A few tables and columns (`tbl_notifications`, `tbl_gate_passes`, `tbl_settings`, and the off-campus columns of `tbl_requisitions`) are also created on demand by `*_ensure_*` helper functions. |
| **Transactions and concurrency** | Multi-row changes use `begin_transaction()`/`commit()`; contested rows are read with `FOR UPDATE`; updates use guarded `WHERE` clauses (for example `WHERE status = 'Pending Approval'`) so a double-click cannot apply twice. |
| **Error handling** | `mysqli` is in strict mode (exceptions). Handlers catch exceptions, log technical details with `error_log`, and show a generic flash message. Validation problems (`InvalidArgumentException`) show their specific message. |
| **Time** | All times use the `Asia/Manila` timezone set in `app.php`; the school-hours window is configurable. |
| **Output encoding** | All dynamic output passes through `h()` (`htmlspecialchars` with `ENT_QUOTES`). |
| **Logging** | PHP `error_log` only. There is no separate audit-log table (who/when columns on business rows serve as the audit trail; see [06-security-and-data-privacy.md](06-security-and-data-privacy.md)). |

---

## 1.12 Design decisions at a glance

| Decision | Reason |
|---|---|
| Per-asset delivery personnel rather than per-order | A single requisition often mixes electronics (EDP) and furniture (maintenance); each person confirms only what they are responsible for. |
| Items fulfilled individually; requisition completes on the last item | Reflects real hand-over and keeps off-campus gate passes to **one pass after everything is handed over**. |
| Availability calculated in SQL, not cached | Always consistent with reservations and deliveries; no stale counters to repair. |
| E-mail sent after the response | Keeps page loads fast and prevents lock contention. |
| Job-order document restricted to custodians and administrators | The printable order carries approvals and signatures; delivery staff work from the Job Orders and Assigned Items screens instead. |
| Direct SMTP client instead of a mail library | Avoids a Composer dependency; the supported subset (STARTTLS or SSL, AUTH LOGIN) is small and tested. |
