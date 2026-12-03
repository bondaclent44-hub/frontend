<?php
declare(strict_types=1);

/**
 * SmartAssist Standalone Frontend Configuration (Zero Database Required)
 */

date_default_timezone_set('Asia/Manila');

define('APP_NAME', 'SmartAssist');
define('STORE_NAME', 'Bayanihan Fresh Market');
define('CURRENCY_SYMBOL', '₱');
define('BROWSE_PAGE_SIZE', 12);
define('PRIVACY_RETENTION_HOURS', 24);

// Primary MySQL Connection (XAMPP 127.0.0.1:3306) with automatic SQLite fallback
define('DB_HOST', '127.0.0.1');
define('DB_PORT', 3306);
define('DB_NAME', 'smartassist_db');
define('DB_USER', 'root');
define('DB_PASS', '');
