<?php
require_once __DIR__.'/../config.php';
start_session();
require_admin();

$type = $_GET['type'] ?? '';

if ($type === 'records') {
    $rows = db()->query("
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
        ORDER BY a.area_name, ir.label_id
    ")->fetchAll();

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
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Export Data</div>
  <div class="export-grid">
    <div class="export-card">
      <div class="export-icon">📊</div>
      <div class="export-title">Inventory Records</div>
      <div class="export-desc">All entered and controlled records with details.</div>
      <a href="?type=records" class="btn btn-primary">Download CSV</a>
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
