/**
 * core.js — Falabella Unified Catalog: Núcleo y Utilidades Compartidas
 * Vanilla JS ES6+
 */
window.Falabella = window.Falabella || {};

Falabella.Core = (function () {
  'use strict';

  // ── Constantes del Sistema ────────────────────────────────────────────────
  const ALL_STORES = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
  const PAGE_SIZE = 30; // 30 modelos por página

  // ── Rutas de la API ────────────────────────────────────────────────────────
  const API = {
    sync:                 '/api/sync.php',
    clean:                '/api/clean.php',
    getCatalog:           '/api/get_catalog.php',
    getFeeds:             '/api/get_feeds.php',
    getFeedDetail:        '/api/get_feed_detail.php',
    bulkStockUpload:      '/api/bulk_stock_upload.php',
    syncLadyGenny:        '/api/sync_ladygenny.php',
    bulkStatus:           '/api/bulk_status.php',
    testSingleProduct:    '/api/test_single_product.php',
  };

  // ── Estado global de la aplicación ────────────────────────────────────────
  const State = {
    catalog:                  [],
    filtered:                 [],
    selectedStore:            'all',
    selectedStatus:           'all',
    sortBy:                   'sku-asc',
    searchQuery:              '',
    currentPage:              1,
    pageSize:                 PAGE_SIZE,
    syncing:                  false,
    cleaning:                 false,
    lastSyncedAt:             null,
    totalModels:              0,
    totalVariants:            0,
    totalStock:               0,
    statusCounts:             { active: 0, inactive: 0, deleted: 0, other: 0 },
    expandedCards:            new Set(),
    allExpanded:              false,
    feedHistoryFeeds:         [],
    feedHistoryStoreFailures: [],
    feedSearchQuery:          '',
    feedType:                 'ProductCreate',
    feedSortKey:              'created',
    feedSortDirection:        'desc',
  };

  // ── Referencias al DOM ────────────────────────────────────────────────────
  const $ = id => document.getElementById(id);

  const DOM = {
    // Toolbar
    get btnSync()          { return $('btn-sync'); },
    get btnSyncToggle()    { return $('btn-sync-toggle'); },
    get syncMenu()         { return $('sync-menu'); },
    get btnSyncQuickOpt()  { return $('btn-sync-quick-opt'); },
    get btnSyncFullOpt()   { return $('btn-sync-full-opt'); },
    get btnClean()         { return $('btn-clean'); },
    get statusDot()        { return $('status-dot'); },
    get statusText()       { return $('status-text'); },
    get progressWrap()     { return $('progress-bar-wrap'); },
    get progressFill()     { return $('progress-bar-fill'); },

    // Stats
    get statModels()       { return $('stat-models'); },
    get statVariants()     { return $('stat-variants'); },
    get statStock()        { return $('stat-stock'); },
    get statLastSync()     { return $('stat-last-sync'); },

    // Filtros
    get searchInput()      { return $('search-input'); },
    get sortSelect()       { return $('sort-select'); },
    get resultsCount()     { return $('results-count'); },
    get btnToggleAll()     { return $('btn-toggle-all'); },
    get btnToggleAllText() { return $('btn-toggle-all-text'); },

    // Badges de conteo
    get badgeActive()      { return $('badge-count-active'); },
    get badgeInactive()    { return $('badge-count-inactive'); },
    get badgeDeleted()     { return $('badge-count-deleted'); },

    // Grid y Paginación
    get catalogGrid()      { return $('catalog-grid'); },
    get paginationNav()    { return $('pagination-nav'); },

    // Modal Limpieza
    get modalOverlay()     { return $('modal-confirm'); },
    get btnModalCancel()   { return $('btn-modal-cancel'); },
    get btnModalConfirm()  { return $('btn-modal-confirm'); },

    // Toast
    get toastContainer()   { return $('toast-container'); },

    // Pestañas
    get tabBtnCatalog()    { return $('tab-btn-catalog'); },
    get tabBtnStock()      { return $('tab-btn-stock'); },
    get tabBtnStatus()     { return $('tab-btn-status'); },
    get tabBtnFeeds()      { return $('tab-btn-feeds'); },
    get viewCatalog()      { return $('view-catalog'); },
    get viewStock()        { return $('view-stock'); },
    get viewStatus()       { return $('view-status'); },
    get viewFeeds()        { return $('view-feeds'); },

    // Feeds
    get feedHistoryBody()   { return $('feed-history-body'); },
    get feedHistoryStatus() { return $('feed-history-status'); },
    get feedSearchInput()   { return $('feed-search-input'); },
    get btnClearFeedSearch(){ return $('btn-clear-feed-search'); },
    get btnFeedRefresh()    { return $('btn-feed-refresh'); },
    get modalFeedDetail()   { return $('modal-feed-detail'); },
    get feedDetailContent() { return $('feed-detail-content'); },
    get btnCloseFeedDetail(){ return $('btn-close-feed-detail'); },

    // Test Individual (1 Producto)
    get singleTestSku()        { return $('single-test-sku'); },
    get singleTestStore()      { return $('single-test-store'); },
    get singleTestQty()        { return $('single-test-qty'); },
    get btnSingleInspect()     { return $('btn-single-inspect'); },
    get btnSingleStock()       { return $('btn-single-stock'); },
    get btnSingleActivate()    { return $('btn-single-activate'); },
    get btnSingleDeactivate()  { return $('btn-single-deactivate'); },
    get singleTestConsole()    { return $('single-test-console'); },
    get singleTestOutput()     { return $('single-test-output'); },
    get btnCloseSingleConsole(){ return $('btn-close-single-console'); },

    // Stock Archivo
    get fileStockInput()       { return $('file-stock-input'); },
    get fileDropzone()         { return $('file-dropzone'); },
    get selectedFileInfo()     { return $('selected-file-info'); },
    get selectedFileName()     { return $('selected-file-name'); },
    get selectedFileSize()     { return $('selected-file-size'); },
    get btnRemoveFile()        { return $('btn-remove-file'); },
    get btnProcessFile()       { return $('btn-process-file'); },
    get btnFileSelectAllStores(){ return $('btn-file-select-all-stores'); },
    get fileResultsBox()       { return $('file-results-box'); },
    get fileResultsMetrics()   { return $('file-results-metrics'); },
    get fileResultsOutput()    { return $('file-results-output'); },
    get btnCloseFileConsole()  { return $('btn-close-file-console'); },

    // Lady Genny
    get btnLadygennyDryrun()    { return $('btn-ladygenny-dryrun'); },
    get btnLadygennySync()      { return $('btn-ladygenny-sync'); },
    get ladygennyResultsBox()   { return $('ladygenny-results-box'); },
    get ladygennyResultsMetrics(){ return $('ladygenny-results-metrics'); },
    get ladygennyResultsOutput(){ return $('ladygenny-results-output'); },
    get btnCloseLadyConsole()   { return $('btn-close-lady-console'); },
    get ladygennyProgressCard()    { return $('ladygenny-progress-card'); },
    get ladygennyProgressTitle()   { return $('ladygenny-progress-title'); },
    get ladygennyProgressSubtitle(){ return $('ladygenny-progress-subtitle'); },
    get ladygennyProgressSpinner() { return $('ladygenny-progress-spinner'); },
    get ladygennyProgressBadge()   { return $('ladygenny-progress-badge'); },
    get ladygennyProgressBarFill() { return $('ladygenny-progress-bar-fill'); },
    get ladygennyProgressStepText(){ return $('ladygenny-progress-step-text'); },
    get ladygennyProgressPercent() { return $('ladygenny-progress-percent'); },
    get ladygennyProgressStores()  { return $('ladygenny-progress-stores'); },

    // Estados Masivos & Emergencia
    get skusListInput()         { return $('skus-list-input'); },
    get skusCounterBadge()      { return $('skus-counter-badge'); },
    get btnActivateSelection()  { return $('btn-activate-selection'); },
    get btnDeactivateSelection(){ return $('btn-deactivate-selection'); },
    get statusResultsBox()      { return $('status-results-box'); },
    get statusResultsOutput()   { return $('status-results-output'); },
    get btnCloseStatusConsole() { return $('btn-close-status-console'); },
    get btnOpenEmergency()      { return $('btn-open-emergency'); },
    get modalEmergencyConfirm() { return $('modal-emergency-confirm'); },
    get emergencyConfirmInput() { return $('emergency-confirm-input'); },
    get btnEmergencyCancel()    { return $('btn-emergency-cancel'); },
    get btnEmergencyExecute()   { return $('btn-emergency-execute'); },
    get chkEmergencyZeroStock() { return $('chk-emergency-zero-stock'); },

    get btnOpenActivateAll()       { return $('btn-open-activate-all'); },
    get modalActivateAllConfirm()  { return $('modal-activate-all-confirm'); },
    get activateAllConfirmInput()  { return $('activate-all-confirm-input'); },
    get btnActivateAllCancel()     { return $('btn-activate-all-cancel'); },
    get btnActivateAllExecute()    { return $('btn-activate-all-execute'); },
    get chkActivateStock()         { return $('chk-activate-stock'); },
    get numActivateStock()         { return $('num-activate-stock'); },
    get wrapActivateStockInput()   { return $('wrap-activate-stock-input'); },

    get btnOpenBrandStock()        { return $('btn-open-brand-stock'); },
    get modalBrandStockConfirm()   { return $('modal-brand-stock-confirm'); },
    get selectBrandTarget()        { return $('select-brand-target'); },
    get numBrandTargetStock()      { return $('num-brand-target-stock'); },
    get chkBrandSetInactive()      { return $('chk-brand-set-inactive'); },
    get brandStockConfirmInput()   { return $('brand-stock-confirm-input'); },
    get btnBrandStockCancel()      { return $('btn-brand-stock-cancel'); },
    get btnBrandStockDryrun()      { return $('btn-brand-stock-dryrun'); },
    get btnBrandStockExecute()     { return $('btn-brand-stock-execute'); },

    get bulkStatusLiveCard()       { return $('bulk-status-live-card'); },
    get bulkProgressTitle()        { return $('bulk-progress-title'); },
    get bulkProgressSubtitle()     { return $('bulk-progress-subtitle'); },
    get bulkProgressSpinner()      { return $('bulk-progress-spinner'); },
    get bulkProgressBadge()        { return $('bulk-progress-badge'); },
    get bulkProgressBarFill()      { return $('bulk-progress-bar-fill'); },
    get bulkProgressStepText()     { return $('bulk-progress-step-text'); },
    get bulkProgressPercent()      { return $('bulk-progress-percent'); },
    get bulkProgressStores()       { return $('bulk-progress-stores'); },
  };

  // ── Utilidades ─────────────────────────────────────────────────────────────
  function escHtml(str) {
    if (str == null) return '';
    return String(str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function fmtPrice(amount) {
    if (amount == null) return '–';
    return new Intl.NumberFormat('es-CL', {
      style: 'currency',
      currency: 'CLP',
      minimumFractionDigits: 0,
    }).format(amount);
  }

  function fmtNumber(num) {
    if (num == null) return '0';
    return new Intl.NumberFormat('es-CL').format(num);
  }

  function fmtDate(isoStr) {
    if (!isoStr) return 'Nunca';
    const d = new Date(isoStr);
    return d.toLocaleString('es-CL', {
      day: '2-digit', month: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit',
    });
  }

  function cleanTitle(title, parentSku) {
    if (!title) return '';
    let t = String(title).trim();
    if (parentSku) {
      const reg = new RegExp('\\s*' + parentSku.replace(/[-/\\^$*+?.()|[\]{}]/g, '\\$&') + '\\s*$', 'i');
      t = t.replace(reg, '').trim();
    }
    return t;
  }

  function debounce(fn, delay) {
    let timer;
    return function (...args) {
      clearTimeout(timer);
      timer = setTimeout(() => fn.apply(this, args), delay);
    };
  }

  // ── Barra de Progreso Superior ──────────────────────────────────────────────
  function showProgress() {
    if (DOM.progressWrap) DOM.progressWrap.classList.add('visible');
    if (DOM.progressFill) DOM.progressFill.style.width = '0%';
  }

  function hideProgress(success = true) {
    if (DOM.progressFill) DOM.progressFill.style.width = success ? '100%' : '0%';
    setTimeout(() => {
      if (DOM.progressWrap) DOM.progressWrap.classList.remove('visible');
      if (DOM.progressFill) DOM.progressFill.style.width = '0%';
    }, 600);
  }

  // ── Tarjeta de Progreso Operaciones Masivas ────────────────────────────────
  function initBulkProgress(title, subtitle, storeList) {
    if (!DOM.bulkStatusLiveCard) return;
    DOM.bulkStatusLiveCard.style.display = 'block';
    DOM.bulkStatusLiveCard.className = 'bulk-progress-card state-running';
    if (DOM.bulkProgressTitle) DOM.bulkProgressTitle.textContent = title;
    if (DOM.bulkProgressSubtitle) DOM.bulkProgressSubtitle.textContent = subtitle;
    if (DOM.bulkProgressSpinner) DOM.bulkProgressSpinner.style.display = 'inline-block';
    if (DOM.bulkProgressBadge) {
      DOM.bulkProgressBadge.className = 'bulk-progress-badge';
      DOM.bulkProgressBadge.textContent = 'En curso';
    }
    if (DOM.bulkProgressBarFill) {
      DOM.bulkProgressBarFill.className = 'bulk-progress-bar-fill';
      DOM.bulkProgressBarFill.style.width = '4%';
    }
    if (DOM.bulkProgressStepText) DOM.bulkProgressStepText.textContent = 'Preparando lotes…';
    if (DOM.bulkProgressPercent) DOM.bulkProgressPercent.textContent = '0%';

    if (DOM.bulkProgressStores) {
      DOM.bulkProgressStores.innerHTML = storeList.map(store => `
        <div class="store-step-item pending" id="step-store-${escHtml(store)}">
          <span class="step-icon">⚪</span>
          <span class="step-name">${escHtml(store)}</span>
          <span class="step-detail">(En espera)</span>
        </div>
      `).join('');
    }

    DOM.bulkStatusLiveCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function updateBulkProgressStore(storeName, state, detailText, currentStep, totalSteps) {
    if (!DOM.bulkStatusLiveCard) return;
    const storeEl = $(`step-store-${storeName}`);
    if (storeEl) {
      storeEl.className = `store-step-item ${state}`;
      const iconEl = storeEl.querySelector('.step-icon');
      const detailEl = storeEl.querySelector('.step-detail');
      if (state === 'running') {
        if (iconEl) iconEl.textContent = '⏳';
        if (detailEl) detailEl.textContent = `(${detailText || 'Enviando feeds a Falabella…'})`;
      } else if (state === 'success') {
        if (iconEl) iconEl.textContent = '🟢';
        if (detailEl) detailEl.textContent = `(${detailText || 'Listo'})`;
      } else if (state === 'error') {
        if (iconEl) iconEl.textContent = '❌';
        if (detailEl) detailEl.textContent = `(${detailText || 'Error'})`;
      }
    }

    const pctPerStore = 100 / totalSteps;
    const basePct = Math.round((currentStep - 1) * pctPerStore);
    const effectivePct = state === 'running' 
      ? Math.min(95, Math.round(basePct + (pctPerStore * 0.4))) 
      : Math.round(currentStep * pctPerStore);

    if (DOM.bulkProgressBarFill) DOM.bulkProgressBarFill.style.width = `${effectivePct}%`;
    if (DOM.bulkProgressPercent) DOM.bulkProgressPercent.textContent = `${effectivePct}%`;
    if (DOM.bulkProgressStepText) {
      DOM.bulkProgressStepText.textContent = `Paso ${currentStep} de ${totalSteps}: ${storeName} · ${state === 'running' ? 'Procesando en Falabella…' : (state === 'success' ? 'Completado' : 'Error')}`;
    }

    if (DOM.progressFill) DOM.progressFill.style.width = `${effectivePct}%`;
  }

  function finishBulkProgress(isSuccess, finalTitle, finalSubtitle) {
    if (!DOM.bulkStatusLiveCard) return;
    DOM.bulkStatusLiveCard.className = `bulk-progress-card ${isSuccess ? 'state-success' : 'state-error'}`;
    if (DOM.bulkProgressTitle) DOM.bulkProgressTitle.textContent = finalTitle;
    if (DOM.bulkProgressSubtitle) DOM.bulkProgressSubtitle.textContent = finalSubtitle;
    if (DOM.bulkProgressSpinner) DOM.bulkProgressSpinner.style.display = 'none';
    if (DOM.bulkProgressBadge) {
      DOM.bulkProgressBadge.className = `bulk-progress-badge ${isSuccess ? 'badge-success' : 'badge-error'}`;
      DOM.bulkProgressBadge.textContent = isSuccess ? 'Finalizado' : 'Con Errores';
    }
    if (DOM.bulkProgressBarFill) {
      DOM.bulkProgressBarFill.className = `bulk-progress-bar-fill ${isSuccess ? 'fill-success' : 'fill-danger'}`;
      DOM.bulkProgressBarFill.style.width = '100%';
    }
    if (DOM.bulkProgressPercent) DOM.bulkProgressPercent.textContent = '100%';
    if (DOM.bulkProgressStepText) {
      DOM.bulkProgressStepText.textContent = isSuccess ? '✔ Todos los lotes fueron recibidos por Falabella' : '✖ Ocurrió un error en el proceso';
    }

    hideProgress(isSuccess);
  }

  // ── Tarjeta de Progreso Lady Genny ─────────────────────────────────────────
  function initLadyGennyProgress(title, subtitle, storeList) {
    if (!DOM.ladygennyProgressCard) return;
    DOM.ladygennyProgressCard.style.display = 'block';
    DOM.ladygennyProgressCard.className = 'bulk-progress-card state-running';
    if (DOM.ladygennyProgressTitle) DOM.ladygennyProgressTitle.textContent = title;
    if (DOM.ladygennyProgressSubtitle) DOM.ladygennyProgressSubtitle.textContent = subtitle;
    if (DOM.ladygennyProgressSpinner) DOM.ladygennyProgressSpinner.style.display = 'inline-block';
    if (DOM.ladygennyProgressBadge) {
      DOM.ladygennyProgressBadge.className = 'bulk-progress-badge';
      DOM.ladygennyProgressBadge.textContent = 'En curso';
    }
    if (DOM.ladygennyProgressBarFill) {
      DOM.ladygennyProgressBarFill.className = 'bulk-progress-bar-fill';
      DOM.ladygennyProgressBarFill.style.width = '4%';
    }
    if (DOM.ladygennyProgressStepText) DOM.ladygennyProgressStepText.textContent = 'Iniciando scraping y lotes…';
    if (DOM.ladygennyProgressPercent) DOM.ladygennyProgressPercent.textContent = '0%';

    if (DOM.ladygennyProgressStores) {
      DOM.ladygennyProgressStores.innerHTML = storeList.map(store => `
        <div class="store-step-item pending" id="step-lady-${escHtml(store)}">
          <span class="step-icon">⚪</span>
          <span class="step-name">${escHtml(store)}</span>
          <span class="step-detail">(En espera)</span>
        </div>
      `).join('');
    }

    DOM.ladygennyProgressCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function updateLadyGennyProgressStore(storeName, state, detailText, currentStep, totalSteps) {
    if (!DOM.ladygennyProgressCard) return;
    const storeEl = $(`step-lady-${storeName}`);
    if (storeEl) {
      storeEl.className = `store-step-item ${state}`;
      const iconEl = storeEl.querySelector('.step-icon');
      const detailEl = storeEl.querySelector('.step-detail');
      if (state === 'running') {
        if (iconEl) iconEl.textContent = '⏳';
        if (detailEl) detailEl.textContent = `(${detailText || 'Despachando lotes…'})`;
      } else if (state === 'success') {
        if (iconEl) iconEl.textContent = '🟢';
        if (detailEl) detailEl.textContent = `(${detailText || 'Listo'})`;
      } else if (state === 'error') {
        if (iconEl) iconEl.textContent = '❌';
        if (detailEl) detailEl.textContent = `(${detailText || 'Error'})`;
      }
    }

    const pctPerStore = 100 / totalSteps;
    const basePct = Math.round((currentStep - 1) * pctPerStore);
    const effectivePct = state === 'running'
      ? Math.min(95, Math.round(basePct + (pctPerStore * 0.4)))
      : Math.round(currentStep * pctPerStore);

    if (DOM.ladygennyProgressBarFill) DOM.ladygennyProgressBarFill.style.width = `${effectivePct}%`;
    if (DOM.ladygennyProgressPercent) DOM.ladygennyProgressPercent.textContent = `${effectivePct}%`;
    if (DOM.ladygennyProgressStepText) {
      DOM.ladygennyProgressStepText.textContent = `Paso ${currentStep} de ${totalSteps}: ${storeName} · ${state === 'running' ? 'Despachando a Falabella API…' : (state === 'success' ? 'Completado' : 'Error')}`;
    }

    if (DOM.progressFill) DOM.progressFill.style.width = `${effectivePct}%`;
  }

  function finishLadyGennyProgress(isSuccess, finalTitle, finalSubtitle) {
    if (!DOM.ladygennyProgressCard) return;
    DOM.ladygennyProgressCard.className = `bulk-progress-card ${isSuccess ? 'state-success' : 'state-error'}`;
    if (DOM.ladygennyProgressTitle) DOM.ladygennyProgressTitle.textContent = finalTitle;
    if (DOM.ladygennyProgressSubtitle) DOM.ladygennyProgressSubtitle.textContent = finalSubtitle;
    if (DOM.ladygennyProgressSpinner) DOM.ladygennyProgressSpinner.style.display = 'none';
    if (DOM.ladygennyProgressBadge) {
      DOM.ladygennyProgressBadge.className = `bulk-progress-badge ${isSuccess ? 'badge-success' : 'badge-error'}`;
      DOM.ladygennyProgressBadge.textContent = isSuccess ? 'Finalizado' : 'Con Errores';
    }
    if (DOM.ladygennyProgressBarFill) {
      DOM.ladygennyProgressBarFill.className = `bulk-progress-bar-fill ${isSuccess ? 'fill-success' : 'fill-danger'}`;
      DOM.ladygennyProgressBarFill.style.width = '100%';
    }
    if (DOM.ladygennyProgressPercent) DOM.ladygennyProgressPercent.textContent = '100%';
    if (DOM.ladygennyProgressStepText) {
      DOM.ladygennyProgressStepText.textContent = isSuccess ? '✔ Todos los lotes de stock fueron recibidos por Falabella' : '✖ Ocurrió un error en la sincronización';
    }

    hideProgress(isSuccess);
  }

  // ── Toasts ─────────────────────────────────────────────────────────────────
  function showToast(type, title, message = '', duration = 5000) {
    const icons = {
      success: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" color="#16A34A">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"/>
                </svg>`,
      error:   `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" color="#DC2626">
                  <circle cx="12" cy="12" r="10"/><path stroke-linecap="round" d="M12 8v4m0 4h.01"/>
                </svg>`,
      warning: `<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" color="#D97706">
                  <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
                </svg>`,
    };

    const toast = document.createElement('div');
    toast.className = `toast ${type !== 'success' ? type : ''}`.trim();
    toast.innerHTML = `
      ${icons[type] || icons.success}
      <div>
        <div class="toast-title">${escHtml(title)}</div>
        ${message ? `<div class="toast-message">${escHtml(message)}</div>` : ''}
      </div>
    `;

    if (DOM.toastContainer) DOM.toastContainer.appendChild(toast);

    if (duration > 0) {
      setTimeout(() => {
        toast.style.opacity = '0';
        toast.style.transform = 'translateX(30px)';
        toast.style.transition = 'all .25s ease';
        setTimeout(() => toast.remove(), 300);
      }, duration);
    }

    return toast;
  }

  // ── Status Bar ──────────────────────────────────────────────────────────────
  function setStatus(state, text) {
    if (DOM.statusDot) DOM.statusDot.className = 'status-dot ' + state;
    if (DOM.statusText) DOM.statusText.textContent = text;
  }

  // ── Pestañas de Navegación ──────────────────────────────────────────────────
  function bindTabs() {
    const tabDefs = [
      { btnId: 'tab-btn-catalog',     viewId: 'view-catalog' },
      { btnId: 'tab-btn-stock',       viewId: 'view-stock' },
      { btnId: 'tab-btn-status',      viewId: 'view-status' },
      { btnId: 'tab-btn-feeds',       viewId: 'view-feeds' },
      { btnId: 'tab-btn-orders',      viewId: 'view-orders' },
      { btnId: 'tab-btn-publication', viewId: 'view-publication' },
      { btnId: 'tab-btn-precios',     viewId: 'view-precios' },
    ];

    // Construir sólo los pares que existan en el DOM — sin abortar si falta alguno
    const tabs = tabDefs
      .map(def => ({ btn: $(def.btnId), view: $(def.viewId) }))
      .filter(t => t.btn && t.view);

    if (tabs.length === 0) return;

    function activateTab(activeIndex) {
      tabs.forEach((t, i) => {
        const isActive = i === activeIndex;
        t.btn.classList.toggle('active', isActive);
        t.btn.setAttribute('aria-selected', String(isActive));

        // Soporta tanto el atributo `hidden` (HTML) como `display:none`
        if (isActive) {
          t.view.hidden = false;
          t.view.style.display = 'block';
        } else {
          t.view.hidden = true;
          t.view.style.display = 'none';
        }
      });
    }

    tabs.forEach((t, i) => {
      t.btn.addEventListener('click', () => activateTab(i));
    });

    // Asegurar que el estado inicial sea coherente (solo el primero visible)
    // Respeta si ya hay uno marcado como active en el HTML
    const initialActive = tabs.findIndex(t => t.btn.classList.contains('active'));
    activateTab(initialActive >= 0 ? initialActive : 0);
  }

  // ── Helper para leer checkboxes de tiendas ──────────────────────────────────
  function getCheckedStores(selector) {
    const checked = [];
    document.querySelectorAll(selector).forEach(chk => {
      if (chk.checked) checked.push(chk.value);
    });
    return checked.length > 0 ? checked : ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
  }

  function init() {
    bindTabs();
  }

  return {
    ALL_STORES,
    PAGE_SIZE,
    API,
    State,
    DOM,
    $,
    escHtml,
    cleanTitle,
    fmtPrice,
    fmtNumber,
    fmtDate,
    debounce,
    showProgress,
    hideProgress,
    initBulkProgress,
    updateBulkProgressStore,
    finishBulkProgress,
    initLadyGennyProgress,
    updateLadyGennyProgressStore,
    finishLadyGennyProgress,
    showToast,
    setStatus,
    bindTabs,
    getCheckedStores,
    init,
  };
})();
