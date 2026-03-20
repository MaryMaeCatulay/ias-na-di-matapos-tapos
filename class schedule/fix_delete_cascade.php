<?php
// Run this script once to ensure schedules uses ON DELETE CASCADE so you can delete sections in phpMyAdmin.
// Usage (CLI): php fix_delete_cascade.php
// Or open in browser: http://localhost/yourpath/fix_delete_cascade.php

error_reporting(E_ALL);
ini_set('display_errors', 1);

$cfg = require __DIR__ . '/db_config.php';
$conn = new mysqli($cfg['host'], $cfg['user'], $cfg['pass'], $cfg['db']);
if ($conn->connect_error) {
    die('DB Connection failed: ' . $conn->connect_error);
}
$conn->set_charset('utf8mb4');

// Find existing foreign key name for schedules.section_id
$res = $conn->query("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'schedules' AND COLUMN_NAME = 'section_id' AND REFERENCED_TABLE_NAME = 'sections' LIMIT 1", MYSQLI_STORE_RESULT);
$fkName = null;
if ($res) {
    $stmt = $conn->prepare("SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'schedules' AND COLUMN_NAME = 'section_id' AND REFERENCED_TABLE_NAME = 'sections' LIMIT 1");
    $stmt->bind_param('s', $cfg['db']);
    $stmt->execute();
    $r = $stmt->get_result();
    if ($r && $row = $r->fetch_assoc()) {
        $fkName = $row['CONSTRAINT_NAME'];
    }
    $stmt->close();
}

if (!$fkName) {
    echo "Could not find foreign key constraint for schedules.section_id.\n";
    exit(1);
}

echo "Found foreign key: $fkName\n";

// Drop existing FK
$dropSql = "ALTER TABLE schedules DROP FOREIGN KEY `$fkName`";
if (!$conn->query($dropSql)) {
    echo "Failed to drop foreign key: " . $conn->error . "\n";
    exit(1);
}

echo "Dropped foreign key $fkName\n";

// Add new FK with ON DELETE CASCADE
$addSql = "ALTER TABLE schedules ADD CONSTRAINT `$fkName` FOREIGN KEY (section_id) REFERENCES sections(section_id) ON DELETE CASCADE";
if (!$conn->query($addSql)) {
    echo "Failed to add cascading foreign key: " . $conn->error . "\n";
    exit(1);
}

echo "Foreign key updated to ON DELETE CASCADE. You can now delete sections in phpMyAdmin without FK errors.\n";

$conn->close();
