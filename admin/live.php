<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();
$inventory_id = (int)($_GET['inventory_id'] ?? 0);
if (!$inventory_id && $inventories) $inventory_id = (int)$inventories[0]['id'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Live — <?= APP_NAME ?></title>
<link rel="stylesheet" href="/assets/css/app.css">
<link rel="icon" type="image/png" href="/assets/img/suprajit-swirl.png">
</head>
<body>
<?php include __DIR__.'/../assets/inc/header.php'; ?>

<main class="admin-main">
  <div class="page-title">Live follow-up
    <span class="page-period"><?= INVENTORY_PERIOD ?></span>
  </div>

  <div class="live-head">
    <form method="GET">
      <select name="inventory_id" class="filter-select" onchange="this.form.submit()">
        <?php foreach ($inventories as $inv): ?>
        <option value="<?= (int)$inv['id'] ?>" <?= (int)$inv['id'] === $inventory_id ? 'selected' : '' ?>>
          <?= htmlspecialchars($inv['name']) ?> (<?= htmlspecialchars($inv['status']) ?>)
        </option>
        <?php endforeach; ?>
      </select>
    </form>
    <span class="section-subtitle" id="liveUpdated">Loading…</span>
    <button class="btn btn-secondary btn-sm" id="liveRefreshBtn">↻ Refresh</button>
  </div>

  <div class="live-card" id="liveOverall"></div>

  <div class="live-card">
    <div class="section-title">🏆 Counters ranking</div>
    <div class="table-wrap" id="liveCounters"></div>
    <p class="section-subtitle">Ranked by labels entered; on a tie, the one corrected less often at control comes first.
      <b>First-time OK</b> = controlled labels that needed no correction.</p>
  </div>

  <div class="live-card">
    <div class="section-title">📦 Progress per area</div>
    <div class="table-wrap" id="liveAreas"></div>
  </div>

  <div class="live-card">
    <div class="section-title">🔍 Control</div>
    <div id="liveControl"></div>
  </div>
</main>

<?php include __DIR__.'/../assets/inc/footer.php'; ?>
<script>
const LIVE_URL = '/api/live.php?inventory_id=<?= $inventory_id ?>';
const LIVE_REFRESH_MS = 30000;
let liveLoading = false;

const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));

function minutesText(m) {
  if (m === null || m === undefined) return '—';
  if (m < 60) return `${m} min`;
  return `${Math.floor(m / 60)} h ${String(m % 60).padStart(2, '0')}`;
}

function progressBar(percent, color = 'blue') {
  const cls = percent >= 100 ? 'green' : color;
  return `<div class="progress-bar-wrap"><div class="progress-bar progress-bar--${cls}" style="width:${Math.min(100, percent)}%"></div></div>`;
}

async function loadLive() {
  if (liveLoading) return;
  liveLoading = true;
  const updated = document.getElementById('liveUpdated');
  try {
    const r = await fetch(LIVE_URL, { credentials: 'same-origin' });
    const res = await r.json();
    if (!res.ok) throw new Error(res.msg || 'Request failed');
    const d = res.data;
    renderOverall(d);
    renderCounters(d);
    renderAreas(d);
    renderControl(d);
    updated.textContent = `Updated ${d.generated_at} · refreshes every ${LIVE_REFRESH_MS / 1000} s`;
  } catch (e) {
    updated.innerHTML = `<span class="txt-red">Could not refresh: ${esc(e.message)}</span>`;
  } finally {
    liveLoading = false;
  }
}

function renderOverall(d) {
  const o = d.overall;
  if (!d.inventory) {
    document.getElementById('liveOverall').innerHTML = '<p class="section-subtitle">No inventory yet. <a href="/admin/inventories.php">Create one</a>.</p>';
    return;
  }
  const eta = o.total === 0 ? '<span class="section-subtitle">— no labels in this inventory</span>'
    : o.remaining === 0 ? '✅ All labels entered'
    : o.eta_at ? `${o.eta_at} <span class="section-subtitle">(in ${minutesText(o.eta_minutes)})</span>`
    : `<span class="section-subtitle">— no label entered in the last ${d.settings.pace_minutes} min</span>`;
  const tiles = [
    [`${o.entered} / ${o.total}`, 'Labels entered', 'blue'],
    [o.remaining, 'Left to enter', 'orange'],
    [o.pace_per_hour, 'Labels / hour (last hour)', 'blue'],
    [o.counters_active, 'Counters active now', 'green'],
    [o.waiting_control, 'Waiting control', 'orange'],
    [o.corrected_percent === null ? '—' : o.corrected_percent + ' %', 'Corrected at control', 'red'],
  ];
  document.getElementById('liveOverall').innerHTML = `
    <div class="live-progress">
      <div class="live-percent">${o.percent} %</div>
      <div style="flex:1">
        <div class="progress-row"><span class="progress-lbl-sm">Entry</span>${progressBar(o.percent)}<span class="progress-val-sm">${o.percent}%</span></div>
        <div class="progress-row"><span class="progress-lbl-sm">Control</span>${progressBar(o.control_percent, 'green')}<span class="progress-val-sm">${o.control_percent}%</span></div>
        <div class="section-subtitle">Estimated finish: <b>${eta}</b> · Controlled: ${o.controlled}</div>
      </div>
    </div>
    <div class="kpi-grid">${tiles.map(([n, l, c]) => `<div class="kpi-card kpi-card--${c}"><div class="kpi-value">${n}</div><div class="kpi-label">${l}</div></div>`).join('')}</div>`;
}

function renderCounters(d) {
  const box = document.getElementById('liveCounters');
  if (!d.counters.length) { box.innerHTML = '<p class="section-subtitle">No counters yet. Give users entry rights on an area.</p>'; return; }
  const medal = ['🥇', '🥈', '🥉'];
  const state = c => c.state === 'active' ? '<span class="badge badge--green">Active</span>'
    : c.state === 'idle' ? `<span class="badge badge--orange">Idle ${minutesText(c.idle_minutes)}</span>`
    : '<span class="badge badge--gray">Not started</span>';
  box.innerHTML = `<table class="data-table">
    <thead><tr><th>#</th><th>Counter</th><th class="num-col">Labels</th><th class="num-col">Last hour</th>
      <th class="num-col">Controlled</th><th class="num-col">First-time OK</th><th>Now at</th><th>Status</th></tr></thead>
    <tbody>${d.counters.map((c, i) => `<tr class="${c.state === 'idle' ? 'row-warn' : ''}">
      <td class="rank">${c.labels > 0 && i < 3 ? medal[i] : i + 1}</td>
      <td><b>${esc(c.name)}</b></td>
      <td class="num-col"><b>${c.labels}</b></td>
      <td class="num-col">${c.last_hour}</td>
      <td class="num-col">${c.controlled}</td>
      <td class="num-col">${c.ok_percent === null ? '—' : c.ok_percent + ' %'}</td>
      <td>${c.now_at ? esc(c.now_at) : '<span class="section-subtitle">—</span>'}</td>
      <td>${state(c)}</td></tr>`).join('')}</tbody></table>`;
}

function renderAreas(d) {
  const box = document.getElementById('liveAreas');
  if (!d.areas.length) { box.innerHTML = '<p class="section-subtitle">No labels imported for this inventory yet.</p>'; return; }
  box.innerHTML = `<table class="data-table">
    <thead><tr><th>Area</th><th style="min-width:160px">Entry progress</th><th class="num-col">Entered</th>
      <th class="num-col">Waiting control</th><th class="num-col">Controlled</th><th class="num-col">Corrected</th>
      <th class="num-col">Counters</th><th class="num-col">Last entry</th></tr></thead>
    <tbody>${d.areas.map(a => `<tr>
      <td><b>${esc(a.area)}</b></td>
      <td><div class="progress-row" style="margin:0">${progressBar(a.percent)}<span class="progress-val-sm">${a.percent}%</span></div></td>
      <td class="num-col">${a.entered} / ${a.total}</td>
      <td class="num-col">${a.waiting_control}</td>
      <td class="num-col">${a.controlled}</td>
      <td class="num-col">${a.corrected ? `<span class="badge badge--red">${a.corrected}</span>` : 0}</td>
      <td class="num-col">${a.counters}</td>
      <td class="num-col">${a.last_entry_minutes === null ? '—' : minutesText(a.last_entry_minutes) + ' ago'}</td></tr>`).join('')}</tbody></table>
    <p class="section-subtitle">Least advanced areas first.</p>`;
}

function renderControl(d) {
  const o = d.overall;
  const items = d.control_queue.map(q => `<tr>
      <td class="record-label">${esc(q.label_id)}</td><td>${esc(q.area)}</td><td>${esc(q.entered_by)}</td>
      <td class="num-col"><b>${minutesText(q.waiting_minutes)}</b></td></tr>`).join('');
  const more = o.waiting_control > d.control_queue.length
    ? `<p class="section-subtitle">+ ${o.waiting_control - d.control_queue.length} more</p>` : '';
  const ctrl = d.controllers.length
    ? `<p class="section-subtitle">Controlled so far: ${d.controllers.map(c => `${esc(c.name)} <b>${c.controlled}</b>`).join(' · ')}</p>` : '';
  document.getElementById('liveControl').innerHTML = `
    <div class="kpi-grid">
      <div class="kpi-card kpi-card--orange"><div class="kpi-value">${o.waiting_control}</div><div class="kpi-label">Waiting</div></div>
      <div class="kpi-card kpi-card--green"><div class="kpi-value">${o.controlled}</div><div class="kpi-label">Controlled</div></div>
      <div class="kpi-card kpi-card--red"><div class="kpi-value">${minutesText(o.oldest_waiting)}</div><div class="kpi-label">Oldest waiting</div></div>
    </div>${ctrl}
    ${items ? `<div class="table-wrap"><table class="data-table"><thead><tr><th>Label</th><th>Area</th><th>Entered by</th>
      <th class="num-col">Waiting</th></tr></thead><tbody>${items}</tbody></table></div>${more}`
      : '<p class="section-subtitle">Nothing waiting for control.</p>'}`;
}

document.getElementById('liveRefreshBtn').addEventListener('click', loadLive);
document.addEventListener('visibilitychange', () => { if (!document.hidden) loadLive(); });
setInterval(() => { if (!document.hidden) loadLive(); }, LIVE_REFRESH_MS);
loadLive();
</script>
</body>
</html>
