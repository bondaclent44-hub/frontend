# SmartAssist Implementation Plan (Agile Scrum)

**Project:** SmartAssist: Intelligent Accessibility Assistance and Product Retrieval System for Persons with Disabilities and Senior Citizens  
**Methodology:** Agile Scrum (2-Week Sprints, Iterative Delivery, Sprint Review & Retrospective)  
**Target Stack in Workspace:** PHP 8.5 (XAMPP), SQLite (`database/smartassist.sqlite` with PostgreSQL-compatible schema), HTML5 / CSS3 / Vanilla JS (WCAG 2.2-informed)

---

## 1. Product Backlog & Sprint Roadmap

### Sprint 1 — Foundation, Database & Accessible Customer Kiosk
**Sprint Goal:** Deliver a login-free, WCAG 2.2-informed kiosk interface backed by a structured SQLite database containing all 8 ERD tables and seed data.

- **User Stories:**
  - *As a customer with mobility or reach limitations*, I can browse products by category/floor/availability, view shelf locations, and adjust text size or high contrast without logging in.
  - *As a customer*, I can add available items to a basket, choose a ground-floor handover point, and receive a tracking code (`SA-XXXX`).
  - *As a developer*, I have a single SQLite database (`database/smartassist.sqlite`) initialized from `database/schema.sql` and seeded via `database/seed.php`.
- **Deliverables:**
  - `database/schema.sql` & `database/smartassist.sqlite` (`user_account`, `product_location`, `assistance_request`, `request_item`, `retrieval_batch`, `ml_prediction_anomaly`, `audit_log`, `report`)
  - `includes/db.php` & `includes/repositories.php` (PDO SQLite layer)
  - Kiosk pages (`index.php`, `browse.php`, `product.php`, `basket.php`, `checkout.php`, `confirmation.php`, `track.php`, `active-requests.php`, `help.php`, `how-to-use.php`, `privacy.php`)
- **Definition of Done:** All customer pages render cleanly, WCAG 2.2 contrast ($\ge 4.5:1$) and $\ge 44\times 44$ px touch targets are enforced, and `php -l` passes with zero errors.

---

### Sprint 2 — Rule-Based Validation & Random Forest Priority Engine
**Sprint Goal:** Protect queue integrity with deterministic validation rules and provide explainable, operational-only Random Forest priority recommendations.

- **User Stories:**
  - *As a store operator*, incoming kiosk requests are automatically checked for stock, quantity limits, duplicates, cooldowns, active-request caps, and rate throttling.
  - *As a customer whose request is rejected*, I see a plain-language explanation and an **Ask Staff for Help** button so I am never turned away.
  - *As a staff member*, each valid request receives an advisory priority (`High`, `Normal`, `Low`) based strictly on operational factors (no personal data) with clear contributing factors.
- **Deliverables:**
  - `includes/algorithms/ValidationEngine.php` (stock, max 10/item, max 20/request, 120s duplicate window, 30s cooldown, max 3 active/kiosk, 5/10min throttle)
  - `includes/algorithms/RandomForestPriority.php` (15-tree ensemble using `waiting_time_min`, `floor_number`, `item_count`, `estimated_retrieval_min`, `queue_length`, `staff_available` + $\ge 15$ min wait safety override)
  - `checkout.php` validation alert + **Ask Staff for Help** fallback
- **Definition of Done:** Validation rules block invalid submissions in testing, and Random Forest evaluation beats the majority-class baseline with `0` High-as-Low errors.

---

### Sprint 3 — Staff Dashboard, Rule-Based Batching & Assisted Requests
**Sprint Goal:** Equip store staff with a role-protected dashboard to manage the queue, override priorities, group compatible trips into batches, and submit requests on a customer's behalf.

- **User Stories:**
  - *As a staff member*, I can sign in (`login.php`), view the queue ordered by priority and wait time, update statuses (`Pending` → `Assigned` → `In Retrieval` → `En Route to Customer` → `Delivered` / `Cancelled` with reason), and override any ML priority.
  - *As a staff member*, I can accept rule-based batch suggestions that group requests sharing a floor and handover point into a single trip.
  - *As a staff member*, I can submit a staff-assisted request for customers who prefer human help.
- **Deliverables:**
  - `login.php`, `logout.php`, `staff.php`
  - `includes/algorithms/BatchingEngine.php` (floor + handover grouping, max 4 requests/batch)
  - `audit_log` recording for logins, status updates, priority overrides, and batch creation
- **Definition of Done:** Staff can complete the full request lifecycle and batching workflow end-to-end with all actions logged.

---

### Sprint 4 — Admin Reports, CSV Export, Model Evaluation & UI Polish
**Sprint Goal:** Give administrators operational visibility, catalog/location management, CSV exports, and model evaluation metrics, plus final UI/accessibility polish.

- **User Stories:**
  - *As an administrator*, I can filter operational metrics by date range, view requests by floor and staff workload, and export reports as CSV (`REPORT` table).
  - *As an administrator*, I can review Random Forest accuracy, macro F1, confusion matrix, and baseline comparison, and update product stock/locations.
  - *As any user*, all interactive controls meet $\ge 44$ px touch targets with clear `:focus-visible` indicators.
- **Deliverables:**
  - `admin.php` (KPIs, date filter, CSV export, RF evaluation panel, catalog/location editor, audit log viewer)
  - `assets/css/style.css` & `assets/css/accessibility.css` polish
- **Definition of Done:** CSV export downloads valid data, product edits persist to SQLite and log to `audit_log`, and all PHP files pass `php -l`.
