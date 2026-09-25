// ============================================================
// Data Entry screen logic
// ============================================================

(function() {
  const scanInput   = document.getElementById('label-scan');
  const labelForm   = document.getElementById('label-form');
  const entryForm   = document.getElementById('entry-form');
  const feedback    = document.getElementById('scan-feedback');
  const formError   = document.getElementById('form-error');
  const successFlash = document.getElementById('success-flash');
  const successMsg  = document.getElementById('success-msg');
  const dupModal    = document.getElementById('dup-modal');
  const dupDetail   = document.getElementById('dup-detail');
  const inventoryId = document.getElementById('inventory-id').value;
  const isAdmin = document.body.dataset.userRole === 'admin';

  // State
  let currentArea = null;
  let editingLabelId = null;
  let duplicateRecord = null;

  function formatQuantity(value) {
    const number = Number(String(value).replace(',', '.'));
    return Number.isFinite(number)
      ? number.toLocaleString('fr-FR', { maximumFractionDigits: 1, useGrouping: false })
      : String(value ?? '');
  }

  loadRecords();

  // ── Scan / lookup ─────────────────────────────────────────────────────────
  scanInput.addEventListener('keydown', e => {
    if (e.key === 'Enter') lookupLabel(scanInput.value.trim().toUpperCase());
  });

  async function lookupLabel(id) {
    if (!id) return;
    feedback.textContent = 'Looking up…';
    const res = await API.get(`/api/label.php?action=check&inventory_id=${inventoryId}&id=${encodeURIComponent(id)}`);

    if (!res.ok) {
      feedback.textContent = '⚠️ ' + res.msg;
      return;
    }

    if (!res.data.is_new) {
      // Show duplicate modal
      const r = res.data.record;
      duplicateRecord = { ...r, area_name: res.data.label.area_name };
      dupDetail.innerHTML = `
        <b>Label:</b> ${escapeHtml(r.label_id)}<br>
        <b>Area:</b> ${escapeHtml(res.data.label.area_name)}<br>
        <b>PN:</b> ${escapeHtml(r.part_number)}<br>
        <b>Qty:</b> ${escapeHtml(formatQuantity(r.quantity))} ${escapeHtml(r.unit)}<br>
        <b>Entered by:</b> ${escapeHtml(r.entered_by_name)}<br>
        <b>At:</b> ${escapeHtml(r.entered_at)}<br>
        <b>Status:</b> ${escapeHtml(r.status.replace(/_/g,' ').toUpperCase())}
      `;
      dupModal.classList.remove('hidden');
      return;
    }

    // New label — populate form
    const lbl = res.data.label;
    editingLabelId = null;
    document.getElementById('btn-submit').textContent = 'SUBMIT ENTRY';
    currentArea = lbl;
    feedback.textContent = '✅ Label found: ' + lbl.area_name;
    document.getElementById('lbl-area-tag').textContent  = lbl.area_name;
    document.getElementById('lbl-id-value').textContent  = id;
    document.getElementById('f-label-id').value   = id;
    document.getElementById('f-area-id').value    = lbl.area_id;
    document.getElementById('f-area-display').textContent = lbl.area_name;

    // Reset form fields
    document.getElementById('f-pn-search').value = '';
    document.getElementById('f-pn-id').value     = '';
    document.getElementById('f-pn-number').value = '';
    document.getElementById('f-pn-selected').classList.add('hidden');
    document.getElementById('f-unit-display').textContent = '—';
    document.getElementById('f-unit').value  = '';
    document.getElementById('f-qty').value   = '';
    delete document.getElementById('f-qty').dataset.decimal;
    document.getElementById('f-obs').value   = '';
    formError.classList.add('hidden');

    labelForm.classList.remove('hidden');
    successFlash.classList.add('hidden');
    setTimeout(() => document.getElementById('f-pn-search').focus(), 100);
  }

  // ── PN Autocomplete ───────────────────────────────────────────────────────
  initPNSearch({
    searchEl:     document.getElementById('f-pn-search'),
    dropdownEl:   document.getElementById('pn-dropdown'),
    selectedEl:   document.getElementById('f-pn-selected'),
    numEl:        document.getElementById('f-pn-disp-num'),
    descEl:       document.getElementById('f-pn-disp-desc'),
    clearEl:      document.getElementById('btn-pn-clear'),
    idHiddenEl:   document.getElementById('f-pn-id'),
    numHiddenEl:  document.getElementById('f-pn-number'),
    unitDisplayEl:document.getElementById('f-unit-display'),
    unitHiddenEl: document.getElementById('f-unit'),
    onSelect: (d) => {
      // PC and ROL take whole numbers; M, KG, L… take 1 decimal
      const qtyInput = document.getElementById('f-qty');
      const decimal = !unitIsWhole(d.unit);
      qtyInput.step = decimal ? '0.1' : '1';
      qtyInput.dataset.decimal = decimal ? '1' : '0';
      qtyInput.placeholder = decimal ? '0,0' : '0';
      setTimeout(() => qtyInput.focus(), 50);
    }
  });

  // ── Form submit ───────────────────────────────────────────────────────────
  entryForm.addEventListener('submit', async e => {
    e.preventDefault();
    formError.classList.add('hidden');

    const data = {
      label_id:      document.getElementById('f-label-id').value,
      inventory_id:  inventoryId,
      area_id:       document.getElementById('f-area-id').value,
      part_master_id:document.getElementById('f-pn-id').value,
      part_number:   document.getElementById('f-pn-number').value,
      quantity:      document.getElementById('f-qty').value,
      unit:          document.getElementById('f-unit').value,
      observation:   document.getElementById('f-obs').value,
    };

    if (!data.part_number) { showErr('Please select a Part Number.'); return; }
    if (!data.quantity)    { showErr('Please enter a quantity.'); return; }
    if (!data.unit)        { showErr('Unit not set — please select a PN first.'); return; }
    if (unitIsWhole(data.unit) && /[.,]/.test(data.quantity)) {
      showErr(`${data.unit}: whole numbers only (no decimals).`); return;
    }
    if (/[.,]\d{2,}$/.test(data.quantity.trim())) {
      showErr(`${data.unit}: max. 1 decimal (e.g. 1,3).`); return;
    }

    const btn = document.getElementById('btn-submit');
    btn.disabled = true;
    btn.textContent = 'Submitting…';

    const action = editingLabelId ? 'update' : 'submit';
    if (editingLabelId) data.label_id = editingLabelId;
    const res = await API.post(`/api/label.php?action=${action}`, data);

    btn.disabled = false;
    btn.textContent = 'SUBMIT ENTRY';

    if (!res.ok) { showErr(res.msg); return; }

    labelForm.classList.add('hidden');
    editingLabelId = null;
    loadRecords();
    scanInput.value = '';
    feedback.textContent = '';
    showSuccess(successFlash, successMsg, res.msg, () => {
      scanInput.focus();
    }, 2500);
  });

  function showErr(msg) {
    formError.textContent = msg;
    formError.classList.remove('hidden');
  }

  // ── Cancel ────────────────────────────────────────────────────────────────
  document.getElementById('btn-cancel').addEventListener('click', () => {
    labelForm.classList.add('hidden');
    editingLabelId = null;
    scanInput.value = '';
    feedback.textContent = '';
    scanInput.focus();
  });

  // ── Duplicate modal buttons ────────────────────────────────────────────────
  document.getElementById('dup-cancel').addEventListener('click', () => {
    dupModal.classList.add('hidden');
    scanInput.value = '';
    scanInput.focus();
  });
  document.getElementById('dup-view').addEventListener('click', () => {
    dupModal.classList.add('hidden');
    if (duplicateRecord && duplicateRecord.status === 'waiting_control') {
      openEditRecord(duplicateRecord);
    } else {
      feedback.textContent = 'This record is already controlled and cannot be edited from Data Entry.';
    }
    scanInput.value = '';
  });

  // ── Existing entries ──────────────────────────────────────────────────────
  async function loadRecords() {
    const status = document.getElementById('entry-records-status');
    const body = document.getElementById('entry-records-body');
    const res = await API.get(`/api/label.php?action=list&inventory_id=${encodeURIComponent(inventoryId)}`);
    if (!res.ok) { status.textContent = res.msg; return; }
    status.textContent = res.data.length ? `${res.data.length} recent entries shown` : 'No entries yet.';
    body.innerHTML = res.data.map(r => {
      const editable = r.status === 'waiting_control';
      const deleteButton = isAdmin && editable
        ? `<button type="button" class="btn btn-sm btn-danger js-delete-record" data-label="${escapeHtml(r.label_id)}">Delete</button>`
        : '';
      return `<tr>
        <td class="record-label">${escapeHtml(r.label_id)}</td>
        <td>${escapeHtml(r.area_name)}</td>
        <td>${escapeHtml(r.part_number)}</td>
        <td>${formatQuantity(r.quantity)} ${escapeHtml(r.unit)}</td>
        <td><span class="status-pill status-${escapeHtml(r.status)}">${escapeHtml(r.status.replace(/_/g, ' '))}</span></td>
        <td class="record-actions">${editable
          ? `<button type="button" class="btn btn-sm btn-outline js-edit-record" data-label="${escapeHtml(r.label_id)}">Edit</button>
             ${deleteButton}`
          : '<span class="record-locked">Controlled</span>'}</td>
      </tr>`;
    }).join('');
  }

  function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>'"]/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;',"'":'&#39;','"':'&quot;'}[c]));
  }

  async function openEditRecord(record) {
    editingLabelId = record.label_id;
    document.getElementById('lbl-area-tag').textContent = record.area_name;
    document.getElementById('lbl-id-value').textContent = record.label_id;
    document.getElementById('f-label-id').value = record.label_id;
    document.getElementById('f-area-id').value = record.area_id;
    document.getElementById('f-area-display').textContent = record.area_name;
    document.getElementById('f-pn-search').value = '';
    document.getElementById('f-pn-id').value = record.part_master_id || '';
    document.getElementById('f-pn-number').value = record.part_number;
    document.getElementById('f-pn-disp-num').textContent = record.part_number;
    document.getElementById('f-pn-disp-desc').textContent = record.pn_desc || '';
    document.getElementById('f-pn-selected').classList.remove('hidden');
    document.getElementById('f-unit-display').textContent = record.unit;
    document.getElementById('f-unit').value = record.unit;
    document.getElementById('f-qty').value = formatQuantity(record.quantity);
    document.getElementById('f-obs').value = record.observation || '';
    document.getElementById('btn-submit').textContent = 'UPDATE ENTRY';
    formError.classList.add('hidden');
    labelForm.classList.remove('hidden');
    labelForm.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  document.getElementById('entry-records-body').addEventListener('click', async e => {
    const edit = e.target.closest('.js-edit-record');
    if (edit) {
      const res = await API.get(`/api/label.php?action=check&inventory_id=${inventoryId}&id=${encodeURIComponent(edit.dataset.label)}`);
      if (res.ok && res.data.record) openEditRecord({ ...res.data.record, area_name: res.data.label.area_name });
      else alert(res.msg || 'Unable to load record.');
      return;
    }
    const del = e.target.closest('.js-delete-record');
    if (del && confirm(`Delete entry ${del.dataset.label}? This cannot be undone.`)) {
      const res = await API.post('/api/label.php?action=delete', {
        inventory_id: inventoryId,
        label_id: del.dataset.label
      });
      if (!res.ok) alert(res.msg); else loadRecords();
    }
  });

  document.getElementById('btn-refresh-records').addEventListener('click', loadRecords);

  // ── Camera ────────────────────────────────────────────────────────────────
  initCamera({
    btnEl:    document.getElementById('btn-camera'),
    modalEl:  document.getElementById('cam-modal'),
    videoEl:  document.getElementById('cam-video'),
    canvasEl: document.getElementById('cam-canvas'),
    statusEl: document.getElementById('cam-status'),
    closeEl:  document.getElementById('cam-close'),
    onScan:   (val) => { scanInput.value = val; lookupLabel(val); }
  });

})();
