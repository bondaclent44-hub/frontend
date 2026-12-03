-- SmartAssist Database Schema (SQLite / PostgreSQL-aligned)
-- Implements ERD entities D1-D7, D3A, plus lookup tables for categories, service points, and help calls.

PRAGMA foreign_keys = ON;

-- D1: USER_ACCOUNT
CREATE TABLE IF NOT EXISTS user_account (
    user_id INTEGER PRIMARY KEY AUTOINCREMENT,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE,
    contact_number VARCHAR(20),
    role VARCHAR(15) NOT NULL CHECK (role IN ('Staff', 'Administrator')),
    is_active INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- Lookup: Categories
CREATE TABLE IF NOT EXISTS categories (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    slug VARCHAR(60) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    sort_order INTEGER NOT NULL DEFAULT 0
);

-- Lookup: Handover Service Points
CREATE TABLE IF NOT EXISTS service_points (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    floor_label VARCHAR(30) NOT NULL DEFAULT 'Ground Floor',
    description TEXT,
    sort_order INTEGER NOT NULL DEFAULT 0
);

-- Lookup: Request Statuses
CREATE TABLE IF NOT EXISTS request_statuses (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    code VARCHAR(25) NOT NULL UNIQUE,
    label VARCHAR(40) NOT NULL,
    badge_description VARCHAR(120) NOT NULL,
    stage_order INTEGER NOT NULL,
    is_terminal INTEGER NOT NULL DEFAULT 0
);

-- D2: PRODUCT_LOCATION
CREATE TABLE IF NOT EXISTS product_location (
    product_id INTEGER PRIMARY KEY AUTOINCREMENT,
    sku VARCHAR(40) NOT NULL UNIQUE,
    product_name VARCHAR(120) NOT NULL,
    category VARCHAR(80) NOT NULL,
    category_slug VARCHAR(60) NOT NULL,
    category_id INTEGER REFERENCES categories(id) ON DELETE SET NULL,
    brand VARCHAR(60),
    description TEXT,
    price DECIMAL(10,2) NOT NULL,
    stock_quantity INTEGER NOT NULL DEFAULT 0,
    low_stock_threshold INTEGER NOT NULL DEFAULT 5,
    availability_status VARCHAR(20) NOT NULL CHECK (availability_status IN ('Available', 'Low Stock', 'Out of Stock')),
    floor_number INTEGER NOT NULL DEFAULT 1,
    floor_label VARCHAR(30) NOT NULL,
    section VARCHAR(50) NOT NULL,
    aisle VARCHAR(30),
    shelf_height VARCHAR(30),
    bin_location VARCHAR(30),
    location_note TEXT,
    image_path TEXT,
    is_active INTEGER NOT NULL DEFAULT 1
);

-- D4: RETRIEVAL_BATCH
CREATE TABLE IF NOT EXISTS retrieval_batch (
    batch_id INTEGER PRIMARY KEY AUTOINCREMENT,
    assigned_staff_id INTEGER REFERENCES user_account(user_id) ON DELETE SET NULL,
    floor_number INTEGER NOT NULL,
    section_summary VARCHAR(80),
    handover_location VARCHAR(80),
    batch_status VARCHAR(20) NOT NULL DEFAULT 'Created' CHECK (batch_status IN ('Created', 'In Progress', 'Completed')),
    total_requests INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    completed_at TEXT
);

-- D3: ASSISTANCE_REQUEST
CREATE TABLE IF NOT EXISTS assistance_request (
    request_id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_code VARCHAR(10) NOT NULL UNIQUE,
    idempotency_key VARCHAR(64) UNIQUE,
    kiosk_id VARCHAR(64) NOT NULL,
    customer_name VARCHAR(60),
    customer_note VARCHAR(255),
    submitted_by_staff_id INTEGER REFERENCES user_account(user_id) ON DELETE SET NULL,
    product_id INTEGER NOT NULL REFERENCES product_location(product_id) ON DELETE RESTRICT,
    assigned_staff_id INTEGER REFERENCES user_account(user_id) ON DELETE SET NULL,
    batch_id INTEGER REFERENCES retrieval_batch(batch_id) ON DELETE SET NULL,
    quantity INTEGER NOT NULL DEFAULT 1,
    handover_location VARCHAR(80) NOT NULL,
    service_point_id INTEGER NOT NULL REFERENCES service_points(id) ON DELETE RESTRICT,
    status VARCHAR(25) NOT NULL DEFAULT 'Pending' CHECK (status IN ('Pending', 'Assigned', 'In Retrieval', 'En Route to Customer', 'Delivered', 'Cancelled')),
    status_id INTEGER REFERENCES request_statuses(id) ON DELETE RESTRICT,
    validation_result VARCHAR(20) NOT NULL DEFAULT 'Valid' CHECK (validation_result IN ('Valid', 'Rejected')),
    cancellation_reason TEXT,
    submitted_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime')),
    delivered_at TEXT
);

-- D3A: REQUEST_ITEM (Junction table for multi-item requests)
CREATE TABLE IF NOT EXISTS request_item (
    request_id INTEGER NOT NULL REFERENCES assistance_request(request_id) ON DELETE CASCADE,
    product_id INTEGER NOT NULL REFERENCES product_location(product_id) ON DELETE RESTRICT,
    product_name_snapshot VARCHAR(120) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INTEGER NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (request_id, product_id)
);

-- D5: ML_PREDICTION_ANOMALY
CREATE TABLE IF NOT EXISTS ml_prediction_anomaly (
    ml_record_id INTEGER PRIMARY KEY AUTOINCREMENT,
    request_id INTEGER NOT NULL REFERENCES assistance_request(request_id) ON DELETE CASCADE,
    reviewed_by INTEGER REFERENCES user_account(user_id) ON DELETE SET NULL,
    model_version VARCHAR(30) NOT NULL DEFAULT 'rf-v1.0',
    priority_class VARCHAR(20) NOT NULL CHECK (priority_class IN ('High', 'Normal', 'Low', 'Needs Review')),
    confidence_score DECIMAL(5,4),
    contributing_factors TEXT,
    anomaly_score DECIMAL(6,4),
    anomaly_flag VARCHAR(20) NOT NULL DEFAULT 'Normal' CHECK (anomaly_flag IN ('Normal', 'Potential Anomaly', 'High Anomaly')),
    review_status VARCHAR(20) NOT NULL DEFAULT 'Not Required' CHECK (review_status IN ('Not Required', 'Pending Review', 'Reviewed')),
    cluster_label VARCHAR(60),
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- D6: AUDIT_LOG
CREATE TABLE IF NOT EXISTS audit_log (
    log_id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER REFERENCES user_account(user_id) ON DELETE SET NULL,
    action VARCHAR(60) NOT NULL,
    entity_type VARCHAR(40),
    entity_id INTEGER,
    details TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- D7: REPORT
CREATE TABLE IF NOT EXISTS report (
    report_id INTEGER PRIMARY KEY AUTOINCREMENT,
    generated_by INTEGER NOT NULL REFERENCES user_account(user_id) ON DELETE CASCADE,
    report_type VARCHAR(40) NOT NULL,
    date_from TEXT NOT NULL,
    date_to TEXT NOT NULL,
    export_format VARCHAR(10),
    report_data TEXT NOT NULL,
    generated_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- Staff Help Calls (from help.php)
CREATE TABLE IF NOT EXISTS staff_help_call (
    help_id INTEGER PRIMARY KEY AUTOINCREMENT,
    help_code VARCHAR(12) NOT NULL UNIQUE,
    kiosk_id VARCHAR(64) NOT NULL,
    service_point_id INTEGER NOT NULL REFERENCES service_points(id) ON DELETE RESTRICT,
    topic VARCHAR(120) NOT NULL,
    customer_note VARCHAR(255),
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    created_at TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))
);

-- Indexes for queue, batching, and reporting performance
CREATE INDEX IF NOT EXISTS idx_request_queue ON assistance_request(status, submitted_at);
CREATE INDEX IF NOT EXISTS idx_request_kiosk ON assistance_request(kiosk_id, submitted_at);
CREATE INDEX IF NOT EXISTS idx_request_batch ON assistance_request(batch_id);
CREATE INDEX IF NOT EXISTS idx_product_floor ON product_location(is_active, floor_number, section);
CREATE INDEX IF NOT EXISTS idx_product_cat ON product_location(category_slug, availability_status);
CREATE INDEX IF NOT EXISTS idx_ml_request_latest ON ml_prediction_anomaly(request_id, ml_record_id);
CREATE INDEX IF NOT EXISTS idx_ri_prod ON request_item(product_id);
CREATE INDEX IF NOT EXISTS idx_audit_created ON audit_log(created_at);
