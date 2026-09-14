<?php
require_once __DIR__.'/../config.php';
start_session();
require_admin();

$page = max(1,(int)($_GET['p'] ?? 1));
$pp   = 100; $off = ($page-1)*$pp;
$f_label  = $_GET['label'] ?? '';
$f_action = $_GET['action'] ?? '';

$where = ['1=1']; $params = [];
if ($f_label)  { $where[] = 'al.label_id = ?';   $params[] = strtoupper($f_label); }
if ($f_action) { $where[] = 'al.action   = ?';   $params[] = $f_action; }
$sql_where = implode(' AND ', $where);

$total = db()->prepare("SELECT COUNT(*) FROM audit_log al WHERE $sql_where");
$total->execute($params); $total = $total->fetchColumn();
$pages = max(1,ceil($total/$pp));

$logs = db()->prepare("
    SELECT al.*, u.name AS user_name
    FROM audit_log al JOIN users u ON u.id=al.user_id
    WHERE $sql_where
    ORDER BY al.timestamp DESC
    LIMIT $pp OFFSET $off
");
$logs->execute($params);
$logs = $logs->fetchAll();

$actions = db()->query("SELECT DISTINCT action FROM audit_log ORDER BY action")->fetchAll(PDO::FETCH_COLUMN);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Audit Log — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Audit Log
    <a href="/admin/export.php?type=audit" class="btn btn-outline btn-sm ml">Export CSV</a>
  </div>

  <form method="GET" class="filter-bar">
    <input type="text" name="label" placeholder="Label ID…"
           value="<?= htmlspecialchars($f_label) ?>" class="filter-input" style="max-width:120px">
    <select name="action" class="filter-select">
      <option value="">All Actions</option>
      <?php foreach ($actions as $a): ?>
      <option value="<?= htmlspecialchars($a) ?>" <?= $f_action===$a?'selected':'' ?>><?= htmlspecialchars($a) ?></option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="/admin/audit.php" class="btn btn-outline btn-sm">Clear</a>
    <span style="font-size:13px;color:#6B7280;margin-left:auto"><?= number_format($total) ?> events</span>
  </form>

  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr><th>Timestamp</th><th>User</th><th>Action</th><th>Label</th>
          <th>Field</th><th>Old Value</th><th>New Value</th><th>IP</th></tr>
    </thead>
    <tbody>
    <?php foreach ($logs as $l): ?>
    <tr>
      <td><?= $l['timestamp'] ?></td>
      <td><?= htmlspecialchars($l['user_name']) ?></td>
      <td><span class="badge <?= str_contains($l['action'],'EDIT')||str_contains($l['action'],'CORRECT') ? 'badge--orange' : (str_contains($l['action'],'VALIDATE')||str_contains($l['action'],'LOGIN')? 'badge--green' : '') ?>"><?= $l['action'] ?></span></td>
      <td><b><?= htmlspecialchars($l['label_id'] ?? '') ?></b></td>
      <td><?= htmlspecialchars($l['field_changed'] ?? '') ?></td>
      <td class="td-obs" style="color:#DC2626"><?= htmlspecialchars($l['old_value'] ?? '') ?></td>
      <td class="td-obs" style="color:#166534"><?= htmlspecialchars($l['new_value'] ?? '') ?></td>
      <td style="font-size:12px;color:#6B7280"><?= htmlspecialchars($l['ip_address'] ?? '') ?></td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$logs): ?><tr><td colspan="8" class="td-empty">No log entries.</td></tr><?php endif; ?>
    </tbody>
  </table>
  </div>
  <?php if ($pages > 1): ?>
  <div class="pagination">
    <?php for($i=1;$i<=$pages;$i++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['p'=>$i])) ?>"
       class="page-btn <?= $i===$page?'page-btn--active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>
</main>
</body>
</html>
