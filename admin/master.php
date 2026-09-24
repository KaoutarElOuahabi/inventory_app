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
        $unit = normalize_unit($_POST['unit'] ?? 'PCS');
        $dec  = isset($_POST['allow_decimal']) && !unit_is_piece($unit) ? 1 : 0;
        if ($pn && $unit) {
            try {
                db()->prepare("INSERT INTO part_master (part_number,description,unit,allow_decimal) VALUES (?,?,?,?)")
                    ->execute([$pn,$desc,$unit,$dec]);
                $msg = "Part number $pn added.";
            } catch (\PDOException $e) { $err = 'Part number already exists.'; }
        } else { $err = 'PN and Unit are required.'; }
    }

    if ($act === 'update_unit') {
        $id   = (int)($_POST['pm_id'] ?? 0);
        $unit = normalize_unit($_POST['unit'] ?? '');
        $dec  = isset($_POST['allow_decimal']) && !unit_is_piece($unit) ? 1 : 0;
        if ($id && $unit !== '') {
            db()->prepare("UPDATE part_master SET unit=?, allow_decimal=? WHERE id=?")->execute([$unit,$dec,$id]);
            $msg = 'Unit updated.';
        } else { $err = 'Unit is required.'; }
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

          $pnIndex = null; $descIndex = null; $unitIndex = null; $decIndex = null;
          foreach ($headerMap as $idx => $name) {
            $name = trim(preg_replace('/[\s_.\-\/]+/', ' ', str_replace("\u{FEFF}", '', $name)));
            if (in_array($name, ['part number', 'partnumber', 'part no', 'pn', 'material', 'material number', 'materialnummer', 'artikel', 'artikelnummer', 'item', 'code'], true)) $pnIndex = $idx;
            if (in_array($name, ['description', 'descript', 'name', 'material description', 'materialkurztext', 'kurztext', 'bezeichnung', 'text'], true)) $descIndex = $idx;
            if (in_array($name, ['unit', 'units', 'uom', 'measure', 'qty unit', 'unit of measure', 'base unit', 'base unit of measure', 'bun', 'bme', 'me', 'meins', 'einheit', 'mengeneinheit', 'basismengeneinheit'], true)) $unitIndex = $idx;
            if (in_array($name, ['decimals', 'decimal', 'allow decimal', 'allow decimals', 'dezimal'], true)) $decIndex = $idx;
          }
          if ($pnIndex !== null && $unitIndex === null) {
            $err = 'No Unit column found in the CSV header (expected e.g. "Unit", "UoM", "Base Unit of Measure", "ME", "Einheit"). Nothing was imported.';
            fclose($f);
          } elseif ($pnIndex === null) {
            rewind($f); // no recognised header: the first line is data
          }
        }
        if (!$err && $f) {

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

          $cnt = 0; $skip = 0; $noUnit = 0;
          while (($row = fgetcsv($f, 0, $delimiter)) !== false) {
            if (empty(array_filter($row, fn($v) => $v !== null && trim((string)$v) !== ''))) continue;

            if (count($row) === 1 && preg_match('/[;,]/', $row[0])) {
              $row = str_getcsv($row[0], $delimiter);
            }

            if ($pnIndex !== null && isset($row[$pnIndex])) {
              $pn = normalize_csv_text($row[$pnIndex]);
              $desc = $descIndex !== null && isset($row[$descIndex]) ? normalize_csv_text($row[$descIndex]) : '';
              $unit = normalize_unit(normalize_csv_text($row[$unitIndex] ?? ''));
              $decRaw = $decIndex !== null ? strtolower(normalize_csv_text($row[$decIndex] ?? '')) : '';
            } else {
              [$pn, $desc, $unit, $decRaw] = array_pad($row, 4, '');
              $pn = strtoupper(normalize_csv_text($pn));
              $desc = normalize_csv_text($desc);
              $unit = normalize_unit(normalize_csv_text($unit));
              $decRaw = strtolower(normalize_csv_text($decRaw));
            }

            if (!$pn) continue;
            if ($unit === '') { $skip++; $noUnit++; continue; }

            // Explicit decimals column wins; otherwise every non-piece unit accepts decimals.
            $dec = $decRaw !== ''
              ? (int)in_array($decRaw, ['1', 'y', 'yes', 'j', 'ja', 'true', 'x'], true)
              : (int)!unit_is_piece($unit);
            if (unit_is_piece($unit)) $dec = 0;

            try {
              db()->prepare("INSERT INTO part_master (part_number,description,unit,allow_decimal)
                             VALUES (?,?,?,?)
                             ON DUPLICATE KEY UPDATE description=VALUES(description),unit=VALUES(unit),allow_decimal=VALUES(allow_decimal)")
                ->execute([$pn, $desc, $unit, $dec]);
              $cnt++;
            } catch (\Exception $e) {
              $skip++;
            }
          }
          fclose($f);
          $msg = "$cnt parts imported, $skip skipped" . ($noUnit ? " ($noUnit without a unit)" : '') . '.';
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
          Format: Part Number, Description, Unit (optional 4th column: Decimals yes/no). The Unit column is required; ST/STK/EA are stored as PCS. PCS never allows decimals, other units (KG, M, L…) do unless the Decimals column says no.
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
  <form method="GET" class="filter-bar" id="master-filter-form">
    <input type="text" name="q" placeholder="Search PN or description…"
           value="<?= htmlspecialchars($q) ?>" class="filter-input" aria-label="Search part numbers and descriptions">
    <button type="submit" class="btn btn-primary btn-sm">Search</button>
    <a href="?q=" class="btn btn-outline btn-sm">Clear</a>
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
      <td colspan="2">
        <form method="POST" style="display:flex;gap:6px;align-items:center">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(csrf_token()) ?>">
          <input type="hidden" name="act" value="update_unit">
          <input type="hidden" name="pm_id" value="<?= $p['id'] ?>">
          <input type="text" name="unit" value="<?= htmlspecialchars($p['unit']) ?>" class="form-input" style="width:70px;padding:3px 6px" aria-label="Unit" required>
          <label class="perm-check" title="PCS never allows decimals"><input type="checkbox" name="allow_decimal" <?= $p['allow_decimal'] ? 'checked' : '' ?>> Dec.</label>
          <button class="btn btn-outline btn-xs">Save</button>
        </form>
      </td>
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
  if (!form || !input) return;

  let timer = null;

  const submitSearch = () => {
    clearTimeout(timer);
    timer = setTimeout(() => {
      form.submit();
    }, 500);
  };

  input.addEventListener('input', submitSearch);
  input.addEventListener('keydown', function (event) {
    if (event.key === 'Enter') {
      event.preventDefault();
      clearTimeout(timer);
      form.submit();
    }
  });
});
</script>
</body>
</html>
