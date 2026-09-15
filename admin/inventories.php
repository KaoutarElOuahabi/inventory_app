<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

$msg = $err = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_request();
    $act = $_POST['act'] ?? '';

    if ($act === 'create') {
        $name = trim($_POST['name'] ?? '');
        $type = in_array($_POST['inventory_type'] ?? '', ['physical', 'cycle_count'], true)
            ? $_POST['inventory_type'] : 'physical';
        $starts = trim($_POST['starts_at'] ?? '') ?: null;
        $ends = trim($_POST['ends_at'] ?? '') ?: null;
        if (!$name) {
            $err = 'Inventory name is required.';
        } else {
            db()->prepare("INSERT INTO inventories
                (name, inventory_type, status, starts_at, ends_at, created_by)
                VALUES (?, ?, 'draft', ?, ?, ?)")
                ->execute([$name, $type, $starts, $ends, $user['id']]);
            audit($user['id'], 'INVENTORY_CREATE', null, null, 'inventory', null, $name);
            $msg = "Inventory '$name' created. Generate its label ranges before activating it.";
        }
    }

    if ($act === 'activate') {
        $id = (int)($_POST['inventory_id'] ?? 0);
        $st = db()->prepare("SELECT * FROM inventories WHERE id=?");
        $st->execute([$id]);
        $inventory = $st->fetch();
        if (!$inventory || $inventory['status'] === 'closed') {
            $err = 'Inventory not found or already closed.';
        } else {
            db()->beginTransaction();
            db()->exec("UPDATE inventories SET status='draft' WHERE status='active'");
            db()->prepare("UPDATE inventories SET status='active' WHERE id=?")->execute([$id]);
            db()->commit();
            audit($user['id'], 'INVENTORY_ACTIVATE', null, null, 'inventory', null, $inventory['name']);
            $msg = "Inventory '{$inventory['name']}' is now active.";
        }
    }

    if ($act === 'close') {
        $id = (int)($_POST['inventory_id'] ?? 0);
        $st = db()->prepare("SELECT * FROM inventories WHERE id=? AND status='active'");
        $st->execute([$id]);
        $inventory = $st->fetch();
        if (!$inventory) {
            $err = 'Only the active inventory can be closed.';
        } else {
            db()->prepare("UPDATE inventories SET status='closed', closed_at=NOW(), ends_at=COALESCE(ends_at, CURDATE()) WHERE id=?")
                ->execute([$id]);
            audit($user['id'], 'INVENTORY_CLOSE', null, null, 'inventory', null, $inventory['name']);
            $msg = "Inventory '{$inventory['name']}' closed. Its history remains available.";
        }
    }
}

$inventories = db()->query("SELECT i.*, u.name AS created_by_name,
    (SELECT COUNT(*) FROM inventory_labels il WHERE il.inventory_id=i.id) AS labels_total,
    (SELECT COUNT(*) FROM inventory_records ir WHERE ir.inventory_id=i.id) AS records_total,
    (SELECT COUNT(*) FROM inventory_records ir WHERE ir.inventory_id=i.id AND ir.controlled=1) AS controlled_total
    FROM inventories i JOIN users u ON u.id=i.created_by ORDER BY i.id DESC")->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Inventories - <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="inventory-page-heading">
    <div>
      <div class="page-title">Inventories</div>
      <p class="inventory-page-subtitle">Create count cycles, assign labels, and keep every result in history.</p>
    </div>
    <a href="/admin/labels.php" class="btn btn-outline">Manage Labels</a>
  </div>
  <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= htmlspecialchars($err) ?></div><?php endif; ?>

  <details class="collapsible" open>
    <summary class="collapsible-title">Create New Inventory</summary>
    <form method="POST" class="inline-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
      <input type="hidden" name="act" value="create">
      <div class="inventory-create-grid">
        <label class="inventory-field inventory-field--name">Inventory name
          <input type="text" name="name" placeholder="e.g. October 2026 Cycle Count" class="form-input" required>
        </label>
        <label class="inventory-field">Type
          <select name="inventory_type" class="form-input">
          <option value="physical">Physical inventory</option>
          <option value="cycle_count">Cycle count</option>
          </select>
        </label>
        <label class="inventory-field">Start date
          <input type="date" name="starts_at" class="form-input">
        </label>
        <label class="inventory-field">End date
          <input type="date" name="ends_at" class="form-input">
        </label>
        <button type="submit" class="btn btn-primary">Create Inventory</button>
      </div>
    </form>
  </details>

  <div class="table-wrap mt">
  <table class="data-table inventory-table">
    <thead><tr><th>Name</th><th>Type</th><th>Status</th><th>Dates</th><th>Labels</th><th>Records</th><th>Controlled</th><th>Actions</th></tr></thead>
    <tbody>
    <?php foreach ($inventories as $i): ?>
      <tr>
        <td><b><?= htmlspecialchars($i['name']) ?></b><br><small>Created by <?= htmlspecialchars($i['created_by_name']) ?></small></td>
        <td><?= $i['inventory_type'] === 'cycle_count' ? 'Cycle count' : 'Physical' ?></td>
        <td><span class="badge <?= $i['status']==='active'?'badge--green':($i['status']==='closed'?'badge--gray':'badge--orange') ?>"><?= htmlspecialchars($i['status']) ?></span></td>
        <td><?= htmlspecialchars($i['starts_at'] ?? '-') ?><br><span class="inventory-date-to">to <?= htmlspecialchars($i['ends_at'] ?? '-') ?></span></td>
        <td><?= number_format($i['labels_total']) ?></td>
        <td><?= number_format($i['records_total']) ?></td>
        <td><?= number_format($i['controlled_total']) ?></td>
        <td class="td-actions">
          <a href="/admin/labels.php?inventory_id=<?= $i['id'] ?>" class="btn btn-outline btn-xs">Labels</a>
          <?php if ($i['status'] !== 'closed'): ?>
          <?php if ($i['status'] !== 'active'): ?><form method="POST"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>"><input type="hidden" name="act" value="activate"><input type="hidden" name="inventory_id" value="<?= $i['id'] ?>"><button class="btn btn-outline btn-xs">Activate</button></form><?php endif; ?>
          <?php if ($i['status'] === 'active'): ?><form method="POST" onsubmit="return confirm('Close this inventory? New entries will stop using it.')"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>"><input type="hidden" name="act" value="close"><input type="hidden" name="inventory_id" value="<?= $i['id'] ?>"><button class="btn btn-danger btn-xs">Close</button></form><?php endif; ?>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$inventories): ?><tr><td colspan="8" class="td-empty">No inventories created yet.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
</main>
</body>
</html>
