<?php
$cfg = include __DIR__ . '/db_config.php';
try {
    $pdo = new PDO("mysql:host={$cfg['host']};dbname={$cfg['db']};charset=utf8mb4", $cfg['user'], $cfg['pass']);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $stmt = $pdo->query('SELECT COUNT(*) AS c FROM schedules');
    $count = $stmt->fetchColumn();
    echo "schedules=" . ($count !== false ? $count : 'NULL');
} catch (Exception $e) {
    echo 'error: ' . $e->getMessage();
}
