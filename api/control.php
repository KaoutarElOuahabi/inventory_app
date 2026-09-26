<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_login();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// ── GET /api/control.php?action=fetch&id=A001 ─────────────────────────────────
if ($method === 'GET' && $action === 'fetch') {
    $inventory_id = (int)($_GET['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($_GET['id'] ?? ''));
    if (!$label_id || !$inventory_id) json_err('Inventory and Label ID are required.');

    $st = db()->prepare("
        SELECT ir.*,
               a.area_code, a.area_name,
               ue.name  AS entered_by_name,
               uc.name  AS controlled_by_name,
               pm.description AS pn_desc
        FROM inventory_records ir
        JOIN areas a ON a.id = ir.area_id
        JOIN users ue ON ue.id = ir.entered_by
        LEFT JOIN users uc ON uc.id = ir.controlled_by
        LEFT JOIN part_master pm ON pm.id = ir.part_master_id
        WHERE ir.inventory_id = ? AND ir.label_id = ?
    ");
    $st->execute([$inventory_id, $label_id]);
    $record = $st->fetch();
    if (!$record) json_err("Label $label_id not found or not entered yet.", 404);

    // Permission check
    if ($user['role'] !== 'admin' && !user_can($user['id'], $record['area_id'], 'can_control'))
        json_err("No control permission for {$record['area_name']}.", 403);

    json_ok($record);
}

// ── POST /api/control.php?action=validate ─────────────────────────────────────
if ($method === 'POST' && $action === 'validate') {
    verify_csrf_request();
    $d = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($d['label_id'] ?? ''));
    if (!$label_id || !$inventory_id) json_err('Inventory and Label ID are required.');

    $st = db()->prepare("SELECT * FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    $rec = $st->fetch();
    if (!$rec) json_err('Record not found.', 404);
    if ($rec['controlled']) json_err('Already controlled.', 409);
    $active = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $active->execute([$inventory_id]);
    if (!$active->fetch()) json_err('This inventory is not active.', 409);

    // Permission
    if ($user['role'] !== 'admin' && !user_can($user['id'], $rec['area_id'], 'can_control'))
        json_err('No permission.', 403);

    // Validate without changes; controlled=0 so two controllers can't both validate it
    $upd = db()->prepare("
        UPDATE inventory_records
        SET controlled=1, controlled_by=?, controlled_at=NOW(),
            status='controlled', updated_at=NOW()
        WHERE inventory_id=? AND label_id=? AND controlled=0
    ");
    $upd->execute([$user['id'], $inventory_id, $label_id]);
    if ($upd->rowCount() !== 1) json_err('Already controlled by someone else.', 409);

    audit($user['id'], 'CONTROL_VALIDATE', $rec['id'], $label_id);
    json_ok(null, "Label $label_id successfully controlled.");
}

// ── POST /api/control.php?action=edit_validate ───────────────────────────────
if ($method === 'POST' && $action === 'edit_validate') {
    verify_csrf_request();
    $d        = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($d['label_id'] ?? ''));
    $pn_id    = ($d['part_master_id'] ?? null) ? (int)$d['part_master_id'] : null;
    $pn       = trim($d['part_number'] ?? '');
    $qty      = str_replace(',', '.', (string)($d['quantity'] ?? ''));
    $unit     = trim($d['unit'] ?? '');
    $obs      = trim($d['observation'] ?? '');

    if (!$inventory_id || !$label_id || !$pn || $qty === '' || !$unit)
        json_err('Missing fields.');
    if (!valid_quantity($qty, true)) json_err('Invalid quantity.');

    $st = db()->prepare("SELECT * FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    $rec = $st->fetch();
    if (!$rec) json_err('Record not found.', 404);
    if ($rec['controlled']) json_err('Already controlled.', 409);
    $active = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $active->execute([$inventory_id]);
    if (!$active->fetch()) json_err('This inventory is not active.', 409);

    if ($user['role'] !== 'admin' && !user_can($user['id'], $rec['area_id'], 'can_control'))
        json_err('No permission.', 403);

    $part = active_part($pn_id ?? 0, $pn, $unit);
    if (!$part) json_err('Invalid or inactive part number selection.', 422);
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit), 422);

    // Detect changes
    $changes = [];
    if ($rec['part_number'] !== $pn)                 $changes['PN']          = ['part_number', $rec['part_number'], $pn];
    if ((float)$rec['quantity'] !== (float)$qty)     $changes['Quantity']    = ['quantity', $rec['quantity'], $qty];
    if (($rec['observation'] ?? '') !== $obs)        $changes['Observation'] = ['observation', $rec['observation'], $obs];
    if (($rec['unit'] ?? '') !== $unit)              $changes['Unit']        = ['unit', $rec['unit'], $unit];

    $corrected = $changes ? 1 : 0;
    $status    = $corrected ? 'controlled_corrected' : 'controlled';

    db()->beginTransaction();
    try {
        // controlled=0 so two controllers can't both validate (and overwrite) the same label
        $upd = db()->prepare("
            UPDATE inventory_records
            SET part_master_id=?, part_number=?, quantity=?, unit=?, observation=?,
                controlled=1, controlled_by=?, controlled_at=NOW(),
                corrected_during_control=?, status=?, updated_at=NOW()
            WHERE inventory_id=? AND label_id=? AND controlled=0
        ");
        $upd->execute([$pn_id,$pn,(float)$qty,$unit,$obs ?: null,
                       $user['id'],$corrected,$status,$inventory_id,$label_id]);
        if ($upd->rowCount() !== 1) {
            db()->rollBack();
            json_err('Already controlled by someone else.', 409);
        }
        foreach ($changes as [$field, $old, $new]) {
            audit($user['id'], 'CONTROL_EDIT', $rec['id'], $label_id, $field, (string)$old, (string)$new);
        }
        audit($user['id'], 'CONTROL_VALIDATE', $rec['id'], $label_id);
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    $changes = array_keys($changes);
    $msg = $corrected
        ? "Label $label_id controlled with corrections (".implode(', ',$changes).")."
        : "Label $label_id successfully controlled.";
    json_ok(['corrected' => $corrected], $msg);
}

// ── POST /api/control.php?action=recorrect ───────────────────────────────────
// Fix a label that was already controlled with wrong values. It stays controlled;
// every changed field is kept in the audit log with its old and new value.
if ($method === 'POST' && $action === 'recorrect') {
    verify_csrf_request();
    $d        = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($d['label_id'] ?? ''));
    $seen_at  = (string)($d['updated_at'] ?? '');
    $pn_id    = ($d['part_master_id'] ?? null) ? (int)$d['part_master_id'] : null;
    $pn       = trim($d['part_number'] ?? '');
    $qty      = str_replace(',', '.', (string)($d['quantity'] ?? ''));
    $unit     = trim($d['unit'] ?? '');
    $obs      = trim($d['observation'] ?? '');

    if (!$inventory_id || !$label_id || !$seen_at || !$pn || $qty === '' || !$unit)
        json_err('Missing fields.');
    if (!valid_quantity($qty, true)) json_err('Invalid quantity.');

    $st = db()->prepare("SELECT * FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    $rec = $st->fetch();
    if (!$rec) json_err('Record not found.', 404);
    if (!$rec['controlled']) json_err('This label is not controlled yet. Use Edit / Validate.', 409);
    $active = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $active->execute([$inventory_id]);
    if (!$active->fetch()) json_err('This inventory is not active.', 409);

    if ($user['role'] !== 'admin' && !user_can($user['id'], $rec['area_id'], 'can_control'))
        json_err('No permission.', 403);

    $part = active_part($pn_id ?? 0, $pn, $unit);
    if (!$part) json_err('Invalid or inactive part number selection.', 422);
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit), 422);

    $changes = [];
    if ($rec['part_number'] !== $pn)                 $changes['PN']          = ['part_number', $rec['part_number'], $pn];
    if ((float)$rec['quantity'] !== (float)$qty)     $changes['Quantity']    = ['quantity', $rec['quantity'], $qty];
    if (($rec['observation'] ?? '') !== $obs)        $changes['Observation'] = ['observation', $rec['observation'], $obs];
    if (($rec['unit'] ?? '') !== $unit)              $changes['Unit']        = ['unit', $rec['unit'], $unit];
    if (!$changes) json_err('Nothing changed.');

    db()->beginTransaction();
    try {
        // updated_at must still be what the user saw, so two corrections can't overwrite each other
        $upd = db()->prepare("
            UPDATE inventory_records
            SET part_master_id=?, part_number=?, quantity=?, unit=?, observation=?,
                controlled_by=?, controlled_at=NOW(),
                corrected_during_control=1, status='controlled_corrected', updated_at=NOW()
            WHERE id=? AND controlled=1 AND updated_at=?
        ");
        $upd->execute([$pn_id,$pn,(float)$qty,$unit,$obs ?: null,
                       $user['id'],$rec['id'],$seen_at]);
        if ($upd->rowCount() !== 1) {
            db()->rollBack();
            json_err('This label was changed by someone else. Scan it again.', 409);
        }
        foreach ($changes as [$field, $old, $new]) {
            audit($user['id'], 'CONTROL_RECORRECT', $rec['id'], $label_id, $field, (string)$old, (string)$new);
        }
        db()->commit();
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        throw $e;
    }
    json_ok(null, "Label $label_id corrected (".implode(', ', array_keys($changes)).").");
}

json_err('Invalid request.');
