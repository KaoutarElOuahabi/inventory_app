<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_login();

if ($user['role'] === 'admin') {
    $areas = db()->query("SELECT * FROM areas WHERE active=1")->fetchAll();
} else {
    $st = db()->prepare(
        "SELECT a.* FROM areas a
         JOIN user_area_permissions uap ON uap.area_id=a.id
         WHERE uap.user_id=? AND uap.can_control=1 AND a.active=1"
    );
    $st->execute([$user['id']]);
    $areas = $st->fetchAll();
}
if (!$areas) { header('Location: /index.php?err=no_control_permission'); exit; }
$active_inventory = db()->query("SELECT * FROM inventories WHERE status='active' ORDER BY id DESC LIMIT 1")->fetch();
if (!$active_inventory) { header('Location: /index.php?err=no_active_inventory'); exit; }
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Control — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="control-main">

  <!-- SCAN -->
  <div class="scan-zone">
    <div class="entry-inventory">Inventory: <b><?= htmlspecialchars($active_inventory['name']) ?></b></div>
    <input type="hidden" id="inventory-id" value="<?= $active_inventory['id'] ?>">
    <div class="scan-zone-title">SCAN INVENTORY LABEL TO CONTROL</div>
    <div class="scan-row">
      <input type="text" id="ctrl-scan" class="scan-input"
             placeholder="Scan or type Label ID…"
             autocomplete="off" autofocus>
      <button id="ctrl-camera" class="btn-icon">📷</button>
    </div>
    <div id="ctrl-feedback" class="scan-feedback"></div>
  </div>

  <!-- RECORD DISPLAY -->
  <div id="ctrl-record" class="ctrl-record hidden">

    <div class="label-header">
      <div class="label-area-tag" id="c-area-tag">—</div>
      <div class="label-id-tag">
        <span class="label-id-prefix">LABEL</span>
        <span class="label-id-value" id="c-label-id">—</span>
      </div>
    </div>

    <div class="ctrl-fields">
      <div class="ctrl-field">
        <div class="ctrl-field-label">Part Number</div>
        <div class="ctrl-field-value" id="c-pn">—</div>
        <div class="ctrl-field-desc" id="c-pn-desc"></div>
      </div>
      <div class="ctrl-field ctrl-field--split">
        <div>
          <div class="ctrl-field-label">Quantity</div>
          <div class="ctrl-field-value ctrl-field-value--qty" id="c-qty">—</div>
        </div>
        <div>
          <div class="ctrl-field-label">Unit</div>
          <div class="unit-display unit-display--ctrl" id="c-unit">—</div>
        </div>
      </div>
      <div class="ctrl-field">
        <div class="ctrl-field-label">Observation</div>
        <div class="ctrl-field-value ctrl-field-value--obs" id="c-obs">—</div>
      </div>
      <div class="ctrl-field ctrl-meta">
        <div>
          <div class="ctrl-field-label">Data Entry By</div>
          <div class="ctrl-field-value ctrl-field-value--sm" id="c-enteredby">—</div>
          <div class="ctrl-field-value ctrl-field-value--sm" id="c-enteredat"></div>
        </div>
        <div>
          <div class="ctrl-field-label">Status</div>
          <div id="c-status-badge" class="status-badge">—</div>
        </div>
      </div>
    </div>

    <!-- ALREADY CONTROLLED WARNING -->
    <div id="ctrl-already-done" class="alert alert-warning hidden">
      This label has already been controlled.
      <span id="ctrl-already-info"></span>
      <button id="btn-recorrect" class="btn btn-secondary btn-full mt">✏️ CORRECT THIS CONTROL</button>
    </div>

    <!-- EDIT FORM (hidden by default) -->
    <div id="ctrl-edit-form" class="ctrl-edit-form hidden">
      <div class="edit-form-title" id="ctrl-edit-title">✏️ Edit Record Before Validating</div>
      <div class="form-section">
        <label class="form-label">Part Number</label>
        <div class="pn-search-wrap">
          <input type="text" id="e-pn-search" class="form-input" inputmode="numeric" pattern="[0-9]*" placeholder="Search PN…">
          <input type="hidden" id="e-pn-id">
          <input type="hidden" id="e-pn-number">
          <div id="e-pn-dropdown" class="pn-dropdown hidden"></div>
        </div>
        <div id="e-pn-selected" class="pn-selected hidden">
          <span id="e-pn-disp-num" class="pn-num"></span>
          <span id="e-pn-disp-desc" class="pn-desc"></span>
          <button type="button" id="e-btn-pn-clear" class="pn-clear">✕</button>
        </div>
      </div>
      <div class="form-section">
        <label class="form-label">Quantity</label>
         <input type="text" id="e-qty" class="form-input form-input--qty"
           inputmode="decimal" placeholder="0,0">
      </div>
      <div class="form-section">
        <label class="form-label">Unit</label>
        <div class="unit-display" id="e-unit">—</div>
        <input type="hidden" id="e-unit-val">
      </div>
      <div class="form-section">
        <label class="form-label">Observation</label>
        <textarea id="e-obs" class="form-input" rows="2"></textarea>
      </div>
      <div id="ctrl-edit-error" class="alert alert-error hidden"></div>
      <button id="btn-save-validate" class="btn btn-primary btn-full btn-lg">
        SAVE & VALIDATE
      </button>
    </div>

    <!-- ACTION BUTTONS -->
    <div id="ctrl-actions" class="ctrl-actions">
      <button id="btn-edit"     class="btn btn-secondary btn-lg">EDIT</button>
      <button id="btn-validate" class="btn btn-success   btn-lg">✅ VALIDATE</button>
    </div>

  </div>

  <!-- SUCCESS -->
  <div id="ctrl-success" class="success-flash hidden">
    <div class="success-flash-icon">✅</div>
    <div class="success-flash-msg" id="ctrl-success-msg"></div>
    <div class="success-flash-next">Ready for next label…</div>
  </div>

  <!-- NOT FOUND -->
  <div id="ctrl-not-found" class="alert alert-error hidden">
    Label not found. This label has not been entered yet.
  </div>

  <!-- CAMERA MODAL -->
  <div id="cam-modal" class="modal hidden">
    <div class="modal-box modal-box--cam">
      <div class="modal-title">Scan Barcode</div>
      <video id="cam-video" autoplay playsinline></video>
      <canvas id="cam-canvas" style="display:none"></canvas>
      <div id="cam-status" class="cam-status">Initializing…</div>
      <button id="cam-close" class="btn btn-secondary mt">Close</button>
    </div>
  </div>

</main>

<input type="hidden" id="ctrl-user-areas"
       value="<?= htmlspecialchars(json_encode(array_column($areas,'area_code'))) ?>">

<script src="/assets/js/app.js?v=<?= filemtime(__DIR__."/../assets/js/app.js") ?>"></script>
<script src="/assets/js/control.js?v=<?= filemtime(__DIR__."/../assets/js/control.js") ?>"></script>
</body>
</html>
