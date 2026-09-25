// ============================================================
// SUPRAJIT INVENTORY APP — Core JS utilities
// ============================================================

// Never throws: a lost connection or a non-JSON error page comes back as { ok:false, msg }
// so buttons are re-enabled and the user sees what happened.
async function apiCall(url, options) {
  let r;
  try {
    r = await fetch(url, { credentials: 'same-origin', ...options });
  } catch (e) {
    return { ok: false, msg: 'No connection — check the Wi-Fi and try again.', data: null };
  }
  if (r.redirected && r.url.includes('/login.php')) {
    return { ok: false, msg: 'Your session has expired — please log in again.', data: null };
  }
  try {
    return await r.json();
  } catch (e) {
    return { ok: false, msg: `Server error (${r.status}) — please try again.`, data: null };
  }
}

const API = {
  get(url) {
    return apiCall(url);
  },
  post(url, data) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    return apiCall(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf },
      body: JSON.stringify(data)
    });
  }
};

// Same list as WHOLE_UNITS in config.php: pieces and rolls take whole numbers, every other unit takes 1 decimal.
const WHOLE_UNITS = ['PCS', 'PC', 'PCE', 'ST', 'STK', 'STCK', 'STUECK', 'STÜCK', 'EA', 'EACH', 'ROL'];
function unitIsWhole(unit) {
  return WHOLE_UNITS.includes(String(unit || '').trim().toUpperCase());
}

// ── PN Autocomplete (shared) ──────────────────────────────────────────────────
function initPNSearch({ searchEl, dropdownEl, selectedEl, numEl, descEl, clearEl,
                        idHiddenEl, numHiddenEl, unitDisplayEl, unitHiddenEl,
                        onSelect }) {
  let debounce;

  searchEl.addEventListener('input', () => {
    clearTimeout(debounce);
    const q = searchEl.value.trim();
    if (q.length < 2) { dropdownEl.classList.add('hidden'); return; }
    debounce = setTimeout(async () => {
      const res = await API.get(`/api/pn.php?q=${encodeURIComponent(q)}`);
      if (!res.ok || !res.data.length) { dropdownEl.classList.add('hidden'); return; }
      dropdownEl.replaceChildren(...res.data.map(p => {
        const option = document.createElement('div');
        option.className = 'pn-option';
        option.dataset.id = p.id;
        option.dataset.pn = p.part_number;
        option.dataset.desc = p.description || '';
        option.dataset.unit = p.unit;
        option.dataset.decimal = p.allow_decimal;
        for (const [className, value] of [['pn-option-num', p.part_number], ['pn-option-desc', p.description || ''], ['pn-option-unit', p.unit]]) {
          const span = document.createElement('span');
          span.className = className;
          span.textContent = value;
          option.appendChild(span);
        }
        return option;
      }));
      dropdownEl.classList.remove('hidden');
    }, 200);
  });

  dropdownEl.addEventListener('click', e => {
    const opt = e.target.closest('.pn-option');
    if (!opt) return;
    selectPN(opt.dataset);
  });

  function selectPN(d) {
    idHiddenEl.value  = d.id;
    numHiddenEl.value = d.pn;
    numEl.textContent = d.pn;
    descEl.textContent = d.desc || '';
    if (unitDisplayEl) unitDisplayEl.textContent = d.unit || '—';
    if (unitHiddenEl)  unitHiddenEl.value = d.unit || '';
    searchEl.value = '';
    dropdownEl.classList.add('hidden');
    selectedEl.classList.remove('hidden');
    if (onSelect) onSelect(d);
  }

  if (clearEl) {
    clearEl.addEventListener('click', () => {
      idHiddenEl.value = '';
      numHiddenEl.value = '';
      if (unitDisplayEl) unitDisplayEl.textContent = '—';
      if (unitHiddenEl)  unitHiddenEl.value = '';
      selectedEl.classList.add('hidden');
      searchEl.value = '';
      searchEl.focus();
    });
  }

  // Close dropdown on outside click
  document.addEventListener('click', e => {
    if (!searchEl.contains(e.target) && !dropdownEl.contains(e.target))
      dropdownEl.classList.add('hidden');
  });
}

// ── Camera barcode scan ───────────────────────────────────────────────────────
function initCamera({ btnEl, modalEl, videoEl, canvasEl, statusEl, closeEl, onScan }) {
  let stream, scanning = false;

  btnEl.addEventListener('click', async () => {
    modalEl.classList.remove('hidden');
    statusEl.textContent = 'Starting camera…';
    try {
      stream = await navigator.mediaDevices.getUserMedia({
        video: { facingMode: 'environment' }
      });
      videoEl.srcObject = stream;
      await videoEl.play();
      statusEl.textContent = 'Point camera at barcode…';
      scanning = true;
      tick();
    } catch(e) {
      statusEl.textContent = 'Camera error: ' + e.message;
    }
  });

  function tick() {
    if (!scanning) return;
    if (videoEl.readyState !== videoEl.HAVE_ENOUGH_DATA) {
      requestAnimationFrame(tick); return;
    }
    const ctx = canvasEl.getContext('2d');
    canvasEl.width  = videoEl.videoWidth;
    canvasEl.height = videoEl.videoHeight;
    ctx.drawImage(videoEl, 0, 0);
    // Use BarcodeDetector if available
    if ('BarcodeDetector' in window) {
      const bd = new BarcodeDetector({ formats: ['code_128','code_39','qr_code'] });
      bd.detect(canvasEl).then(codes => {
        if (codes.length > 0) {
          const val = codes[0].rawValue;
          stopCamera();
          onScan(val.trim().toUpperCase());
        } else {
          requestAnimationFrame(tick);
        }
      });
    } else {
      scanning = false;
      if (stream) stream.getTracks().forEach(t => t.stop());
      statusEl.textContent = 'Camera barcode scanning is not supported here. Please type the label manually.';
    }
  }

  function stopCamera() {
    scanning = false;
    if (stream) stream.getTracks().forEach(t => t.stop());
    modalEl.classList.add('hidden');
  }

  closeEl.addEventListener('click', stopCamera);
}

// ── Flash success then reset ──────────────────────────────────────────────────
function showSuccess(flashEl, msgEl, message, onDone, delay=2000) {
  msgEl.textContent = message;
  flashEl.classList.remove('hidden');
  setTimeout(() => {
    flashEl.classList.add('hidden');
    if (onDone) onDone();
  }, delay);
}
