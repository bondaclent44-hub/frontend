-- SmartAssist MySQL Schema (smartassist_db on 127.0.0.1:3306)
-- Implements ERD entities D1-D7, D3A, plus lookup tables.

CREATE TABLE IF NOT EXISTS user_account (
    user_id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    email VARCHAR(100) UNIQUE,
    contact_number VARCHAR(20),
    role ENUM('Staff', 'Administrator') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS categories (
    id INT AUTO_INCREMENT PRIMARY KEY,
    slug VARCHAR(60) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS service_points (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    name VARCHAR(80) NOT NULL,
    floor_label VARCHAR(30) NOT NULL DEFAULT 'Ground Floor',
    description TEXT,
    sort_order INT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_statuses (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(25) NOT NULL UNIQUE,
    label VARCHAR(40) NOT NULL,
    badge_description VARCHAR(120) NOT NULL,
    stage_order INT NOT NULL,
    is_terminal TINYINT(1) NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS product_location (
    product_id INT AUTO_INCREMENT PRIMARY KEY,
    sku VARCHAR(40) NOT NULL UNIQUE,
    product_name VARCHAR(120) NOT NULL,
    category VARCHAR(80) NOT NULL,
    category_slug VARCHAR(60) NOT NULL,
    category_id INT UNSIGNED NULL,
    brand VARCHAR(60),
    description TEXT,
    price DECIMAL(10,2) NOT NULL,
    stock_quantity INT NOT NULL DEFAULT 0,
    low_stock_threshold INT NOT NULL DEFAULT 5,
    availability_status ENUM('Available', 'Low Stock', 'Out of Stock') NOT NULL,
    floor_number INT NOT NULL DEFAULT 1,
    floor_label VARCHAR(30) NOT NULL,
    section VARCHAR(50) NOT NULL,
    aisle VARCHAR(30),
    shelf_height VARCHAR(30),
    bin_location VARCHAR(30),
    location_note TEXT,
    image_path TEXT,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    INDEX idx_pl_floor (floor_number, section)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS retrieval_batch (
    batch_id INT AUTO_INCREMENT PRIMARY KEY,
    assigned_staff_id INT NULL,
    floor_number INT NOT NULL,
    section_summary VARCHAR(80),
    handover_location VARCHAR(80),
    batch_status ENUM('Created', 'In Progress', 'Completed') NOT NULL DEFAULT 'Created',
    total_requests INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    completed_at DATETIME NULL,
    CONSTRAINT fk_rb_staff FOREIGN KEY (assigned_staff_id) REFERENCES user_account(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS assistance_request (
    request_id INT AUTO_INCREMENT PRIMARY KEY,
    request_code VARCHAR(10) NOT NULL UNIQUE,
    idempotency_key VARCHAR(64) NULL UNIQUE,
    kiosk_id VARCHAR(64) NOT NULL,
    customer_name VARCHAR(60),
    customer_note VARCHAR(255),
    submitted_by_staff_id INT NULL,
    product_id INT NOT NULL,
    assigned_staff_id INT NULL,
    batch_id INT NULL,
    quantity INT NOT NULL DEFAULT 1,
    handover_location VARCHAR(80) NOT NULL,
    service_point_id INT UNSIGNED NOT NULL,
    status ENUM('Pending', 'Assigned', 'In Retrieval', 'En Route to Customer', 'Delivered', 'Cancelled') NOT NULL DEFAULT 'Pending',
    status_id TINYINT UNSIGNED NULL,
    validation_result ENUM('Valid', 'Rejected') NOT NULL DEFAULT 'Valid',
    cancellation_reason TEXT,
    submitted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    delivered_at DATETIME NULL,
    INDEX idx_ar_queue (status, submitted_at),
    INDEX idx_ar_kiosk_time (kiosk_id, submitted_at),
    INDEX idx_ar_batch (batch_id),
    CONSTRAINT fk_ar_sub_staff FOREIGN KEY (submitted_by_staff_id) REFERENCES user_account(user_id) ON DELETE SET NULL,
    CONSTRAINT fk_ar_prod FOREIGN KEY (product_id) REFERENCES product_location(product_id) ON DELETE RESTRICT,
    CONSTRAINT fk_ar_assign_staff FOREIGN KEY (assigned_staff_id) REFERENCES user_account(user_id) ON DELETE SET NULL,
    CONSTRAINT fk_ar_batch FOREIGN KEY (batch_id) REFERENCES retrieval_batch(batch_id) ON DELETE SET NULL,
    CONSTRAINT fk_ar_sp FOREIGN KEY (service_point_id) REFERENCES service_points(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS request_item (
    request_id INT NOT NULL,
    product_id INT NOT NULL,
    product_name_snapshot VARCHAR(120) NOT NULL,
    unit_price DECIMAL(10,2) NOT NULL,
    quantity INT NOT NULL,
    subtotal DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (request_id, product_id),
    INDEX idx_ri_prod (product_id),
    CONSTRAINT fk_ri_req FOREIGN KEY (request_id) REFERENCES assistance_request(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_ri_prod FOREIGN KEY (product_id) REFERENCES product_location(product_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS ml_prediction_anomaly (
    ml_record_id INT AUTO_INCREMENT PRIMARY KEY,
    request_id INT NOT NULL,
    reviewed_by INT NULL,
    model_version VARCHAR(30) NOT NULL DEFAULT 'rf-v1.0',
    priority_class ENUM('High', 'Normal', 'Low', 'Needs Review') NOT NULL,
    confidence_score DECIMAL(5,4),
    contributing_factors TEXT,
    anomaly_score DECIMAL(6,4),
    anomaly_flag ENUM('Normal', 'Potential Anomaly', 'High Anomaly') NOT NULL DEFAULT 'Normal',
    review_status ENUM('Not Required', 'Pending Review', 'Reviewed') NOT NULL DEFAULT 'Not Required',
    cluster_label VARCHAR(60),
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ml_req_latest (request_id, ml_record_id),
    CONSTRAINT fk_ml_req FOREIGN KEY (request_id) REFERENCES assistance_request(request_id) ON DELETE CASCADE,
    CONSTRAINT fk_ml_rev FOREIGN KEY (reviewed_by) REFERENCES user_account(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS audit_log (
    log_id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NULL,
    action VARCHAR(60) NOT NULL,
    entity_type VARCHAR(40),
    entity_id INT,
    details TEXT,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_al_created (created_at),
    CONSTRAINT fk_al_user FOREIGN KEY (user_id) REFERENCES user_account(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS report (
    report_id INT AUTO_INCREMENT PRIMARY KEY,
    generated_by INT NOT NULL,
    report_type VARCHAR(40) NOT NULL,
    date_from DATE NOT NULL,
    date_to DATE NOT NULL,
    export_format VARCHAR(10),
    report_data TEXT NOT NULL,
    generated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_rep_user FOREIGN KEY (generated_by) REFERENCES user_account(user_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS staff_help_call (
    help_id INT AUTO_INCREMENT PRIMARY KEY,
    help_code VARCHAR(12) NOT NULL UNIQUE,
    kiosk_id VARCHAR(64) NOT NULL,
    service_point_id INT UNSIGNED NOT NULL,
    topic VARCHAR(120) NOT NULL,
    customer_note VARCHAR(255),
    status VARCHAR(20) NOT NULL DEFAULT 'open',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_hc_sp FOREIGN KEY (service_point_id) REFERENCES service_points(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
