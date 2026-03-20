<?php
header('Content-Type: application/json');
require_once('db_local.php'); // Use local DB for audit_trail

$search = isset($_GET['search']) ? trim($_GET['search']) : '';
$module = isset($_GET['module']) ? trim($_GET['module']) : '';

$q = "SELECT * FROM audit_trail WHERE 1";
$params = [];
$types = '';

if ($search !== '') {
    $q .= " AND (user LIKE ? OR action LIKE ? OR module LIKE ? OR details LIKE ?)";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $params[] = "%$search%";
    $types .= 'ssss';
}
if ($module !== '') {
    $q .= " AND module = ?";
    $params[] = $module;
    $types .= 's';
}
$q .= " ORDER BY created_at DESC LIMIT 100";

$stmt = $local_db->prepare($q);
if ($types !== '') {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$res = $stmt->get_result();
$data = [];
while ($row = $res->fetch_assoc()) {
    $data[] = $row;
}
$stmt->close();

echo json_encode(['success' => true, 'data' => $data]);
