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

  // State
  let currentArea = null;

  // ── Scan / lookup ─────────────────────────────────────────────────────────
  scanInput.addEventListener('keydown', e => {
    if (e.key === 'Enter') lookupLabel(scanInput.value.trim().toUpperCase());
  });

  async function lookupLabel(id) {
    if (!id) return;
    feedback.textContent = 'Looking up…';
    const res = await API.get(`/api/label.php?action=check&id=${encodeURIComponent(id)}`);

    if (!res.ok) {
      feedback.textContent = '⚠️ ' + res.msg;
      return;
    }

    if (!res.data.is_new) {
      // Show duplicate modal
      const r = res.data.record;
      dupDetail.innerHTML = `
        <b>Label:</b> ${r.label_id}<br>
        <b>Area:</b> ${res.data.label.area_name}<br>
        <b>PN:</b> ${r.part_number}<br>
        <b>Qty:</b> ${r.quantity} ${r.unit}<br>
        <b>Entered by:</b> ${r.entered_by_name}<br>
        <b>At:</b> ${r.entered_at}<br>
        <b>Status:</b> ${r.status.replace(/_/g,' ').toUpperCase()}
      `;
      dupModal.classList.remove('hidden');
      return;
    }

    // New label — populate form
    const lbl = res.data.label;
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
      // Set step based on decimal permission
      const qtyInput = document.getElementById('f-qty');
      qtyInput.step = d.decimal === '1' ? '0.001' : '1';
      setTimeout(() => qtyInput.focus(), 50);
    }
  });

  // ── Form submit ───────────────────────────────────────────────────────────
  entryForm.addEventListener('submit', async e => {
    e.preventDefault();
    formError.classList.add('hidden');

    const data = {
      label_id:      document.getElementById('f-label-id').value,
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

    const btn = document.getElementById('btn-submit');
    btn.disabled = true;
    btn.textContent = 'Submitting…';

    const res = await API.post('/api/label.php?action=submit', data);

    btn.disabled = false;
    btn.textContent = 'SUBMIT ENTRY';

    if (!res.ok) { showErr(res.msg); return; }

    labelForm.classList.add('hidden');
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
    // Admin can view the record (just close for now)
    scanInput.value = '';
    scanInput.focus();
  });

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
