<?php
require_once __DIR__.'/../config.php';
start_session();
$user = require_admin();
$inventories = db()->query("SELECT * FROM inventories ORDER BY status='active' DESC, id DESC")->fetchAll();
$inventory_id = (int)($_GET['inventory_id'] ?? 0);
if (!$inventory_id && $inventories) $inventory_id = (int)$inventories[0]['id'];
// ?demo=1 shows made-up numbers generated in the browser, to preview the page. Nothing is read or written.
$demo = isset($_GET['demo']);
$area_names = db()->query("SELECT area_name FROM areas WHERE active=1 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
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

  <?php if ($demo): ?>
  <div class="live-demo">
    <b>Demo — sample data only.</b> These numbers are made up to preview the page; they change a little on every refresh.
    <a href="/admin/live.php">Back to real data</a>
  </div>
  <?php endif; ?>

  <div class="live-head">
    <?php if ($inventories && !$demo): ?>
    <form method="GET">
      <select name="inventory_id" class="filter-select" onchange="this.form.submit()">
        <?php foreach ($inventories as $inv): ?>
        <option value="<?= (int)$inv['id'] ?>" <?= (int)$inv['id'] === $inventory_id ? 'selected' : '' ?>>
          <?= htmlspecialchars($inv['name']) ?> (<?= htmlspecialchars($inv['status']) ?>)
        </option>
        <?php endforeach; ?>
      </select>
    </form>
    <?php endif; ?>
    <span class="section-subtitle" id="liveUpdated">Loading…</span>
    <?php if (!$demo): ?><a class="btn btn-outline btn-sm" href="/admin/live.php?demo=1">Preview with sample data</a><?php endif; ?>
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
const DEMO = <?= $demo ? 'true' : 'false' ?>;
const DEMO_AREAS = <?= json_encode($area_names ?: ['Area 1', 'Area 2', 'Area 3']) ?>;
let liveLoading = false;
let demoTick = 0;

// Sample payload shaped like /api/live.php; grows a little on each refresh.
function demoData() {
  const rnd = (i, n) => Math.abs(Math.sin(i * 12.9898 + n * 78.233)) % 1;
  const t = demoTick++;
  const now = new Date();
  const areas = DEMO_AREAS.map((name, i) => {
    const total = 120 + Math.round(rnd(i, 1) * 180);
    const entered = Math.min(total, Math.round(total * (0.15 + rnd(i, 2) * 0.8)) + t * 2);
    const controlled = Math.min(entered, Math.round(entered * (0.4 + rnd(i, 3) * 0.5)));
    return { area: name, total, entered, waiting_control: entered - controlled, controlled,
      corrected: Math.round(controlled * rnd(i, 4) * 0.08), counters: entered ? 1 + Math.round(rnd(i, 5) * 3) : 0,
      last_entry_minutes: entered === total ? 40 + i * 7 : Math.round(rnd(i, 6) * 12),
      percent: Math.floor(entered * 100 / total) };
  }).sort((a, b) => a.percent - b.percent || a.area.localeCompare(b.area));
  const sum = k => areas.reduce((s, a) => s + a[k], 0);
  const total = sum('total'), entered = sum('entered'), controlled = sum('controlled'), corrected = sum('corrected');
  const counters = Array.from({ length: 12 }, (_, i) => {
    const labels = i === 11 ? 0 : Math.round(40 + rnd(i, 7) * 160) + (i < 8 ? t : 0);
    const ctrl = Math.round(labels * (0.4 + rnd(i, 8) * 0.4)), corr = Math.round(ctrl * rnd(i, 9) * 0.12);
    const idle = i === 11 ? null : i % 5 === 3 ? 18 + i * 3 : Math.round(rnd(i, 10) * 9);
    const state = idle === null ? 'not_started' : idle >= 15 ? 'idle' : 'active';
    return { name: `Counter ${String(i + 1).padStart(2, '0')}`, labels, last_hour: labels ? Math.round(rnd(i, 11) * 30) : 0,
      controlled: ctrl, corrected: corr, ok_percent: ctrl ? Math.round((ctrl - corr) * 100 / ctrl) : null,
      now_at: state === 'active' ? DEMO_AREAS[i % DEMO_AREAS.length] : null, idle_minutes: idle, state };
  }).sort((a, b) => b.labels - a.labels || (b.ok_percent ?? -1) - (a.ok_percent ?? -1));
  const pace = counters.reduce((s, c) => s + c.last_hour, 0), remaining = total - entered;
  const eta = remaining > 0 && pace > 0 ? Math.ceil(remaining / pace * 60) : null;
  const hhmm = d => d.toTimeString().slice(0, 5);
  const queue = Array.from({ length: Math.min(15, entered - controlled) }, (_, i) => ({
    label_id: `L${String(10230 + i * 17).padStart(6, '0')}`, area: DEMO_AREAS[i % DEMO_AREAS.length],
    entered_by: counters[i % 11].name, waiting_minutes: Math.max(1, 55 - i * 3) }));
  return {
    generated_at: hhmm(now), inventory: { id: 0, name: 'Demo' }, settings: { idle_minutes: 15, pace_minutes: 60 },
    overall: { total, entered, remaining, controlled, waiting_control: entered - controlled,
      percent: Math.floor(entered * 100 / total), control_percent: Math.floor(controlled * 100 / entered),
      corrected_percent: controlled ? Math.round(corrected * 100 / controlled) : null, pace_per_hour: pace,
      eta_minutes: eta, eta_at: eta ? hhmm(new Date(now.getTime() + eta * 60000)) : null,
      counters_active: counters.filter(c => c.state === 'active').length, oldest_waiting: queue.length ? queue[0].waiting_minutes : null },
    counters, areas, control_queue: queue,
    controllers: [{ name: 'Controller A', controlled: Math.round(controlled * 0.45) }, { name: 'Controller B', controlled: Math.round(controlled * 0.35) },
      { name: 'Controller C', controlled: controlled - Math.round(controlled * 0.45) - Math.round(controlled * 0.35) }],
  };
}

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
    let d;
    if (DEMO) {
      d = demoData();
    } else {
      const r = await fetch(LIVE_URL, { credentials: 'same-origin' });
      const res = await r.json();
      if (!res.ok) throw new Error(res.msg || 'Request failed');
      d = res.data;
    }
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
