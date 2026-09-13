<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

$msg = $err = '';
$selected_inventory_id = (int)($_GET['inventory_id'] ?? $_POST['inventory_id'] ?? 0);
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();
if (!$selected_inventory_id) {
  $selected_inventory_id = (int)(db()->query("SELECT id FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetchColumn() ?: 0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $act = $_POST['act'] ?? '';

    if ($act === 'generate') {
      $inventory_id = (int)($_POST['inventory_id'] ?? 0);
        $area_id = (int)($_POST['area_id'] ?? 0);
        $prefix = strtoupper(trim($_POST['prefix'] ?? ''));
        $from = (int)($_POST['from'] ?? 0);
        $to = (int)($_POST['to'] ?? 0);
        $pad = (int)($_POST['pad'] ?? 3);

        $ist = db()->prepare("SELECT * FROM inventories WHERE id=?");
        $ist->execute([$inventory_id]);
        $inventory = $ist->fetch();
        if (!$inventory || $inventory['status'] === 'closed') {
          $err = 'Select a draft or active inventory.';
        } elseif (!$area_id || !$prefix || !$from || !$to || $from > $to) {
            $err = 'All fields are required and From must be less than To.';
        } else {
            $st = db()->prepare('SELECT * FROM areas WHERE id=?');
            $st->execute([$area_id]);
            $area = $st->fetch();
            if (!$area) {
                $err = 'Area not found.';
            } else {
                $ins = db()->prepare('INSERT IGNORE INTO inventory_labels (inventory_id, label_id, area_id) VALUES (?,?,?)');
                $cnt = 0;
                $skip = 0;
                db()->beginTransaction();
                for ($n = $from; $n <= $to; $n++) {
                    $label_id = $prefix . str_pad($n, $pad, '0', STR_PAD_LEFT);
                    $ins->execute([$inventory_id, $label_id, $area_id]);
                    if ($ins->rowCount()) {
                        $cnt++;
                    } else {
                        $skip++;
                    }
                }
                db()->commit();
                $msg = "$cnt labels generated for {$inventory['name']} / {$area['area_name']} ({$prefix}"
                     . str_pad($from, $pad, '0', STR_PAD_LEFT) . " -> {$prefix}"
                     . str_pad($to, $pad, '0', STR_PAD_LEFT) . ")."
                     . ($skip ? " $skip already existed, skipped." : '');
                audit($user['id'], 'LABELS_GENERATE', null, null, 'inventory', null, $inventory['name']." / ".$area['area_name']." $cnt labels");
            }
        }
    }

    if ($act === 'delete_area') {
      $inventory_id = (int)($_POST['inventory_id'] ?? 0);
        $area_id = (int)($_POST['area_id'] ?? 0);
      $used = db()->prepare('SELECT COUNT(*) FROM inventory_records WHERE inventory_id=? AND area_id=?');
      $used->execute([$inventory_id, $area_id]);
        if ($used->fetchColumn() > 0) {
            $err = 'Cannot delete - inventory records already exist for this area.';
        } else {
            $del = db()->prepare('DELETE FROM inventory_labels WHERE inventory_id=? AND area_id=?');
            $del->execute([$inventory_id, $area_id]);
            $msg = $del->rowCount() . ' labels deleted.';
        }
    }
}

$areas = db()->query('SELECT * FROM areas WHERE active=1 ORDER BY area_name')->fetchAll();
$summary_st = db()->prepare('
  SELECT il.area_id, a.area_name, COUNT(il.id) AS total,
           MIN(il.label_id) AS first_label, MAX(il.label_id) AS last_label,
           COUNT(ir.id) AS entered, SUM(ir.controlled) AS controlled
    FROM inventory_labels il
    JOIN areas a ON a.id = il.area_id
  LEFT JOIN inventory_records ir ON ir.inventory_id=il.inventory_id AND ir.label_id = il.label_id
  WHERE il.inventory_id=?
  GROUP BY il.area_id, a.area_name
  ORDER BY a.area_name
');
$summary_st->execute([$selected_inventory_id]);
$summary = $summary_st->fetchAll();
$total_labels = array_sum(array_column($summary, 'total'));
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Label Ranges - <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
<style>
.range-form { display:grid; grid-template-columns:1fr 100px 80px 80px 70px auto; gap:8px; align-items:end; }
.range-form label { font-size:11px; font-weight:700; color:#6B7280; text-transform:uppercase; display:block; margin-bottom:4px; }
.label-range { font-family:monospace; font-weight:700; font-size:13px; }
@media(max-width:700px) { .range-form { grid-template-columns:1fr 1fr; } }
</style>
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Label Ranges
    <span class="page-period"><?= number_format($total_labels) ?> total labels defined</span>
  </div>
  <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= htmlspecialchars($err) ?></div><?php endif; ?>
  <form method="GET" class="filter-bar"><label>Inventory</label><select name="inventory_id" class="filter-select" onchange="this.form.submit()">
    <?php foreach ($inventories as $i): ?><option value="<?= $i['id'] ?>" <?= $selected_inventory_id===$i['id']?'selected':'' ?>><?= htmlspecialchars($i['name']) ?> (<?= $i['status'] ?>)</option><?php endforeach; ?>
  </select></form>
  <div style="background:#fff;border:2px solid #1B2F6E;border-radius:8px;padding:20px;margin-bottom:24px">
    <div style="font-weight:700;color:#1B2F6E;margin-bottom:16px;font-size:15px">Generate Label Range</div>
    <form method="POST">
      <input type="hidden" name="act" value="generate">
      <input type="hidden" name="inventory_id" value="<?= $selected_inventory_id ?>">
      <div class="range-form">
        <div><label>Area</label><select name="area_id" class="form-input" required><option value="">Select area...</option><?php foreach ($areas as $a): ?><option value="<?= $a['id'] ?>"><?= htmlspecialchars($a['area_name']) ?></option><?php endforeach; ?></select></div>
        <div><label>Prefix</label><input type="text" name="prefix" class="form-input" placeholder="A" maxlength="5" required></div>
        <div><label>From #</label><input type="number" name="from" class="form-input" placeholder="1" min="1" required></div>
        <div><label>To #</label><input type="number" name="to" class="form-input" placeholder="800" min="1" required></div>
        <div><label>Digits</label><select name="pad" class="form-input"><option value="3">3 -> A001</option><option value="4">4 -> A0001</option><option value="2">2 -> A01</option></select></div>
        <div><button type="submit" class="btn btn-primary">Generate</button></div>
      </div>
      <div id="preview" style="margin-top:12px;font-size:13px;color:#6B7280;min-height:20px"></div>
    </form>
  </div>
  <?php if ($summary): ?>
  <div style="font-weight:700;margin-bottom:12px;font-size:15px">Current Label Ranges</div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Area</th><th>Total Labels</th><th>First</th><th>Last</th><th>Entered</th><th>Controlled</th><th>Remaining</th><th>Actions</th></tr></thead><tbody>
  <?php foreach ($summary as $s): $remaining = $s['total'] - $s['entered']; ?>
    <tr><td><b><?= htmlspecialchars($s['area_name']) ?></b></td><td><?= number_format($s['total']) ?></td><td><span class="label-range"><?= htmlspecialchars($s['first_label']) ?></span></td><td><span class="label-range"><?= htmlspecialchars($s['last_label']) ?></span></td><td><?= $s['entered'] ?></td><td><?= $s['controlled'] ?></td><td><?= $remaining ?></td><td><?php if ($s['entered'] == 0): ?><form method="POST" onsubmit="return confirm('Delete all labels for this area?')"><input type="hidden" name="act" value="delete_area"><input type="hidden" name="inventory_id" value="<?= $selected_inventory_id ?>"><input type="hidden" name="area_id" value="<?= $s['area_id'] ?>"><button class="btn btn-danger btn-xs">Delete</button></form><?php else: ?><span>Locked (has entries)</span><?php endif; ?></td></tr>
  <?php endforeach; ?>
    <tr style="background:#EEF2FF;font-weight:700"><td>TOTAL</td><td><?= number_format($total_labels) ?></td><td colspan="6"></td></tr>
  </tbody></table></div>
  <?php else: ?><div class="alert alert-warning">No labels defined yet. Use the form above to generate label ranges for each area.</div><?php endif; ?>
</main>
<script>
function updatePreview() {
  const prefix = (document.querySelector('[name=prefix]').value || '').toUpperCase();
  const from = parseInt(document.querySelector('[name=from]').value) || 0;
  const to = parseInt(document.querySelector('[name=to]').value) || 0;
  const pad = parseInt(document.querySelector('[name=pad]').value) || 3;
  if (!prefix || !from || !to) { document.getElementById('preview').textContent = ''; return; }
  document.getElementById('preview').textContent = 'Will generate ' + (to - from + 1).toLocaleString() + ' labels: ' + prefix + String(from).padStart(pad, '0') + ' -> ' + prefix + String(to).padStart(pad, '0');
}
document.querySelectorAll('[name=prefix],[name=from],[name=to],[name=pad]').forEach(el => el.addEventListener('input', updatePreview));
</script>
</body>
</html>
