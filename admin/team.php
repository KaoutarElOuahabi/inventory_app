<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();

// Team per area: who is assigned where, how much is left per counter, and
// suggested moves to spread the remaining labels fairly across counters.

const IDLE_MINUTES = 15;

$areas_all = db()->query("SELECT id, area_name FROM areas WHERE active=1 ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);

// ── Handle moves / assignments (POST, then redirect) ─────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf_request();
    $act  = $_POST['act'] ?? '';
    $uid  = (int)($_POST['user_id'] ?? 0);
    $from = (int)($_POST['from_area'] ?? 0);
    $to   = (int)($_POST['to_area'] ?? 0);
    $kind = ($_POST['kind'] ?? '') === 'control' ? 'can_control' : 'can_data_entry';

    $st = db()->prepare("SELECT name FROM users WHERE id=? AND active=1 AND role='user'");
    $st->execute([$uid]);
    $uname = $st->fetchColumn();

    $set = function (int $area, string $col, int $value) use ($uid) {
        $other = $col === 'can_control' ? 'can_data_entry' : 'can_control';
        db()->prepare("INSERT INTO user_area_permissions (user_id, area_id, $col, $other) VALUES (?,?,?,0)
                       ON DUPLICATE KEY UPDATE $col=VALUES($col)")->execute([$uid, $area, $value]);
    };

    if (!$uname) {
        $_SESSION['team_flash'] = ['err', 'User not found or not active.'];
    } elseif ($act === 'move' && isset($areas_all[$from], $areas_all[$to]) && $from !== $to) {
        db()->beginTransaction();
        $set($from, $kind, 0);
        $set($to, $kind, 1);
        audit($user['id'], 'PERM_MOVE', null, null, $kind, $areas_all[$from], $areas_all[$to].' ('.$uname.')');
        db()->commit();
        $_SESSION['team_flash'] = ['ok', "$uname moved from {$areas_all[$from]} to {$areas_all[$to]}."];
    } elseif ($act === 'add' && isset($areas_all[$to])) {
        $set($to, $kind, 1);
        audit($user['id'], 'PERM_ADD', null, null, $kind, null, $areas_all[$to].' ('.$uname.')');
        $_SESSION['team_flash'] = ['ok', "$uname added to {$areas_all[$to]} as ".($kind === 'can_control' ? 'controller' : 'counter').'.'];
    } elseif ($act === 'remove' && isset($areas_all[$from])) {
        $set($from, $kind, 0);
        audit($user['id'], 'PERM_REMOVE', null, null, $kind, $areas_all[$from].' ('.$uname.')', null);
        $_SESSION['team_flash'] = ['ok', "$uname removed from {$areas_all[$from]}."];
    } else {
        $_SESSION['team_flash'] = ['err', 'Invalid request.'];
    }
    header('Location: /admin/team.php');
    exit;
}
$flash = $_SESSION['team_flash'] ?? null;
unset($_SESSION['team_flash']);

// ── Data ──────────────────────────────────────────────────────────────────────
$inventory = db()->query("SELECT id, name, status FROM inventories ORDER BY status='active' DESC, id DESC LIMIT 1")->fetch() ?: null;
$inv = $inventory ? (int)$inventory['id'] : 0;

$rows = function (string $sql, array $params = []) {
    $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll();
};

$areas = [];
foreach ($areas_all as $aid => $aname) {
    $areas[$aid] = ['id' => $aid, 'name' => $aname, 'total' => 0, 'entered' => 0, 'today' => 0,
                    'counters' => [], 'controllers' => []];
}
foreach ($rows("
    SELECT il.area_id, COUNT(il.id) AS total, COUNT(ir.id) AS entered,
           COALESCE(SUM(ir.entered_at >= CURDATE()), 0) AS today
    FROM inventory_labels il
    LEFT JOIN inventory_records ir ON ir.inventory_id=il.inventory_id AND ir.label_id=il.label_id
    WHERE il.inventory_id=?
    GROUP BY il.area_id", [$inv]) as $r) {
    if (!isset($areas[(int)$r['area_id']])) continue;
    $areas[(int)$r['area_id']]['total']   = (int)$r['total'];
    $areas[(int)$r['area_id']]['entered'] = (int)$r['entered'];
    $areas[(int)$r['area_id']]['today']   = (int)$r['today'];
}

// Per person and area: labels entered (total and today) and controlled today.
$work = [];
foreach ($rows("
    SELECT entered_by AS uid, area_id, COUNT(*) AS total, COALESCE(SUM(entered_at >= CURDATE()), 0) AS today
    FROM inventory_records WHERE inventory_id=? GROUP BY entered_by, area_id", [$inv]) as $r) {
    $work[(int)$r['uid']][(int)$r['area_id']] = ['total' => (int)$r['total'], 'today' => (int)$r['today']];
}
$controlled = [];
foreach ($rows("
    SELECT controlled_by AS uid, area_id, COALESCE(SUM(controlled_at >= CURDATE()), 0) AS today, COUNT(*) AS total
    FROM inventory_records WHERE inventory_id=? AND controlled=1 GROUP BY controlled_by, area_id", [$inv]) as $r) {
    $controlled[(int)$r['uid']][(int)$r['area_id']] = ['total' => (int)$r['total'], 'today' => (int)$r['today']];
}
$idle = [];
foreach ($rows("
    SELECT uid, TIMESTAMPDIFF(MINUTE, MAX(t), NOW()) AS idle FROM (
      SELECT entered_by AS uid, entered_at AS t FROM inventory_records WHERE inventory_id=?
      UNION ALL
      SELECT controlled_by, controlled_at FROM inventory_records WHERE inventory_id=? AND controlled=1
    ) x GROUP BY uid", [$inv, $inv]) as $r) {
    $idle[(int)$r['uid']] = (int)$r['idle'];
}

$people = $rows("SELECT id, name, login FROM users WHERE active=1 AND role='user' ORDER BY name");
$names = array_column($people, 'name', 'id');
$entry_areas = [];   // uid => [area ids with entry]
$assigned = [];
foreach ($rows("
    SELECT p.user_id, p.area_id, p.can_data_entry, p.can_control
    FROM user_area_permissions p JOIN users u ON u.id=p.user_id
    WHERE u.active=1 AND u.role='user' AND (p.can_data_entry=1 OR p.can_control=1)") as $p) {
    $uid = (int)$p['user_id']; $aid = (int)$p['area_id'];
    if (!isset($areas[$aid])) continue;
    $assigned[$uid] = true;
    $state = !isset($idle[$uid]) ? 'not_started' : ($idle[$uid] >= IDLE_MINUTES ? 'idle' : 'active');
    $person = ['id' => $uid, 'name' => $names[$uid] ?? '?', 'state' => $state, 'idle' => $idle[$uid] ?? null];
    if ($p['can_data_entry']) {
        $entry_areas[$uid][] = $aid;
        $areas[$aid]['counters'][] = $person + ['today' => $work[$uid][$aid]['today'] ?? 0, 'total' => $work[$uid][$aid]['total'] ?? 0];
    }
    if ($p['can_control']) {
        $areas[$aid]['controllers'][] = $person + ['today' => $controlled[$uid][$aid]['today'] ?? 0, 'total' => $controlled[$uid][$aid]['total'] ?? 0];
    }
}
$unassigned = array_values(array_filter($people, fn($p) => !isset($assigned[(int)$p['id']])));

// ── Workload and status per area ─────────────────────────────────────────────
$load = fn(int $left, int $counters) => $left === 0 ? 0.0 : ($counters === 0 ? INF : $left / $counters);
$total_left = 0; $counters_on_open = 0;
foreach ($areas as &$a) {
    $a['left'] = $a['total'] - $a['entered'];
    $a['percent'] = $a['total'] ? (int)floor($a['entered'] * 100 / $a['total']) : 0;
    $a['load'] = $load($a['left'], count($a['counters']));
    usort($a['counters'], fn($x, $y) => [$y['today'], $x['name']] <=> [$x['today'], $y['name']]);
    usort($a['controllers'], fn($x, $y) => [$y['today'], $x['name']] <=> [$x['today'], $y['name']]);
    if ($a['left'] > 0) { $total_left += $a['left']; $counters_on_open += count($a['counters']); }
}
unset($a);
$avg = $counters_on_open ? $total_left / $counters_on_open : null;

foreach ($areas as &$a) {
    $n = count($a['counters']);
    if ($a['total'] === 0)                 $a['status'] = ['No labels', 'gray', 5];
    elseif ($a['left'] === 0)              $a['status'] = ['Finished', 'green', 4];
    elseif ($n === 0)                      $a['status'] = ['No counter', 'red', 0];
    elseif ($avg && $a['load'] > $avg * 1.25) $a['status'] = ['Needs help', 'red', 1];
    elseif ($avg && $a['load'] < $avg * 0.75) $a['status'] = ['Can give', 'blue', 3];
    else                                   $a['status'] = ['Balanced', 'green', 2];
}
unset($a);

// ── Suggested moves: take a counter from the lightest area, give it to the
// heaviest, as long as that lowers the heaviest labels-left-per-counter. ─────
$sim = [];
foreach ($areas as $aid => $a) {
    if ($a['total'] > 0) $sim[$aid] = ['left' => $a['left'], 'n' => count($a['counters']),
        'pool' => array_map(fn($c) => $c, $a['counters'])];
}
$suggestions = [];
$moved = [];
for ($i = 0; $i < 10; $i++) {
    $need = null; $donor = null;
    foreach ($sim as $aid => $s) {
        if ($s['left'] > 0 && ($need === null || $load($s['left'], $s['n']) > $load($sim[$need]['left'], $sim[$need]['n']))) $need = $aid;
    }
    if ($need === null) break;
    foreach ($sim as $aid => $s) {
        if ($aid === $need || $s['n'] === 0 || ($s['left'] > 0 && $s['n'] < 2)) continue;
        $movable = array_filter($s['pool'], fn($c) => !isset($moved[$c['id']]));
        if (!$movable) continue;
        if ($donor === null || $load($s['left'], $s['n']) < $load($sim[$donor]['left'], $sim[$donor]['n'])) $donor = $aid;
    }
    if ($donor === null) break;
    $before = $load($sim[$need]['left'], $sim[$need]['n']);
    $after  = max($load($sim[$need]['left'], $sim[$need]['n'] + 1), $load($sim[$donor]['left'], $sim[$donor]['n'] - 1));
    if (!($after < $before)) break;

    // Prefer someone assigned to that area only, then idle, then fewest labels today.
    $candidates = array_values(array_filter($sim[$donor]['pool'], fn($c) => !isset($moved[$c['id']])));
    usort($candidates, fn($x, $y) => [count($entry_areas[$x['id']] ?? []), $x['state'] === 'active', $x['today']]
                                   <=> [count($entry_areas[$y['id']] ?? []), $y['state'] === 'active', $y['today']]);
    $who = $candidates[0];
    $moved[$who['id']] = true;
    $after_need = (string)round($load($sim[$need]['left'], $sim[$need]['n'] + 1));
    $suggestions[] = ['user' => $who, 'from' => $donor, 'to' => $need,
                      'why' => is_infinite($before)
                          ? sprintf('%s has no counter → %s labels for this person', $areas[$need]['name'], $after_need)
                          : sprintf('%s: %s labels left per counter → %s', $areas[$need]['name'], (string)round($before), $after_need)];
    $sim[$need]['n']++;
    $sim[$donor]['n']--;
}

uasort($areas, fn($x, $y) => [$x['status'][2], -$x['load'], $x['name']] <=> [$y['status'][2], -$y['load'], $y['name']]);

$fmt_load = fn(float $l) => is_infinite($l) ? '—' : number_format($l, 0, ',', ' ');
$csrf = htmlspecialchars(csrf_token());
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Team — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="admin-main">
  <div class="page-title">Team per area
    <span class="page-period"><?= $inventory ? htmlspecialchars($inventory['name']).' ('.htmlspecialchars($inventory['status']).')' : 'No inventory yet' ?></span>
    <a href="/admin/team.php" class="btn btn-secondary btn-sm">↻ Refresh</a>
  </div>

  <?php if ($flash): ?>
  <div class="alert <?= $flash[0] === 'ok' ? 'alert-success' : 'alert-error' ?>"><?= htmlspecialchars($flash[1]) ?></div>
  <?php endif; ?>

  <?php
  $n_counters = count(array_unique(array_merge([], ...array_values(array_map(fn($a) => array_column($a['counters'], 'id'), $areas)))));
  $n_controllers = count(array_unique(array_merge([], ...array_values(array_map(fn($a) => array_column($a['controllers'], 'id'), $areas)))));
  $n_active = 0;
  foreach ($people as $p) if (($idle[(int)$p['id']] ?? null) !== null && $idle[(int)$p['id']] < IDLE_MINUTES) $n_active++;
  ?>
  <div class="kpi-grid">
    <div class="kpi-card kpi-card--blue"><div class="kpi-value"><?= $n_counters ?></div><div class="kpi-label">Counters assigned</div></div>
    <div class="kpi-card kpi-card--green"><div class="kpi-value"><?= $n_controllers ?></div><div class="kpi-label">Controllers assigned</div></div>
    <div class="kpi-card kpi-card--green"><div class="kpi-value"><?= $n_active ?></div><div class="kpi-label">Active now</div></div>
    <div class="kpi-card kpi-card--orange"><div class="kpi-value"><?= count($unassigned) ?></div><div class="kpi-label">Active, no area</div></div>
    <div class="kpi-card"><div class="kpi-value"><?= number_format($total_left, 0, ',', ' ') ?></div><div class="kpi-label">Labels left</div></div>
    <div class="kpi-card"><div class="kpi-value"><?= $avg === null ? '—' : $fmt_load($avg) ?></div><div class="kpi-label">Fair share per counter</div></div>
  </div>

  <div class="live-card">
    <div class="section-title">⚖️ Suggested moves</div>
    <?php if (!$inventory || $total_left === 0 && !$suggestions): ?>
      <p class="section-subtitle"><?= $inventory ? 'Nothing left to count — no move needed.' : 'Create and activate an inventory, then import its labels.' ?></p>
    <?php elseif (!$suggestions): ?>
      <p class="section-subtitle">The team is balanced: no move would lower the heaviest workload.</p>
    <?php else: ?>
      <p class="section-subtitle">Goal: about the same number of labels left per counter in every area. Suggestions only — nothing changes until you press Apply.</p>
      <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Counter</th><th>From</th><th>To</th><th>Effect</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($suggestions as $s): ?>
          <tr>
            <td><b><?= htmlspecialchars($s['user']['name']) ?></b> <span class="section-subtitle"><?= (int)$s['user']['today'] ?> today</span></td>
            <td><?= htmlspecialchars($areas[$s['from']]['name']) ?></td>
            <td><b><?= htmlspecialchars($areas[$s['to']]['name']) ?></b></td>
            <td class="section-subtitle"><?= htmlspecialchars($s['why']) ?></td>
            <td>
              <form method="POST" onsubmit="return confirm('Move <?= htmlspecialchars(addslashes($s['user']['name'])) ?> to <?= htmlspecialchars(addslashes($areas[$s['to']]['name'])) ?>?')">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="act" value="move">
                <input type="hidden" name="user_id" value="<?= (int)$s['user']['id'] ?>">
                <input type="hidden" name="from_area" value="<?= (int)$s['from'] ?>">
                <input type="hidden" name="to_area" value="<?= (int)$s['to'] ?>">
                <button class="btn btn-primary btn-xs" type="submit">Apply</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <div class="team-grid">
  <?php foreach ($areas as $a): [$label, $color] = $a['status']; ?>
    <div class="team-card team-card--<?= $color ?>">
      <div class="team-card-head">
        <div class="team-card-title"><?= htmlspecialchars($a['name']) ?></div>
        <span class="badge badge--<?= $color ?>"><?= $label ?></span>
      </div>
      <div class="progress-row">
        <div class="progress-bar-wrap"><div class="progress-bar progress-bar--<?= $a['percent'] >= 100 ? 'green' : 'blue' ?>" style="width:<?= min(100, $a['percent']) ?>%"></div></div>
        <span class="progress-val-sm"><?= $a['percent'] ?>%</span>
      </div>
      <div class="team-stats">
        <span><b><?= number_format($a['left'], 0, ',', ' ') ?></b> left of <?= number_format($a['total'], 0, ',', ' ') ?></span>
        <span><b><?= $fmt_load($a['load']) ?></b> per counter</span>
        <span><b><?= $a['today'] ?></b> today</span>
      </div>

      <div class="team-sub">Counters (<?= count($a['counters']) ?>)</div>
      <?php if (!$a['counters']): ?><div class="team-empty">Nobody assigned for entry.</div><?php endif; ?>
      <?php foreach ($a['counters'] as $c): ?>
        <div class="team-person">
          <span class="dot dot--<?= $c['state'] ?>" title="<?= $c['state'] === 'active' ? 'Active' : ($c['state'] === 'idle' ? 'Idle '.$c['idle'].' min' : 'Not started') ?>"></span>
          <span class="team-name"><?= htmlspecialchars($c['name']) ?></span>
          <span class="team-num" title="Labels entered in this area: today / total"><?= $c['today'] ?> / <?= $c['total'] ?></span>
          <form method="POST" class="team-move">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="act" value="move">
            <input type="hidden" name="user_id" value="<?= $c['id'] ?>">
            <input type="hidden" name="from_area" value="<?= $a['id'] ?>">
            <select name="to_area" class="filter-select" onchange="if (this.value && confirm('Move <?= htmlspecialchars(addslashes($c['name'])) ?> to ' + this.options[this.selectedIndex].text + '?')) this.form.submit(); else this.value='';">
              <option value="">Move to…</option>
              <?php foreach ($areas_all as $oid => $oname): if ($oid === $a['id']) continue; ?>
              <option value="<?= $oid ?>"><?= htmlspecialchars($oname) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </div>
      <?php endforeach; ?>

      <div class="team-sub">Controllers (<?= count($a['controllers']) ?>)</div>
      <?php if (!$a['controllers']): ?><div class="team-empty">Nobody assigned for control.</div><?php endif; ?>
      <?php foreach ($a['controllers'] as $c): ?>
        <div class="team-person">
          <span class="dot dot--<?= $c['state'] ?>"></span>
          <span class="team-name"><?= htmlspecialchars($c['name']) ?></span>
          <span class="team-num" title="Labels controlled in this area: today / total"><?= $c['today'] ?> / <?= $c['total'] ?></span>
          <form method="POST" class="team-move">
            <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
            <input type="hidden" name="act" value="move">
            <input type="hidden" name="kind" value="control">
            <input type="hidden" name="user_id" value="<?= $c['id'] ?>">
            <input type="hidden" name="from_area" value="<?= $a['id'] ?>">
            <select name="to_area" class="filter-select" onchange="if (this.value && confirm('Move <?= htmlspecialchars(addslashes($c['name'])) ?> (control) to ' + this.options[this.selectedIndex].text + '?')) this.form.submit(); else this.value='';">
              <option value="">Move to…</option>
              <?php foreach ($areas_all as $oid => $oname): if ($oid === $a['id']) continue; ?>
              <option value="<?= $oid ?>"><?= htmlspecialchars($oname) ?></option>
              <?php endforeach; ?>
            </select>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="live-card">
    <div class="section-title">🙋 Active users with no area (<?= count($unassigned) ?>)</div>
    <?php if (!$unassigned): ?>
      <p class="section-subtitle">Everyone active has at least one area.</p>
    <?php else: ?>
      <div class="table-wrap"><table class="data-table">
        <thead><tr><th>Name</th><th>Username</th><th>Assign</th></tr></thead>
        <tbody>
        <?php foreach ($unassigned as $p): ?>
          <tr>
            <td><b><?= htmlspecialchars($p['name']) ?></b></td>
            <td><?= htmlspecialchars($p['login']) ?></td>
            <td>
              <form method="POST" class="team-assign">
                <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
                <input type="hidden" name="act" value="add">
                <input type="hidden" name="user_id" value="<?= (int)$p['id'] ?>">
                <select name="to_area" class="filter-select" required>
                  <option value="">Area…</option>
                  <?php foreach ($areas_all as $oid => $oname): ?>
                  <option value="<?= $oid ?>"><?= htmlspecialchars($oname) ?></option>
                  <?php endforeach; ?>
                </select>
                <select name="kind" class="filter-select">
                  <option value="entry">Counter</option>
                  <option value="control">Controller</option>
                </select>
                <button class="btn btn-primary btn-xs" type="submit">Assign</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>

  <p class="section-subtitle">
    <span class="dot dot--active"></span> active in the last <?= IDLE_MINUTES ?> min ·
    <span class="dot dot--idle"></span> idle ·
    <span class="dot dot--not_started"></span> nothing entered yet ·
    numbers = labels today / total in that area. A move keeps the person's other areas and control rights;
    detailed rights stay on <a href="/admin/users.php">Users → Permissions</a>.
  </p>
</main>

<?php include __DIR__.'/../assets/inc/footer.php'; ?>
</body>
</html>
