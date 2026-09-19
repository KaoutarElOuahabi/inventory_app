<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

$msg = $err = '';

function normalize_csv_text($value) {
    $value = trim((string)$value);
    $value = str_replace(["\r", "\n"], ' ', $value);
    $value = preg_replace('/\s+/', ' ', $value);
    return $value;
}

function detect_csv_delimiter($filePath) {
    $handle = fopen($filePath, 'r');
    if (!$handle) return ',';
    $sample = fgets($handle, 4096);
    fclose($handle);
    if ($sample === false) return ',';
    $countComma = substr_count($sample, ',');
    $countSemicolon = substr_count($sample, ';');
    return $countSemicolon > $countComma ? ';' : ',';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
  verify_csrf_request();
    $act = $_POST['act'] ?? '';

    if ($act === 'add') {
        $pn   = strtoupper(trim($_POST['part_number'] ?? ''));
        $desc = trim($_POST['description'] ?? '');
        $unit = strtoupper(trim($_POST['unit'] ?? 'PCS'));
        $dec  = isset($_POST['allow_decimal']) ? 1 : 0;
        if ($pn && $unit) {
            try {
                db()->prepare("INSERT INTO part_master (part_number,description,unit,allow_decimal) VALUES (?,?,?,?)")
                    ->execute([$pn,$desc,$unit,$dec]);
                $msg = "Part number $pn added.";
            } catch (\PDOException $e) { $err = 'Part number already exists.'; }
        } else { $err = 'PN and Unit are required.'; }
    }

    if ($act === 'toggle') {
        $id = (int)$_POST['pm_id'];
        $st = db()->prepare("SELECT active FROM part_master WHERE id=?");
        $st->execute([$id]); $pm = $st->fetch();
        if ($pm) {
            $new = $pm['active'] ? 0 : 1;
            db()->prepare("UPDATE part_master SET active=? WHERE id=?")->execute([$new,$id]);
            $msg = 'Status updated.';
        }
    }

    // CSV Import
    if ($act === 'import' && isset($_FILES['csv'])) {
      if ($_FILES['csv']['error'] !== UPLOAD_ERR_OK || $_FILES['csv']['size'] > 5 * 1024 * 1024) {
        $err = 'Upload failed or file is larger than 5 MB.';
      } elseif (strtolower(pathinfo($_FILES['csv']['name'], PATHINFO_EXTENSION)) !== 'csv') {
        $err = 'Only CSV files are accepted.';
      } else {
        $file = $_FILES['csv']['tmp_name'];
        $delimiter = detect_csv_delimiter($file);
        $f = fopen($file, 'r');
        if (!$f) {
          $err = 'Could not read the uploaded file.';
        } else {
          $header = fgetcsv($f, 0, $delimiter);
          $headerMap = [];
          if (is_array($header)) {
            foreach ($header as $i => $name) {
              $headerMap[$i] = strtolower(normalize_csv_text($name));
            }
          }

          $pnIndex = null; $descIndex = null; $unitIndex = null;
          foreach ($headerMap as $idx => $name) {
            if (in_array($name, ['part number', 'partnumber', 'pn', 'material', 'item', 'code'], true)) $pnIndex = $idx;
            if (in_array($name, ['description', 'descript', 'name'], true)) $descIndex = $idx;
            if (in_array($name, ['unit', 'uom', 'measure', 'qty unit'], true)) $unitIndex = $idx;
          }

          $replaceExisting = !empty($_POST['replace_existing']);
          if ($replaceExisting) {
            try {
              db()->beginTransaction();
              db()->exec('DELETE FROM audit_log WHERE inventory_record_id IS NOT NULL');
              db()->exec('DELETE FROM inventory_records');
              db()->exec('DELETE FROM part_master');
              db()->commit();

              db()->exec('ALTER TABLE part_master AUTO_INCREMENT = 1');
            } catch (\Exception $e) {
              if (db()->inTransaction()) {
                db()->rollBack();
              }
              throw $e;
            }
          }

          $cnt = 0; $skip = 0;
          while (($row = fgetcsv($f, 0, $delimiter)) !== false) {
            if (empty(array_filter($row, fn($v) => $v !== null && trim((string)$v) !== ''))) continue;

            if (count($row) === 1 && preg_match('/[;,]/', $row[0])) {
              $row = str_getcsv($row[0], $delimiter);
            }

            if ($pnIndex !== null && isset($row[$pnIndex])) {
              $pn = normalize_csv_text($row[$pnIndex]);
              $desc = $descIndex !== null && isset($row[$descIndex]) ? normalize_csv_text($row[$descIndex]) : '';
              $unit = $unitIndex !== null && isset($row[$unitIndex]) ? strtoupper(normalize_csv_text($row[$unitIndex])) : 'PCS';
            } else {
              [$pn, $desc, $unit] = array_pad($row, 3, '');
              $pn = strtoupper(normalize_csv_text($pn));
              $desc = normalize_csv_text($desc);
              $unit = strtoupper(normalize_csv_text($unit)) ?: 'PCS';
            }

            if (!$pn) continue;

            try {
              if (!$replaceExisting && $pnIndex === null) {
                db()->prepare("INSERT INTO part_master (part_number,description,unit)
                               VALUES (?,?,?)
                               ON DUPLICATE KEY UPDATE description=?,unit=?")
                  ->execute([$pn, $desc, $unit, $desc, $unit]);
              } else {
                db()->prepare("INSERT INTO part_master (part_number,description,unit)
                               VALUES (?,?,?)")
                  ->execute([$pn, $desc, $unit]);
              }
              $cnt++;
            } catch (\Exception $e) {
              $skip++;
            }
          }
          fclose($f);
          $msg = "$cnt parts imported, $skip skipped.";
        }
      }
    }
}

$q    = $_GET['q'] ?? '';
$page = max(1,(int)($_GET['p'] ?? 1));
$pp   = 50; $off = ($page-1)*$pp;
$like = "%$q%";
$total = db()->prepare("SELECT COUNT(*) FROM part_master WHERE part_number LIKE ? OR description LIKE ?");
$total->execute([$like,$like]);
$total = $total->fetchColumn();
$pages = max(1,ceil($total/$pp));
$parts = db()->prepare("SELECT * FROM part_master WHERE part_number LIKE ? OR description LIKE ?
                         ORDER BY part_number LIMIT $pp OFFSET $off");
$parts->execute([$like,$like]);
$parts = $parts->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Master Data — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>
<main class="admin-main">
  <div class="page-title">Part Number Master Data</div>
  <?php if ($msg): ?><div class="alert alert-success"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
  <?php if ($err): ?><div class="alert alert-error"><?= htmlspecialchars($err) ?></div><?php endif; ?>

  <div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:16px">
    <!-- Add PN -->
    <details class="collapsible" style="flex:1;min-width:260px">
      <summary class="collapsible-title">➕ Add Part Number</summary>
      <form method="POST" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="act" value="add">
        <div class="inline-form-fields" style="flex-direction:column;align-items:stretch">
          <input type="text" name="part_number" placeholder="Part Number *" class="form-input" required>
          <input type="text" name="description" placeholder="Description" class="form-input">
          <input type="text" name="unit" placeholder="Unit (PCS, KG, M…)" class="form-input" value="PCS" required>
          <label class="perm-check"><input type="checkbox" name="allow_decimal"> Allow decimals</label>
          <button type="submit" class="btn btn-primary">Add</button>
        </div>
      </form>
    </details>

    <!-- Import CSV -->
    <details class="collapsible" style="flex:1;min-width:260px">
      <summary class="collapsible-title">📁 Import from CSV</summary>
      <form method="POST" enctype="multipart/form-data" class="inline-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
        <input type="hidden" name="act" value="import">
        <p style="font-size:12px;color:#6B7280;margin-bottom:8px">
          Format: Part Number, Description, Unit (header optional). Use replace to clear current master data first.
        </p>
        <label class="perm-check" style="margin-bottom:10px;display:block">
          <input type="checkbox" name="replace_existing" value="1" checked>
          Replace existing master data before import
        </label>
        <input type="file" name="csv" accept=".csv" class="form-input" required>
        <button type="submit" class="btn btn-primary mt">Import</button>
      </form>
    </details>
  </div>

  <!-- Search & table -->
  <form class="filter-bar" id="master-filter-form" action="javascript:void(0)">
    <input type="text" name="q" placeholder="Search PN or description…"
           value="<?= htmlspecialchars($q) ?>" class="filter-input" aria-label="Search part numbers and descriptions">
    <button type="button" class="btn btn-primary btn-sm" id="master-search-btn">Search</button>
    <button type="button" class="btn btn-outline btn-sm" id="master-clear-btn">Clear</button>
    <span style="font-size:13px;color:#6B7280;margin-left:auto"><?= number_format($total) ?> parts</span>
  </form>

  <div class="table-wrap">
  <table class="data-table">
    <thead>
      <tr><th>Part Number</th><th>Description</th><th>Unit</th><th>Decimals</th><th>Status</th><th>Actions</th></tr>
    </thead>
    <tbody>
    <?php foreach ($parts as $p): ?>
    <tr class="<?= !$p['active']?'row-inactive':'' ?>">
      <td><b style="font-family:monospace"><?= htmlspecialchars($p['part_number']) ?></b></td>
      <td><?= htmlspecialchars($p['description'] ?? '') ?></td>
      <td><span class="unit-display" style="font-size:13px;padding:3px 10px"><?= htmlspecialchars($p['unit']) ?></span></td>
      <td><?= $p['allow_decimal'] ? 'Yes' : 'No' ?></td>
      <td><?= $p['active'] ? '<span class="badge badge--green">Active</span>' : '<span class="badge">Inactive</span>' ?></td>
      <td>
        <form method="POST" style="display:inline">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="act" value="toggle">
          <input type="hidden" name="pm_id" value="<?= $p['id'] ?>">
          <button class="btn btn-outline btn-xs"><?= $p['active'] ? 'Disable' : 'Enable' ?></button>
        </form>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if (!$parts): ?><tr><td colspan="6" class="td-empty">No parts found.</td></tr><?php endif; ?>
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
<script>
document.addEventListener('DOMContentLoaded', function () {
  const form = document.getElementById('master-filter-form');
  const input = form?.querySelector('input[name="q"]');
  const clearBtn = document.getElementById('master-clear-btn');
  const searchBtn = document.getElementById('master-search-btn');
  const rows = Array.from(document.querySelectorAll('tbody tr'));

  if (!form || !input || !rows.length) return;

  const filterRows = () => {
    const term = input.value.trim().toLowerCase();
    let visible = 0;

    rows.forEach((row) => {
      const text = row.textContent.toLowerCase();
      const match = !term || text.includes(term);
      row.style.display = match ? '' : 'none';
      if (match) visible++;
    });

    const countEl = form.querySelector('span');
    if (countEl) {
      countEl.textContent = `${visible} parts`;
    }
  };

  input.addEventListener('input', filterRows);
  searchBtn?.addEventListener('click', filterRows);
  clearBtn?.addEventListener('click', function () {
    input.value = '';
    filterRows();
    input.focus();
  });

  input.addEventListener('keydown', function (event) {
    if (event.key === 'Enter') {
      event.preventDefault();
      filterRows();
    }
  });

  filterRows();
});
</script>
</body>
</html>
