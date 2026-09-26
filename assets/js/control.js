// ============================================================
// Control screen logic
// ============================================================

(function() {
  const scanInput    = document.getElementById('ctrl-scan');
  const feedback     = document.getElementById('ctrl-feedback');
  const recordDiv    = document.getElementById('ctrl-record');
  const notFound     = document.getElementById('ctrl-not-found');
  const successDiv   = document.getElementById('ctrl-success');
  const successMsg   = document.getElementById('ctrl-success-msg');
  const editForm     = document.getElementById('ctrl-edit-form');
  const ctrlActions  = document.getElementById('ctrl-actions');
  const alreadyDone  = document.getElementById('ctrl-already-done');
  const editError    = document.getElementById('ctrl-edit-error');
  const inventoryId  = document.getElementById('inventory-id').value;

  let currentRecord  = null;
  let recorrecting   = false; // editing a label that is already controlled

  // ── Scan ──────────────────────────────────────────────────────────────────
  scanInput.addEventListener('keydown', e => {
    if (e.key === 'Enter') fetchRecord(scanInput.value.trim().toUpperCase());
  });

  async function fetchRecord(id) {
    if (!id) return;
    feedback.textContent = 'Loading…';
    recordDiv.classList.add('hidden');
    notFound.classList.add('hidden');
    successDiv.classList.add('hidden');

    const res = await API.get(`/api/control.php?action=fetch&inventory_id=${inventoryId}&id=${encodeURIComponent(id)}`);

    if (!res.ok) {
      feedback.textContent = '';
      if (res.msg.includes('not found') || res.msg.includes('not entered')) {
        notFound.classList.remove('hidden');
      } else {
        feedback.textContent = '⚠️ ' + res.msg;
      }
      return;
    }

    currentRecord = res.data;
    feedback.textContent = '';
    renderRecord(res.data);
    recordDiv.classList.remove('hidden');
  }

  function renderRecord(r) {
    document.getElementById('c-area-tag').textContent  = r.area_name;
    document.getElementById('c-label-id').textContent  = r.label_id;
    document.getElementById('c-pn').textContent        = r.part_number;
    document.getElementById('c-pn-desc').textContent   = r.pn_desc || '';
    document.getElementById('c-qty').textContent       = formatQty(r.quantity);
    document.getElementById('c-unit').textContent      = r.unit;
    document.getElementById('c-obs').textContent       = r.observation || 'No observation';
    document.getElementById('c-enteredby').textContent = r.entered_by_name;
    document.getElementById('c-enteredat').textContent = r.entered_at;

    const badge = document.getElementById('c-status-badge');
    const statusMap = {
      waiting_control: { cls: 'badge--orange', txt: 'Waiting Control' },
      controlled:      { cls: 'badge--green',  txt: 'Controlled' },
      controlled_corrected: { cls: 'badge--red', txt: 'Corrected' }
    };
    const s = statusMap[r.status] || { cls: '', txt: r.status };
    badge.className = `status-badge badge ${s.cls}`;
    badge.textContent = s.txt;

    // Reset UI state
    editForm.classList.add('hidden');
    ctrlActions.classList.remove('hidden');
    alreadyDone.classList.add('hidden');
    editError.classList.add('hidden');

    if (r.controlled) {
      const doneInfo = document.getElementById('ctrl-already-info');
      doneInfo.textContent = ` Controlled by ${r.controlled_by_name} at ${r.controlled_at}.`;
      alreadyDone.classList.remove('hidden');
      ctrlActions.classList.add('hidden');
    }
  }

  function formatQty(v) {
    const n = parseFloat(v);
    return n.toLocaleString('fr-FR', { maximumFractionDigits: 1, useGrouping: false });
  }

  // ── Validate ──────────────────────────────────────────────────────────────
  document.getElementById('btn-validate').addEventListener('click', async () => {
    if (!currentRecord) return;
    const btn = document.getElementById('btn-validate');
    btn.disabled = true; btn.textContent = 'Validating…';

    const res = await API.post('/api/control.php?action=validate', {
      inventory_id: inventoryId,
      label_id: currentRecord.label_id
    });

    btn.disabled = false; btn.textContent = '✅ VALIDATE';

    if (!res.ok) { feedback.textContent = '⚠️ ' + res.msg; return; }

    recordDiv.classList.add('hidden');
    scanInput.value = '';
    showSuccess(successDiv, successMsg, res.msg, () => scanInput.focus(), 2500);
  });

  // ── Edit toggle ───────────────────────────────────────────────────────────
  document.getElementById('btn-edit').addEventListener('click', () => openEditForm(false));
  document.getElementById('btn-recorrect').addEventListener('click', () => openEditForm(true));

  function openEditForm(recorrect) {
    if (!currentRecord) return;
    recorrecting = recorrect;
    document.getElementById('ctrl-edit-title').textContent =
      recorrect ? '✏️ Correct Controlled Label' : '✏️ Edit Record Before Validating';
    document.getElementById('btn-save-validate').textContent = recorrect ? 'SAVE CORRECTION' : 'SAVE & VALIDATE';
    editForm.classList.remove('hidden');
    ctrlActions.classList.add('hidden');
    alreadyDone.classList.add('hidden');

    // Pre-fill edit form with current values
    document.getElementById('e-pn-search').value = '';
    document.getElementById('e-pn-id').value     = currentRecord.part_master_id || '';
    document.getElementById('e-pn-number').value = currentRecord.part_number;
    document.getElementById('e-pn-disp-num').textContent  = currentRecord.part_number;
    document.getElementById('e-pn-disp-desc').textContent = currentRecord.pn_desc || '';
    document.getElementById('e-pn-selected').classList.remove('hidden');
    document.getElementById('e-unit').textContent  = currentRecord.unit;
    document.getElementById('e-unit-val').value    = currentRecord.unit;
    document.getElementById('e-qty').value         = formatQty(currentRecord.quantity);
    document.getElementById('e-obs').value         = currentRecord.observation || '';
    document.getElementById('e-qty').focus();
  }

  // ── Edit PN autocomplete ─────────────────────────────────────────────────
  initPNSearch({
    searchEl:     document.getElementById('e-pn-search'),
    dropdownEl:   document.getElementById('e-pn-dropdown'),
    selectedEl:   document.getElementById('e-pn-selected'),
    numEl:        document.getElementById('e-pn-disp-num'),
    descEl:       document.getElementById('e-pn-disp-desc'),
    clearEl:      document.getElementById('e-btn-pn-clear'),
    idHiddenEl:   document.getElementById('e-pn-id'),
    numHiddenEl:  document.getElementById('e-pn-number'),
    unitDisplayEl:document.getElementById('e-unit'),
    unitHiddenEl: document.getElementById('e-unit-val'),
  });

  // ── Save & Validate ───────────────────────────────────────────────────────
  document.getElementById('btn-save-validate').addEventListener('click', async () => {
    if (!currentRecord) return;
    editError.classList.add('hidden');

    const pn  = document.getElementById('e-pn-number').value;
    const qty = document.getElementById('e-qty').value;
    const unit = document.getElementById('e-unit-val').value;

    if (!pn)  { editError.textContent = 'Part Number required.'; editError.classList.remove('hidden'); return; }
    if (!qty) { editError.textContent = 'Quantity required.'; editError.classList.remove('hidden'); return; }

    const btn = document.getElementById('btn-save-validate');
    btn.disabled = true; btn.textContent = 'Saving…';

    const res = await API.post(`/api/control.php?action=${recorrecting ? 'recorrect' : 'edit_validate'}`, {
      inventory_id:    inventoryId,
      label_id:       currentRecord.label_id,
      updated_at:     currentRecord.updated_at,
      part_master_id: document.getElementById('e-pn-id').value,
      part_number:    pn,
      quantity:       qty,
      unit:           unit,
      observation:    document.getElementById('e-obs').value,
    });

    btn.disabled = false; btn.textContent = recorrecting ? 'SAVE CORRECTION' : 'SAVE & VALIDATE';

    if (!res.ok) {
      editError.textContent = res.msg;
      editError.classList.remove('hidden');
      return;
    }

    recordDiv.classList.add('hidden');
    scanInput.value = '';
    showSuccess(successDiv, successMsg, res.msg, () => scanInput.focus(), 2500);
  });

  // ── Camera ────────────────────────────────────────────────────────────────
  initCamera({
    btnEl:    document.getElementById('ctrl-camera'),
    modalEl:  document.getElementById('cam-modal'),
    videoEl:  document.getElementById('cam-video'),
    canvasEl: document.getElementById('cam-canvas'),
    statusEl: document.getElementById('cam-status'),
    closeEl:  document.getElementById('cam-close'),
    onScan:   (val) => { scanInput.value = val; fetchRecord(val); }
  });

})();
