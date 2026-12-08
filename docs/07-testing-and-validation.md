# 7. Testing and Validation

This document explains how PMQTS is verified: the automated tests that exist, what each one proves, the results of the latest run, the manual and browser checks performed during development, and what is **not** yet covered.

---

## 7.1 Summary

| Item | Result |
|---|---|
| Automated test files | **10** (6 PHP, 4 JavaScript) |
| Automated checks | roughly **200** assertions and checks (PHP and JavaScript combined) |
| Latest full run | **All 10 files passed** (exit code 0) |
| Static check | `php -l` passes for all 29 page scripts and the modified configuration files |
| Whitespace check | `git diff --check` clean for the files changed in the most recent work |
| Test framework | None. Each test is a plain script that throws on failure and prints a "passed" line on success |

> One of the PHP files, `delivery-workflow.php`, is a database-backed workflow test that runs against a disposable database. The others are fast unit-style tests.

---

## 7.2 How to run the tests

From the project root (`C:\xampp\htdocs\pmqts`):

```powershell
# PHP tests (use the PHP from XAMPP)
C:\xampp\php\php.exe tests\supplier-cache.php
C:\xampp\php\php.exe tests\supplier-findings.php
C:\xampp\php\php.exe tests\gemini-supplier-cards.php
C:\xampp\php\php.exe tests\gemini-transport.php
C:\xampp\php\php.exe tests\notification-email.php
C:\xampp\php\php.exe tests\delivery-workflow.php

# JavaScript tests (any Node.js 18+; each file is a stand-alone script)
node tests\procurement-actions.js
node tests\purchase-item-search.js
node tests\supplier-search-progress.js
node tests\table-pagination.js
```

Each file ends by printing a line such as `Delivery workflow checks passed.` and exits with a non-zero code if any check fails, so the commands can be chained in a script or a continuous-integration job.

Requirements: MariaDB must be running for `supplier-cache.php` and `delivery-workflow.php` (the only tests that open a database connection), and the PHP `mysqli`, `curl`, and `dom` extensions must be enabled.

---

## 7.3 Automated tests in detail

### PHP tests

| File | Subject | What it checks | Database |
|---|---|---|---|
| `gemini-supplier-cards.php` | `config/gemini-search.php` | Valid, fenced, empty, incomplete and plain-text supplier JSON; unsafe source and image URLs rejected; price versus sale-condition separation; ambiguous prices rejected; stock labels (known, unstated, unavailable, conflicting); invalid stock count rejected; grounded responses keep citations and search suggestions; an incompletely grounded response is **refused**; quota messages keep the retry delay and do not expose model names | None |
| `gemini-transport.php` | `search_gemini_suppliers()` | Replaces the cURL functions with **stubs** and verifies the request: timeouts, payload (model, tool, `store:false`), the optional *medium* thinking level, rejection of invalid configuration, custom models keeping default thinking, transport failure and timeout handling | None |
| `supplier-findings.php` | Supplier display helpers | Price ordering (peso first, unknown last); table rows per finding; HTML escaping and rejection of `javascript:` links; peso/foreign/unlabelled price formatting and grouping; ranges not reformatted; unstated availability hidden, explicit unavailability shown | None |
| `supplier-cache.php` | `config/supplier-cache.php` | Saving, case- and space-insensitive item matching, unpriced findings not saved, unpriced updates **do not overwrite** a listed price, legacy unpriced rows hidden but not deleted, foreign-currency prices kept, updates versus new findings, ordering | **Temporary table** created from the real migration; nothing permanent is written |
| `notification-email.php` | `build_notification_email()` | Title and creation time in the text part; original message and link; recipient and title escaped in HTML; `<script>` in a message not emitted; line breaks preserved; link escaped; generic greeting for an empty name; no "view details" button without a link | None |
| `delivery-workflow.php` | Roles, assignments, delivery, job orders, inventory | See 7.4 | **Disposable database** (created and dropped by the test) |

### JavaScript tests

| File | Subject | What it checks |
|---|---|---|
| `procurement-actions.js` | Action menu on the purchase request table | The menu is positioned beside its button, **flips above** the button near the bottom of the screen, stays inside the viewport, closes when its button scrolls out of view, only one menu is open at a time, **Escape** closes it and returns focus, an outside click closes it, and it stays open while a supplier search is running |
| `purchase-item-search.js` | Accessible item combobox | The native select is hidden and the search field is required with the message "Select an item from the list."; typing filters inventory items and announces "1 matching inventory item."; the "+ Enter a new item" option is always last; arrow keys and **Enter** select an item and fire `change`; unmatched text clears the selection; choosing the new-item option moves focus to the custom-name field; **Escape** closes the list; a previously selected item is restored |
| `supplier-search-progress.js` | Progress panel for supplier search | Submitting shows the panel, disables every search button, sets `aria-busy`, and defers the real submit until after a paint; a different status message appears every 5 seconds (21 distinct messages) with alternating animation hooks; **Back/forward (pageshow)** resets the panel; **Cancel** stops the page load, never submits later, and re-enables the buttons |
| `table-pagination.js` | Client-side pagination | Default 10 rows per page; Next/Previous and "Page x of y"; the filter box narrows results and hides the controls when only one page remains; a "no matching results" row; re-sorting keeps the right rows visible; changing the page size (25, 10, All); the same behaviour for card grids that use a search text attribute ("Items per page" label); the transition class on page change |

The JavaScript modules are loaded into Node's `vm` with small stand-ins for the DOM, so they run without a browser.

---

## 7.4 The workflow test (`tests/delivery-workflow.php`)

This is the most important test. It exercises the real page scripts end to end against a **throw-away database**.

### How it works

1. Generates a unique database name (`pmqts_delivery_test_<random>`) and creates it with `utf8mb4_unicode_ci`.
2. Points the application at it through `PMQTS_DB_NAME`; the real `pmqts` database is **never touched**.
3. Imports `database/schema.sql`, ensures the run-time tables, inserts users in every relevant role, locations, assets, and requisitions, then applies the delivery migration **twice** to prove it is repeatable.
4. For every check it starts a **separate PHP process** that includes the actual page (for example `pages/requisitions.php`) with a simulated session, CSRF token, `$_POST`, and `$_GET`, captures the output, and reads the flash message.
5. SMTP is deliberately misconfigured (`PMQTS_SMTP_PORT=99999`), so **no e-mail can be sent** during tests.
6. Drops the database in a `finally` block, even when a check fails.

### What it verifies (53 `check()` calls)

| Area | Checks |
|---|---|
| **Migration** | Runs twice without error; historical fulfilled requisitions are back-filled with delivery records |
| **Stock arithmetic** | Initial reservations are counted; delivery deducts stock and does **not** double-count the reservation; returns restore undamaged units |
| **Assignment isolation** | Maintenance users see only their assets; EDP users see only theirs; teachers are refused access to My Assigned Items; concurrent reservations of one countable asset are all listed |
| **Role parity** | EDP personnel can open Maintenance and deliver items exactly like Maintenance personnel |
| **Delivery authorisation** | Another assignee cannot deliver; a custodian cannot deliver an *assigned* item; the assigned person can; a duplicate delivery is rejected; a custodian can deliver an *unassigned* item; an administrator can deliver any item; whole-order fulfilment without an item is rejected |
| **Partial fulfilment** | The requisition stays *Ready for Fulfillment* after a partial delivery; **no gate pass** is issued early; after the last item it becomes *Fulfilled* and **exactly one** gate pass exists |
| **Gate pass wording** | Assigned-items screen distinguishes *Gate pass pending* (not all items handed over) from *Awaiting gate exit* (pass issued) |
| **Damage reports** | A teacher can report only delivered items, even in a partly delivered order; an undelivered item cannot be reported; split damaged stock inherits the delivery assignment; the report appears on My Assigned Items |
| **Return** | EDP can return a completed order; stock and the asset's original location are restored |
| **Job-order visibility** | Custodian and administrator get the document with HTTP 200 and see the print links; maintenance, EDP, teacher, approver, and department head get **HTTP 404** for both an open and a completed order, and no print link anywhere; delivery controls remain visible to maintenance and EDP |
| **Inventory assignment form** | New assets can be saved with a delivery person; invalid input is rejected rather than silently cleared; an **inactive** person cannot be newly assigned; an active reassignment works and notifies the new assignee; an existing assignment to an inactive person is shown as "reassign" and **preserved** on save |
| **Notifications** | Processing a requisition notifies the assigned delivery person exactly once |

---

## 7.5 Static and consistency checks

| Check | Command / method | Outcome |
|---|---|---|
| PHP syntax | `php -l` on each page and config file | All 29 pages pass |
| Whitespace | `git diff --check` on changed files | Clean for the latest changes (the schema file has one pre-existing trailing-space line that was left untouched) |
| Schema parity | `database/schema.sql`, the migrations, and the live database were compared when columns were added | Consistent; the delivery migration was applied to the local database and re-run to prove it is idempotent |
| Role and page review | Every explicit `maintenance_personnel` check was reviewed when EDP personnel were added | EDP access matches maintenance access in `config/app.php`, requisitions, job orders, gate-pass view, dashboard, notifications |

---

## 7.6 Manual and browser verification performed

Interactive checks were done in an automated browser against locally generated pages and a disposable fixture (a uniquely named test user that was deleted afterwards; real requisitions were not created).

| Feature | What was checked |
|---|---|
| Requisition dialog | Empty-cart validation; **review step** shows items, total, destination, purpose, and period; returning to edit; the actual submission intercepted (so no real requisition was created); behaviour at a 390 px phone width |
| Delivery pages | My Assigned Items and Job Orders render without horizontal overflow at phone and desktop widths; the **Confirm delivery** button opens the confirmation dialog with the correct message |
| Form redesign | Inventory (asset dialog), Procurement (purchase request dialog), User Accounts (add user), Requisition dialog, and Login: consistent input height, border, focus ring, and no horizontal overflow at 390 px and 1440 px |
| Profile | Details, password, and picture changes; automatic upload on file selection; migration applied; integration checks |
| E-mail | Template rendered in a synthetic visual preview and unit-tested; **no real e-mail was sent during the template checks**. The owner configured SMTP locally and confirms delivery to a real inbox; that is not covered by an automated test |
| Reports | Developed and reviewed interactively (automatic refresh on period change, separate print summary, pie chart of most-requested items); not covered by an automated test |
| Gate pass | Slip-sized layout (`@page` 5.5 × 8.5 in) implemented and reviewed on screen; verify the physical print on the school's printer |

These browser checks are **not automated regression tests**; they are not re-run by any script.

---

## 7.7 Validation of data and behaviour built into the application

Testing is complemented by runtime validation (details in [06-security-and-data-privacy.md](06-security-and-data-privacy.md)):

* every input is validated on the server, regardless of browser checks;
* `mysqli` strict mode turns database errors into exceptions that roll the transaction back;
* guarded `UPDATE ... WHERE` clauses and `affected_rows` checks prevent double actions;
* unique and foreign keys reject inconsistent data;
* the supplier search validates every external response before use.

---

## 7.8 Test data and environments

| Environment | Use |
|---|---|
| Development PC (XAMPP) | Day-to-day work, browser checks |
| Disposable database | `delivery-workflow.php` (created and dropped per run) |
| Temporary table | `supplier-cache.php` |
| Stubs | `gemini-transport.php` replaces cURL; `delivery-workflow.php` disables SMTP |
| Sample data | `database/sample-data.sql` (optional demonstration assets) |

No test uses real credentials, real API keys, or real e-mail addresses.

---

## 7.9 Coverage gaps (honest assessment)

| Gap | Risk | Suggested next step |
|---|---|---|
| **No automated tests for authentication** (login, lockout, password change) | Regressions could go unnoticed | Add request-level tests using the same harness as `delivery-workflow.php` |
| **Approval workflow** (per-item approval, auto-approval, rejection) has no dedicated automated test | Business-critical logic is only manually verified | Add scenarios to the workflow test |
| **Procurement approval and restocking** untested | Stock could be mis-counted | Add scenarios: countable restock, single-asset creation, requisition link |
| **Maintenance status propagation** untested | Asset status could be wrong | Add scenarios |
| **Gate-pass exit/return validation** (date windows, double scan) untested | Security-relevant | Add scenarios |
| **Reports** calculations untested | Wrong totals in printed reports | Unit-test the bucket and period logic by extracting it into a function |
| **Live Gemini call** is not tested automatically | Behaviour of the real service can change | Optional, opt-in smoke test |
| **Real SMTP delivery** is not automated | Provider changes can break e-mail | Optional smoke test with a test inbox |
| **Browser-level (end-to-end) tests** are manual | UI regressions | Add Playwright specs for the main flows |
| **No load or concurrency tests** | Row-locking behaviour under many users is unproven | Parallel-request test of allocation |
| **No automated accessibility or cross-browser testing** | | Axe checks; test on Chrome, Edge, Firefox, Safari |
| **No coverage measurement** | Unknown percentage | Introduce PHPUnit/Xdebug or pcov |

The existing tests focus on the **riskiest and newest** logic (delivery assignment, partial fulfilment, access to job orders, supplier-search parsing and security). Extending the same harness is the recommended path to broader coverage.
