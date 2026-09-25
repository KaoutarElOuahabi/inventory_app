<?php
require_once __DIR__.'/config.php';
start_session();
$user = require_login();

// Get user permissions across all areas
$perms = [];
if ($user['role'] === 'admin') {
    $can_entry   = true;
    $can_control = true;
} else {
    $st = db()->prepare(
        "SELECT a.area_code, uap.can_data_entry, uap.can_control
         FROM user_area_permissions uap
         JOIN areas a ON a.id=uap.area_id
         WHERE uap.user_id=?"
    );
    $st->execute([$user['id']]);
    foreach ($st->fetchAll() as $r) $perms[$r['area_code']] = $r;
    $can_entry   = count(array_filter($perms, fn($p) => $p['can_data_entry'])) > 0;
    $can_control = count(array_filter($perms, fn($p) => $p['can_control'])) > 0;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/assets/inc/header.php'; ?>

<main class="home-main">
  <div class="home-period">
    <span class="home-period-label">INVENTORY</span>
    <span class="home-period-value"><?= INVENTORY_PERIOD ?></span>
  </div>

  <div class="home-grid">

    <?php if ($can_entry): ?>
    <a href="/entry/index.php" class="home-card home-card--entry">
      <div class="home-card-icon">✏️</div>
      <div class="home-card-title">DATA ENTRY</div>
      <div class="home-card-sub">Record inventory labels</div>
    </a>
    <?php endif; ?>

    <?php if ($can_control): ?>
    <a href="/control/index.php" class="home-card home-card--control">
      <div class="home-card-icon">✅</div>
      <div class="home-card-title">CONTROL</div>
      <div class="home-card-sub">Validate recorded labels</div>
    </a>
    <?php endif; ?>

    <?php if ($user['role'] === 'admin'): ?>
    <a href="/admin/live.php" class="home-card home-card--admin">
      <div class="home-card-icon">⏱️</div>
      <div class="home-card-title">LIVE</div>
      <div class="home-card-sub">Follow the count as it runs</div>
    </a>
    <a href="/admin/team.php" class="home-card home-card--admin">
      <div class="home-card-icon">⚖️</div>
      <div class="home-card-title">TEAM</div>
      <div class="home-card-sub">Who works where & balance areas</div>
    </a>
    <a href="/admin/dashboard.php" class="home-card home-card--admin">
      <div class="home-card-icon">📊</div>
      <div class="home-card-title">DASHBOARD</div>
      <div class="home-card-sub">Inventory progress & KPIs</div>
    </a>
    <a href="/admin/records.php" class="home-card home-card--admin">
      <div class="home-card-icon">📋</div>
      <div class="home-card-title">RECORDS</div>
      <div class="home-card-sub">All inventory records</div>
    </a>
    <a href="/admin/users.php" class="home-card home-card--admin">
      <div class="home-card-icon">👥</div>
      <div class="home-card-title">USERS</div>
      <div class="home-card-sub">Manage users & permissions</div>
    </a>
    <a href="/admin/master.php" class="home-card home-card--admin">
      <div class="home-card-icon">🔧</div>
      <div class="home-card-title">MASTER DATA</div>
      <div class="home-card-sub">Part numbers & units</div>
    </a>
    <a href="/admin/export.php" class="home-card home-card--admin">
      <div class="home-card-icon">📥</div>
      <div class="home-card-title">EXPORT</div>
      <div class="home-card-sub">Download results & audit log</div>
    </a>
    <a href="/admin/labels.php" class="home-card home-card--admin">
      <div class="home-card-icon">🏷️</div>
      <div class="home-card-title">LABEL RANGES</div>
      <div class="home-card-sub">Define and manage label IDs</div>
    </a>
    <a href="/admin/audit.php" class="home-card home-card--admin">
      <div class="home-card-icon">🔍</div>
      <div class="home-card-title">AUDIT LOG</div>
      <div class="home-card-sub">Full traceability history</div>
    </a>
    <?php endif; ?>

  </div>
</main>

<?php include __DIR__.'/assets/inc/footer.php'; ?>
</body>
</html>
