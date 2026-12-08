# PMQTS Technical Documentation

**PMQTS — Preventive Management Quality Tracking System** is a web application for school property and asset management: inventory, requisitions and approvals, per-asset delivery, maintenance, procurement with AI-assisted supplier search, gate passes, reports, and notifications.

These documents describe the system **as built**. They are based on the source code, the database schema, and the automated test results in this repository.

| # | Document | What it covers |
|---|---|---|
| 1 | [System Architecture](01-system-architecture.md) | Architectural style, request lifecycle, tiers, access-control design, module responsibilities, workflow state machines, deployment |
| 2 | [Programming Languages and Frameworks](02-programming-languages-and-frameworks.md) | PHP, SQL, JavaScript, Bootstrap, Chart.js, QR libraries, tooling, and why no framework was used |
| 3 | [Database Structure](03-database-structure.md) | All 16 tables, columns, keys, relationships, reusable SQL rules, integrity, migrations |
| 4 | [Algorithms and AI Integration](04-algorithms-and-ai-integration.md) | Gemini supplier search (with Google Search grounding) and the allocation, delivery, return, notification, and reporting algorithms |
| 5 | [System Functionalities](05-system-functionalities.md) | Every screen and feature, role by role |
| 6 | [Security and Data Privacy](06-security-and-data-privacy.md) | Authentication, authorisation, CSRF, validation, data protection, privacy, gaps and recommendations |
| 7 | [Testing and Validation](07-testing-and-validation.md) | Automated tests, what each proves, how to run them, manual checks, and coverage gaps |
| 8 | [Technical Limitations](08-technical-limitations.md) | Architecture, data, business-logic, AI, e-mail, usability, scalability, and operations limits with remedies |
| 9 | [Actual Implementation](09-actual-implementation.md) | Environment, installation, what was built and how, a worked example, implementation status, and a developer maintenance guide |

## Suggested reading order

* **Understanding the system:** 1 → 5 → 9.
* **Developers taking over the code:** 1 → 2 → 3 → 4 → 9 → 7.
* **Reviewers, auditors, or administrators:** 6 → 8 → 7.

## Related files

* `database/README.md` — installation and upgrade steps for the database, plus feature notes for procurement, supplier search, and gate passes.
* `database/schema.sql` and `database/migrations/` — the schema source of truth.
* `tests/` — automated tests (run instructions are in document 7).

## Conventions used in these documents

* **Statuses** are shown in their stored form, for example `Ready for Fulfillment`.
* **Page names** are shown with their file path, for example `pages/requisitions.php`.
* **"Administrator"** always passes role checks unless a rule explicitly excludes it.
* Secrets (API keys, SMTP passwords) are never reproduced in the documentation.
