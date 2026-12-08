# 8. Technical Limitations

This document lists the known technical limits of PMQTS: what it does not do, where it will struggle as it grows, and what should be improved. Each item states the **cause**, the **impact**, and a **suggested remedy**. Security-specific gaps are in [06-security-and-data-privacy.md](06-security-and-data-privacy.md#612-known-security-gaps-and-recommendations); this document points to them but also covers architecture, data, AI, operations, and usability.

---

## 8.1 Architecture and code

| # | Limitation | Cause and impact | Suggested remedy |
|---|---|---|---|
| A1 | **Very large page files that mix logic and markup** (`requisitions.php` ≈ 106 KB, `inventory.php` ≈ 73 KB) | Each page is controller, model, and view. Changes risk side effects; code is hard to review and to reuse | Move business logic into service functions or classes in `config/` (or a `src/` folder) and keep pages thin |
| A2 | **No framework, router, or ORM** | Validation, routing, and escaping are hand-written and repeated across pages | Adopt a micro-framework or at least shared validation and view helpers |
| A3 | **No dependency manager** (no Composer or npm); libraries are copied into `assets/vendor` | Versions are untracked; unused template libraries (TinyMCE, Quill, ECharts, ApexCharts, Boxicons, Remix Icon) increase page weight. The template's `main.js` also calls TinyMCE unguarded, so pages without it log a console error | Track versions in a manifest; remove unused libraries and guard the call |
| A4 | **Business rules are duplicated** between PHP and JavaScript (for example the school-hours slots and the cart limits) | The server is authoritative, but the two can drift apart | Expose the limits from one PHP source into the page as JSON |
| A5 | **Workflow statuses are free-text `VARCHAR`** with legal transitions enforced only in code | A direct database edit or a code mistake can create an illegal state | Use `ENUM` or lookup tables, or add `CHECK` constraints |
| A6 | **Some schema objects are created at run time** (`tbl_notifications`, `tbl_gate_passes`, `tbl_settings`, two columns of `tbl_requisitions`) | A `CREATE TABLE IF NOT EXISTS` runs on page loads; MySQL's DDL implicitly **commits** an open transaction, so these helpers must be called *before* a transaction starts (the code does this) | Run all DDL only through migrations; remove `ensure_*` helpers once every environment is migrated |
| A7 | **Role filtering of the requisition list is done in PHP**, after loading all requisitions | Cost grows with the number of requisitions | Filter in SQL and paginate on the server |
| A8 | **Table sorting and pagination are client-side** | The browser loads every row; large tables become slow | Server-side pagination and sorting |
| A9 | **No automated database migration runner** | Migrations are applied by hand, in order | Add a small runner that records applied migrations |
| A10 | **Timezone is fixed in code** (`Asia/Manila`) | The system assumes one site | Make it a setting |

---

## 8.2 Database and data integrity

| # | Limitation | Impact | Suggested remedy |
|---|---|---|---|
| D1 | **Missing foreign keys** on `tbl_requisitions` (`reviewed_by`, `processed_by`, `fulfilled_by`, `returned_by`), `tbl_procurement.requisition_id`, `tbl_notifications.user_id`, `tbl_gate_passes.*`, and `tbl_requisition_reports.split_inventory_id/reported_by` | Orphaned ids are possible after manual deletions | Add the keys with `ON DELETE SET NULL` (or `CASCADE` for notifications) |
| D2 | **Asset deletion cascades** to requisition allocations and maintenance records | Deleting an asset used in past requisitions erases that history | Disable deletion of assets with history; use *Retired* instead |
| D3 | **No soft delete or user deletion** | Users can only be deactivated; data is never purged | Define a retention policy and a purge job |
| D4 | **Denormalised text copies** of location labels and names | A direct SQL change to `tbl_locations` would not update copies (the *Locations* page does) | Route all renames through the application, or derive labels with a view |
| D5 | **Countable vs single assets share one table** with `quantity` NULL for single assets | Application must remember the distinction in every query | Acceptable; document it (this file does) or split into two tables |
| D6 | **Sequential asset tags** are computed as `max suffix + 1` | Two simultaneous creations may collide; the unique key makes the second fail with a "duplicate tag" message | Use a counter table or a database sequence |
| D7 | **Profile pictures are stored as blobs in the database** | Adds to backup size and memory use | Fine at this scale; move to files or object storage if users grow |
| D8 | **No history of asset edits** (only custody history) | Cannot show who changed a cost or a status | Add an audit table |
| D9 | **MariaDB 10.4 / MySQL features only**; no partitioning, no read replica | Single database server | Acceptable for the intended scale |

---

## 8.3 Business logic limits

| # | Limitation | Detail |
|---|---|---|
| B1 | **Return is per requisition, not per item** | Items are *delivered* individually, but the whole requisition is returned after its active period ends. An early return of a single item is not supported. |
| B2 | **Reassigning a delivery person changes responsibility for outstanding deliveries** | If an asset is reassigned while a delivery is pending, the new person (not the old one) may confirm it. Notifications are sent, but there is no hand-over record. |
| B3 | **Allocation is first-fit by inventory id** | There is no preference for the nearest location, the oldest item, or the lowest-cost item |
| B4 | **One gate pass per requisition**, issued only after the final item | Partial off-campus hand-overs cannot pass the gate until the last item is delivered |
| B5 | **Stock is not reserved at approval time** | Availability is checked when the custodian processes the requisition; stock may have changed since the requester saw it. Shortages are then sent to Procurement. |
| B6 | **No partial approval of a quantity** | An item is approved or rejected as a whole; the approver cannot reduce the quantity |
| B7 | **Purchase requests are approved as a whole** and approval adds stock immediately | There is no receiving or invoice step; estimated cost is not reconciled with actual cost |
| B8 | **Preventive maintenance is manual** | Schedules are entered by people; there are no recurring schedules, no usage- or time-based triggers, and no predictive analytics |
| B9 | **Only one custodian, one approver, and one delivery person per inventory row** | Cover during absences or shared duties requires reassigning |
| B10 | **Maintenance and EDP personnel have identical access** by design | EDP cannot be given narrower or wider rights without changing `ROLE_ACCESS` |
| B11 | **Reports use the current inventory status**, not historical status | Past months cannot be reproduced exactly as they were; only acquisition totals and requisition counts are period-based |
| B12 | **Requisition counts are per item line**, regardless of status | Rejected or cancelled requests still count toward "most requested" |
| B13 | **School-hours restriction is global** | No separate hours for different sites, days, or exceptions (holidays, weekends) |
| B14 | **Cancellation is only possible before processing** | After a job order exists, a requisition cannot be cancelled in the application |

---

## 8.4 AI integration limits

| # | Limitation | Impact |
|---|---|---|
| AI1 | **The only AI feature is grounded supplier search** | There is no AI for forecasting demand, anomaly detection, or maintenance prediction |
| AI2 | **Results are not guaranteed accurate or current** | Prices, availability, and supplier details come from web pages summarised by a model; staff must verify them |
| AI3 | **Depends on an external, paid service** | Requires internet access, a valid `GEMINI_API_KEY`, quota, and billing. Searches can cost money, can time out (110 s limit), and can be rate-limited (HTTP 429) |
| AI4 | **Model and API names can change** | The code uses a specific API path, revision header (`2026-05-20`), and default model (`gemini-4-hydrogen`). A provider change may require code updates |
| AI5 | **Only priced findings are kept** | Suppliers that do not list a numeric price are discarded, which can hide valid options |
| AI6 | **Only Philippine-peso prices feed the estimate** | Foreign-currency and ambiguous prices are shown but not used; no currency conversion exists |
| AI7 | **The estimate is a simple average** | It ignores quantity discounts, delivery fees, tax, and outliers; each finding counts once, so one supplier with many listings can dominate |
| AI8 | **No semantic matching of item names** | The cache key is the exact (case-insensitive, trimmed) item name; "Electric fan" and "Fan, electric" are separate |
| AI9 | **Grounding rules reject some good answers** | A response without citations or search suggestions is refused even if the content is plausible |
| AI10 | **One search per 10 seconds per user** (session-based throttle) | Prevents accidental repeats, but can be bypassed with a new session and is not a global cost limit |
| AI11 | **Item name and quantity leave the school network** | Sent to Google when a search is started; staff must not put confidential text in item names |
| AI12 | **The prompt is a mitigation against prompt injection, not a guarantee** | Safety rests on the response validators, not on the model obeying instructions |
| AI13 | **No automated test of the live API** | Behaviour is tested only against stubs |

---

## 8.5 E-mail and notifications

| # | Limitation | Impact |
|---|---|---|
| N1 | **Direct SMTP client supports only `AUTH LOGIN` with STARTTLS or SSL** | Providers requiring OAuth2 or other mechanisms will not work |
| N2 | **E-mails are sent in a shutdown function on the same PHP process** | If the web server cannot release the connection early (no `fastcgi_finish_request`, as with mod_php), the browser may wait for slow SMTP; there is a hard 8-second timeout per socket operation |
| N3 | **No retry, queue table, or bounce handling** | A failed e-mail is logged and lost; the in-app notification remains |
| N4 | **No per-user preferences** | Every notification is e-mailed; users cannot opt out of categories |
| N5 | **Gmail accounts may be restricted** | App passwords require 2-Step Verification and may be unavailable for some accounts (a limitation of the provider, encountered during setup) |
| N6 | **In-app bell polls every 45 seconds** | Notifications are near-real-time, not instant (no WebSocket or push) |
| N7 | **`app_url` for e-mail links must be set** when the site is behind a different public address; otherwise links use the server name | Wrong or unreachable links in e-mails |
| N8 | **Notification text is stored as plain text up to 255 characters** | Long messages are truncated by the column |

---

## 8.6 User interface and usability

| # | Limitation |
|---|---|
| U1 | **English only**; no internationalisation framework |
| U2 | **Browser support** is that of Bootstrap 5.3 (current Chrome, Edge, Firefox, Safari). Internet Explorer is not supported |
| U3 | **Camera scanning requires HTTPS or localhost** (browser rule); otherwise users must upload an image |
| U4 | **QR scanning from images/PDFs is best-effort** (jsQR/html5-qrcode); blurred or tiny codes may fail; PDFs are limited to the first five pages |
| U5 | **Printing relies on the browser's print dialog**; there is no server-side PDF generation, so output depends on browser and printer settings (the gate pass assumes a 5.5 × 8.5 in slip) |
| U6 | **No offline mode or installable app** |
| U7 | **Accessibility** has been considered (labels, ARIA on the combobox, focus styles) but has not been audited against WCAG |
| U8 | **No bulk operations** (import/export of assets, bulk user creation) |
| U9 | **No CSV/Excel export** of reports; printing is the only output |
| U10 | **Fonts and the search results rely on external hosts** (Google Fonts, supplier image hosts) |

---

## 8.7 Performance and scalability

| Area | Current limit | Notes |
|---|---|---|
| Concurrency | Designed for tens of concurrent users | PHP sessions are file based; Apache/XAMPP defaults |
| Availability queries | One correlated subquery per inventory row | Adequate for thousands of assets; add indexes or summary tables beyond that |
| Requisition list | Loads all rows, then filters in PHP | Degrades as history grows |
| Notifications | `list_notifications` limits to 8 (bell) or 200 (page) | Older ones are not reachable from the UI |
| Supplier search | A single request can hold a PHP worker for up to 110 s | The session is released early, but a worker is still busy; several simultaneous searches can exhaust workers |
| Reports | Reads the whole inventory table on each view | Acceptable for thousands of rows |
| Horizontal scaling | Not supported out of the box | Needs shared session storage, shared file/log storage, and a managed database |
| Caching | None for pages; the supplier cache is a data cache | Static assets rely on browser caching (CSS uses a `?v=` file-time query) |

---

## 8.8 Operations and maintainability

| # | Limitation | Suggested remedy |
|---|---|---|
| O1 | **No built-in backup or restore** | Schedule `mysqldump`; test restores |
| O2 | **No health check or monitoring**; errors go to the PHP error log | Add log rotation and alerts |
| O3 | **No continuous integration**; tests are run by hand | Add a script that runs all tests, and a CI workflow |
| O4 | **No staging environment or configuration profiles** | Use environment variables per environment |
| O5 | **Development database credentials are the XAMPP defaults** | Use least-privilege accounts in production |
| O6 | **`config/mail.local.php` exists in the working tree** (git-ignored) | Keep secrets in the server environment where possible |
| O7 | **`index.zip` and `tests.zip` are large archives in the project folder** | Remove build artefacts from the repository |
| O8 | **Documentation of the database is in `database/README.md` plus this folder** | Keep both updated when the schema changes |

---

## 8.9 Security limitations (summary)

The most important items, detailed in [06-security-and-data-privacy.md](06-security-and-data-privacy.md#612-known-security-gaps-and-recommendations):

1. No login throttling or lockout.
2. The "Remember me" checkbox is not implemented.
3. Session cookie flags and global security headers are not set in code.
4. No general audit log, multi-factor authentication, or password-reset flow.
5. HTTPS is not enforced by the application.
6. Passwords created by an administrator are not length-capped at 72 bytes, and bcrypt ignores bytes beyond that.
7. No privacy notice, consent capture, retention schedule, or data-subject tooling inside the system.

---

## 8.10 Recommended improvement roadmap

| Priority | Improvement | Benefit |
|---|---|---|
| High | Login throttling, session cookie flags, security headers, HTTPS enforcement | Closes the main security gaps |
| High | Automated backups; least-privilege database account; production `php.ini` | Reliability and safety |
| High | More automated tests (authentication, approval, procurement, gate pass, reports) | Confidence when changing code |
| Medium | Extract business logic from page files into functions or classes | Maintainability |
| Medium | Server-side pagination; SQL-side role filtering | Scalability |
| Medium | Add the missing foreign keys; replace deletion of assets with retirement | Data integrity |
| Medium | Audit log table | Traceability and accountability |
| Medium | Notification preferences; e-mail retry queue | Usability and reliability |
| Low | CSV/PDF export for reports; self-hosted fonts; remove unused libraries | Convenience and performance |
| Low | Recurring maintenance schedules; per-item return | Feature depth |
| Low | Item-name normalisation and richer estimates for supplier search | Better AI results |
