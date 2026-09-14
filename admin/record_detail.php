<?php
require_once __DIR__.'/../config.php';
start_session();
require_admin();

$id = (int)($_GET['id'] ?? 0);
$st = db()->prepare("SELECT ir.*, a.area_name, ue.name AS entered_by_name,
    uc.name AS controlled_by_name, pm.description AS pn_desc
    FROM inventory_records ir
    JOIN areas a ON a.id=ir.area_id
    JOIN users ue ON ue.id=ir.entered_by
    LEFT JOIN users uc ON uc.id=ir.controlled_by
    LEFT JOIN part_master pm ON pm.id=ir.part_master_id
    WHERE ir.id=?");
$st->execute([$id]);
$record = $st->fetch();
if (!$record) { http_response_code(404); exit('Record not found.'); }

$audit_st = db()->prepare('SELECT al.*, u.name AS user_name FROM audit_log al JOIN users u ON u.id=al.user_id WHERE al.inventory_record_id=? OR (al.label_id=? AND al.inventory_record_id IS NULL) ORDER BY al.timestamp DESC');
$audit_st->execute([$record['id'], $record['label_id']]);
$events = $audit_st->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Record Detail - <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Record Detail <a href="/admin/records.php" class="btn btn-outline btn-sm">Back to Records</a></div>
  <div class="table-wrap">
    <table class="data-table">
      <tbody>
        <tr><th>Label</th><td><?= htmlspecialchars($record['label_id']) ?></td></tr>
        <tr><th>Area</th><td><?= htmlspecialchars($record['area_name']) ?></td></tr>
        <tr><th>Part Number</th><td><?= htmlspecialchars($record['part_number']) ?></td></tr>
        <tr><th>Description</th><td><?= htmlspecialchars($record['pn_desc'] ?? '') ?></td></tr>
        <tr><th>Quantity</th><td><?= number_format((float)$record['quantity'], 3, ',', '.') ?> <?= htmlspecialchars($record['unit']) ?></td></tr>
        <tr><th>Observation</th><td><?= nl2br(htmlspecialchars($record['observation'] ?? '')) ?></td></tr>
        <tr><th>Status</th><td><?= htmlspecialchars($record['status']) ?></td></tr>
        <tr><th>Entered By</th><td><?= htmlspecialchars($record['entered_by_name']) ?> at <?= htmlspecialchars($record['entered_at']) ?></td></tr>
        <tr><th>Controlled By</th><td><?= htmlspecialchars($record['controlled_by_name'] ?? '') ?> <?= htmlspecialchars($record['controlled_at'] ?? '') ?></td></tr>
      </tbody>
    </table>
  </div>
  <div class="section-title">Audit History</div>
  <div class="table-wrap">
    <table class="data-table">
      <thead><tr><th>Timestamp</th><th>User</th><th>Action</th><th>Field</th><th>Old Value</th><th>New Value</th></tr></thead>
      <tbody>
      <?php foreach ($events as $event): ?>
        <tr>
          <td><?= htmlspecialchars($event['timestamp']) ?></td>
          <td><?= htmlspecialchars($event['user_name']) ?></td>
          <td><?= htmlspecialchars($event['action']) ?></td>
          <td><?= htmlspecialchars($event['field_changed'] ?? '') ?></td>
          <td><?= htmlspecialchars($event['old_value'] ?? '') ?></td>
          <td><?= htmlspecialchars($event['new_value'] ?? '') ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$events): ?><tr><td colspan="6" class="td-empty">No audit events found.</td></tr><?php endif; ?>
      </tbody>
    </table>
  </div>
</main>
</body>
</html>
