/**
 * modules/precios/frontend/precios.js
 *
 * Módulo de Actualización de Precios — lógica frontend.
 *
 * Responsabilidades:
 *  1. Gestión de tabs internos (Unitario / Masivo)
 *  2. Toggle Dry-Run con feedback visual
 *  3. Cálculo de descuento en tiempo real
 *  4. Drag & Drop para planillas XLSX / CSV
 *  5. Lógica de preview (dry-run) → modal de doble confirmación → envío real
 *  6. Renderizado de resultados en tarjetas
 */

(function PreciosModule() {
  'use strict';

  // ── Configuración ──────────────────────────────────────────────
  const API_BASE    = '/modules/precios/backend/controller.php';
  const FLOOR_PRICE = 1990;

  // Admin token leído desde meta tag o variable global (inyectado por PHP)
  const getAdminToken = () =>
    document.querySelector('meta[name="x-admin-token"]')?.content ??
    window.__ADMIN_TOKEN ?? '';

  // ── Estado ─────────────────────────────────────────────────────
  const state = {
    isDryRun:       true,
    bulkFile:       null,
    previewDataUnit: null,
    previewDataBulk: null,
    pendingAction:  null, // 'unit' | 'bulk'
  };

  // ── Referencias DOM ────────────────────────────────────────────
  const $ = (selector, parent = document) => parent.querySelector(selector);
  const $$ = (selector, parent = document) => [...parent.querySelectorAll(selector)];

  let dom = {};

  function cacheDom() {
    dom = {
      // Toggles y alertas
      dryrunCheckbox:    $('#precios-dryrun'),
      alertReal:         $('#precios-alert-real'),

      // Tabs
      tabUnit:           $('#ptab-unit'),
      tabBulk:           $('#ptab-bulk'),
      panelUnit:         $('#ptab-panel-unit'),
      panelBulk:         $('#ptab-panel-bulk'),

      // Formulario unitario
      formUnit:          $('#form-precio-unit'),
      puSku:             $('#pu-sku'),
      puPrice:           $('#pu-price'),
      puSalePrice:       $('#pu-sale-price'),
      puDateFrom:        $('#pu-date-from'),
      puDateTo:          $('#pu-date-to'),
      discountPreview:   $('#pu-discount-preview'),
      discountPill:      $('#pu-discount-pill'),
      discountText:      $('#pu-discount-text'),
      btnUnitSubmit:     $('#btn-precio-unit-submit'),
      btnUnitLabel:      $('#btn-precio-unit-label'),
      btnUnitSpinner:    $('#btn-precio-unit-submit .btn-spinner'),
      resultUnit:        $('#precio-unit-result'),
      resultUnitInner:   $('#precio-unit-result-inner'),

      // Carga masiva
      dropzone:          $('#precios-dropzone'),
      dropzoneText:      $('.dropzone-text', $('#precios-dropzone')),
      fileInput:         $('#precios-file-input'),
      btnBrowse:         $('#btn-precios-browse'),
      filePreview:       $('#selected-file-info') || $('#precios-file-preview'),
      fileName:          $('#precios-file-name'),
      fileSize:          $('#precios-file-size'),
      btnFileClear:      $('#btn-precios-file-clear'),
      btnBulkPreview:    $('#btn-precio-bulk-preview'),
      btnBulkSubmit:     $('#btn-precio-bulk-submit'),
      btnBulkLabel:      $('#btn-precio-bulk-label'),
      btnBulkSpinnerPrev:$('.btn-spinner--preview'),
      btnBulkSpinnerBulk:$('.btn-spinner--bulk'),
      resultBulk:        $('#precio-bulk-result'),
      resultBulkInner:   $('#precio-bulk-result-inner'),

      // Modal
      modal:             $('#modal-precio-confirm'),
      modalSkusCount:    $('#pmodal-skus-count'),
      modalMinPrice:     $('#pmodal-min-price'),
      modalMaxDiscount:  $('#pmodal-max-discount'),
      modalRejectedWrap: $('#pmodal-rejected-wrap'),
      modalRejectedCount:$('#pmodal-rejected-count'),
      modalRejectedList: $('#pmodal-rejected-list'),
      modalConfirmCheck: $('#pmodal-confirm-check-input'),
      btnModalCancel:    $('#btn-pmodal-cancel'),
      btnModalConfirm:   $('#btn-pmodal-confirm'),
    };
  }

  // ─────────────────────────────────────────────────────────────────
  // INICIALIZACIÓN
  // ─────────────────────────────────────────────────────────────────

  function init() {
    // Esperar a que la pestaña de precios sea visible
    const tabBtn = document.getElementById('tab-btn-precios');
    if (!tabBtn) return; // La pestaña no existe (sin permisos)

    cacheDom();
    bindEvents();
    syncDryRunUI();
    updateUnitButtonLabel();
  }

  // ─────────────────────────────────────────────────────────────────
  // EVENTOS
  // ─────────────────────────────────────────────────────────────────

  function bindEvents() {
    // Toggle Dry-Run
    dom.dryrunCheckbox?.addEventListener('change', () => {
      state.isDryRun = dom.dryrunCheckbox.checked;
      syncDryRunUI();
      updateUnitButtonLabel();
      updateBulkButtonLabel();
    });

    // Tabs internos
    dom.tabUnit?.addEventListener('click', () => switchTab('unit'));
    dom.tabBulk?.addEventListener('click', () => switchTab('bulk'));

    // Descuento en tiempo real
    dom.puPrice?.addEventListener('input', updateDiscountPreview);
    dom.puSalePrice?.addEventListener('input', updateDiscountPreview);

    // Formulario unitario
    dom.formUnit?.addEventListener('submit', handleUnitSubmit);

    // Dropzone
    setupDropzone();

    // Botones masivos
    dom.btnBulkPreview?.addEventListener('click', handleBulkPreview);
    dom.btnBulkSubmit?.addEventListener('click', () => openModal('bulk'));

    // Modal
    dom.btnModalCancel?.addEventListener('click', closeModal);
    dom.btnModalConfirm?.addEventListener('click', handleModalConfirm);
    dom.modalConfirmCheck?.addEventListener('change', () => {
      if (dom.btnModalConfirm) {
        dom.btnModalConfirm.disabled = !dom.modalConfirmCheck.checked;
      }
    });

    // Cerrar modal con Escape
    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && !dom.modal?.hidden) closeModal();
    });

    // Cerrar modal al clic en backdrop
    dom.modal?.addEventListener('click', (e) => {
      if (e.target === dom.modal) closeModal();
    });
  }

  // ─────────────────────────────────────────────────────────────────
  // TABS INTERNOS
  // ─────────────────────────────────────────────────────────────────

  function switchTab(tab) {
    const isUnit = tab === 'unit';
    dom.tabUnit?.classList.toggle('active', isUnit);
    dom.tabBulk?.classList.toggle('active', !isUnit);
    dom.tabUnit?.setAttribute('aria-selected', String(isUnit));
    dom.tabBulk?.setAttribute('aria-selected', String(!isUnit));
    if (dom.panelUnit) dom.panelUnit.hidden = !isUnit;
    if (dom.panelBulk) dom.panelBulk.hidden = isUnit;
  }

  // ─────────────────────────────────────────────────────────────────
  // DRY-RUN UI
  // ─────────────────────────────────────────────────────────────────

  function syncDryRunUI() {
    if (dom.alertReal) {
      dom.alertReal.hidden = state.isDryRun;
    }
  }

  function updateUnitButtonLabel() {
    if (dom.btnUnitLabel) {
      dom.btnUnitLabel.textContent = state.isDryRun
        ? 'Simular Actualización'
        : 'Actualizar Precio';
    }
    if (dom.btnUnitSubmit) {
      dom.btnUnitSubmit.classList.toggle('btn-precio-real', !state.isDryRun);
    }
  }

  function updateBulkButtonLabel() {
    if (dom.btnBulkLabel) {
      dom.btnBulkLabel.textContent = state.isDryRun
        ? 'Simular Carga'
        : 'Enviar a Falabella';
    }
  }

  // ─────────────────────────────────────────────────────────────────
  // DESCUENTO EN TIEMPO REAL
  // ─────────────────────────────────────────────────────────────────

  function updateDiscountPreview() {
    const price     = parseCLPInput(dom.puPrice?.value ?? '');
    const salePrice = parseCLPInput(dom.puSalePrice?.value ?? '');

    if (price === null || salePrice === null || salePrice <= 0) {
      if (dom.discountPreview) dom.discountPreview.hidden = true;
      return;
    }

    if (dom.discountPreview) dom.discountPreview.hidden = false;

    const discountPct = ((price - salePrice) / price) * 100;
    const minAllowed  = Math.floor(price * 0.40);
    const isWarn      = salePrice >= price || salePrice < minAllowed || salePrice < FLOOR_PRICE;

    if (dom.discountPill) {
      dom.discountPill.classList.toggle('discount-warn', isWarn);
    }

    if (dom.discountText) {
      if (isWarn) {
        if (salePrice >= price) {
          dom.discountText.textContent = '⚠ Oferta debe ser menor al precio normal';
        } else if (salePrice < FLOOR_PRICE) {
          dom.discountText.textContent = `⚠ Precio oferta mínimo: $${formatCLP(FLOOR_PRICE)}`;
        } else {
          dom.discountText.textContent = `⚠ Oferta mínima: $${formatCLP(minAllowed)} (40%)`;
        }
      } else {
        dom.discountText.textContent = `${discountPct.toFixed(1)}% descuento · Oferta: $${formatCLP(salePrice)}`;
      }
    }
  }

  // ─────────────────────────────────────────────────────────────────
  // FORMULARIO UNITARIO
  // ─────────────────────────────────────────────────────────────────

  async function handleUnitSubmit(e) {
    e.preventDefault();

    const sku       = dom.puSku?.value.trim() ?? '';
    const priceRaw  = dom.puPrice?.value.trim() ?? '';
    const saleRaw   = dom.puSalePrice?.value.trim() ?? '';
    const dateFrom  = dom.puDateFrom?.value ?? '';
    const dateTo    = dom.puDateTo?.value ?? '';

    if (!sku || !priceRaw) {
      showUnitResult({ success: false, message: 'SKU y Precio Normal son obligatorios.' });
      return;
    }

    if (state.isDryRun) {
      await executeUnitAction('preview_unit', { sku, price: priceRaw, sale_price: saleRaw, date_from: dateFrom, date_to: dateTo });
    } else {
      // Primero hacer preview para el modal
      setUnitLoading(true);
      try {
        const previewRes = await callApi('preview_unit', { sku, price: priceRaw, sale_price: saleRaw, date_from: dateFrom, date_to: dateTo });
        state.previewDataUnit = { sku, price: priceRaw, sale_price: saleRaw, date_from: dateFrom, date_to: dateTo, preview: previewRes };
        openModal('unit', previewRes);
      } catch (err) {
        showUnitResult({ success: false, message: err.message });
      } finally {
        setUnitLoading(false);
      }
    }
  }

  async function executeUnitAction(action, payload) {
    setUnitLoading(true);
    try {
      const result = await callApi(action, payload);
      showUnitResult(result);
      if (result.success && !state.isDryRun) {
        dom.formUnit?.reset();
        state.previewDataUnit = null;
      }
    } catch (err) {
      showUnitResult({ success: false, message: err.message });
    } finally {
      setUnitLoading(false);
    }
  }

  function setUnitLoading(loading) {
    if (dom.btnUnitSubmit)  dom.btnUnitSubmit.disabled  = loading;
    if (dom.btnUnitSpinner) dom.btnUnitSpinner.hidden    = !loading;
  }

  // ─────────────────────────────────────────────────────────────────
  // DROPZONE
  // ─────────────────────────────────────────────────────────────────

  function setupDropzone() {
    const dz = dom.dropzone;
    if (!dz) return;

    // Click en el botón "Examinar" dispara el input
    dom.btnBrowse?.addEventListener('click', (e) => {
      e.stopPropagation();
      dom.fileInput?.click();
    });

    // Drag eventos
    dz.addEventListener('dragenter', (e) => { e.preventDefault(); dz.classList.add('drag-over'); });
    dz.addEventListener('dragover',  (e) => { e.preventDefault(); });
    dz.addEventListener('dragleave', (e) => {
      if (!dz.contains(e.relatedTarget)) dz.classList.remove('drag-over');
    });
    dz.addEventListener('drop', (e) => {
      e.preventDefault();
      dz.classList.remove('drag-over');
      const file = e.dataTransfer?.files[0];
      if (file) setFile(file);
    });

    // Teclado
    dz.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); dom.fileInput?.click(); }
    });

    // Input file
    dom.fileInput?.addEventListener('change', (e) => {
      const file = e.target.files?.[0];
      if (file) setFile(file);
    });

    // Limpiar
    dom.btnFileClear?.addEventListener('click', clearFile);
  }

  function setFile(file) {
    const allowed = ['xlsx', 'xls', 'csv'];
    const ext = file.name.split('.').pop()?.toLowerCase() ?? '';
    if (!allowed.includes(ext)) {
      showBulkResult({ success: false, message: `Formato no soportado: .${ext}. Usa .xlsx o .csv` });
      return;
    }

    state.bulkFile = file;

    // Feedback visual: Ocultar texto del dropzone y mostrar mensaje de éxito
    if (dom.dropzoneText) dom.dropzoneText.style.display = 'none';
    if (dom.fileName)     dom.fileName.textContent       = `📄 ${file.name} cargado`;
    if (dom.fileSize)     dom.fileSize.textContent       = formatBytes(file.size);
    if (dom.filePreview) {
      dom.filePreview.style.display = 'flex';
      dom.filePreview.hidden        = false;
    }
    if (dom.btnBulkPreview) dom.btnBulkPreview.disabled = false;
    if (dom.btnBulkSubmit) {
      dom.btnBulkSubmit.hidden   = true;
      dom.btnBulkSubmit.disabled = true;
    }

    // Limpiar resultado anterior
    if (dom.resultBulk) dom.resultBulk.hidden = true;
    state.previewDataBulk = null;
  }

  function clearFile() {
    state.bulkFile = null;
    state.previewDataBulk = null;
    if (dom.filePreview) {
      dom.filePreview.style.display = 'none';
      dom.filePreview.hidden        = true;
    }
    if (dom.dropzoneText) dom.dropzoneText.style.display = '';
    if (dom.fileInput)   dom.fileInput.value            = '';
    if (dom.btnBulkPreview) dom.btnBulkPreview.disabled = true;
    if (dom.btnBulkSubmit) {
      dom.btnBulkSubmit.hidden   = true;
      dom.btnBulkSubmit.disabled = true;
    }
    if (dom.resultBulk) dom.resultBulk.hidden = true;
  }

  // ─────────────────────────────────────────────────────────────────
  // CARGA MASIVA — PREVIEW
  // ─────────────────────────────────────────────────────────────────

  async function handleBulkPreview() {
    if (!state.bulkFile) return;

    setBulkLoading('preview', true);
    try {
      const result = await callApiWithFile('preview_bulk', state.bulkFile);
      state.previewDataBulk = result;
      showBulkResult(result);

      if (result.success && !state.isDryRun && (result.sku_count ?? 0) > 0) {
        // Habilitar botón de envío real
        if (dom.btnBulkSubmit) {
          dom.btnBulkSubmit.hidden   = false;
          dom.btnBulkSubmit.disabled = false;
        }
      } else if (result.success && state.isDryRun) {
        // En dry-run el preview ya es el resultado final
        if (dom.btnBulkSubmit) dom.btnBulkSubmit.hidden = true;
      }
    } catch (err) {
      showBulkResult({ success: false, message: err.message });
    } finally {
      setBulkLoading('preview', false);
    }
  }

  function setBulkLoading(which, loading) {
    if (which === 'preview') {
      if (dom.btnBulkPreview)     dom.btnBulkPreview.disabled = loading;
      if (dom.btnBulkSpinnerPrev) dom.btnBulkSpinnerPrev.hidden = !loading;
    } else {
      if (dom.btnBulkSubmit)      dom.btnBulkSubmit.disabled = loading;
      if (dom.btnBulkSpinnerBulk) dom.btnBulkSpinnerBulk.hidden = !loading;
    }
  }

  // ─────────────────────────────────────────────────────────────────
  // MODAL DE DOBLE CONFIRMACIÓN
  // ─────────────────────────────────────────────────────────────────

  function openModal(source, previewData) {
    state.pendingAction = source;

    const data = previewData ??
      (source === 'unit' ? state.previewDataUnit?.preview : state.previewDataBulk);

    const summary   = data?.summary ?? {};
    const rejected  = data?.rejected ?? [];
    const skuCount  = data?.sku_count ?? summary?.total_valid ?? 0;
    const minPrice  = summary?.min_price;
    const maxDisc   = summary?.max_discount_pct;

    // Poblar stats
    if (dom.modalSkusCount)   dom.modalSkusCount.textContent   = skuCount.toLocaleString('es-CL');
    if (dom.modalMinPrice)    dom.modalMinPrice.textContent     = minPrice ? `$${formatCLP(minPrice)}` : '—';
    if (dom.modalMaxDiscount) dom.modalMaxDiscount.textContent  = maxDisc  ? `${maxDisc}%`             : '—';

    // Rechazados
    if (rejected.length > 0 && dom.modalRejectedWrap) {
      dom.modalRejectedWrap.hidden = false;
      if (dom.modalRejectedCount) dom.modalRejectedCount.textContent = rejected.length;
      if (dom.modalRejectedList) {
        dom.modalRejectedList.innerHTML = '';
        rejected.slice(0, 8).forEach((r) => {
          const li = document.createElement('li');
          li.textContent = `${r.sku}: ${r.reason}`;
          dom.modalRejectedList.appendChild(li);
        });
        if (rejected.length > 8) {
          const li = document.createElement('li');
          li.textContent = `… y ${rejected.length - 8} más`;
          li.style.color = '#64748b';
          dom.modalRejectedList.appendChild(li);
        }
      }
    } else if (dom.modalRejectedWrap) {
      dom.modalRejectedWrap.hidden = true;
    }

    // Reset checkbox
    if (dom.modalConfirmCheck)  dom.modalConfirmCheck.checked  = false;
    if (dom.btnModalConfirm)    dom.btnModalConfirm.disabled   = true;

    if (dom.modal) dom.modal.hidden = false;
    document.body.style.overflow = 'hidden';
  }

  function closeModal() {
    if (dom.modal) dom.modal.hidden = true;
    document.body.style.overflow = '';
    state.pendingAction = null;
  }

  async function handleModalConfirm() {
    if (!dom.modalConfirmCheck?.checked) return;
    closeModal();

    if (state.pendingAction === 'unit') {
      const payload = state.previewDataUnit;
      if (!payload) return;
      await executeUnitAction('update_unit', {
        sku:        payload.sku,
        price:      payload.price,
        sale_price: payload.sale_price,
        date_from:  payload.date_from,
        date_to:    payload.date_to,
      });
    } else if (state.pendingAction === 'bulk') {
      if (!state.bulkFile) return;
      setBulkLoading('bulk', true);
      try {
        const result = await callApiWithFile('update_bulk', state.bulkFile);
        showBulkResult(result);
        if (result.success) clearFile();
      } catch (err) {
        showBulkResult({ success: false, message: err.message });
      } finally {
        setBulkLoading('bulk', false);
        if (dom.btnBulkSubmit) dom.btnBulkSubmit.hidden = true;
      }
    }
  }

  // ─────────────────────────────────────────────────────────────────
  // RENDERIZADO DE RESULTADOS
  // ─────────────────────────────────────────────────────────────────

  function showUnitResult(data) {
    if (!dom.resultUnit || !dom.resultUnitInner) return;
    dom.resultUnit.hidden = false;
    dom.resultUnitInner.innerHTML = renderResult(data, 'unit');
  }

  function showBulkResult(data) {
    if (!dom.resultBulk || !dom.resultBulkInner) return;
    dom.resultBulk.hidden = false;
    dom.resultBulkInner.innerHTML = renderResult(data, 'bulk');
  }

  function renderResult(data, _mode) {
    if (!data.success) {
      return `
        <div class="result-alert result-alert-error">
          <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/>
            <line x1="12" y1="16" x2="12.01" y2="16"/>
          </svg>
          ${escHtml(data.message ?? 'Error desconocido')}
        </div>`;
    }

    const summary   = data.summary   ?? {};
    const rejected  = data.rejected  ?? [];
    const stores    = data.stores    ?? [];
    const isDry     = data.dry_run   ?? true;
    const skuCount  = data.sku_count ?? summary.total_valid ?? 0;
    const minPrice  = summary.min_price;
    const maxDisc   = summary.max_discount_pct;

    let html = `
      <div class="result-alert ${isDry ? 'result-alert-warn' : 'result-alert-success'}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
          ${isDry
            ? '<path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>'
            : '<path stroke-linecap="round" stroke-linejoin="round" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/>'}
        </svg>
        ${isDry ? '✓ Simulación completada — sin cambios enviados a Falabella' : '✓ Actualización enviada a Falabella Seller Center'}
      </div>

      <div class="result-card-grid">
        <div class="result-card">
          <div class="result-card-value color-blue">${skuCount.toLocaleString('es-CL')}</div>
          <div class="result-card-label">SKUs ${isDry ? 'detectados' : 'actualizados'}</div>
        </div>
        <div class="result-card">
          <div class="result-card-value color-green">${minPrice ? '$' + formatCLP(minPrice) : '—'}</div>
          <div class="result-card-label">Precio mínimo</div>
        </div>
        <div class="result-card">
          <div class="result-card-value color-amber">${maxDisc ? maxDisc + '%' : '—'}</div>
          <div class="result-card-label">Descuento máximo</div>
        </div>
        <div class="result-card">
          <div class="result-card-value color-red">${rejected.length}</div>
          <div class="result-card-label">Rechazados</div>
        </div>
      </div>`;

    // Estado por tienda (solo en envío real)
    if (stores.length > 0) {
      html += `<div class="store-results-grid">`;
      stores.forEach((s) => {
        html += `
          <div class="store-result-row">
            <span class="store-result-name">${escHtml(s.store)}</span>
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="store-result-status ${s.success ? 'status-ok' : 'status-err'}">
                ${s.success ? 'OK' : 'Error'}
              </span>
              ${s.feed_id ? `<span class="store-result-feedid">${escHtml(s.feed_id)}</span>` : ''}
              ${s.error   ? `<span style="font-size:11px;color:#f87171;">${escHtml(s.error)}</span>` : ''}
            </div>
          </div>`;
      });
      html += `</div>`;
    }

    // Tabla de rechazados
    if (rejected.length > 0) {
      html += `
        <div class="rejected-table-wrap">
          <div class="rejected-table-title">
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/>
              <line x1="12" y1="16" x2="12.01" y2="16"/>
            </svg>
            ${rejected.length} fila(s) rechazada(s) por el Escudo Anti-Fraude
          </div>
          <div class="rejected-list">`;
      rejected.forEach((r) => {
        html += `
          <div class="rejected-item">
            <span class="rejected-sku">${escHtml(r.sku ?? '—')}</span>
            <span class="rejected-reason">${escHtml(r.reason ?? '')}</span>
          </div>`;
      });
      html += `</div></div>`;
    }

    return html;
  }

  // ─────────────────────────────────────────────────────────────────
  // API CALLS
  // ─────────────────────────────────────────────────────────────────

  async function callApi(action, params = {}) {
    const form = new FormData();
    Object.entries(params).forEach(([k, v]) => form.append(k, v ?? ''));
    form.append('admin_token', getAdminToken());

    const res = await fetch(`${API_BASE}?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      body:   form,
    });

    const json = await res.json();
    if (!res.ok && !json.message) {
      throw new Error(`Error HTTP ${res.status}`);
    }
    return json;
  }

  async function callApiWithFile(action, file) {
    const form = new FormData();
    form.append('file', file, file.name);
    form.append('admin_token', getAdminToken());

    const res = await fetch(`${API_BASE}?action=${encodeURIComponent(action)}`, {
      method: 'POST',
      body:   form,
    });

    const json = await res.json();
    if (!res.ok && !json.message) {
      throw new Error(`Error HTTP ${res.status}`);
    }
    return json;
  }

  // ─────────────────────────────────────────────────────────────────
  // UTILIDADES
  // ─────────────────────────────────────────────────────────────────

  function parseCLPInput(val) {
    const cleaned = val.replace(/[$\s.]/g, '').replace(',', '.');
    const n = parseFloat(cleaned);
    return isNaN(n) ? null : Math.round(n);
  }

  function formatCLP(n) {
    return Number(n).toLocaleString('es-CL');
  }

  function formatBytes(bytes) {
    if (bytes < 1024)         return bytes + ' B';
    if (bytes < 1024 * 1024) return (bytes / 1024).toFixed(1) + ' KB';
    return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
  }

  function escHtml(str) {
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  // ─────────────────────────────────────────────────────────────────
  // ARRANQUE
  // ─────────────────────────────────────────────────────────────────

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

})();
