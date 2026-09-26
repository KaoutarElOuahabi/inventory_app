<?php
require_once __DIR__.'/../config.php';
start_session();
$user = current_user();
if (!$user) json_err('Not logged in.', 401);
if ($user['role'] !== 'admin') json_err('Forbidden', 403);

// Live follow-up of a running inventory: overall progress and finish estimate,
// counters ranking, progress per area and the control queue.
// Ages are computed in SQL (NOW()) so they use the same clock as entered_at.

const IDLE_MINUTES = 15;  // counter with no entry for longer = idle
const PACE_MINUTES = 60;  // window used for the pace and the finish estimate

$inventory_id = (int)($_GET['inventory_id'] ?? 0);
if (!$inventory_id) $inventory_id = (int)(db()->query("SELECT id FROM inventories ORDER BY status='active' DESC, id DESC LIMIT 1")->fetchColumn() ?: 0);

$st = db()->prepare('SELECT id, name, status FROM inventories WHERE id=?');
$st->execute([$inventory_id]);
$inventory = $st->fetch() ?: null;

$rows = function (string $sql, array $params = []) {
  $st = db()->prepare($sql); $st->execute($params); return $st->fetchAll();
};

try {
  // ── Overall ────────────────────────────────────────────────────────────────
  $o = $rows("
    SELECT
      (SELECT COUNT(*) FROM inventory_labels WHERE inventory_id=:i2) AS total,
      COUNT(ir.id) AS entered,
      COALESCE(SUM(ir.controlled=1), 0) AS controlled,
      COALESCE(SUM(ir.corrected_during_control=1), 0) AS corrected,
      COALESCE(SUM(ir.entered_at >= NOW() - INTERVAL ".PACE_MINUTES." MINUTE), 0) AS last_window,
      MAX(CASE WHEN ir.controlled=0 THEN TIMESTAMPDIFF(MINUTE, ir.entered_at, NOW()) END) AS oldest_waiting
    FROM inventory_records ir
    JOIN inventory_labels il ON il.inventory_id=ir.inventory_id AND il.label_id=ir.label_id
    WHERE ir.inventory_id=:i", ['i' => $inventory_id, 'i2' => $inventory_id])[0];

  // Progress is followed against the labels really expected, not the generated ranges.
  $total      = (int)$o['total'] ? EXPECTED_LABELS : 0;
  $entered    = (int)$o['entered'];
  $controlled = (int)$o['controlled'];
  $corrected  = (int)$o['corrected'];
  $remaining  = max(0, $total - $entered);
  $pace       = (int)$o['last_window'] * 60 / PACE_MINUTES;
  $eta        = ($remaining > 0 && $pace > 0) ? (int)ceil($remaining / $pace * 60) : null;

  // ── Counters: anyone with entry rights on an area, plus anyone who entered ─
  $counters = $rows("
    SELECT u.id, u.name,
           COUNT(ir.id) AS labels,
           COALESCE(SUM(ir.entered_at >= NOW() - INTERVAL ".PACE_MINUTES." MINUTE), 0) AS last_hour,
           COALESCE(SUM(ir.controlled=1), 0) AS controlled,
           COALESCE(SUM(ir.corrected_during_control=1), 0) AS corrected,
           TIMESTAMPDIFF(MINUTE, GREATEST(COALESCE(MAX(ir.entered_at), '1970-01-01'),
                                          COALESCE(MAX(al.last_edit), '1970-01-01')), NOW()) AS idle_minutes,
           MAX(ir.entered_at) AS last_entry
    FROM users u
    LEFT JOIN inventory_records ir ON ir.entered_by=u.id AND ir.inventory_id=:i
    LEFT JOIN (SELECT a.user_id, MAX(a.timestamp) AS last_edit FROM audit_log a
               JOIN inventory_records r ON r.id=a.inventory_record_id AND r.inventory_id=:i2
               WHERE a.action='DATA_ENTRY_EDIT' GROUP BY a.user_id) al ON al.user_id=u.id
    WHERE u.id IN (SELECT entered_by FROM inventory_records WHERE inventory_id=:i3)
       OR (u.active=1 AND u.id IN (SELECT user_id FROM user_area_permissions WHERE can_data_entry=1))
    GROUP BY u.id, u.name", ['i' => $inventory_id, 'i2' => $inventory_id, 'i3' => $inventory_id]);

  // Area of each counter's latest entry = where they are now.
  $now_at = [];
  foreach ($rows("
    SELECT ir.entered_by, a.area_name
    FROM inventory_records ir
    JOIN areas a ON a.id=ir.area_id
    JOIN (SELECT entered_by, MAX(id) AS id FROM inventory_records WHERE inventory_id=:i GROUP BY entered_by) latest
      ON latest.id=ir.id", ['i' => $inventory_id]) as $r) {
    $now_at[(int)$r['entered_by']] = $r['area_name'];
  }

  $counters = array_map(function ($c) use ($now_at) {
    $labels = (int)$c['labels'];
    $idle = $c['last_entry'] !== null ? (int)$c['idle_minutes'] : null;
    $state = $idle === null ? 'not_started' : ($idle >= IDLE_MINUTES ? 'idle' : 'active');
    return [
      'name'        => $c['name'],
      'labels'      => $labels,
      'last_hour'   => (int)$c['last_hour'],
      'controlled'  => (int)$c['controlled'],
      'corrected'   => (int)$c['corrected'],
      'ok_percent'  => (int)$c['controlled'] ? (int)round(((int)$c['controlled'] - (int)$c['corrected']) * 100 / (int)$c['controlled']) : null,
      'now_at'      => $state === 'active' ? ($now_at[(int)$c['id']] ?? null) : null,
      'idle_minutes'=> $idle,
      'state'       => $state,
    ];
  }, $counters);
  // Most labels first; on a tie, the one corrected less often at control.
  usort($counters, fn($x, $y) => [$y['labels'], $y['ok_percent'] ?? -1, $x['name']]
                                 <=> [$x['labels'], $x['ok_percent'] ?? -1, $y['name']]);

  // ── Areas: least advanced first ───────────────────────────────────────────
  $areas = array_map(function ($a) {
    $a = array_map(fn($v) => is_numeric($v) ? (int)$v : $v, $a);
    $a['percent'] = $a['total'] ? (int)floor($a['entered'] * 100 / $a['total']) : 0;
    return $a;
  }, $rows("
    SELECT a.area_name AS area,
           COUNT(il.id) AS total,
           COUNT(ir.id) AS entered,
           COALESCE(SUM(ir.controlled=0), 0) AS waiting_control,
           COALESCE(SUM(ir.controlled=1), 0) AS controlled,
           COALESCE(SUM(ir.corrected_during_control=1), 0) AS corrected,
           COUNT(DISTINCT ir.entered_by) AS counters,
           TIMESTAMPDIFF(MINUTE, MAX(ir.entered_at), NOW()) AS last_entry_minutes
    FROM areas a
    JOIN inventory_labels il ON il.area_id=a.id AND il.inventory_id=:i
    LEFT JOIN inventory_records ir ON ir.inventory_id=il.inventory_id AND ir.label_id=il.label_id
    GROUP BY a.id, a.area_name", ['i' => $inventory_id]));
  foreach ($areas as &$a) if ($a['entered'] === 0) $a['last_entry_minutes'] = null;
  unset($a);
  usort($areas, fn($x, $y) => [$x['percent'], $x['area']] <=> [$y['percent'], $y['area']]);

  // ── Control queue and controllers ─────────────────────────────────────────
  $queue = $rows("
    SELECT ir.label_id, a.area_name AS area, u.name AS entered_by,
           TIMESTAMPDIFF(MINUTE, ir.entered_at, NOW()) AS waiting_minutes
    FROM inventory_records ir
    JOIN areas a ON a.id=ir.area_id
    JOIN users u ON u.id=ir.entered_by
    WHERE ir.inventory_id=:i AND ir.controlled=0
    ORDER BY ir.entered_at ASC
    LIMIT 15", ['i' => $inventory_id]);

  $controllers = $rows("
    SELECT u.name, COUNT(*) AS controlled, SUM(ir.corrected_during_control=1) AS corrected
    FROM inventory_records ir JOIN users u ON u.id=ir.controlled_by
    WHERE ir.inventory_id=:i AND ir.controlled=1
    GROUP BY u.id, u.name
    ORDER BY controlled DESC, u.name", ['i' => $inventory_id]);

  json_ok([
    'generated_at' => date('H:i'),
    'inventory'    => $inventory,
    'settings'     => ['idle_minutes' => IDLE_MINUTES, 'pace_minutes' => PACE_MINUTES],
    'overall'      => [
      'total'            => $total,
      'entered'          => $entered,
      'remaining'        => $remaining,
      'controlled'       => $controlled,
      'waiting_control'  => $entered - $controlled,
      'percent'          => $total ? min(100, (int)floor($entered * 100 / $total)) : 0,
      'control_percent'  => $entered ? (int)floor($controlled * 100 / $entered) : 0,
      'corrected_percent'=> $controlled ? (int)round($corrected * 100 / $controlled) : null,
      'pace_per_hour'    => round($pace, 1),
      'eta_minutes'      => $eta,
      'eta_at'           => $eta !== null ? date('H:i', time() + $eta * 60) : null,
      'counters_active'  => count(array_filter($counters, fn($c) => $c['state'] === 'active')),
      'oldest_waiting'   => $o['oldest_waiting'] !== null ? (int)$o['oldest_waiting'] : null,
    ],
    'counters'     => $counters,
    'areas'        => $areas,
    'control_queue'=> $queue,
    'controllers'  => $controllers,
  ]);
} catch (Throwable $e) {
  error_log('[inventory-app] live failed: '.$e->getMessage());
  json_err('Live view query failed.', 500);
}
