# 9. Actual Implementation of the System

This document describes how PMQTS is actually built and running: the environment, how to install and configure it, how the main features were implemented, a worked example from request to return, the implementation status of each feature, and a snapshot of the current system. It is the "as built" record; the other documents explain the design in more depth.

---

## 9.1 Implementation environment

| Item | Value |
|---|---|
| Operating system | Windows (development machine) |
| Server stack | **XAMPP**: Apache, PHP 8.0.30 (thread-safe build, x64), MariaDB 10.4.32 |
| Project location | `C:\xampp\htdocs\pmqts` |
| Application URL | `http://localhost/pmqts/` (the base path is detected automatically) |
| Database | `pmqts` (InnoDB, `utf8mb4_unicode_ci`), 16 tables |
| Time zone | `Asia/Manila` |
| Source control | Git (repository `phdecipher/pmqts`) |
| Browsers used for checking | A Chromium-based integrated browser (desktop and a 390 px phone viewport) |

### Size of the code base (at the time of writing)

| Part | Size |
|---|---|
| PHP (`pages/`, `config/`, `includes/`) | about **10,000** lines in 29 pages, 8 configuration modules, and 7 include files |
| JavaScript (`assets/js/`) | about **1,000** lines in 10 custom modules, plus inline page scripts |
| CSS (`assets/css/`) | about **1,900** lines in 5 files |
| Tests (`tests/`) | about **900** lines in 10 test files |
| SQL migrations | 20 files in `database/migrations/`, plus `schema.sql` and `sample-data.sql` |

---

## 9.2 Installation and set-up (as performed)

1. **Install XAMPP** and start **Apache** and **MySQL** (MariaDB) in the control panel.
2. **Copy the project** to `C:\xampp\htdocs\pmqts`.
3. **Create the database.** Import `database/schema.sql` (it creates `pmqts` and 13 tables). For an existing installation, apply the migrations in the order given in `database/README.md`; the most recent are `20261208_add_profile_pictures.sql` and `20261208_add_delivery_assignments.sql`.
4. *(Optional)* import `database/sample-data.sql` for demonstration assets.
5. **Create the first administrator** at `http://localhost/pmqts/pages/setup_admin.php`. The page works only while no user exists.
6. **Sign in** at `http://localhost/pmqts/pages/login.php`.
7. **Create the reference data** in this order:
   1. *Locations* (Departments → buildings → rooms). Assets cannot be saved until a location exists.
   2. *User accounts* for each role (User Accounts page).
   3. *Assets* in Inventory, with category, location, and — for requestable items — the **custodian**, **approver**, and **delivery personnel**.
   4. *School hours* (User Accounts page) if they differ from 05:00–18:00.
8. **Optional integrations**
   * **Supplier search (Gemini):** set `GEMINI_API_KEY` in the Apache environment (for example `SetEnv GEMINI_API_KEY "..."` in the Apache configuration) and restart Apache. Optionally set `GEMINI_MODEL`.
   * **E-mail notifications:** copy `config/mail.local.example.php` to `config/mail.local.php` and enter the SMTP host, port, encryption (`tls` or `ssl`), user, password, sender, and `app_url`. For Gmail, an application password is required. The file is ignored by Git. Alternatively set the `PMQTS_SMTP_*` and `PMQTS_MAIL_*` environment variables.

Configuration is complete when notifications arrive both in the bell menu and the recipient's inbox, and a supplier search returns cards for a pending purchase request.

---

## 9.3 What was implemented, in order

The system grew through iterative requests. This is the record of what each step changed.

| Step | Feature | Implementation highlights |
|---|---|---|
| 1 | **Requisition approval screen** | Approvers see only the items assigned to them (`LINE_APPROVER_SQL`); each item is approved or rejected on its own; the approver's own name is shown only for the logged-in user; decided requisitions stay in the table |
| 2 | **Required purpose and confirmation** | Purpose is mandatory; a review step precedes submission (later redesigned, see step 12) |
| 3 | **Teacher repair requests** | A teacher can report a repair for delivered items on their own requisitions; the request goes to the custodian |
| 4 | **Procurement reason labels** | "Manual" became **Out of stock**; **Replacement** was added; low stock is shown as **Low stock** |
| 5 | **Stock colours** | Out-of-stock items in red; low stock in a warning colour in both Item Stock and Inventory |
| 6 | **Removed the empty Recommendation page** | Navigation and the page were cleaned up |
| 7 | **Gate pass printing** | The printed pass is **slip-sized** (`@page { size: 5.5in 8.5in }`) with a QR code and three signature lines |
| 8 | **Reports** | Monthly and school-year reports, date acquired included, charts with informative labels, automatic refresh on period change, and a **separate print-only summary** |
| 9 | **Most requested items** | The pie chart shows the most frequently requested items for the period (top 7 plus *Other items*) |
| 10 | **E-mail notifications** | Every notification is also e-mailed through a direct SMTP client after the response is sent; the template was later redesigned (creation time, readable HTML plus plain text, optional link) |
| 11 | **Profile page** | Details, password, and **profile picture** with immediate upload; stored in `tbl_user_profile_pictures`; redundancies removed |
| 12 | **Requisition review step** | The confirmation became an in-dialog review (items, total, destination, purpose, period) with *Go back and edit* and *Confirm submission* |
| 13 | **EDP Personnel role** | New role `edp_personnel` with the same access as maintenance personnel across Maintenance, Job Orders, Requisitions, and notifications |
| 14 | **Per-asset delivery personnel** | `tbl_inventory.delivery_personnel_id` selected on the asset form; delivery is confirmed **per asset**; unassigned assets can be delivered by a custodian; an administrator can deliver any |
| 15 | **Partial fulfilment** | `tbl_requisition_items.fulfilled_at/by`; the requisition completes and (if off campus) **one** gate pass is issued only after the last item |
| 16 | **My Assigned Items** | New page showing each assigned asset with its requisitions, destination or deployment, set period, and delivery state |
| 17 | **Interface simplification and form redesign** | Redundant labels and descriptions removed; one shared form style (inputs, selects, input groups, modals) applied system-wide |
| 18 | **Job-order visibility** | The printable job-order document is limited to custodians and administrators |

---

## 9.4 Main implementation details

### 9.4.1 Access control
`config/app.php` holds the role list, the `ROLE_ACCESS` matrix, `has_role()`, `can_access()`, `require_access()`, and `can_deliver_asset()`. Every page begins with `require_login()` and, where relevant, `require_access('area')`. The sidebar (`includes/navbar.php`) shows only permitted entries.

### 9.4.2 Requisition engine (`pages/requisitions.php`)
The page handles actions `create`, `approve`/`reject`, `process`, `fulfill`, `return`, `report`, and `cancel` in one POST handler inside a transaction. Notable decisions:

* Rows are locked with `SELECT … FOR UPDATE` before checking status.
* `AVAILABLE_EXPR` is the single definition of "available units".
* `fulfill` requires an `inventory_id`; there is **no** whole-order fulfilment path.
* After the last delivery it sets `Fulfilled`, issues the gate pass (once, because of a unique key), and notifies the requester and Security.
* Notifications are created inside the transaction; e-mails are sent after the response.
* The notifications table is ensured **before** `begin_transaction()` because DDL would otherwise commit the transaction implicitly.

### 9.4.3 Delivery assignments (`pages/inventory.php`, `config/app.php`)
The asset form lists **active** Maintenance and EDP users. The server validates the choice: invalid input is rejected (never silently cleared); a newly assigned person must be active and in the right role; an existing assignment to a person who has since become inactive is shown as "(inactive or role changed; reassign)" and preserved unless the custodian changes it. Changing the assignment notifies the new person, and warns custodians if outstanding deliveries become unassigned. Split damaged stock inherits the assignment.

### 9.4.4 My Assigned Items (`pages/assigned-assets.php`)
Two prepared queries, both bound to the session user: the user's assets, and the reservations/loans of those assets (`status` is *Ready for Fulfillment* or *Fulfilled*) joined with the gate pass and any damage report. The page derives the badge (*Awaiting delivery*, *On loan*, *Gate pass pending*, *Awaiting gate exit*, *Back on campus; return pending*) from delivery time, off-campus flag, and gate-pass status.

### 9.4.5 Job-order document (`pages/job-order.php`)
Starts with a role check (`has_role('property_custodian')`); everyone else gets HTTP 404. The "View / print" links on Job Orders and Requisitions use the same check.

### 9.4.6 Procurement and supplier search
`pages/procurement.php` handles purchase requests; `procurement-search.php` calls `search_gemini_suppliers()`, validates and stores the results (`supplier-cache.php`), and renders cards. Display helpers sanitise names and links; estimates use the incremental mean of peso prices.

### 9.4.7 Notifications and e-mail
`config/notifications.php` inserts the in-app record and queues the e-mail; `config/mailer.php` builds the multipart message and talks SMTP. The header's JavaScript polls `pages/notifications-feed.php` every 45 seconds.

### 9.4.8 Reports (`pages/reports.php`)
Server-side period parsing and validation; inventory read once; grouped query for requested items; Chart.js for the pie and bar charts; a hidden, print-only summary block styled with `@media print`.

### 9.4.9 Gate pass (`config/gate-pass.php`, `pages/gate-security.php`, `pages/gate-pass.php`)
The pass is issued on final delivery; Security verifies the exit within the approved period and the return; the printable slip shows a QR code containing a 256-bit token. Scanning supports the camera, an image, or a PDF.

### 9.4.10 User interface
Bootstrap 5.3.1 with the NiceAdmin theme. `assets/css/style.css` ends with the **shared form styling** (labels, 2.7 rem inputs with rounded borders, focus ring, input-group joining, dialog header and footer). `responsive.css` handles phones; page-specific styles stay in their pages. Redundant helper text was removed so forms show labels and only the guidance that prevents mistakes (for example password length).

---

## 9.5 Worked example: one requisition from request to return

*Scenario:* A teacher needs a projector (an EDP-assigned asset) and ten chairs (a countable item delivered by Maintenance) for an **off-campus** event.

1. **Request.** The teacher opens **Requisitions → New Requisition**, adds *Projector ×1* and *Chair ×10*, selects **Off campus**, types the destination, chooses from/to times inside school hours, types the purpose, and presses **Submit Requisition**. The review panel summarises everything; the teacher presses **Confirm submission**. Status: *Pending Approval*. The approvers assigned to each item receive an in-app and e-mail notification.
2. **Approval.** The approver of the projector and the approver of the chairs each see **only their item**. Each approves. When the last item is decided the status becomes *Pending Custodian* and the custodians assigned to these items are notified. The teacher is told the request was approved.
3. **Processing.** The custodian presses **Process**. Stock is sufficient, so the system reserves the projector row and ten chairs from the chair pool, creates job order `JO-YYYYMMDD-XXXXXX`, and sets *Ready for Fulfillment*. The EDP user and the Maintenance user are notified; the teacher is told the request is ready.
4. **Delivery.** In **Job Orders → To fulfill**, the EDP user sees the projector card with **Confirm delivery** (the chairs show *Awaiting delivery*). They confirm; the projector is recorded as delivered. The card badge reads **Partially delivered**. The Maintenance user confirms the chairs; ten units are deducted from stock. This was the last item.
5. **Release.** The requisition becomes *Fulfilled*; **one gate pass** `GP-YYYYMMDD-XXXXXX` is issued; Security and the teacher are notified. The teacher prints the slip-sized pass.
6. **Gate.** At the gate Security scans the pass; if it is inside the approved period the exit is verified (*Out*). On return Security verifies the return (*Returned*).
7. **Return.** After the period ends, the custodian, Maintenance, or EDP opens **Job Orders → To return** and presses **I've returned the assets**. The chairs go back into stock (less any reported damage) and the projector goes back to its original location. The requisition is *Returned*.
8. **During all steps** each person's **My Assigned Items** page shows only their assets, what is reserved or on loan, where it is, and the set period.

If the chairs had been short, step 3 would instead have created a purchase request automatically; once procurement approved it and stock was restocked, the requisition would return to the custodian for processing.

---

## 9.6 Implementation status

| Area | Status | Notes |
|---|---|---|
| Authentication, roles, access matrix | **Complete** | No lockout or MFA |
| User accounts, school hours, profile and picture | **Complete** | |
| Inventory, locations, QR labels and scanner, disposal | **Complete** | |
| Item stock view with colour states | **Complete** | |
| Requisition workflow (create, review, approve, process, deliver, return, cancel, report) | **Complete** | Return is per requisition |
| Delivery assignments and partial fulfilment | **Complete** | Reassignment transfers responsibility |
| My Assigned Items | **Complete** | |
| Job-order document with restricted access | **Complete** | |
| Maintenance scheduling and pull-out | **Complete** | Manual scheduling only |
| Procurement (requests, approve/reject, restock) | **Complete** | No goods-received step |
| AI supplier search, caching, estimate, internal quotation | **Complete** | Requires a Gemini key and billing |
| Gate passes | **Complete** | One per requisition |
| Notifications (in-app + e-mail) | **Complete** | Needs SMTP configuration; no retry queue |
| Reports and print summary | **Complete** | Status is current, not historical |
| Dashboard by role | **Complete** | |
| Responsive interface and unified forms | **Complete** | |
| Automated tests | **Partial** | 10 files pass; authentication, approval, procurement, gate-pass and reports lack automated tests |
| Audit log, MFA, password reset flow | **Not implemented** | See [08-technical-limitations.md](08-technical-limitations.md) |
| Data export (CSV/Excel), bulk import | **Not implemented** | |
| Recurring or predictive maintenance | **Not implemented** | |
| Multi-language | **Not implemented** | |

---

## 9.7 Snapshot of the current development system

Counts from the local development database on 8 December 2026 (test and demonstration data, not production records):

| Table | Records |
|---|---|
| Users | 9 (1 administrator, 1 property custodian, 2 approvers, 1 maintenance, 1 EDP, 1 security, 2 teachers) |
| Locations | 12 |
| Inventory rows | 5 |
| Requisitions | 13 (10 fulfilled, 1 ready for fulfilment, 1 pending custodian, 1 cancelled) |
| Requisition items | 17 |
| Purchase requests | 4 |
| Gate passes | 6 |
| Maintenance records | 1 |
| Notifications | 116 |
| Saved supplier findings | 24 |

The migrations for profile pictures and delivery assignments have been applied to this database.

---

## 9.8 Verification of the as-built system

* All 10 automated test files pass, including the workflow test that exercises the real pages against a disposable database (see [07-testing-and-validation.md](07-testing-and-validation.md)).
* All 29 page scripts pass PHP syntax checks.
* The responsive layout and the redesigned forms were checked at 390 px and 1440 px widths.
* The delivery migration is idempotent (applied twice in the test and once in the local database).

---

## 9.9 Maintenance guide for developers

| Task | Where to change it |
|---|---|
| Add a role | `USER_ROLES` and `ROLE_ACCESS` in `config/app.php`; review every explicit `has_role(...)` list that should include it (search for an existing role such as `edp_personnel`); update `users.php` role help and the dashboard branch in `dashboard.php` |
| Add a page | Create `pages/<name>.php` following the standard head (`require app.php`, `require_login`, `require_access`, CSRF on POST); add an entry in `includes/navbar.php` |
| Change a workflow status | Update the handler in `requisitions.php`, the badge array(s) at the end of the PHP section, the dashboard status list, `REQUISITION_STATUSES`, and any SQL fragments in `app.php` that mention the status |
| Change stock availability rules | Edit `AVAILABLE_EXPR` and `STOCK_DISPLAY_EXPR` **together**, then run `tests/delivery-workflow.php` |
| Change the e-mail look | `build_notification_email()` in `config/mailer.php`; run `tests/notification-email.php` |
| Change school hours | **User Accounts → School hours** (stored in `tbl_settings`) |
| Change the form look | The *Shared form styling* block at the end of `assets/css/style.css` |
| Add a database change | New dated file in `database/migrations/` that is safe to run twice; mirror it in `database/schema.sql`; document it in `database/README.md` |
| Run all tests | See [07-testing-and-validation.md](07-testing-and-validation.md#72-how-to-run-the-tests) |
