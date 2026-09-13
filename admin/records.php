<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

$areas    = db()->query("SELECT * FROM areas WHERE active=1 ORDER BY area_name")->fetchAll();
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();
$f_inventory = (int)($_GET['inventory_id'] ?? 0);
if (!$f_inventory) $f_inventory = (int)(db()->query("SELECT id FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
$statuses = ['waiting_control','controlled','controlled_corrected'];

// Filters
$f_area   = $_GET['area']   ?? '';
$f_status = $_GET['status'] ?? '';
$f_search = $_GET['q']      ?? '';
$f_user   = $_GET['user']   ?? '';
$page     = max(1,(int)($_GET['p'] ?? 1));
$per_page = 50;
$offset   = ($page-1)*$per_page;

$where = ['1=1']; $params = [];
if ($f_inventory) { $where[] = 'ir.inventory_id=?'; $params[] = $f_inventory; }
if ($f_area)   { $where[] = 'ir.area_id=?';   $params[] = $f_area; }
if ($f_status) { $where[] = 'ir.status=?';    $params[] = $f_status; }
if ($f_search) { $where[] = '(ir.label_id LIKE ? OR ir.part_number LIKE ?)';
                 $params[] = "%$f_search%"; $params[] = "%$f_search%"; }
if ($f_user)   { $where[] = 'ir.entered_by=?'; $params[] = $f_user; }

$sql_where = implode(' AND ', $where);

$total_rows = db()->prepare("SELECT COUNT(*) FROM inventory_records ir WHERE $sql_where");
$total_rows->execute($params);
$total = $total_rows->fetchColumn();
$pages = max(1, ceil($total/$per_page));

$st = db()->prepare("
    SELECT ir.*,
           a.area_name,
           ue.name AS entered_by_name,
           uc.name AS controlled_by_name,
           pm.description AS pn_desc
    FROM inventory_records ir
    JOIN areas a ON a.id=ir.area_id
    JOIN users ue ON ue.id=ir.entered_by
    LEFT JOIN users uc ON uc.id=ir.controlled_by
    LEFT JOIN part_master pm ON pm.id=ir.part_master_id
    WHERE $sql_where
    ORDER BY ir.entered_at DESC
    LIMIT $per_page OFFSET $offset
");
$st->execute($params);
$records = $st->fetchAll();

$users_list = db()->query("SELECT id,name FROM users WHERE active=1 ORDER BY name")->fetchAll();

function status_badge(string $s): string {
    return match($s) {
        'waiting_control'       => '<span class="badge badge--orange">Waiting Control</span>',
        'controlled'            => '<span class="badge badge--green">Controlled</span>',
        'controlled_corrected'  => '<span class="badge badge--red">Corrected</span>',
        default                 => '<span class="badge">'.$s.'</span>'
    };
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Records — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Inventory Records
    <a href="/admin/labels.php" class="btn btn-outline btn-sm">Label Ranges</a>
    <a href="/admin/export.php" class="btn btn-outline btn-sm ml">Export</a>
  </div>

  <!-- Filters -->
  <form method="GET" class="filter-bar" id="records-filter">
    <select name="inventory_id" class="filter-select">
      <?php foreach ($inventories as $i): ?><option value="<?= $i['id'] ?>" <?= $f_inventory===$i['id']?'selected':'' ?>><?= htmlspecialchars($i['name']) ?></option><?php endforeach; ?>
    </select>
    <input type="text" name="q" placeholder="Label ID or PN…"
           value="<?= htmlspecialchars($f_search) ?>" class="filter-input">
    <select name="area" class="filter-select">
      <option value="">All Areas</option>
      <?php foreach ($areas as $a): ?>
      <option value="<?= $a['id'] ?>" <?= $f_area==$a['id']?'selected':'' ?>>
        <?= htmlspecialchars($a['area_name']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <select name="status" class="filter-select">
      <option value="">All Statuses</option>
      <option value="waiting_control" <?= $f_status==='waiting_control'?'selected':'' ?>>Waiting Control</option>
      <option value="controlled"      <?= $f_status==='controlled'?'selected':'' ?>>Controlled</option>
      <option value="controlled_corrected" <?= $f_status==='controlled_corrected'?'selected':'' ?>>Corrected</option>
    </select>
    <select name="user" class="filter-select">
      <option value="">All Users</option>
      <?php foreach ($users_list as $u): ?>
      <option value="<?= $u['id'] ?>" <?= $f_user==$u['id']?'selected':'' ?>>
        <?= htmlspecialchars($u['name']) ?>
      </option>
      <?php endforeach; ?>
    </select>
    <button type="submit" class="btn btn-primary btn-sm">Filter</button>
    <a href="/admin/records.php" class="btn btn-outline btn-sm">Clear</a>
  </form>

  <div class="records-count"><?= number_format($total) ?> records found</div>

  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr>
        <th>Label ID</th><th>Area</th><th>Part Number</th><th>Description</th>
        <th>Qty</th><th>Unit</th><th>Observation</th>
        <th>Entered By</th><th>Entered At</th>
        <th>Controller</th><th>Controlled At</th>
        <th>Status</th><th>Corrected</th><th>Actions</th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($records as $r): ?>
    <tr>
      <td><b><?= htmlspecialchars($r['label_id']) ?></b></td>
      <td><?= htmlspecialchars($r['area_name']) ?></td>
      <td><?= htmlspecialchars($r['part_number']) ?></td>
      <td class="td-desc"><?= htmlspecialchars($r['pn_desc'] ?? '') ?></td>
      <td><?= number_format((float)$r['quantity'],3) ?></td>
      <td><?= htmlspecialchars($r['unit']) ?></td>
      <td class="td-obs"><?= htmlspecialchars($r['observation'] ?? '') ?></td>
      <td><?= htmlspecialchars($r['entered_by_name']) ?></td>
      <td><?= $r['entered_at'] ?></td>
      <td><?= htmlspecialchars($r['controlled_by_name'] ?? '') ?></td>
      <td><?= $r['controlled_at'] ?? '' ?></td>
      <td><?= status_badge($r['status']) ?></td>
      <td><?= $r['corrected_during_control'] ? '<span class="txt-red">Yes</span>' : 'No' ?></td>
      <td>
        <a href="/admin/record_detail.php?id=<?= $r['id'] ?>"
           class="btn btn-outline btn-xs">Detail</a>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$records): ?>
    <tr><td colspan="14" class="td-empty">No records found.</td></tr>
    <?php endif; ?>
    </tbody>
  </table>
  </div>

  <!-- Pagination -->
  <?php if ($pages > 1): ?>
  <div class="pagination">
    <?php for ($i=1;$i<=$pages;$i++): ?>
    <a href="?<?= http_build_query(array_merge($_GET,['p'=>$i])) ?>"
       class="page-btn <?= $i===$page?'page-btn--active':'' ?>"><?= $i ?></a>
    <?php endfor; ?>
  </div>
  <?php endif; ?>

</main>
<script src="/assets/js/app.js"></script>
<script>
const recordsFilter = document.getElementById('records-filter');
recordsFilter.querySelectorAll('select').forEach(select => {
  select.addEventListener('change', () => recordsFilter.submit());
});
const recordsSearch = recordsFilter.querySelector('[name="q"]');
let searchTimer;
recordsSearch.addEventListener('input', () => {
  clearTimeout(searchTimer);
  searchTimer = setTimeout(() => recordsFilter.submit(), 350);
});
</script>
</body>
</html>
