# 3. Database Structure

PMQTS stores all durable data in one MariaDB database named `pmqts`.

| Property | Value |
|---|---|
| Engine | MariaDB 10.4.32 (MySQL-compatible) |
| Storage engine | InnoDB (transactions, row locks, foreign keys) |
| Character set / collation | `utf8mb4` / `utf8mb4_unicode_ci` |
| Tables | 16 |
| Primary schema file | `database/schema.sql` |
| Upgrade scripts | `database/migrations/*.sql` (dated, idempotent) |
| Connection | `config/db.php` — defaults `localhost:3306`, user `root`, database `pmqts`; overridden by `PMQTS_DB_HOST`, `PMQTS_DB_PORT`, `PMQTS_DB_USER`, `PMQTS_DB_PASSWORD`, `PMQTS_DB_NAME` |

---

## 3.1 Entity-relationship overview

```mermaid
erDiagram
    tbl_users ||--o| tbl_user_profile_pictures : "has one picture"
    tbl_users ||--o{ tbl_requisitions : "requests"
    tbl_users ||--o{ tbl_inventory : "custodian / approver / delivery person"
    tbl_users ||--o{ tbl_notifications : "receives"
    tbl_locations ||--o{ tbl_inventory : "stored at"
    tbl_locations ||--o{ tbl_requisitions : "used at"
    tbl_inventory ||--o{ tbl_custodian_history : "custody log"
    tbl_inventory ||--o{ tbl_maintenance : "maintenance records"
    tbl_inventory ||--o{ tbl_requisition_items : "allocated as"
    tbl_requisitions ||--|{ tbl_requisition_lines : "requested items"
    tbl_requisitions ||--o{ tbl_requisition_items : "allocated assets"
    tbl_requisitions ||--o{ tbl_requisition_reports : "damage reports"
    tbl_requisitions ||--o| tbl_gate_passes : "off-campus pass"
    tbl_requisitions ||--o{ tbl_procurement : "shortage purchase requests"
    tbl_procurement ||--o{ tbl_procurement_quotations : "supplier offers"
    tbl_settings {
        string setting_key PK
        string setting_value
    }
    tbl_supplier_search_cache {
        binary item_key
        binary finding_key
    }
```

`tbl_settings` and `tbl_supplier_search_cache` are standalone: settings are key/value pairs and the supplier cache is keyed by a hash of the item name instead of a foreign key.

---

## 3.2 Table reference

Legend: **PK** primary key, **UQ** unique, **FK** foreign key, **IX** index. "Cascade" is `ON UPDATE CASCADE`; delete behaviour is written out.

### Accounts

#### `tbl_users`
Account, role, and activation state.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK, auto-increment | |
| `full_name` | VARCHAR(150), default `''` | Displayed everywhere |
| `username` | VARCHAR(80), **UQ** | 3–80 characters, `A–Z a–z 0–9 _ . -` |
| `email` | VARCHAR(190), **UQ** | Used to sign in and for notification e-mail |
| `password_hash` | VARCHAR(255) | `password_hash()` with `PASSWORD_DEFAULT` (bcrypt in PHP 8.0). The plain password is never stored. |
| `role` | VARCHAR(30), default `staff` | One of the nine roles defined in `config/app.php`; **not** a database enum |
| `is_active` | TINYINT(1), default 1 | Inactive accounts cannot sign in; IX `idx_users_active` |
| `created_at` | TIMESTAMP | |

#### `tbl_user_profile_pictures`
One optional profile picture per user, stored in the database.

| Column | Type | Notes |
|---|---|---|
| `user_id` | INT UNSIGNED, PK | FK → `tbl_users.id`, **delete cascade** |
| `mime_type` | VARCHAR(20) | `image/jpeg`, `image/png`, or `image/webp` |
| `image_data` | MEDIUMBLOB | Raw image (limit 2 MB, at most 4000 × 4000 px, enforced by the application) |

### Places

#### `tbl_locations`
Department → building → room.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `department`, `building` | VARCHAR(100) | |
| `room_number` | VARCHAR(40) | |
| `created_at` | TIMESTAMP | |
| Constraint | **UQ** `(department, building, room_number)` | No duplicate rooms |

### Assets

#### `tbl_inventory`
The central table. A row is **either one physical asset** (`is_countable = 0`) **or a pool of identical consumable/countable units** (`is_countable = 1`, with a `quantity`).

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `asset_tag` | VARCHAR(40), **UQ** | Format `AST-YYYY-NNNN` (sequential) or `AST-YYYY-XXXXXXXX` (created by procurement approval) |
| `qr_token` | CHAR(64), **UQ**, nullable | 256-bit random token (64 hex characters) printed in the QR code; generated automatically the next time the Inventory page loads for any row that lacks one |
| `asset_name` | VARCHAR(180), IX | Requisitions and stock group by this name |
| `category` | VARCHAR(100) | `Furniture`, `Fixtures`, `Equipment` (or others created by procurement) |
| `is_countable` | TINYINT(1) | 1 = tracked by quantity |
| `quantity` | INT UNSIGNED, nullable | On-hand units for countable rows |
| `date_acquired` | DATE, nullable | Used by Reports |
| `acquisition_cost` | DECIMAL(12,2), nullable | |
| `location` | VARCHAR(150), default `Unassigned` | Text copy of the location label (kept in step with the location by `locations.php`) |
| `location_id` | INT UNSIGNED, nullable | FK → `tbl_locations`, delete **set null** |
| `custodian_id` | INT UNSIGNED, nullable | FK → `tbl_users`, delete set null |
| `approver_id` | INT UNSIGNED, nullable | FK → `tbl_users`, delete set null. The user who approves requests for this item |
| `delivery_personnel_id` | INT UNSIGNED, nullable | FK → `tbl_users`, delete set null. Maintenance or EDP user who delivers this asset |
| `status` | VARCHAR(30), IX, default `Active` | `Active`, `Under Maintenance`, `For Replacement`, `Retired` |
| `disposal_method` | VARCHAR(30), nullable | `Donation`, `Scrap`, `Thrown Away` (required when `Retired`) |
| `disposal_date` | DATE, nullable | Set when retired |
| `created_at`, `updated_at` | TIMESTAMP | `updated_at` updates automatically |

#### `tbl_custodian_history`
Append-only log of who held custody of an asset.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `inventory_id` | INT UNSIGNED | FK → `tbl_inventory`, delete **cascade**; IX `(inventory_id, assigned_at)` |
| `custodian_id` | INT UNSIGNED, nullable | FK → `tbl_users`, delete set null |
| `custodian_name` | VARCHAR(150) | Name copied at the time, so history survives renames and deletions |
| `assigned_at` / `released_at` | DATETIME | `released_at IS NULL` marks the current holder |

#### `tbl_maintenance`
Scheduled and corrective maintenance.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `inventory_id` | INT UNSIGNED | FK → `tbl_inventory`, delete **cascade** |
| `maintenance_type` | VARCHAR(120) | e.g. *Preventive cleaning*, *Repair* |
| `due_date` | DATE, IX | |
| `status` | VARCHAR(30), IX | `Scheduled`, `Pulled Out`, `Completed` |
| `notes` | TEXT | |
| `pulled_out_at`, `completed_at` | DATETIME, nullable | |
| `created_at` | TIMESTAMP | |

### Requisition workflow

#### `tbl_requisitions`
The request header.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `req_number` | VARCHAR(40), **UQ** | `REQ-YYYYMMDD-XXXXXX` |
| `requester_id` | INT UNSIGNED | FK → `tbl_users` |
| `item_name`, `category`, `quantity` | VARCHAR / VARCHAR / INT | Header **summary** (first item "+ N more", category or `Multiple`, total quantity) for lists |
| `location_id` | INT UNSIGNED, nullable | FK → `tbl_locations`, set null. `NULL` for off-campus requests |
| `use_location` | VARCHAR(150) | Text label, or `Off campus: <destination>` |
| `purpose` | VARCHAR(255) | Required by the form |
| `borrow_from`, `borrow_until` | DATETIME, nullable | The requested active period |
| `status` | VARCHAR(30), IX | See the state machine in [01-system-architecture.md](01-system-architecture.md) |
| `reviewed_by`, `review_note`, `reviewed_at` | | Set when all items have been decided |
| `processed_by`, `processed_at` | | The custodian who processed it |
| `job_order_number` | VARCHAR(40), **UQ** | `JO-YYYYMMDD-XXXXXX`; set when stock is allocated |
| `fulfilled_by`, `fulfilled_at` | | Set when the **last** item is delivered |
| `returned_by`, `returned_at` | | Set on return |
| `created_at` | TIMESTAMP | Also the date used by the Reports "most requested items" chart |
| `is_offsite` | TINYINT(1), default 0 | **Added at run time** by `gate_pass_ensure_schema()` |
| `destination` | VARCHAR(190), nullable | **Added at run time** |

#### `tbl_requisition_lines`
One row per **requested item name**; each is approved or rejected on its own.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `requisition_id` | INT UNSIGNED | FK → `tbl_requisitions`, delete cascade |
| `item_name`, `category` | VARCHAR | |
| `quantity` | INT UNSIGNED | Requested units |
| `approval_status` | VARCHAR(10), default `Approved` | `Pending`, `Approved`, `Rejected` |
| `decided_by` | INT UNSIGNED, nullable | FK → `tbl_users`, set null |
| `decided_at`, `decision_note` | | A rejection requires a note |
| Constraint | **UQ** `(requisition_id, item_name)` | Duplicate rows in the cart are merged |

#### `tbl_requisition_items`
The **actual inventory rows reserved** for a requisition, created when the custodian processes it.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `requisition_id` | INT UNSIGNED | FK → `tbl_requisitions`, delete cascade |
| `inventory_id` | INT UNSIGNED, IX | FK → `tbl_inventory`, delete cascade |
| `quantity` | INT UNSIGNED, default 1 | Units taken from a countable row |
| `origin_location`, `origin_location_id` | VARCHAR(255) / INT | Where the asset came from at delivery, so it can go back on return |
| `fulfilled_at`, `fulfilled_by` | DATETIME / INT | Per-item delivery record; FK `fulfilled_by` → `tbl_users`, set null |
| Constraint | **UQ** `(requisition_id, inventory_id)` | |

#### `tbl_requisition_reports`
Damage and disposal reports raised while items are on loan.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `requisition_id`, `inventory_id` | INT UNSIGNED | FKs, delete cascade |
| `report_type` | VARCHAR(20) | `Repair` or `Disposal` |
| `quantity` | INT UNSIGNED | Affected units |
| `disposal_method` | VARCHAR(30), nullable | |
| `notes` | TEXT | |
| `split_inventory_id` | INT UNSIGNED, nullable | The new inventory row created for affected units of a countable item |
| `reported_by`, `reported_at` | | |
| Constraint | **UQ** `(requisition_id, inventory_id)` | One report per asset per requisition |

### Gate passes

#### `tbl_gate_passes` *(created at run time by `gate_pass_ensure_schema()`)*

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `requisition_id` | INT UNSIGNED, **UQ** | At most **one pass per requisition** |
| `pass_number` | VARCHAR(30), **UQ** | `GP-YYYYMMDD-XXXXXX` |
| `token` | CHAR(64), **UQ** | 256-bit random token carried in the QR code |
| `destination` | VARCHAR(190) | |
| `status` | VARCHAR(20), default `Issued` | `Issued`, `Out`, `Returned` |
| `issued_by`, `issued_at` | | |
| `out_by`, `out_at` | | Security verified the exit |
| `in_by`, `in_at` | | Security verified the return |
| `remarks` | VARCHAR(255) | |

### Procurement

#### `tbl_procurement`
Purchase requests.

| Column | Type | Notes |
|---|---|---|
| `id` | INT UNSIGNED, PK | |
| `pr_number` | VARCHAR(40), **UQ** | `PR-YYYYMMDD-XXXXXX` |
| `item_name` | VARCHAR(180) | |
| `quantity` | INT UNSIGNED, default 1 | 1 to 1,000,000 |
| `source_trigger` | VARCHAR(60) | `Out of stock`, `Low Stock Alert` (shown as *Low stock*), `Replacement`, or `Requisition` (auto-created from a shortage) |
| `estimated_cost` | DECIMAL(12,2) | Total for the full quantity |
| `status` | VARCHAR(30), IX | `Pending Approval`, `Approved`, `Rejected` |
| `requisition_id` | INT UNSIGNED, nullable, IX | The requisition that caused the shortage. **No foreign key.** |
| `created_at` | TIMESTAMP, IX | |

#### `tbl_procurement_quotations`
Recorded supplier offers. New offers can no longer be entered through the interface, but existing rows remain selectable.

| Column | Type | Notes |
|---|---|---|
| `id`, `procurement_id` | PK / FK → `tbl_procurement`, delete cascade | |
| `supplier_name` | VARCHAR(180) | |
| `unit_price` | DECIMAL(12,2) | |
| `source_url` | VARCHAR(2048), `notes` VARCHAR(500) | |
| `created_by`, `created_at` | | FK → `tbl_users`, set null |
| `selected_by`, `selected_at` | | Marks the chosen offer; FK → `tbl_users`, set null |

#### `tbl_supplier_search_cache`
Saved Gemini findings, shared by item name.

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED, PK | |
| `item_key` | BINARY(32) | SHA-256 of the lower-cased, trimmed item name |
| `finding_key` | BINARY(32) | SHA-256 of `[supplier, product, source URL]`, or random bytes when the finding lacks an identity |
| `finding_json` | MEDIUMTEXT | Only `supplier`, `product`, `unit_price`, `source_url`, and a validated HTTPS `image_url` |
| `summary`, `citations_json`, `suggestions_json` | MEDIUMTEXT | Retained from older versions; stored empty by the current code |
| `searched_at` | DATETIME | |
| Constraint | **UQ** `(item_key, finding_key)` | Upsert target |

### Communication and settings

#### `tbl_notifications` *(also created at run time by `notifications_ensure_table()`)*

| Column | Type | Notes |
|---|---|---|
| `id` | BIGINT UNSIGNED, PK | |
| `user_id` | INT UNSIGNED | Recipient. IX `(user_id, is_read, created_at)`. **No foreign key** |
| `icon` | VARCHAR(40) | Bootstrap Icons class |
| `title` | VARCHAR(190), `message` VARCHAR(255) | |
| `link` | VARCHAR(255), nullable | App-relative link opened from the bell menu |
| `is_read` | TINYINT(1) | |
| `created_at` | DATETIME | |

#### `tbl_settings` *(created at run time by `school_hours_ensure_table()`)*

| Column | Type | Notes |
|---|---|---|
| `setting_key` | VARCHAR(60), PK | Currently `school_open` and `school_close` |
| `setting_value` | VARCHAR(255) | `HH:MM` |
| `updated_at` | DATETIME | |

---

## 3.3 Where tables come from

| Source | Tables / columns |
|---|---|
| `database/schema.sql` (13 tables) | `tbl_users`, `tbl_user_profile_pictures`, `tbl_locations`, `tbl_inventory`, `tbl_custodian_history`, `tbl_procurement`, `tbl_procurement_quotations`, `tbl_supplier_search_cache`, `tbl_requisitions`, `tbl_requisition_items`, `tbl_requisition_reports`, `tbl_requisition_lines`, `tbl_maintenance` |
| Migration **and** run-time helper | `tbl_notifications` (`20261202_add_notifications.sql`), `tbl_settings` (`20261202_add_settings.sql`) |
| Run-time helper only | `tbl_gate_passes`, and the `is_offsite` / `destination` columns of `tbl_requisitions` |

A fresh `schema.sql` import therefore produces 13 tables; the remaining three appear the first time the relevant page runs (or when the matching migration is applied).

---

## 3.4 Derived data: reusable SQL expressions (`config/app.php`)

Stock availability and assignment rules are expressed once, as SQL fragments, and reused by many queries.

### `AVAILABLE_EXPR` — units that can still be reserved

```sql
CASE WHEN i.is_countable = 1
  THEN GREATEST(
         CAST(COALESCE(i.quantity, 0) AS SIGNED)
         - COALESCE((SELECT SUM(ri.quantity)
                     FROM tbl_requisition_items ri
                     JOIN tbl_requisitions r ON r.id = ri.requisition_id
                     WHERE ri.inventory_id = i.id
                       AND r.status = 'Ready for Fulfillment'
                       AND ri.fulfilled_at IS NULL), 0), 0)
  ELSE IF(EXISTS (SELECT 1 FROM tbl_requisition_items ri
                  JOIN tbl_requisitions r ON r.id = ri.requisition_id
                  WHERE ri.inventory_id = i.id
                    AND r.status IN ('Ready for Fulfillment', 'Fulfilled')), 0, 1)
END
```

* **Countable rows:** on-hand quantity minus units *reserved but not yet delivered*. Delivered units have already been subtracted from `quantity`, so they are not subtracted twice.
* **Single assets:** available (1) unless reserved or currently on loan.

### `STOCK_DISPLAY_EXPR`
What the *Item Stock* page shows: the on-hand quantity for countable rows (reservations limit allocation but are not subtracted from the display) and 0/1 for single assets.

### `ASSIGNED_SQL` and `LINE_APPROVER_SQL`
Implement the rule **"assigned, otherwise open to the whole role"**:

* A user is *assigned* to a requisition (as custodian) when they are the custodian of any inventory row whose name matches a requested item. If **none** of the requested items has a custodian, the requisition is open to every eligible user.
* An approver may decide a line when they are the approver of an inventory row with that item name, or when no row with that name has an approver.

---

## 3.5 Constraints and integrity rules

| Mechanism | Examples |
|---|---|
| **Primary keys** | Every table has one (`tbl_settings` uses `setting_key`; the profile picture table uses `user_id`) |
| **Unique keys** | Username, e-mail, asset tag, QR token, requisition / job order / purchase request / gate pass numbers, gate-pass token and requisition, location triple, requisition item and line combinations, cache finding |
| **Foreign keys** | Inventory → locations/users; requisitions → users/locations; requisition lines/items/reports → requisitions; quotations → procurement; maintenance and custodian history → inventory; profile picture → users |
| **Delete rules** | `SET NULL` for optional ownership (a user deleted from the table leaves assets unassigned); `CASCADE` for dependent detail rows |
| **Application validation** | Quantities 1–1,000,000, name lengths, date validity, allowed statuses, disposal method required for retired assets, school-hours window |
| **Row locking** | `SELECT ... FOR UPDATE` on requisitions, items, inventory rows, and purchase requests inside transactions |
| **Guarded updates** | `UPDATE ... WHERE status = 'Pending Approval'` and `WHERE fulfilled_at IS NULL` make repeated clicks harmless; the code checks `affected_rows` |

### Known gaps in referential integrity

* `tbl_requisitions.reviewed_by`, `processed_by`, `fulfilled_by`, `returned_by` have no foreign keys.
* `tbl_procurement.requisition_id`, `tbl_notifications.user_id`, and `tbl_gate_passes.*` have no foreign keys.
* `tbl_requisition_reports.split_inventory_id` and `reported_by` have no foreign keys.
* Status columns are free `VARCHAR`; only application code restricts the values.
* Deleting an inventory row cascades to its requisition allocations and maintenance records.

These are documented in [08-technical-limitations.md](08-technical-limitations.md).

---

## 3.6 Denormalised copies and why they exist

| Copy | Source | Reason |
|---|---|---|
| `tbl_inventory.location`, `tbl_requisitions.use_location` | `tbl_locations` | Fast display and a stable label on printed documents. `locations.php` rewrites them in the same transaction when a location is renamed. |
| `tbl_custodian_history.custodian_name` | `tbl_users.full_name` | History stays meaningful if the user is renamed or removed. |
| `tbl_requisitions.item_name/category/quantity` | `tbl_requisition_lines` | List screens need a one-line summary; recomputed when the approved set changes. |
| `tbl_requisition_items.origin_location*` | `tbl_inventory.location*` | Remembers where to return the asset. |

---

## 3.7 Migrations

Run in the order listed in `database/README.md`. Each script checks `information_schema` (or uses `IF NOT EXISTS`) before changing anything, so re-running is safe.

| Migration | Adds |
|---|---|
| `20261006_add_inventory_qr_tokens` | `qr_token` |
| `20261031_inventory_details_locations_custodians` | Acquisition and disposal fields, locations, custodian history |
| `20261031_add_maintenance_pull_out` | Pulled-out maintenance state |
| `20261031_add_requisitions` | Requisition workflow and procurement link |
| `20261031_add_countable_assets` | Countable assets and quantity |
| `20261031_add_user_full_name` | `full_name` |
| `20261031_add_asset_approver` | Per-asset approver |
| `20261031_add_requisition_lines` | Several items per requisition |
| `20261031_add_requisition_line_approval` | Per-item approval |
| `20261031_add_requisition_borrow_until`, `20261101_borrow_until_datetime`, `20261101_add_requisition_borrow_from` | Active period |
| `20261101_add_requisition_return` | Origin location, return fields |
| `20261115_add_requisition_reports` | Damage and disposal reports |
| `20261128_add_procurement_quotations` | Supplier offers |
| `20261129_add_supplier_search_cache` | Saved Gemini findings |
| `20261202_add_notifications` | Notifications |
| `20261202_add_settings` | School-hours settings |
| `20261208_add_profile_pictures` | Profile pictures |
| `20261208_add_delivery_assignments` | `delivery_personnel_id`, per-item fulfilment; back-fills completed historical requisitions |

`database/sample-data.sql` inserts a few demonstration assets and maintenance schedules (idempotent).

---

## 3.8 Sensitive data in the database

| Table | Personal or sensitive content |
|---|---|
| `tbl_users` | Full name, username, e-mail, password hash, role |
| `tbl_user_profile_pictures` | The user's photograph |
| `tbl_notifications` | Free-text messages that may mention people and requisitions |
| `tbl_requisitions` | Requester, purpose, destination |
| `tbl_gate_passes` | Pass token (capability secret), who released and verified |

Handling of this data is covered in [06-security-and-data-privacy.md](06-security-and-data-privacy.md).
