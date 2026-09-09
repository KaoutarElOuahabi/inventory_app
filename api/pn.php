<?php
require_once __DIR__.'/../config.php';
start_session();
require_login();

$q = trim($_GET['q'] ?? '');
if (strlen($q) < 2) json_ok([]);

$like = "%$q%";
$st = db()->prepare("
    SELECT id, part_number, description, unit, allow_decimal
    FROM part_master
    WHERE active=1 AND (part_number LIKE ? OR description LIKE ?)
    ORDER BY part_number
    LIMIT 20
");
$st->execute([$like, $like]);
json_ok($st->fetchAll());
