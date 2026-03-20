<?php
// Local database connection for audit_trail only
$local_db = new mysqli('127.0.0.1', 'root', '', 'class_schedule');
if ($local_db->connect_error) {
    $local_db = null;
    return;
}
// Create audit_trail table if not exists
$local_db->query("CREATE TABLE IF NOT EXISTS audit_trail (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user VARCHAR(100) NOT NULL,
    action VARCHAR(100) NOT NULL,
    module VARCHAR(100) NOT NULL,
    details TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
)");
