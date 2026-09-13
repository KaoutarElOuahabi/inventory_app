<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_login();

// Get areas where this user can do data entry
if ($user['role'] === 'admin') {
    $areas = db()->query("SELECT * FROM areas WHERE active=1 ORDER BY area_name")->fetchAll();
} else {
    $st = db()->prepare(
        "SELECT a.* FROM areas a
         JOIN user_area_permissions uap ON uap.area_id=a.id
         WHERE uap.user_id=? AND uap.can_data_entry=1 AND a.active=1
         ORDER BY a.area_name"
    );
    $st->execute([$user['id']]);
    $areas = $st->fetchAll();
}
if (!$areas) {
    header('Location: /index.php?err=no_entry_permission'); exit;
}
$inventories = db()->query("SELECT * FROM inventories WHERE status='active' ORDER BY id DESC")->fetchAll();
if (!$inventories) {
  header('Location: /index.php?err=no_active_inventory'); exit;
}
$active_inventory = $inventories[0];
$range_st = db()->prepare("SELECT a.area_name, COUNT(il.id) AS label_total,
  MIN(il.label_id) AS first_label, MAX(il.label_id) AS last_label
  FROM areas a
  LEFT JOIN inventory_labels il ON il.area_id=a.id AND il.inventory_id=?
  WHERE a.id IN (" . implode(',', array_fill(0, count($areas), '?')) . ")
  GROUP BY il.area_id, a.area_name ORDER BY a.area_name");
$range_st->execute(array_merge([$active_inventory['id']], array_column($areas, 'id')));
$area_ranges = $range_st->fetchAll();
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Data Entry — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="entry-main">

  <!-- ── TOP: SCAN ZONE ─────────────────────────────────────── -->
  <div class="scan-zone">
    <div class="entry-inventory">Inventory: <b><?= htmlspecialchars($active_inventory['name']) ?></b></div>
    <input type="hidden" id="inventory-id" value="<?= $active_inventory['id'] ?>">
    <div class="entry-permission-title">Your assigned areas</div>
    <div class="entry-area-list">
      <?php foreach ($area_ranges as $range): ?>
      <div class="entry-area-card">
        <strong><?= htmlspecialchars($range['area_name']) ?></strong>
        <span><?= number_format($range['label_total']) ?> labels</span>
        <?php if ((int)$range['label_total'] > 0): ?>
          <code><?= htmlspecialchars((string)$range['first_label']) ?> - <?= htmlspecialchars((string)$range['last_label']) ?></code>
        <?php else: ?>
          <code class="entry-area-empty">No labels generated yet</code>
        <?php endif; ?>
      </div>
      <?php endforeach; ?>
      <?php if (!$area_ranges): ?><div class="entry-area-empty">No label range has been created for your assigned areas yet.</div><?php endif; ?>
    </div>
    <div class="scan-zone-title">SCAN OR ENTER LABEL ID</div>
    <div class="scan-row">
      <input type="text" id="label-scan" class="scan-input"
             placeholder="Scan barcode or type A001…"
             autocomplete="off" autocorrect="off"
             inputmode="text" autofocus>
      <button id="btn-camera" class="btn-icon" title="Camera scan">📷</button>
    </div>
    <div id="scan-feedback" class="scan-feedback"></div>
  </div>

  <!-- ── LABEL FORM (hidden until scan) ─────────────────────── -->
  <div id="label-form" class="label-form hidden">

    <!-- Label header (mimics physical label) -->
    <div class="label-header">
      <div class="label-area-tag" id="lbl-area-tag">—</div>
      <div class="label-id-tag">
        <span class="label-id-prefix">LABEL</span>
        <span class="label-id-value" id="lbl-id-value">—</span>
      </div>
    </div>

    <form id="entry-form" autocomplete="off">
      <input type="hidden" id="f-label-id" name="label_id">
      <input type="hidden" id="f-area-id"  name="area_id">

      <!-- AREA (auto-filled, read-only) -->
      <div class="form-section">
        <label class="form-label">Area</label>
        <div class="form-display" id="f-area-display">—</div>
      </div>

      <!-- PART NUMBER -->
      <div class="form-section">
        <label class="form-label required">Part Number (PN)</label>
        <div class="pn-search-wrap">
          <input type="text" id="f-pn-search" class="form-input"
                 placeholder="Type PN or description…"
                 autocomplete="off">
          <input type="hidden" id="f-pn-id"     name="part_master_id">
          <input type="hidden" id="f-pn-number" name="part_number">
          <div id="pn-dropdown" class="pn-dropdown hidden"></div>
        </div>
        <div id="f-pn-selected" class="pn-selected hidden">
          <span id="f-pn-disp-num" class="pn-num"></span>
          <span id="f-pn-disp-desc" class="pn-desc"></span>
          <button type="button" id="btn-pn-clear" class="pn-clear">✕</button>
        </div>
      </div>

      <!-- UNIT (auto from PN) -->
      <div class="form-section">
        <label class="form-label">Unit</label>
        <div class="unit-display" id="f-unit-display">—</div>
        <input type="hidden" id="f-unit" name="unit">
      </div>

      <!-- QUANTITY -->
      <div class="form-section">
        <label class="form-label required">Quantity</label>
        <input type="number" id="f-qty" name="quantity"
               class="form-input form-input--qty"
               min="0" step="1" placeholder="0"
               inputmode="decimal">
      </div>

      <!-- OBSERVATION -->
      <div class="form-section">
        <label class="form-label">Observation <span class="optional">(optional)</span></label>
        <textarea id="f-obs" name="observation" class="form-input"
                  rows="2" placeholder="Leave blank if none"></textarea>
      </div>

      <div id="form-error" class="alert alert-error hidden"></div>

      <div class="form-actions">
        <button type="button" id="btn-cancel" class="btn btn-secondary">Cancel</button>
        <button type="submit" id="btn-submit" class="btn btn-primary btn-lg">
          SUBMIT ENTRY
        </button>
      </div>
    </form>
  </div>

  <!-- ── SUCCESS FLASH ──────────────────────────────────────── -->
  <div id="success-flash" class="success-flash hidden">
    <div class="success-flash-icon">✅</div>
    <div class="success-flash-msg" id="success-msg"></div>
    <div class="success-flash-next">Ready for next label…</div>
  </div>

  <section class="entry-records">
    <div class="entry-records-head">
      <div>
        <h2 class="section-title">Recent entries</h2>
        <p class="section-subtitle">Entries in your permitted areas. Controlled records are read-only here.</p>
      </div>
      <button type="button" id="btn-refresh-records" class="btn btn-outline">Refresh</button>
    </div>
    <div id="entry-records-status" class="scan-feedback">Loading entries…</div>
    <div class="table-wrap">
      <table class="data-table entry-records-table">
        <thead>
          <tr><th>Label</th><th>Area</th><th>Part Number</th><th>Quantity</th><th>Status</th><th>Actions</th></tr>
        </thead>
        <tbody id="entry-records-body"></tbody>
      </table>
    </div>
  </section>

  <!-- ── DUPLICATE WARNING MODAL ────────────────────────────── -->
  <div id="dup-modal" class="modal hidden">
    <div class="modal-box">
      <div class="modal-title warning">⚠️ Label Already Entered</div>
      <div id="dup-detail" class="dup-detail"></div>
      <div class="modal-actions">
        <button id="dup-cancel" class="btn btn-secondary">Cancel</button>
        <button id="dup-view"   class="btn btn-outline">Edit Record</button>
      </div>
    </div>
  </div>

  <!-- ── CAMERA SCAN MODAL ───────────────────────────────────── -->
  <div id="cam-modal" class="modal hidden">
    <div class="modal-box modal-box--cam">
      <div class="modal-title">Scan Barcode</div>
      <video id="cam-video" autoplay playsinline></video>
      <canvas id="cam-canvas" style="display:none"></canvas>
      <div id="cam-status" class="cam-status">Initializing camera…</div>
      <button id="cam-close" class="btn btn-secondary mt">Close Camera</button>
    </div>
  </div>

</main>

<script src="/assets/js/app.js"></script>
<script src="/assets/js/entry.js"></script>
</body>
</html>
