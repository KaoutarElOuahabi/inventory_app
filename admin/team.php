<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

// Area heatmap: one box per area, filled by the share of labels entered,
// with the number of people assigned. ?demo=1 shows made-up numbers.

$demo = isset($_GET['demo']);
$areas = db()->query("SELECT id, area_name FROM areas WHERE active=1 ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$inventory = db()->query("SELECT id FROM inventories ORDER BY status='active' DESC, id DESC LIMIT 1")->fetchColumn();

$boxes = [];
foreach ($areas as $aid => $name) $boxes[$aid] = ['name' => $name, 'total' => 0, 'entered' => 0, 'counters' => 0, 'controllers' => 0];

if ($demo) {
    $i = 0;
    foreach ($boxes as &$b) {
        $i++;
        $b['total'] = 150 + ($i * 37) % 200;
        $b['entered'] = (int)round($b['total'] * [0.12, 0.35, 0.58, 0.81, 1, 0.27, 0.66, 0.44, 0.93, 0.05, 0.72][($i - 1) % 11]);
        $b['counters'] = 2 + ($i * 3) % 5;
        $b['controllers'] = 1 + $i % 2;
    }
    unset($b);
} else {
    $st = db()->prepare("
        SELECT il.area_id, COUNT(il.id) AS total, COUNT(ir.id) AS entered
        FROM inventory_labels il
        LEFT JOIN inventory_records ir ON ir.inventory_id=il.inventory_id AND ir.label_id=il.label_id
        WHERE il.inventory_id=?
        GROUP BY il.area_id");
    $st->execute([(int)$inventory]);
    foreach ($st->fetchAll() as $r) {
        if (!isset($boxes[(int)$r['area_id']])) continue;
        $boxes[(int)$r['area_id']]['total'] = (int)$r['total'];
        $boxes[(int)$r['area_id']]['entered'] = (int)$r['entered'];
    }
    foreach (db()->query("
        SELECT p.area_id, SUM(p.can_data_entry=1) AS counters, SUM(p.can_control=1) AS controllers
        FROM user_area_permissions p JOIN users u ON u.id=p.user_id AND u.active=1
        GROUP BY p.area_id")->fetchAll() as $r) {
        if (!isset($boxes[(int)$r['area_id']])) continue;
        $boxes[(int)$r['area_id']]['counters'] = (int)$r['counters'];
        $boxes[(int)$r['area_id']]['controllers'] = (int)$r['controllers'];
    }
}

// Heat colour by progress: red (just started) → amber → green (done).
function heat(int $pct): string {
    if ($pct >= 100) return '#1A7B4E';
    if ($pct >= 75)  return '#65A30D';
    if ($pct >= 50)  return '#CA8A04';
    if ($pct >= 25)  return '#EA580C';
    return '#DC2626';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Areas — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="admin-main">
  <div class="page-title">Areas
    <span class="page-period"><?= INVENTORY_PERIOD ?></span>
    <?php if ($demo): ?>
      <a href="/admin/team.php" class="btn btn-secondary btn-sm">Back to real data</a>
    <?php else: ?>
      <a href="/admin/team.php?demo=1" class="btn btn-outline btn-sm">Preview with sample data</a>
    <?php endif; ?>
  </div>

  <?php if ($demo): ?>
  <div class="live-demo"><b>Demo — sample data only.</b> These numbers are made up to preview the page.</div>
  <?php endif; ?>

  <div class="heatmap">
  <?php foreach ($boxes as $b):
    $pct = $b['total'] ? (int)floor($b['entered'] * 100 / $b['total']) : 0;
    $people = $b['counters'] + $b['controllers'];
    $color = heat($pct);
  ?>
    <div class="heat-box" style="--fill:<?= $pct ?>%;--heat:<?= $color ?>">
      <div class="heat-fill"></div>
      <div class="heat-content">
        <div class="heat-name"><?= htmlspecialchars($b['name']) ?></div>
        <div class="heat-pct"><?= $b['total'] ? $pct.' %' : '—' ?></div>
        <div class="heat-users">👥 <b><?= $people ?></b> <?= $people === 1 ? 'user' : 'users' ?></div>
        <div class="heat-detail"><?= $b['counters'] ?> entry · <?= $b['controllers'] ?> control</div>
        <div class="heat-detail"><?= $b['total'] ? number_format($b['total'] - $b['entered'], 0, ',', ' ').' labels left' : 'no labels' ?></div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="heat-legend">
    <span><i style="background:#DC2626"></i>0–24 %</span>
    <span><i style="background:#EA580C"></i>25–49 %</span>
    <span><i style="background:#CA8A04"></i>50–74 %</span>
    <span><i style="background:#65A30D"></i>75–99 %</span>
    <span><i style="background:#1A7B4E"></i>Finished</span>
    <span class="section-subtitle">Box filled = labels entered · refreshes every 30 s</span>
  </div>
</main>

<?php include __DIR__.'/../assets/inc/footer.php'; ?>
<?php if (!$demo): ?><script>setTimeout(() => location.reload(), 30000);</script><?php endif; ?>
</body>
</html>
