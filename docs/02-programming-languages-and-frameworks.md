# 2. Programming Languages and Frameworks

This document lists every language, framework, library, and runtime used by PMQTS, what each is used for, and how it is used in the code. Versions are those actually present in the project or on the development machine.

---

## 2.1 Technology summary

| Layer | Technology | Version | Role |
|---|---|---|---|
| Server language | **PHP** | 8.0.30 (ZTS, x64) | All server logic, page rendering, integrations |
| Database | **MariaDB** (MySQL-compatible) | 10.4.32 | Persistent storage |
| Database language | **SQL** (MariaDB dialect) | — | Schema, migrations, queries |
| Client language | **JavaScript** (vanilla, ES2020+) | Browser-provided | Interactivity |
| Markup and style | **HTML5**, **CSS3** | — | Pages, theme, print layout |
| UI framework | **Bootstrap** | 5.3.1 | Layout, components, modals, utilities |
| Icons | **Bootstrap Icons** | bundled | Icons used throughout |
| Charts | **Chart.js** | bundled (UMD build) | Report charts |
| QR generation | **qrcode.js** (QRCode) | bundled | Asset QR labels and gate-pass QR |
| QR scanning | **html5-qrcode**, **jsQR**, **pdf.js** (Mozilla) | bundled | Camera/image/PDF QR decoding |
| Web server | **Apache HTTP Server** (XAMPP) | — | Serves PHP |
| Fonts | **Google Fonts** (Open Sans, Nunito, Poppins) | — | Typography (loaded from Google's CDN) |
| Runtime for JS tests | Node-compatible runtime | — | Runs `tests/*.js` |

There is **no Composer, no npm, no bundler, and no transpiler**. The project is served exactly as it is stored.

---

## 2.2 PHP

### Why PHP

PHP runs directly on XAMPP and on inexpensive shared hosting, needs no build step, and has first-class `mysqli` support. That matches the school-IT deployment context.

### Language features used

The code targets PHP 8.0 and uses:

| Feature | Example use |
|---|---|
| `match` expressions | Maintenance filters (`'due' => ...`), asset icon selection from the asset category |
| `str_contains`, `str_starts_with` | URL and string checks (`gemini-search.php`, `app.php`) |
| Arrow functions and `static fn` | Sorting, filtering, mapping arrays (`array_filter`, `usort`) |
| Constants with expressions | `ROLE_ACCESS`, `USER_ROLES`, `AVAILABLE_EXPR`, `ASSIGNED_SQL` |
| Strict exceptions | `mysqli_report(MYSQLI_REPORT_ERROR \| MYSQLI_REPORT_STRICT)` converts database errors into exceptions |
| `JSON_THROW_ON_ERROR` | Every `json_decode`/`json_encode` of external or stored data |
| Null coalescing `??` | Defensive reading of `$_POST`, `$_GET`, array keys |
| `hrtime()` | Timing the Gemini call |
| `random_bytes()` / `hash_equals()` | Tokens, identifiers, and constant-time CSRF comparison |

### PHP extensions required

| Extension | Needed for |
|---|---|
| `mysqli` | All database access |
| `curl` | Gemini API calls (`search_gemini_suppliers`) |
| `dom` | Validating Google search-suggestion HTML (`DOMDocument`) |
| `mbstring` | Multibyte-safe length checks and case folding (`mb_strlen`, `mb_strtolower`, `mb_substr`) |
| `openssl` | STARTTLS/SSL in the SMTP client |
| `fileinfo` / image functions | Profile-picture validation (`getimagesize`) |
| `json` | JSON handling |

### Coding patterns

* **Page-controller files** with this layout: bootstrap → access check → POST handler → data queries → HTML.
* **Prepared statements everywhere** (`$conn->prepare()`, `bind_param()`); the few raw `query()` calls use constants or integers cast with `(int)`.
* **Small helper functions** per module, declared at the top of the file that needs them (for example `available_rows()` and `fetch_requisition()` in `requisitions.php`).
* **Escaping helper** `h()` for all HTML output.
* **Flash messages** (`set_flash`, `take_flash`) for cross-redirect feedback.
* **Idempotent schema helpers** (`CREATE TABLE IF NOT EXISTS`, `SHOW COLUMNS ... LIKE`) for objects that may be created at runtime.

### Size of the PHP code base

| Area | Approximate size |
|---|---|
| `pages/`, `config/`, `includes/` | about 10,000 lines of PHP (including embedded HTML and page scripts) |
| Largest pages | `requisitions.php` (~106 KB), `inventory.php` (~73 KB), `locations.php` (~38 KB), `job-orders.php` (~32 KB) |

---

## 2.3 SQL (MariaDB dialect)

* **Engine:** InnoDB for every table (transactions, row-level locks, foreign keys).
* **Character set:** `utf8mb4` with `utf8mb4_unicode_ci` collation.
* **Features used:** foreign keys with `ON UPDATE CASCADE` and `ON DELETE SET NULL/CASCADE`; unique composite keys; `SELECT ... FOR UPDATE`; `INSERT ... ON DUPLICATE KEY UPDATE`; correlated `EXISTS`/`NOT EXISTS` subqueries; `GROUP_CONCAT`; conditional aggregation; generated identifiers via application code.
* **Migrations:** plain `.sql` files that use `information_schema` checks plus `PREPARE`/`EXECUTE` so they can be run more than once.

See [03-database-structure.md](03-database-structure.md) for the full schema.

---

## 2.4 JavaScript (browser)

All JavaScript is **vanilla** (no jQuery, React, or Vue). It uses modern, widely supported features: arrow functions, `async`/`await`, `fetch`, template literals, `Map`/`Set`, optional chaining and nullish coalescing, `Intl.Collator`, `createImageBitmap`, canvas APIs, and `async` generators.

### Custom modules (`assets/js/`)

| File | Purpose |
|---|---|
| `app-dialogs.js` | Confirmation dialogs for destructive form actions |
| `table-sort.js` | Click-to-sort for any table (numbers, dates, text with a numeric-aware collator) |
| `table-pagination.js` | Client-side pagination (10/25/50/100/All), search integration, accessible controls |
| `purchase-item-search.js` | Accessible combobox for choosing a purchase item |
| `procurement-actions.js` | Action menu behaviour on the purchase request table |
| `supplier-offers.js` | Sorting and presenting supplier offers |
| `supplier-search-progress.js` | Progress panel for the long-running supplier search |
| `supplier-search-results.js` | Result-card interaction |
| `responsive.js` | Writes `data-label` on table cells for the mobile card layout |
| `main.js` | Template initialisation (sidebar toggle, tooltips, and so on) |

### Inline page scripts

Larger interactive features are written next to the markup they control: the requisition cart and review step (`requisitions.php`), the asset form logic (`inventory.php`), QR scanning (`qrscanner.php`, `gate-security.php`), QR stickers (`qr-generator.php`), and report charts (`reports.php`).

---

## 2.5 Front-end libraries

### Used by features

| Library | Where it is used | Notes |
|---|---|---|
| **Bootstrap 5.3.1** (CSS + bundle JS) | Every page | Grid, cards, modals, dropdowns, forms, tooltips |
| **Bootstrap Icons** | Every page | Icon font |
| **Chart.js** | `reports.php` | "Most requested items" pie chart and "units acquired" bar chart |
| **qrcode.js** | `inventory.php`, `qr-generator.php`, `gate-pass.php` | Creates QR codes at level M error correction |
| **html5-qrcode** | `qrscanner.php`, `gate-security.php` | Camera stream decoding and file scanning |
| **jsQR** | `gate-security.php` | Fallback decoder for large images and PDF pages (tries several scales and a white margin) |
| **pdf.js** (Mozilla, 2023 build) | `gate-security.php` | Renders up to five PDF pages to canvas so a QR printed to PDF can be read |

### Bundled with the template (loaded but not central to any feature)

The NiceAdmin theme brings extra libraries that are linked in page headers: **TinyMCE 6.6.2**, **Quill**, **ECharts**, **ApexCharts**, **simple-datatables**, **Boxicons**, **Remix Icon**, and `php-email-form`'s `validate.js`. PMQTS's own features do not depend on them. However, the template's `main.js` calls `tinymce.init(...)` without checking that TinyMCE is loaded, so pages that do not include `tinymce.min.js` log a harmless "tinymce is not defined" error in the browser console and the remainder of `main.js` does not run on those pages. Pages that rely on the rest of `main.js` therefore include the TinyMCE script. Removing the unused libraries and guarding that call would reduce page weight and console noise (see [08-technical-limitations.md](08-technical-limitations.md)).

---

## 2.6 CSS

| File | Contents |
|---|---|
| `style.css` | NiceAdmin theme, system colours, cards, sidebar, table pagination, and the **shared form-styling block** (labels, inputs, selects, input groups, validation focus ring, modal header/footer) |
| `responsive.css` | Phone/tablet adaptations: stacked-card tables, full-screen modals, 16 px inputs (prevents iOS zoom), tap-friendly buttons |
| `animations.css` | Short transitions for focus and hover |
| `procurement.css` | Purchase request page and "New purchase request" modal |
| `supplier-search.css` | Supplier search progress and result cards |

Print styling is defined per page with `@page` and `@media print` (for example the gate pass uses `@page { size: 5.5in 8.5in }`, a half-letter slip).

---

## 2.7 Third-party services accessed from code

| Service | Protocol | Purpose |
|---|---|---|
| **Google Gemini API** (`generativelanguage.googleapis.com/v1beta/interactions`) | HTTPS via PHP cURL | Grounded supplier search (see [04-algorithms-and-ai-integration.md](04-algorithms-and-ai-integration.md)) |
| **SMTP server** (Gmail by default in the example config) | SMTP, STARTTLS on 587 or SSL on 465 | E-mail copy of each notification |
| **Google Fonts** | HTTPS from the browser | Fonts |

---

## 2.8 Development and test tooling

| Tool | Use |
|---|---|
| `php -l` | Syntax check of each page (all 29 pages pass) |
| PHP test scripts (`tests/*.php`) | Backend logic and workflow tests that exit non-zero on failure |
| JavaScript test scripts (`tests/*.js`) | Run with `node tests/<file>.js`; use Node's `assert` and `vm` modules to load the browser modules against light-weight DOM stand-ins |
| Browser automation (Playwright via the editor) | Ad-hoc responsive and interaction checks during development; not committed as automated tests |
| Git | Source control (`.gitignore` excludes `config/mail.local.php`) |

See [07-testing-and-validation.md](07-testing-and-validation.md).

---

## 2.9 Why no framework?

| Consideration | Outcome |
|---|---|
| Deployment simplicity | Copy folder + import SQL. No `composer install`, no build. |
| Team skill fit | Plain PHP/SQL/HTML is easy to read and maintain in a school setting. |
| Dependency risk | Fewer third-party packages means fewer supply-chain and upgrade concerns. |
| Cost | Page files grow large and mix logic with markup; there is no automatic routing, validation, or ORM. A framework (Laravel, Symfony) would give these and a standard test harness. This is listed as a future improvement in [08-technical-limitations.md](08-technical-limitations.md). |
