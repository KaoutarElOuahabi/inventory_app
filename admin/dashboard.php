<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();
$inventory_id = (int)($_GET['inventory_id'] ?? 0);
if (!$inventory_id) $inventory_id = (int)(db()->query("SELECT id FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
$selected_inventory = null;
foreach ($inventories as $inventory) if ((int)$inventory['id'] === $inventory_id) $selected_inventory = $inventory;

// ── KPIs ─────────────────────────────────────────────────────────────────────
$count = function (string $sql, array $params = []) {
  $st = db()->prepare($sql); $st->execute($params); return $st->fetchColumn();
};
$total_labels = $count("SELECT COUNT(*) FROM inventory_labels WHERE inventory_id=?", [$inventory_id]);
$entered      = $count("SELECT COUNT(*) FROM inventory_records WHERE inventory_id=?", [$inventory_id]);
$controlled   = $count("SELECT COUNT(*) FROM inventory_records WHERE inventory_id=? AND controlled=1", [$inventory_id]);
$waiting      = $count("SELECT COUNT(*) FROM inventory_records WHERE inventory_id=? AND controlled=0", [$inventory_id]);
$corrected    = $count("SELECT COUNT(*) FROM inventory_records WHERE inventory_id=? AND corrected_during_control=1", [$inventory_id]);
$pct_entry    = $total_labels ? round($entered / $total_labels * 100) : 0;
$pct_ctrl     = $entered      ? round($controlled / $entered * 100)   : 0;

// ── Per-area breakdown ────────────────────────────────────────────────────────
$areas_st = db()->prepare("
    SELECT a.area_name,
           COUNT(il.id)                                      AS total,
           COUNT(ir.id)                                      AS entered,
           SUM(CASE WHEN ir.controlled=1 THEN 1 ELSE 0 END) AS controlled,
           SUM(CASE WHEN ir.corrected_during_control=1 THEN 1 ELSE 0 END) AS corrected
    FROM areas a
    LEFT JOIN inventory_labels il ON il.area_id = a.id AND il.inventory_id=?
    LEFT JOIN inventory_records ir ON ir.inventory_id=il.inventory_id AND ir.label_id = il.label_id
    WHERE a.active=1
    GROUP BY a.id, a.area_name
    ORDER BY a.area_name
  ");
  $areas_st->execute([$inventory_id]);
  $areas_data = $areas_st->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Dashboard — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="admin-main">
  <div class="page-title">Inventory Dashboard
    <span class="page-period"><?= htmlspecialchars($selected_inventory['name'] ?? INVENTORY_PERIOD) ?></span>
  </div>
  <form method="GET" class="filter-bar"><label>Inventory</label><select name="inventory_id" class="filter-select" onchange="this.form.submit()">
    <?php foreach ($inventories as $i): ?><option value="<?= $i['id'] ?>" <?= $inventory_id===$i['id']?'selected':'' ?>><?= htmlspecialchars($i['name']) ?> (<?= $i['status'] ?>)</option><?php endforeach; ?>
  </select></form>

  <!-- ── GLOBAL KPIs ─────────────────────────────────────────────────────── -->
  <div class="kpi-grid">
    <div class="kpi-card">
      <div class="kpi-value"><?= number_format($total_labels) ?></div>
      <div class="kpi-label">Total Labels</div>
    </div>
    <div class="kpi-card kpi-card--blue">
      <div class="kpi-value"><?= number_format($entered) ?></div>
      <div class="kpi-label">Entered</div>
      <div class="kpi-pct"><?= $pct_entry ?>%</div>
    </div>
    <div class="kpi-card kpi-card--green">
      <div class="kpi-value"><?= number_format($controlled) ?></div>
      <div class="kpi-label">Controlled</div>
      <div class="kpi-pct"><?= $pct_ctrl ?>%</div>
    </div>
    <div class="kpi-card kpi-card--orange">
      <div class="kpi-value"><?= number_format($waiting) ?></div>
      <div class="kpi-label">Waiting Control</div>
    </div>
    <div class="kpi-card kpi-card--red">
      <div class="kpi-value"><?= number_format($corrected) ?></div>
      <div class="kpi-label">Corrected</div>
    </div>
  </div>

  <!-- Global progress bars -->
  <div class="progress-section">
    <div class="progress-row">
      <span class="progress-lbl">Entry Progress</span>
      <div class="progress-bar-wrap">
        <div class="progress-bar progress-bar--blue" style="width:<?= $pct_entry ?>%"></div>
      </div>
      <span class="progress-val"><?= $pct_entry ?>%</span>
    </div>
    <div class="progress-row">
      <span class="progress-lbl">Control Progress</span>
      <div class="progress-bar-wrap">
        <div class="progress-bar progress-bar--green" style="width:<?= $pct_ctrl ?>%"></div>
      </div>
      <span class="progress-val"><?= $pct_ctrl ?>%</span>
    </div>
  </div>

  <!-- ── PER AREA ──────────────────────────────────────────────────────────── -->
  <div class="section-title">Progress by Area</div>
  <div class="area-grid">
  <?php foreach ($areas_data as $a):
    $pct_e = $a['total'] ? round($a['entered']    / $a['total']  * 100) : 0;
    $pct_c = $a['entered'] ? round($a['controlled'] / $a['entered'] * 100) : 0;
  ?>
  <div class="area-card">
    <div class="area-card-title"><?= htmlspecialchars($a['area_name']) ?></div>
    <div class="area-card-stats">
      <span>Total: <b><?= $a['total'] ?></b></span>
      <span>Entered: <b><?= $a['entered'] ?></b></span>
      <span>Controlled: <b><?= $a['controlled'] ?></b></span>
      <?php if ($a['corrected']): ?>
      <span class="txt-red">Corrected: <b><?= $a['corrected'] ?></b></span>
      <?php endif; ?>
    </div>
    <div class="progress-row">
      <span class="progress-lbl-sm">Entry</span>
      <div class="progress-bar-wrap">
        <div class="progress-bar progress-bar--blue" style="width:<?= $pct_e ?>%"></div>
      </div>
      <span class="progress-val-sm"><?= $pct_e ?>%</span>
    </div>
    <div class="progress-row">
      <span class="progress-lbl-sm">Control</span>
      <div class="progress-bar-wrap">
        <div class="progress-bar progress-bar--green" style="width:<?= $pct_c ?>%"></div>
      </div>
      <span class="progress-val-sm"><?= $pct_c ?>%</span>
    </div>
  </div>
  <?php endforeach; ?>
  </div>

  <!-- quick links -->
  <div class="dash-links">
    <a href="/admin/records.php"  class="btn btn-outline">View All Records</a>
    <a href="/admin/export.php"   class="btn btn-outline">Export Data</a>
    <a href="/admin/users.php"    class="btn btn-outline">Manage Users</a>
  </div>
</main>

<script src="/assets/js/app.js"></script>
<script>
  // Auto-refresh every 30s
  setTimeout(() => location.reload(), 30000);
</script>
</body>
</html>
