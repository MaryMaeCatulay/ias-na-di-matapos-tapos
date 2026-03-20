<?php
$c = include __DIR__ . '/db_config.php';
$m = new mysqli($c['host'], $c['user'], $c['pass'], $c['db']);
if ($m->connect_error) {
    echo 'connect error ' . $m->connect_error;
    exit(1);
}
$r = $m->query('SELECT COUNT(*) AS c FROM schedules');
$row = $r->fetch_assoc();
echo 'schedules=' . ($row['c'] ?? 'NULL');
