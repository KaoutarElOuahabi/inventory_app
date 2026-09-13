<?php
require_once __DIR__.'/../config.php';
start_session();
require_admin();

$type = $_GET['type'] ?? '';
$inventory_id = (int)($_GET['inventory_id'] ?? 0);
if (!$inventory_id) $inventory_id = (int)(db()->query("SELECT id FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();

if ($type === 'records') {
    $st = db()->prepare("
        SELECT ir.label_id, a.area_name, ir.part_number, pm.description,
               ir.quantity, ir.unit, ir.observation,
               ue.name AS entered_by, ir.entered_at,
               uc.name AS controller, ir.controlled_at,
               ir.status, ir.corrected_during_control
        FROM inventory_records ir
        JOIN areas a   ON a.id=ir.area_id
        JOIN users ue  ON ue.id=ir.entered_by
        LEFT JOIN users uc      ON uc.id=ir.controlled_by
        LEFT JOIN part_master pm ON pm.id=ir.part_master_id
        WHERE ir.inventory_id=?
        ORDER BY a.area_name, ir.label_id
      ");
      $st->execute([$inventory_id]);
      $rows = $st->fetchAll();

    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="inventory_'.date('Ymd_His').'.csv"');
    $f = fopen('php://output','w');
    fputcsv($f, ['Label ID','Area','Part Number','Description','Quantity','Unit',
                 'Observation','Entered By','Entered At','Controller','Controlled At',
                 'Status','Corrected']);
    foreach ($rows as $r)
        fputcsv($f, [$r['label_id'],$r['area_name'],$r['part_number'],$r['description'],
                     $r['quantity'],$r['unit'],$r['observation'],$r['entered_by'],
                     $r['entered_at'],$r['controller'],$r['controlled_at'],
                     $r['status'], $r['corrected_during_control']?'Yes':'No']);
    fclose($f); exit;
}

if ($type === 'audit') {
    $rows = db()->query("
        SELECT al.timestamp, u.name AS user, al.action,
               al.label_id, al.field_changed, al.old_value, al.new_value, al.ip_address
        FROM audit_log al
        JOIN users u ON u.id=al.user_id
        ORDER BY al.timestamp DESC
    ")->fetchAll();
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="audit_log_'.date('Ymd_His').'.csv"');
    $f = fopen('php://output','w');
    fputcsv($f,['Timestamp','User','Action','Label ID','Field','Old Value','New Value','IP']);
    foreach ($rows as $r)
        fputcsv($f,[$r['timestamp'],$r['user'],$r['action'],$r['label_id'],
                    $r['field_changed'],$r['old_value'],$r['new_value'],$r['ip_address']]);
    fclose($f); exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Export — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Export Data</div>
  <form method="GET" class="filter-bar"><label>Inventory</label><select name="inventory_id" class="filter-select" onchange="this.form.submit()">
    <?php foreach ($inventories as $i): ?><option value="<?= $i['id'] ?>" <?= $inventory_id===$i['id']?'selected':'' ?>><?= htmlspecialchars($i['name']) ?> (<?= $i['status'] ?>)</option><?php endforeach; ?>
  </select></form>
  <div class="export-grid">
    <div class="export-card">
      <div class="export-icon">📊</div>
      <div class="export-title">Inventory Records</div>
      <div class="export-desc">All entered and controlled records with details.</div>
      <a href="?type=records&inventory_id=<?= $inventory_id ?>" class="btn btn-primary">Download CSV</a>
    </div>
    <div class="export-card">
      <div class="export-icon">🔍</div>
      <div class="export-title">Audit Log</div>
      <div class="export-desc">Complete traceability of all changes and actions.</div>
      <a href="?type=audit" class="btn btn-primary">Download CSV</a>
    </div>
  </div>
</main>
</body>
</html>
