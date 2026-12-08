# 6. Security and Data Privacy

This document describes the protections that are **actually implemented**, where they live in the code, and the gaps that remain. It is an honest description, not a compliance certificate: the system has not had an independent security audit or penetration test.

---

## 6.1 Security model at a glance

| Threat | Protection in PMQTS | Where |
|---|---|---|
| Unauthorised page access | Login required; role-based access matrix; admin always allowed | `require_login()`, `require_access()`, `ROLE_ACCESS` (`config/app.php`) |
| Privilege escalation by editing the form | Every action re-checks the role and assignment **on the server**; the user interface merely hides buttons | `has_role()`, `can_deliver_asset()`, `can_decide_line()`, `is_assigned()` |
| Stale permissions after a role change | The account is re-read on **every request**; a deactivated or re-assigned user is affected immediately | `refresh_session_user()` |
| SQL injection | Prepared statements with bound parameters throughout; values that cannot be bound are cast to integers or taken from constants | all `pages/*.php` |
| Cross-site scripting (XSS) | All dynamic output is escaped with `h()` (`htmlspecialchars`, `ENT_QUOTES`); JavaScript builds DOM nodes with `textContent` or escapes values; e-mail HTML is escaped | `h()`, `includes/header.php`, `config/mailer.php` |
| Cross-site request forgery (CSRF) | Per-session random token on every state-changing form; constant-time comparison | `csrf_token()`, `verify_csrf_token()` |
| Password theft from the database | Passwords stored only as `password_hash()` output (bcrypt) | `login.php`, `users.php`, `profile.php`, `setup_admin.php` |
| Session fixation | `session_regenerate_id(true)` after sign-in and after a password change | `login.php`, `profile.php` |
| Account takeover through profile edit | Changing name, username, or e-mail requires the **current password** | `profile.php` |
| Double submission / race conditions | Transactions, `SELECT ... FOR UPDATE`, guarded updates with `affected_rows` checks | `requisitions.php`, `procurement.php`, `gate-security.php` |
| Malicious file upload | Only one upload path (profile picture) with size, type and dimension checks | `profile.php` |
| Open redirect | Notification link targets must match `^pages/[a-z0-9_\-]+\.php(\?…)?$` | `notifications.php` |
| Header injection in e-mail | Line breaks removed from header values; non-ASCII headers RFC 2047-encoded | `config/mailer.php` |
| Untrusted AI output | Strict schema validation, URL allow-lists, grounded-answer checks, HTML allow-list for search suggestions | `config/gemini-search.php` |
| Leaked secrets | API key and SMTP password read from environment variables or a **git-ignored** file; never echoed or logged | `.gitignore`, `config/mailer.php`, `config/gemini-search.php` |

---

## 6.2 Authentication

### Sign-in
* Credentials: username **or** e-mail plus password. The query selects only **active** accounts (`is_active = 1`).
* The message for any failure is the same — *"Invalid username/email or password."* — so it does not reveal which part was wrong.
* The form carries a CSRF token. After success, the session id is regenerated.
* `password_verify()` compares against the stored hash.

### Password rules
| Rule | Enforced where |
|---|---|
| At least 12 characters | Setup, user creation, administrator reset, profile change |
| At most 72 bytes | Profile password change |
| Hash algorithm | `password_hash($password, PASSWORD_DEFAULT)` (bcrypt in PHP 8.0, salted, adaptive cost) |
| Confirmation must match | Setup and profile change |

### First administrator
`setup_admin.php` creates an account **only when `tbl_users` is empty**. After the first account exists the page refuses to create another, so it cannot be used to add rogue administrators.

### Sign-out
`logout.php` clears `$_SESSION`, expires the session cookie, and destroys the session.

---

## 6.3 Authorisation

Authorisation is enforced at **page**, **action**, and **data** level (see [01-system-architecture.md](01-system-architecture.md#15-access-control-architecture)).

Specific safeguards:

| Rule | Implementation |
|---|---|
| Only the item's assigned approver may decide that item | `LINE_APPROVER_SQL` + `can_decide_line()` (administrators excepted) |
| Approvers see only requisitions that contain items assigned to them | Server-side filter in `requisitions.php` |
| A delivery person can only confirm assets assigned to them | `can_deliver_asset()` evaluated again in the POST handler, even if the form was forged |
| Custodians may deliver only **unassigned** assets | Same function |
| Whole-order fulfilment without naming an asset is refused | The handler requires `inventory_id` |
| A user cannot change their own role or deactivate themselves | `users.php` |
| Teachers can request only **repairs** and only for **their own** requisitions | `requisitions.php` (`current_role() === 'teacher'`, not `has_role`, because `has_role` is always true for administrators) |
| Job-order document restricted to custodians and administrators | `job-order.php` returns HTTP 404 to everyone else, and the buttons are hidden |
| My Assigned Items restricted to the signed-in user's assets | `WHERE delivery_personnel_id = <session user>` — there is no id parameter that could be changed |
| Gate-pass verification restricted to security personnel (and admin) | `gate-security.php` |
| Gate pass visibility | Custodian, maintenance, EDP, security, the requester, or the issuing user (`gate-pass.php`) |

An unauthorised page request returns **HTTP 403** ("Your role does not have access to this page."); a forbidden or non-existent document returns **404** so its existence is not revealed.

---

## 6.4 Session management

| Aspect | Current behaviour |
|---|---|
| Mechanism | Native PHP sessions (`session_start()` in `config/app.php`) |
| Stored in session | `user_id`, `username`, `full_name`, `user_role`, `csrf_token`, one-time flash message, `after_login` redirect, a throttle timestamp for supplier search |
| Identity refresh | Every request (`refresh_session_user()`); deactivated users are signed out with a message |
| Id regeneration | After sign-in and after changing the password |
| Post-login redirect | Only same-application paths starting with the application base are stored |
| Session lock | The session is released (`session_write_close()`) before long operations (the supplier search and e-mail sending) so other requests are not blocked |

Not configured: custom cookie flags (`Secure`, `HttpOnly`, `SameSite`), custom session lifetime, session storage outside the default. See 6.12.

---

## 6.5 CSRF protection

* One random 256-bit token per session (`bin2hex(random_bytes(32))`).
* Compared with `hash_equals()` (constant time).
* Required on **every** state-changing request: all form posts, the notification actions, the QR validation endpoint, the login form, and the setup form.
* On failure the request stops with HTTP 400 and the message *"Invalid form token. Refresh the page and try again."*
* Pages that read data only (GET) do not change state.

Exception: `logout.php` is a plain GET link (it only ends the user's own session).

---

## 6.6 Input validation and output encoding

### Validation (always on the server)

| Data | Rule |
|---|---|
| Names / usernames | Full name ≤ 150 characters; username `^[A-Za-z0-9_.-]{3,80}$`; e-mail `FILTER_VALIDATE_EMAIL`, ≤ 190 characters |
| Quantities | Whole numbers, 1–1,000,000 (requisitions, purchase requests); inventory quantity ≤ 1,000,000 |
| Money | Non-negative, at most two decimals, below 10,000,000,000 |
| Dates | Parsed with `DateTime::createFromFormat` and re-formatted to prove they round-trip; acquisition dates cannot be in the future |
| Requisition period | Within school hours, end after start, end in the future |
| Enumerations | Roles from `USER_ROLES`; statuses, categories, and disposal methods from fixed lists |
| Free text | Length limits (purpose 255, notes 500/1,000, decision note 255) |
| Identifiers from the browser | `filter_var(..., FILTER_VALIDATE_INT)`; hex tokens validated with `^[a-f0-9]{64}$` |
| Cart | At most 30 distinct items; each must exist in the catalogue |
| Delivery personnel | Must be a valid non-empty id; a **newly** assigned person must be an **active** Maintenance or EDP user |

### Output encoding

* PHP templates call `h()` on all dynamic values; attributes are quoted.
* JavaScript that builds HTML from data uses an `escapeHtml()` function or `textContent`.
* The e-mail HTML escapes every value (`htmlspecialchars`) and preserves line breaks with `nl2br` **after** escaping. A unit test checks that a `<script>` tag in a message is not emitted.
* JSON passed into inline scripts is produced by `json_encode`.
* External content (supplier links and images) is validated as described in 6.8.

---

## 6.7 Data protection in storage and transit

| Data | Protection |
|---|---|
| Passwords | Salted bcrypt hashes only |
| QR tokens, gate-pass tokens | 256-bit random hex strings with unique keys; the QR code carries the token, not a guessable id |
| Profile pictures | Stored in the database as blobs; type, size, and dimensions validated; served with `Cache-Control: private, no-store` and `X-Content-Type-Options: nosniff`, only to the signed-in owner |
| Secrets | `GEMINI_API_KEY` and SMTP credentials come from the environment or `config/mail.local.php`, which is listed in `.gitignore`. An example file (`mail.local.example.php`) contains no secrets. |
| Database credentials | Environment variables, with local XAMPP defaults (`root`, no password) that **must be changed** for any real deployment |
| In transit to the browser | HTTPS is **not forced by the application**; it depends on the web-server configuration |
| In transit to Google | HTTPS with default certificate verification |
| In transit to SMTP | STARTTLS (port 587) or SSL (port 465) when configured; `none` is possible but not recommended |

---

## 6.8 Safe handling of AI and third-party content

* The Gemini call sends only the **item name and quantity** — no personal data, no requisition details.
* The prompt treats the item as data (JSON-encoded) rather than instructions, and the response is validated rather than trusted ([04-algorithms-and-ai-integration.md](04-algorithms-and-ai-integration.md)).
* **Supplier URLs** must be `http`/`https` without embedded credentials; **image URLs** must be HTTPS, on a public-looking host name, without an explicit port, IP address, or local-style top-level domain.
* The search results page sends its own security headers: a restrictive **Content-Security-Policy** (`default-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: https:; object-src 'none'; base-uri 'self'; frame-ancestors 'none'`), `Referrer-Policy: no-referrer`, and `Cache-Control: no-store, private`.
* Google's search-suggestion HTML is accepted only if it passes a tag, attribute, and host allow-list.
* The API key is checked for line breaks and never written to logs. Logs contain only the model name, thinking level, elapsed time, and a grounded yes/no flag — never the item or the response.
* A session throttle allows one supplier search every 10 seconds per user, limiting accidental cost.
* Failure messages avoid disclosing the API key, project, or raw error bodies; quota details are filtered through strict patterns.

---

## 6.9 Auditability

PMQTS records **who did what and when** on business rows rather than in a separate audit table:

| Event | Recorded |
|---|---|
| Item approval or rejection | `decided_by`, `decided_at`, `decision_note` |
| Requisition review, processing, fulfilment, return | `reviewed_by/at`, `processed_by/at`, `fulfilled_by/at`, `returned_by/at` |
| Per-item delivery | `tbl_requisition_items.fulfilled_by/at`, plus the origin location |
| Gate pass | `issued_by/at`, `out_by/at`, `in_by/at` |
| Custodian changes | `tbl_custodian_history` (name copied, assigned and released times) |
| Damage reports | `reported_by`, `reported_at` |
| Supplier offer selection | `selected_by`, `selected_at` |
| Notifications | Every notification is a stored record with its creation time |

There is **no** general audit log of logins, failed logins, user-account changes, or inventory edits; this is listed as a limitation.

---

## 6.10 Data privacy

### Personal data held

| Category | Fields | Table |
|---|---|---|
| Identity and contact | Full name, username, e-mail address | `tbl_users` |
| Authentication | Password hash | `tbl_users` |
| Photograph | Profile picture (optional) | `tbl_user_profile_pictures` |
| Role and activity | Role, active status, requisitions made, approvals decided, deliveries confirmed | `tbl_users`, `tbl_requisitions`, `tbl_requisition_*`, `tbl_gate_passes` |
| Communication | In-app notification text (may name people and documents) | `tbl_notifications` |

The system does **not** collect government identifiers, financial data about people, location tracking, or health data.

### Who can see what

* A user sees **their own** requisitions; approvers and custodians see requisitions assigned to them; administrators see all.
* Delivery personnel see **only the assets assigned to them** in My Assigned Items and the job orders involving them.
* Job-order documents (with approver and custodian names and signatures) are limited to custodians and administrators.
* Only the signed-in user can load their own profile picture.
* The user list (names, usernames, e-mails, roles) is visible only to administrators.

### Disclosure to third parties

| Recipient | What is sent | When |
|---|---|---|
| **Google (Gemini API and Google Search)** | Item name and quantity | Only when procurement staff start a supplier search |
| **SMTP provider** (for example Gmail) | Recipient name and e-mail, notification title, message and link | For every notification, when SMTP is configured |
| **Google Fonts** | The visitor's IP address and browser information | Every page load (fonts are loaded from Google's CDN) |
| **Supplier image hosts** | The visitor's IP address | When a supplier search or saved-findings page displays an external image |

Because notification e-mails leave the school's network, messages should be kept free of unnecessary personal detail. The current messages contain requisition numbers, item names, and the names of requesters or staff.

### Philippine context

The Data Privacy Act of 2012 (Republic Act No. 10173) applies to personal information held by an organisation in the Philippines. Principles that the school should apply operationally include transparency, legitimate purpose, and proportionality. The system supports these in part (minimum data, role-based access, no sale or sharing beyond the integrations above) but **PMQTS itself does not provide**: a privacy notice or consent screen, data-subject request tooling (access, correction, deletion, export), retention schedules, breach logging, or a data-processing agreement with providers. These remain organisational responsibilities. This document is a technical description, not legal advice.

### Retention and deletion

* There is **no automatic purge**. Notifications, requisitions, gate passes, and history grow indefinitely.
* A user cannot be deleted through the interface; accounts are **deactivated**. Records that reference the user keep working because the name is shown from the live account or copied (custodian history).
* Deleting a user directly in the database sets optional ownership columns to `NULL`; some columns without a foreign key (for example the approvers on a requisition) would keep an orphaned id.
* The `store: false` option asks Google not to retain the supplier-search interaction.

---

## 6.11 Secure configuration checklist (for deployment)

| Item | Action |
|---|---|
| HTTPS | Serve the site over HTTPS only and redirect HTTP; this also protects the session cookie and the camera features (browsers allow the camera only on HTTPS or localhost) |
| Database | Create a dedicated MariaDB user with only the privileges the application needs; set a strong password; do not use `root` |
| Secrets | Set `GEMINI_API_KEY`, `PMQTS_SMTP_*`, `PMQTS_DB_*` in the server environment; keep `config/mail.local.php` out of the web root if possible and out of version control |
| Session cookie | Set `session.cookie_secure=1`, `session.cookie_httponly=1`, `session.cookie_samesite=Lax` (or Strict) in `php.ini` |
| PHP | `display_errors=Off` in production; keep `log_errors=On` and protect the log files |
| Apache | Block direct access to `config/`, `database/`, `tests/`, and `docs/`; disable directory listing |
| Administrator | Create the first administrator immediately after installing; use a long unique password |
| Backups | Back up the database regularly and test restoring; it holds profile pictures and all history |
| Updates | Keep PHP, MariaDB, and the bundled front-end libraries updated |
| Mail | Use an application password or a dedicated sender account; never the personal account password |
| Quota | Set a Google Cloud budget and quota for the Gemini key |

---

## 6.12 Known security gaps and recommendations

| # | Gap | Impact | Suggested fix |
|---|---|---|---|
| 1 | **No login throttling or lockout** | Password guessing is not slowed | Count failures per account/IP, add a delay or temporary lock, and log failed attempts |
| 2 | **"Remember me" checkbox is not implemented** | Misleading control; sessions follow PHP defaults | Remove the checkbox or implement a secure persistent-login token |
| 3 | **Session cookie flags are not set in code** | Cookie may lack `Secure`/`HttpOnly`/`SameSite` depending on `php.ini` | Call `session_set_cookie_params()` in `config/app.php` |
| 4 | **No global security headers** (CSP, `X-Frame-Options`/`frame-ancestors`, `X-Content-Type-Options`, HSTS) | Only the supplier search and profile picture pages send them | Send a baseline header set from `config/app.php` or Apache |
| 5 | **Logout is a GET link** | A third-party page could log a user out (low impact) | Make logout a POST with a CSRF token |
| 6 | **Password length cap (72 bytes) is not enforced on administrator-created passwords** | Bcrypt ignores bytes after 72; longer passwords are silently truncated | Apply the 72-byte limit in `setup_admin.php`, `users.php` |
| 7 | **No audit log** for sign-ins, user changes, and inventory edits | Limited traceability | Add an append-only audit table |
| 8 | **No multi-factor authentication or password-reset flow** | Forgotten passwords need an administrator | Optional TOTP; time-limited reset links |
| 9 | **Default database account is `root` without a password** (XAMPP) | Acceptable only on an isolated development PC | Use a least-privilege account |
| 10 | **No rate limit on the notification feed and other read endpoints** | Minor load risk | Not urgent |
| 11 | **Missing foreign keys** on several user-reference columns | Orphaned references after manual deletes | Add foreign keys with `ON DELETE SET NULL` |
| 12 | **Third-party libraries are copied into `assets/vendor`** and not tracked by a package manager | Vulnerable versions may go unnoticed | Track versions; remove unused libraries (TinyMCE, Quill, ECharts, ApexCharts) |
| 13 | **Fonts are loaded from Google's CDN** | IP disclosure; breaks offline | Self-host the fonts |
| 14 | **Notification e-mails are not encrypted end-to-end** | Content visible to mail providers | Keep messages concise; avoid sensitive details |

These items are described again, with other constraints, in [08-technical-limitations.md](08-technical-limitations.md).
