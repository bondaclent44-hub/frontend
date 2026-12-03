# SmartAssist — Intelligent Accessibility Assistance & Product Retrieval System

Web-based in-store assistance kiosk, staff retrieval queue, and administrator analytics portal designed for **Persons with Disabilities (PWDs)** and **Senior Citizens** in a multi-level commercial establishment.

---

## Project Progress: **100% Complete**

| Progress | Milestone | Completed Deliverables |
|---|---|---|
| **10%** | **Initial Layout** | Semantic HTML5 customer kiosk pages (`index.php`, `browse.php`, `product.php`, `basket.php`, `checkout.php`, `confirmation.php`, `track.php`, `active-requests.php`, `help.php`, `how-to-use.php`, `privacy.php`) and WCAG 2.2-informed base structure. |
| **20%** | **Component & Navigation Architecture** | Reusable PHP components (`head.php`, `topbar.php`, `bottom_nav.php`, `product_card.php`, `timeline.php`, `alerts.php`) and responsive CSS grid/card system (`style.css`). |
| **30%** | **Accessibility Foundations** | Large-text mode (`Text: Large/Normal`), WCAG AAA high-contrast mode (`Higher contrast: On/Off`), `>= 44x44` px touch targets, and `:focus-visible` keyboard navigation (`accessibility.css`). |
| **40%** | **Database Schema & ERD Design** | Complete 8-table thesis ERD (`user_account`, `product_location`, `assistance_request`, `request_item`, `retrieval_batch`, `ml_prediction_anomaly`, `audit_log`, `report`) plus lookup tables (`categories`, `service_points`, `request_statuses`, `staff_help_call`) with **16 Foreign Key constraints** (`schema_mysql.sql`, `schema.sql`). |
| **50%** | **Backend & Database Integration** | Dual-driver PDO layer (`includes/db.php`) connecting to **MySQL (`127.0.0.1:3306`, `smartassist_db`)** with automatic **SQLite (`database/smartassist.sqlite`)** fallback and automated seed script (`database/seed.php`). |
| **60%** | **Core Algorithms & Validation** | `ValidationEngine` (stock, quantity caps, duplicate detection, cooldown, active-request cap, throttling), `RandomForestPriority` (15-tree operational-only classifier + R11 wait-time safety guard + `ml/train_random_forest.py`), and `BatchingEngine` (floor + handover grouping). |
| **70%** | **Final UX / UI** | Dedicated **Staff Portal** (`login.php` → `staff.php`) and **Administrator Console** (`admin-login.php` → `admin.php`) with responsive sidebars, Analytics Overview landing page (**Priority Matrix**, **Floor × Priority Heatmap**, **Daily Volume & Peak Hours**, **Trending Products**, **Staff Workload**), **Okabe-Ito Colorblind-Safe Mode**, and **TalkBack-style Text-to-Speech** (tap once to hear with availability & peso normalization, tap twice to activate). |
| **80%** | **Role Management & Operations** | Admin Staff Account creation/activation, Catalog & `+ Add Stock` manager, Staff-Assisted request submission, real-time stock decrement/restore, and CSV operational report export. |
| **90%** | **Full Polished Backend** | Database-level **`idempotency_key` (`UNIQUE`)**, sliding-window **rate-limit throttling** (`api/basket.php`, `api/products.php`), **JS debouncing & throttling** (`app.js`), **$O(N)$ batch hydration** (eliminating N+1 queries), and **composite B-Tree indexes**. |
| **100%** | **Test Cases & Verification** | `php -l` syntax checks across all PHP files, live MySQL FK/index verification (0 orphaned rows), `ValidationEngine` & `BatchingEngine` functional tests, `RandomForestPriority` evaluation vs. majority-class baseline (`100%` vs `40%`, `0` High-as-Low errors), and full render verification across customer, staff, and admin routes. |

---

## Quick Start

### Recommended: **PhIDE (Web Dev IDE)**
Using **PhIDE** is recommended because it includes built-in database tools, **phpMyAdmin**, and **automatic ERD** visualization for `smartassist_db`:

1. **Open PhIDE** and open the `frontend` workspace.
2. **Hover over the Database icon** in the toolbar/sidebar.
3. Open **Settings** and confirm the MySQL connection (`127.0.0.1:3306`, user `root`, blank password).
4. Click **Start PWA** to launch the local web/database services.
5. Open **phpMyAdmin** from the Database menu to inspect `smartassist_db` — PhIDE also provides an **automatic ERD** view of all 12 tables and 16 Foreign Key relationships.

### Alternative: **XAMPP**
1. Place this folder in `c:\xampp\htdocs\frontend`.
2. Start **Apache** and **MySQL** (`127.0.0.1:3306`, user `root`, blank password) in the XAMPP Control Panel.
3. Database `smartassist_db` auto-initializes on first load (or run `php database/seed.php` to re-seed both MySQL and SQLite).

---

## Access URLs & Demo Accounts
- **Customer Kiosk:** `index.php` (no login required)
- **Staff Portal:** `login.php` → `marco` / `Staff@2026`
- **Administrator Console:** `admin-login.php` → `admin` / `Admin@2026`

---

## Key Documentation
- Implementation Roadmap (Agile Scrum): [PLAN.md](PLAN.md)
- MySQL Schema: [database/schema_mysql.sql](database/schema_mysql.sql)
- SQLite Schema: [database/schema.sql](database/schema.sql)
- Python Random Forest Trainer: [ml/train_random_forest.py](ml/train_random_forest.py)
