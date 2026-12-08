# 5. System Functionalities

This document describes what PMQTS does, screen by screen and role by role. Each section names the page file so it can be found in the code.

---

## 5.1 Roles and what each can do

| Role | Main purpose | Pages they can open |
|---|---|---|
| **Administrator** (`admin`) | Full access, user accounts | Everything, including **User Accounts** |
| **Property Custodian** (`property_custodian`) | Owns assets, processes requisitions, hands over unassigned items | Dashboard, Requisitions, Job Orders, Gate Pass (view), Inventory, Locations, Maintenance, Disposal, QR Scanner, QR Labels, Procurement, Reports, Profile (Item Stock is reachable but replaced by Inventory in the sidebar) |
| **Teacher** (`teacher`) | Requests items, reports repairs | Dashboard, Requisitions, Job Orders (their own, for repair reports), Item Stock, QR Scanner, Profile |
| **Office / Department Head** (`department_head`) | Requests and approves items | Dashboard, Requisitions, Item Stock, QR Scanner, Profile |
| **Designated Approver** (`approver`) | Approves items assigned to them; reviews purchase requests | Dashboard, Requisitions, Item Stock, Procurement, QR Scanner, Profile |
| **Maintenance Personnel** (`maintenance_personnel`) | Delivers assigned assets, maintains assets | Dashboard, Requisitions, Job Orders, My Assigned Items, Maintenance, QR Scanner, Profile |
| **EDP Personnel** (`edp_personnel`) | Same access as maintenance, normally for electronic assets | Same as Maintenance Personnel |
| **Procurement Personnel** (`procurement_personnel`) | Purchase requests and supplier search | Dashboard, Procurement, QR Scanner, Profile |
| **Security Personnel** (`security_personnel`) | Verifies equipment leaving and returning to campus | Dashboard, Gate Pass (scan and verify), QR Scanner, Profile |

> The Job-order **document** (`pages/job-order.php`, the printable form) is available only to the property custodian and the administrator. Maintenance and EDP personnel carry out deliveries from **Job Orders** and **My Assigned Items**.

---

## 5.2 Sign-in, session, and account

### Sign-in (`login.php`)
* Sign in with **username or e-mail** and password. Inactive accounts are refused.
* The page protects the form with a CSRF token and regenerates the session identifier on success.
* After sign-in the user returns to the page they originally requested.
* A message says to contact the administrator for access; there is no self-registration.

### First-time setup (`setup_admin.php`)
Available **only while the user table is empty**. Creates the first administrator (name, username, e-mail, a password of at least 12 characters and a matching confirmation). Afterwards the page refuses to create accounts.

### Sign out (`logout.php`)
Clears the session data, expires the session cookie, destroys the session, and returns to the login page.

### My Profile (`profile.php`)
| Feature | Detail |
|---|---|
| Edit details | Full name, username, e-mail. Requires the **current password**. Duplicate username or e-mail is reported clearly. |
| Change password | Current password, new password (12–72 bytes), confirmation. The session identifier is regenerated. |
| Profile picture | JPEG, PNG, or WebP, up to 2 MB and 4000 × 4000 px. Selecting a file **uploads it immediately** (no separate button). The picture can be removed. |
| Read-only facts | Role, account status, member since. |
| Notice | A short note that notifications are sent to the user's e-mail. |

The picture is served by `profile-picture.php` (private, no-store cache, `nosniff`) and falls back to a default avatar.

---

## 5.3 Dashboard (`dashboard.php`)

The dashboard shows **role-specific cards and tables**. Each card links to the screen that lists the underlying records.

| Role | Cards | Panels |
|---|---|---|
| Administrator | Total assets, active assets, maintenance due, for replacement, awaiting approval, awaiting custodian, pending purchase requests, active users | Recent requisitions, upcoming maintenance |
| Property custodian | Inventory cards, requisitions **to process** (those assigned to them), **unassigned deliveries** | Requisitions needing action, upcoming maintenance |
| Maintenance / EDP | Maintenance due, overdue, pulled out for repair, **assigned items**, **my deliveries ready** | My deliveries ready (job orders with undelivered items assigned to them), upcoming maintenance |
| Approver / Department head | Items awaiting **their** approval, items they approved, items they rejected, pending purchase requests (approvers) | Requisitions awaiting their approval |
| Teacher | My requisitions, awaiting approval, in progress, fulfilled | My recent requisitions |
| Procurement | Pending, approved, rejected purchase requests | Recent purchase requests |

---

## 5.4 Requisitions (`requisitions.php`)

The core workflow. All roles that can open the page see only what concerns them (requesters see their own; approvers and custodians see requisitions assigned to them; administrators and delivery staff see all).

### Creating a requisition
Available to teachers, department heads, approvers, and custodians (and administrators).

1. **Browse the catalogue** — searchable cards grouped by category chips, each showing available units (items may be requested even when stock is short; shortages go to Procurement later).
2. **Build the cart** — click a card to add and adjust the quantity (1–1,000,000); at most 30 items.
3. **Where** — *On campus* (choose a room from a searchable location picker) or *Off campus* (type the destination; a gate pass will be issued after delivery).
4. **When** — a *from* and *to* date and time, restricted to **school hours** in 30-minute slots, with quick buttons (Today, Tomorrow, 1 week). The end must be in the future and after the start.
5. **Purpose** — required.
6. **Review step** — *Submit Requisition* first shows a **review** inside the same dialog (items and total, destination or room, purpose, from, until). The user can go back to edit or *Confirm submission*. An empty cart or an invalid form never reaches the review step.

The server repeats every validation. When the requisition is created, each requested item becomes a **line**. If the requester is the assigned approver for an item, that line is **auto-approved**; if every line is auto-approved the requisition goes straight to the custodian.

### Approving items
* Approvers and department heads see **only the items assigned to them** (assigned by the approver on the inventory asset). Items with no assigned approver are open to any approver.
* Each item is **approved** or **rejected** separately; rejection requires a reason (up to 255 characters).
* Decided requisitions **stay in the table**. A decision shows the approver's name only when that approver is the signed-in user (marked **You**), because the approver is already logged in to their own account; other approvers' names are not shown on lines that are not theirs.
* When all items are decided, the requisition goes to the custodian (if at least one item was approved) or is rejected.

### Processing (property custodian)
The custodian presses **Process**. The system checks stock for every approved item:

* **Enough stock** → assets are reserved, a **job order number** is issued, and the status becomes *Ready for Fulfillment*. The requester and the assigned delivery personnel are notified; custodians are told about items that have no assigned delivery person.
* **Shortage** → one **purchase request** per short item is created automatically; the status becomes *Awaiting Procurement*.

### Delivery (per asset)
Delivery is confirmed **item by item** from **Job Orders** (see 5.5). When the **last** item is delivered:

* the requisition becomes *Fulfilled*;
* for **off-campus** requests, **one** gate pass is issued and Security is notified;
* the requester is notified (with the return time).

### Return
After the active period ends, the custodian, maintenance or EDP staff, or the administrator marks the requisition **Returned**; stock is restored and single assets go back to their original location.

### Cancellation
The requester (or an administrator) can cancel while the requisition is *Pending Approval* or *Pending Custodian*.

### Status filters and details
A status filter row shows counts per status. The table shows the requester, items, asset tags, location, period, current status, and who approved, processed, and fulfilled it, with **You** badges for the signed-in user.

---

## 5.5 Job Orders (`job-orders.php`) and the job-order document (`job-order.php`)

### Job Orders screen
Visible to custodians, maintenance, EDP, administrators, and (in a reduced form) teachers.

| Tab | Content |
|---|---|
| **To fulfill** | Requisitions that are *Ready for Fulfillment*. Each allocated asset shows its delivery person, where to pick it up, and one of: **Confirm delivery** (only for the person allowed to deliver it), **Delivered**, or **Awaiting delivery** |
| **To return** | *Fulfilled* requisitions that are out on loan. Shows **Report** for each asset and the **I've returned the assets** button (available once the period has ended; otherwise a disabled button shows when it becomes available) |
| **Returned** | History |

* Each card shows the job-order and requisition numbers, requester, destination (*Deliver to*), and the borrow period (red when past its end time).
* A badge says **Partially delivered** when some, but not all, items have been handed over.
* A search box filters by job order, requisition, requester, item, asset tag, or location.
* **Report** opens a dialog: *Damaged – needs repair* or *Beyond repair – for disposal* (staff only), with disposal method, number of affected units for countable items, and notes. Repairs go to Maintenance as **Pulled Out** and to the responsible custodian; disposals go to the Disposal records.
* **Teachers** see only their own delivered items and may only request a **repair**, including for already delivered items of a partially fulfilled requisition.

### Job-order document
A printable page with requester, location, period, purpose, asset list, approvals, and electronic signature blocks (approver, custodian, delivery personnel). Visible only to the **property custodian and administrators**; everyone else receives "Job order not found" (HTTP 404). The "View / print job order" buttons are hidden for other roles.

---

## 5.6 My Assigned Items (`assigned-assets.php`)

For maintenance and EDP personnel. Shows **only the assets whose delivery person is the signed-in user**, including assets that are not currently borrowed.

For every asset: name, tag, status, category, whether it is a single asset or *N units on hand*, and its location. For every reservation or loan:

* requisition and job-order number, units, requester;
* **Destination / Deployed to**, **From** and **Until** (the set period);
* a status badge: **Awaiting delivery**, **On loan**, **Gate pass pending** (off campus, all items not yet handed over), **Awaiting gate exit** (pass issued), **Back on campus; return pending**;
* any **repair or disposal report**.

A countable asset can show several concurrent loans.

---

## 5.7 Inventory and assets

### Inventory (`inventory.php`) — custodian
* **Card view** of assets with search, status filters, and counts; **stock colours**: out of stock in red, low stock in a warning colour.
* **Add / edit asset** dialog: asset tag (auto-suggested `AST-YYYY-NNNN`), name, category (`Furniture`, `Fixtures`, `Equipment`), **countable** toggle and quantity, date acquired, acquisition cost, location (department → building/room), status, disposal method (when retired), **custodian**, **approver**, and **delivery personnel** (active Maintenance or EDP users).
* **Custodian history**, **QR label** (view and print), **QR stickers** (batch), **delete asset** (removes its schedules).
* Changing status to *Under Maintenance* creates a maintenance record and notifies Maintenance and EDP; changing the delivery person notifies the new person, and warns custodians if outstanding deliveries become unassigned.
* **Request purchase** shortcut from an asset card (for roles that can use Procurement).
* A person who is no longer an active Maintenance/EDP user but is still assigned appears as "(inactive or role changed; reassign)" so the assignment is never silently lost.

### Locations (`locations.php`)
Departments → buildings → rooms; add, rename, delete (blocked while assets use the room), and **Room items** view showing what is stored in a room and what is currently borrowed into it. Renaming updates the text labels on assets and requisitions.

### Item Stock (`stock.php`)
A searchable list of items with available units, for requesters and approvers who cannot open Inventory.

### Disposal (`disposal.php`)
Retired assets by disposal method (Donation, Scrap, Thrown Away) with counts, date, cost, and search.

### QR Labels (`qr-generator.php`) and QR Scanner (`qrscanner.php`)
* **Labels:** generate QR codes (a link containing the asset's 256-bit token) for individual labels and printable sticker sheets (save as PDF from the print dialog).
* **Scanner:** camera scan, or upload an image; the token is verified by `qr-validate.php` and the equipment record (`asset.php`) opens with details and maintenance history. Retired assets are not accepted.

---

## 5.8 Maintenance (`maintenance.php`)

* Filters: **All, Due soon (7 days), Overdue, Pulled out, Completed**, with counts.
* **Add schedule** (asset, type, due date), **Pull out for repair**, **Mark complete** with optional notes (up to 1,000 characters), **Delete**.
* Pulling out sets the asset to *Under Maintenance*; completing returns it to *Active* when no other record for the asset is still pulled out.
* Notifications go to Maintenance, EDP, and administrators when a schedule is created or an asset needs maintenance.
* Maintenance and EDP personnel have identical access.

---

## 5.9 Procurement (`procurement.php`, `procurement-search.php`, `procurement-quotes.php`, `procurement-quotation.php`)

* **Purchase requests table** (sortable, paginated): number, item, source/reason, estimated cost, status, actions.
* **New purchase request:** choose an inventory item (searchable) or enter a new one, quantity (1–1,000,000), **reason** (*Out of stock*, *Low stock*, *Replacement*), and an optional estimated **total** cost.
* **Approve / Reject** pending requests. Approval restocks inventory immediately; for a request created from a requisition shortage it moves that requisition forward, and rejection rejects the requisition. Requesters are notified.
* **Look for suppliers** (AI, see [04-algorithms-and-ai-integration.md](04-algorithms-and-ai-integration.md)): a progress panel runs the search and shows supplier cards (supplier, product, price, source link, availability) with Google citations and search suggestions.
* **Saved findings** are reused and listed in a sortable, searchable table. A live **estimated total** (average peso price × quantity) is displayed for requests without a selected offer.
* **Recorded offers:** previously recorded supplier offers remain selectable; selecting one sets the estimate (`unit price × quantity`) without approving the request. A selected offer can be printed as an **internal quotation** (not an official supplier quotation).

---

## 5.10 Gate passes (`gate-security.php`, `gate-pass.php`)

For **off-campus** requisitions only. One pass per requisition, issued after **all** items are handed over.

| Step | Who | Effect |
|---|---|---|
| Pass issued | System (on final delivery) | Security notified; requester can open and print the pass |
| **Scan pass** | Security | Camera, image, or PDF scan; or type the pass number |
| **Verify exit** | Security | Valid only inside the approved period (not before the start date, not after the end) → status *Out*; requester and custodians notified |
| **Verify return** | Security | Status *Returned*; requester and custodians notified |
| Return recorded by staff | Custodian/maintenance/EDP | The pass is marked returned automatically when the requisition is returned |

* A log of up to 100 recent passes is shown, with *Out* first.
* The printed pass is **slip-sized (5.5 × 8.5 in)** and contains a QR code, destination, requester, period, purpose, items with asset tags, and three signature lines (released, exit verified, return verified).
* Only security personnel and administrators can verify; custodians, maintenance and EDP personnel can view a pass; the requester can open their own.

---

## 5.11 Reports (`reports.php`) — custodian

* **Period:** *Monthly* or *School year* (June–May). Changing the period **refreshes automatically**.
* **Summary cards:** inventory records, units represented, acquired in period, records missing an acquisition date.
* **Charts (Chart.js):** a **pie** of the **most requested items** for the period (top 7 plus *Other items*), and a **bar** chart of **units acquired** by day (monthly) or by month (school year), each with informative labels.
* **Table:** every inventory record with asset tag, item, category, **date acquired**, current status, units, location, custodian.
* **Print:** *Print summary* generates a **separate, print-only summary** of the selected period (metrics, status breakdown, requested items, acquisition totals), not a screenshot of the page.
* Inventory status is **current**; the selected period filters acquisition totals and requisition counts only.

---

## 5.12 Notifications

* **In-app:** a bell with an unread count and the latest items, refreshed every 45 seconds, plus a full **Notifications** page (latest 200, *Mark all as read*). Opening a notification marks it read and goes to its target (links are restricted to `pages/…php` paths).
* **E-mail:** every notification is also e-mailed to the recipient's registered address when SMTP is configured. The message has the title, **creation date and time**, the recipient's name, the details, and a **View details in PMQTS** button (HTML and plain-text versions).
* **Who is notified** (examples): approvers when an item awaits their decision; the requester on approval, rejection, readiness, delivery, release, and return; custodians on new items to process and unassigned deliveries; assigned delivery personnel on job orders and new assignments; Security on gate passes; procurement on shortages; maintenance and EDP on maintenance work.

---

## 5.13 User accounts (`users.php`) — administrator

* List with inline editing of **full name, role, and active status**; **Add user** (name, username, e-mail, role, temporary password ≥ 12 characters); **Reset password**.
* Administrators cannot change their own role or deactivate themselves.
* **School hours:** set the opening and closing time that limits requisition periods (default 05:00–18:00).
* A **Roles** summary describes each role.

---

## 5.14 User-interface features common to all pages

| Feature | Detail |
|---|---|
| Responsive layout | Tables become stacked cards on tablets and phones; dialogs become full-screen sheets on phones |
| Sidebar | Shows only the pages the signed-in role may use; highlights the current page |
| Confirmation dialogs | Destructive or irreversible actions ask for confirmation |
| Flash messages | Success and error banners after every action |
| Unified form design | One consistent look for inputs, selects, input groups, validation focus ring, and dialog headers/footers |
| Table tools | Click-to-sort and pagination (10/25/50/100/All) on long tables |
| Printing | Job order, gate pass slip, QR stickers, quotation, and report summary print cleanly |
| Colour coding | Out-of-stock red, low-stock warning colour, status badges |
