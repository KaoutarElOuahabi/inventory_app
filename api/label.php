<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_login();

$method = $_SERVER['REQUEST_METHOD'];
$action = $_GET['action'] ?? '';

// ── GET /api/label.php?action=list ───────────────────────────────────────────
if ($method === 'GET' && $action === 'list') {
    $inventory_id = (int)($_GET['inventory_id'] ?? 0);
    $sql = "SELECT ir.*, a.area_name, u.name AS entered_by_name
            FROM inventory_records ir
            JOIN areas a ON a.id=ir.area_id
            JOIN users u ON u.id=ir.entered_by";
    $params = [];
    if ($user['role'] !== 'admin') {
        $sql .= " JOIN user_area_permissions uap
                  ON uap.area_id=ir.area_id AND uap.user_id=? AND uap.can_data_entry=1";
        $params[] = $user['id'];
    }
    $sql .= " WHERE ir.inventory_id=?";
    $params[] = $inventory_id;
    if ($user['role'] !== 'admin') {
        $sql .= " AND ir.entered_by=?";
        $params[] = $user['id'];
    }
    $sql .= " ORDER BY ir.updated_at DESC, ir.id DESC LIMIT 200";
    $st = db()->prepare($sql);
    $st->execute($params);
    json_ok($st->fetchAll());
}

// ── GET /api/label.php?action=check&id=A001 ──────────────────────────────────
if ($method === 'GET' && $action === 'check') {
    $inventory_id = (int)($_GET['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($_GET['id'] ?? ''));
    if (!$label_id || !$inventory_id) json_err('Inventory and Label ID are required');

    // Does the label exist in the pre-generated list?
    $st = db()->prepare(
        "SELECT il.*, a.area_code, a.area_name
         FROM inventory_labels il
            JOIN areas a ON a.id=il.area_id
            JOIN inventories i ON i.id=il.inventory_id AND i.status='active'
            WHERE il.inventory_id=? AND il.label_id=?"
    );
        $st->execute([$inventory_id, $label_id]);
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
            WHERE ir.inventory_id=? AND ir.label_id=?"
    );
        $st2->execute([$inventory_id, $label_id]);
    $record = $st2->fetch();

    json_ok([
        'label'    => $label,
        'record'   => $record,
        'is_new'   => !$record,
    ]);
}

// ── POST /api/label.php?action=submit ────────────────────────────────────────
if ($method === 'POST' && $action === 'submit') {
    verify_csrf_request();
    $d = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id  = strtoupper(trim($d['label_id'] ?? ''));
    $area_id   = (int)($d['area_id'] ?? 0);
    $pn_id     = ($d['part_master_id'] ?? null) ? (int)$d['part_master_id'] : null;
    $pn        = trim($d['part_number'] ?? '');
    $qty       = str_replace(',', '.', (string)($d['quantity'] ?? ''));
    $unit      = trim($d['unit'] ?? '');
    $obs       = trim($d['observation'] ?? '');

    if (!$inventory_id || !$label_id || !$area_id || !$pn || $qty === '' || !$unit)
        json_err('Missing required fields.');
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit));

    // Permission check
    if ($user['role'] !== 'admin' && !user_can($user['id'], $area_id, 'can_data_entry'))
        json_err('No permission for this area.', 403);

    $st = db()->prepare("SELECT id FROM inventory_labels WHERE inventory_id=? AND label_id=? AND area_id=?");
    $st->execute([$inventory_id, $label_id, $area_id]);
    if (!$st->fetch()) json_err('Label does not belong to this inventory and area.', 400);
    $st = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $st->execute([$inventory_id]);
    if (!$st->fetch()) json_err('This inventory is not active.', 409);

    $part = active_part($pn_id ?? 0, $pn, $unit);
    if (!$part) json_err('Invalid or inactive part number selection.', 422);
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit), 422);

    // Duplicate check
    $st = db()->prepare("SELECT id FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    if ($st->fetch()) json_err("Label $label_id already entered.", 409);

    // Insert
    $ins = db()->prepare("
        INSERT INTO inventory_records
        (inventory_id,label_id,area_id,part_master_id,part_number,quantity,unit,observation,entered_by,status)
        VALUES (?,?,?,?,?,?,?,?,?,'waiting_control')
    ");
    try {
        $ins->execute([$inventory_id,$label_id,$area_id,$pn_id,$pn,(float)$qty,$unit,$obs ?: null,$user['id']]);
    } catch (PDOException $e) {
        // Someone else entered the same label a moment ago (unique key on inventory + label).
        if (($e->errorInfo[1] ?? 0) === 1062) json_err("Label $label_id already entered.", 409);
        throw $e;
    }
    $rec_id = db()->lastInsertId();

    audit($user['id'], 'DATA_ENTRY', $rec_id, $label_id);

    json_ok(['record_id' => $rec_id], "Label $label_id successfully recorded.");
}

// ── POST /api/label.php?action=update ───────────────────────────────────────
if ($method === 'POST' && $action === 'update') {
    verify_csrf_request();
    $d         = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id  = strtoupper(trim($d['label_id'] ?? ''));
    $pn_id     = ($d['part_master_id'] ?? null) ? (int)$d['part_master_id'] : null;
    $pn        = trim($d['part_number'] ?? '');
    $qty       = str_replace(',', '.', (string)($d['quantity'] ?? ''));
    $unit      = trim($d['unit'] ?? '');
    $obs       = trim($d['observation'] ?? '');

    if (!$inventory_id || !$label_id || !$pn || $qty === '' || !$unit)
        json_err('Missing required fields.');
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit));

    $st = db()->prepare("SELECT * FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    $rec = $st->fetch();
    if (!$rec) json_err('Record not found.', 404);
    if ($rec['status'] !== 'waiting_control' || $rec['controlled'])
        json_err('This record is already controlled and cannot be edited here.', 409);
    $active = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $active->execute([$inventory_id]);
    if (!$active->fetch()) json_err('This inventory is not active.', 409);
    if ($user['role'] !== 'admin' && !user_can($user['id'], $rec['area_id'], 'can_data_entry'))
        json_err('No permission for this area.', 403);

    $part = active_part($pn_id ?? 0, $pn, $unit);
    if (!$part) json_err('Invalid or inactive part number selection.', 422);
    if (!valid_quantity_for_unit($qty, $unit)) json_err(quantity_error($unit), 422);

    $changes = [];
    if ($rec['part_number'] !== $pn) $changes[] = ['part_number', $rec['part_number'], $pn];
    if ((float)$rec['quantity'] !== (float)$qty) $changes[] = ['quantity', $rec['quantity'], $qty];
    if (($rec['unit'] ?? '') !== $unit) $changes[] = ['unit', $rec['unit'], $unit];
    if (($rec['observation'] ?? '') !== $obs) $changes[] = ['observation', $rec['observation'], $obs];

    db()->beginTransaction();
    try {
        // Lock the row and re-check: a controller may have validated it since we read it.
        $lock = db()->prepare("SELECT controlled FROM inventory_records WHERE id=? FOR UPDATE");
        $lock->execute([$rec['id']]);
        if ((int)$lock->fetchColumn() !== 0) {
            db()->rollBack();
            json_err('This record was just controlled and cannot be edited here.', 409);
        }
        db()->prepare("UPDATE inventory_records
                       SET part_master_id=?, part_number=?, quantity=?, unit=?, observation=?, updated_at=NOW()
                       WHERE id=?")
          ->execute([$pn_id, $pn, (float)$qty, $unit, $obs ?: null, $rec['id']]);
        foreach ($changes as [$field, $old, $new]) {
            audit($user['id'], 'DATA_ENTRY_EDIT', $rec['id'], $label_id, $field, (string)$old, (string)$new);
        }
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    json_ok(null, "Label $label_id updated successfully.");
}

// ── POST /api/label.php?action=delete ───────────────────────────────────────
if ($method === 'POST' && $action === 'delete') {
    verify_csrf_request();
    if ($user['role'] !== 'admin') {
        json_err('Only admins can delete entries.', 403);
    }
    $d = body();
    $inventory_id = (int)($d['inventory_id'] ?? 0);
    $label_id = strtoupper(trim($d['label_id'] ?? ''));
    if (!$inventory_id || !$label_id) json_err('Inventory and Label ID are required.');

    $st = db()->prepare("SELECT * FROM inventory_records WHERE inventory_id=? AND label_id=?");
    $st->execute([$inventory_id, $label_id]);
    $rec = $st->fetch();
    if (!$rec) json_err('Record not found.', 404);
    if ($rec['status'] !== 'waiting_control' || $rec['controlled'])
        json_err('This record is already controlled and cannot be deleted here.', 409);
    $active = db()->prepare("SELECT id FROM inventories WHERE id=? AND status='active'");
    $active->execute([$inventory_id]);
    if (!$active->fetch()) json_err('This inventory is not active.', 409);
    if ($user['role'] !== 'admin' && !user_can($user['id'], $rec['area_id'], 'can_data_entry'))
        json_err('No permission for this area.', 403);

    db()->beginTransaction();
    try {
        // Keep the audit trail while removing the record referenced by its FK.
        db()->prepare("UPDATE audit_log SET inventory_record_id=NULL WHERE inventory_record_id=?")
          ->execute([$rec['id']]);
        $del = db()->prepare("DELETE FROM inventory_records WHERE id=? AND controlled=0");
        $del->execute([$rec['id']]);
        if ($del->rowCount() !== 1) {
            db()->rollBack();
            json_err('This record was just controlled and cannot be deleted here.', 409);
        }
        audit($user['id'], 'DATA_ENTRY_DELETE', null, $label_id,
              null, $rec['part_number'].' / '.$rec['quantity'].' '.$rec['unit'], null);
        db()->commit();
    } catch (Throwable $e) {
        db()->rollBack();
        throw $e;
    }
    json_ok(null, "Label $label_id deleted successfully.");
}

json_err('Invalid request.');
