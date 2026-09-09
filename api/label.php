<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_login();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// ── GET /api/label.php?action=check&id=A001 ──────────────────────────────────
if ($method === 'GET' && $action === 'check') {
    $label_id = strtoupper(trim($_GET['id'] ?? ''));
    if (!$label_id) json_err('Label ID required');

    // Does the label exist in the pre-generated list?
    $st = db()->prepare(
        "SELECT il.*, a.area_code, a.area_name
         FROM inventory_labels il
         JOIN areas a ON a.id=il.area_id
         WHERE il.label_id=?"
    );
    $st->execute([$label_id]);
    $label = $st->fetch();
    if (!$label) json_err("Label $label_id is not in the inventory list.", 404);

    // Check user permission for this area
    if ($user['role'] !== 'admin' && !user_can($user['id'], $label['area_id'], 'can_data_entry')) {
        json_err("You don't have Data Entry permission for {$label['area_name']}.", 403);
    }

    // Already entered?
    $st2 = db()->prepare(
        "SELECT ir.*, u.name AS entered_by_name
         FROM inventory_records ir
         JOIN users u ON u.id=ir.entered_by
         WHERE ir.label_id=?"
    );
    $st2->execute([$label_id]);
    $record = $st2->fetch();

    json_ok([
        'label'    => $label,
        'record'   => $record,
        'is_new'   => !$record,
    ]);
}

// ── POST /api/label.php?action=submit ────────────────────────────────────────
if ($method === 'POST' && $action === 'submit') {
    $d = body();
    $label_id  = strtoupper(trim($d['label_id'] ?? ''));
    $area_id   = (int)($d['area_id'] ?? 0);
    $pn_id     = ($d['part_master_id'] ?? null) ? (int)$d['part_master_id'] : null;
    $pn        = trim($d['part_number'] ?? '');
    $qty       = $d['quantity'] ?? '';
    $unit      = trim($d['unit'] ?? '');
    $obs       = trim($d['observation'] ?? '');

    if (!$label_id || !$area_id || !$pn || $qty === '' || !$unit)
        json_err('Missing required fields.');
    if (!is_numeric($qty) || $qty < 0)
        json_err('Invalid quantity.');

    // Permission check
    if ($user['role'] !== 'admin' && !user_can($user['id'], $area_id, 'can_data_entry'))
        json_err('No permission for this area.', 403);

    // Duplicate check
    $st = db()->prepare("SELECT id FROM inventory_records WHERE label_id=?");
    $st->execute([$label_id]);
    if ($st->fetch()) json_err("Label $label_id already entered.", 409);

    // Insert
    $ins = db()->prepare("
        INSERT INTO inventory_records
        (label_id,area_id,part_master_id,part_number,quantity,unit,observation,entered_by,status)
        VALUES (?,?,?,?,?,?,?,?,'waiting_control')
    ");
    $ins->execute([$label_id,$area_id,$pn_id,$pn,(float)$qty,$unit,$obs ?: null,$user['id']]);
    $rec_id = db()->lastInsertId();

    audit($user['id'], 'DATA_ENTRY', $rec_id, $label_id);

    json_ok(['record_id' => $rec_id], "Label $label_id successfully recorded.");
}

json_err('Invalid request.');
