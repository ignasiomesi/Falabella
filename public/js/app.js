/**
 * app.js — Catálogo Unificado Multi-Tienda Falabella
 * Vanilla JS ES6+
 *
 * Características:
 *  - Agrupación por SKU Padre Maestro (Modelo).
 *  - Límite de 30 SKU Padres por página con paginación interactiva.
 *  - Tarjetas colapsables tipo acordeón (vienen cerradas por defecto).
 *  - Desglose multi-tienda por variante: enlaces directos funcionales a Falabella.
 *  - Si un producto NO está en una tienda, se muestra deshabilitado y al pasar
 *    el mouse encima advierte claramente que no está disponible en esa tienda.
 */

(function () {
  'use strict';

  // ── Constantes del Sistema ────────────────────────────────────────────────
  const ALL_STORES = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
  const PAGE_SIZE = 30; // 30 modelos por página

  // ── Rutas de la API ────────────────────────────────────────────────────────
  const API = {
    sync:       '/api/sync.php',
    clean:      '/api/clean.php',
    getCatalog: '/api/get_catalog.php',
    getFeeds:   '/api/get_feeds.php',
    getFeedDetail: '/api/get_feed_detail.php',
  };

  // ── Estado global de la aplicación ────────────────────────────────────────
  const State = {
    catalog:          [],        // Catálogo original del servidor (modelos padres)
    filtered:         [],        // Catálogo filtrado y ordenado
    selectedStore:    'all',     // 'all' | 'CrazyFamily' | 'OfertasImperdibles' | 'Abizi'
    selectedStatus:   'all',     // 'all' | 'active' | 'inactive' | 'deleted' | 'other'
    sortBy:           'sku-asc', // 'sku-asc' | 'sku-desc' | 'title-asc' | 'variants-desc' | 'stock-desc' | 'stock-asc' | 'price-desc' | 'price-asc'
    searchQuery:      '',
    currentPage:      1,         // Página activa (1-based)
    pageSize:         PAGE_SIZE, // 30 modelos padres por página
    syncing:          false,
    cleaning:         false,
    lastSyncedAt:     null,
    totalModels:      0,
    totalVariants:    0,
    totalStock:       0,
    statusCounts:     { active: 0, inactive: 0, deleted: 0, other: 0 },
    expandedCards:    new Set(), // Conjunto de product_id desplegados
    allExpanded:      false,     // Estado global del toggle-all
    feedHistoryFeeds: [],
    feedHistoryStoreFailures: [],
    feedSearchQuery:  '',
    feedType:           'ProductCreate',
    feedSortKey:        'created',
    feedSortDirection:  'desc',
  };

  // ── Referencias al DOM ────────────────────────────────────────────────────
  const $ = id => document.getElementById(id);

  const DOM = {
    // Toolbar
    btnSync:          $('btn-sync'),
    btnClean:         $('btn-clean'),
    statusDot:        $('status-dot'),
    statusText:       $('status-text'),
    progressWrap:     $('progress-bar-wrap'),
    progressFill:     $('progress-bar-fill'),

    // Stats
    statModels:       $('stat-models'),
    statVariants:     $('stat-variants'),
    statStock:        $('stat-stock'),
    statLastSync:     $('stat-last-sync'),

    // Filtros
    searchInput:      $('search-input'),
    sortSelect:       $('sort-select'),
    resultsCount:     $('results-count'),
    btnToggleAll:     $('btn-toggle-all'),
    btnToggleAllText: $('btn-toggle-all-text'),

    // Badges de conteo
    badgeActive:      $('badge-count-active'),
    badgeInactive:    $('badge-count-inactive'),
    badgeDeleted:     $('badge-count-deleted'),

    // Grid y Paginación
    catalogGrid:      $('catalog-grid'),
    paginationNav:    $('pagination-nav'),

    // Modal Limpieza
    modalOverlay:     $('modal-confirm'),
    btnModalCancel:   $('btn-modal-cancel'),
    btnModalConfirm:  $('btn-modal-confirm'),

    // Toast
    toastContainer:   $('toast-container'),

    // Pestañas (3 tabs)
    tabBtnCatalog:    $('tab-btn-catalog'),
    tabBtnStock:      $('tab-btn-stock'),
    tabBtnStatus:     $('tab-btn-status'),
    tabBtnFeeds:      $('tab-btn-feeds'),
    viewCatalog:      $('view-catalog'),
    viewStock:        $('view-stock'),
    viewStatus:       $('view-status'),
    viewFeeds:        $('view-feeds'),

    feedHistoryBody:  $('feed-history-body'),
    feedHistoryStatus:$('feed-history-status'),
    feedSearchInput:  $('feed-search-input'),
    btnClearFeedSearch:$('btn-clear-feed-search'),
    btnFeedRefresh:   $('btn-feed-refresh'),
    modalFeedDetail:  $('modal-feed-detail'),
    feedDetailContent:$('feed-detail-content'),
    btnCloseFeedDetail:$('btn-close-feed-detail'),

    // Test Individual (1 Producto)
    singleTestSku:        $('single-test-sku'),
    singleTestStore:      $('single-test-store'),
    singleTestQty:        $('single-test-qty'),
    btnSingleInspect:     $('btn-single-inspect'),
    btnSingleStock:       $('btn-single-stock'),
    btnSingleActivate:    $('btn-single-activate'),
    btnSingleDeactivate:  $('btn-single-deactivate'),
    singleTestConsole:    $('single-test-console'),
    singleTestOutput:     $('single-test-output'),
    btnCloseSingleConsole:$('btn-close-single-console'),

    // Módulo A (Archivo)
    fileStockInput:       $('file-stock-input'),
    fileDropzone:         $('file-dropzone'),
    selectedFileInfo:     $('selected-file-info'),
    selectedFileName:     $('selected-file-name'),
    selectedFileSize:     $('selected-file-size'),
    btnRemoveFile:        $('btn-remove-file'),
    btnProcessFile:       $('btn-process-file'),
    btnFileSelectAllStores:$('btn-file-select-all-stores'),
    fileResultsBox:       $('file-results-box'),
    fileResultsMetrics:   $('file-results-metrics'),
    fileResultsOutput:    $('file-results-output'),
    btnCloseFileConsole:  $('btn-close-file-console'),

    // Módulo B (Lady Genny)
    btnLadygennyDryrun:   $('btn-ladygenny-dryrun'),
    btnLadygennySync:     $('btn-ladygenny-sync'),
    ladygennyResultsBox:  $('ladygenny-results-box'),
    ladygennyResultsMetrics:$('ladygenny-results-metrics'),
    ladygennyResultsOutput: $('ladygenny-results-output'),
    btnCloseLadyConsole:  $('btn-close-lady-console'),
    ladygennyProgressCard:   $('ladygenny-progress-card'),
    ladygennyProgressTitle:  $('ladygenny-progress-title'),
    ladygennyProgressSubtitle:$('ladygenny-progress-subtitle'),
    ladygennyProgressSpinner:$('ladygenny-progress-spinner'),
    ladygennyProgressBadge:  $('ladygenny-progress-badge'),
    ladygennyProgressBarFill:$('ladygenny-progress-bar-fill'),
    ladygennyProgressStepText:$('ladygenny-progress-step-text'),
    ladygennyProgressPercent:$('ladygenny-progress-percent'),
    ladygennyProgressStores: $('ladygenny-progress-stores'),

    // Módulo C (Estados Masivos & Emergencia)
    skusListInput:        $('skus-list-input'),
    skusCounterBadge:     $('skus-counter-badge'),
    btnActivateSelection: $('btn-activate-selection'),
    btnDeactivateSelection:$('btn-deactivate-selection'),
    statusResultsBox:     $('status-results-box'),
    statusResultsOutput:  $('status-results-output'),
    btnCloseStatusConsole:$('btn-close-status-console'),
    btnOpenEmergency:     $('btn-open-emergency'),
    modalEmergencyConfirm:$('modal-emergency-confirm'),
    emergencyConfirmInput:$('emergency-confirm-input'),
    btnEmergencyCancel:      $('btn-emergency-cancel'),
    btnEmergencyExecute:     $('btn-emergency-execute'),
    chkEmergencyZeroStock:   $('chk-emergency-zero-stock'),

    btnOpenActivateAll:      $('btn-open-activate-all'),
    modalActivateAllConfirm: $('modal-activate-all-confirm'),
    activateAllConfirmInput: $('activate-all-confirm-input'),
    btnActivateAllCancel:    $('btn-activate-all-cancel'),
    btnActivateAllExecute:   $('btn-activate-all-execute'),
    chkActivateStock:        $('chk-activate-stock'),
    numActivateStock:        $('num-activate-stock'),
    wrapActivateStockInput:  $('wrap-activate-stock-input'),

    // Tarjeta de Progreso en Vivo
    bulkStatusLiveCard:      $('bulk-status-live-card'),
    bulkProgressTitle:       $('bulk-progress-title'),
    bulkProgressSubtitle:    $('bulk-progress-subtitle'),
    bulkProgressSpinner:     $('bulk-progress-spinner'),
    bulkProgressBadge:       $('bulk-progress-badge'),
    bulkProgressBarFill:     $('bulk-progress-bar-fill'),
    bulkProgressStepText:    $('bulk-progress-step-text'),
    bulkProgressPercent:     $('bulk-progress-percent'),
    bulkProgressStores:      $('bulk-progress-stores'),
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

  function debounce(fn, delay) {
    let timer;
    return function (...args) {
      clearTimeout(timer);
      timer = setTimeout(() => fn.apply(this, args), delay);
    };
  }

  // ── Barra de Progreso ───────────────────────────────────────────────────────

  function showProgress() {
    DOM.progressWrap.classList.add('visible');
    DOM.progressFill.style.width = '0%';
  }

  function hideProgress(success = true) {
    DOM.progressFill.style.width = success ? '100%' : '0%';
    setTimeout(() => {
      DOM.progressWrap.classList.remove('visible');
      DOM.progressFill.style.width = '0%';
    }, 600);
  }

  // ── Tarjeta de Progreso en Vivo para Operaciones Masivas ──────────────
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

    // Scroll suave a la tarjeta para que el usuario la vea directamente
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

    // Sincronizar barra global superior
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

  // ── Tarjeta de Progreso en Vivo para Lady Genny ────────────────────────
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

    DOM.toastContainer.appendChild(toast);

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
    DOM.statusDot.className = 'status-dot ' + state;
    DOM.statusText.textContent = text;
  }

  // ── Skeleton Loader ────────────────────────────────────────────────────────

  function renderSkeletons(count = 6) {
    DOM.catalogGrid.innerHTML = Array.from({ length: count }, () => `
      <div class="skeleton-card" style="height: 110px;">
        <div class="skeleton skeleton-thumb" style="width: 84px; height: 84px; border-radius: 8px;"></div>
        <div class="skeleton-lines">
          <div class="skeleton skeleton-line skeleton-line-sm" style="width: 25%;"></div>
          <div class="skeleton skeleton-line" style="width: 80%;"></div>
          <div class="skeleton skeleton-line" style="width: 50%;"></div>
        </div>
      </div>
    `).join('');
    if (DOM.paginationNav) DOM.paginationNav.innerHTML = '';
  }

  // ── Estados Vacíos ─────────────────────────────────────────────────────────

  function renderEmpty(message = 'No se encontraron productos con los filtros actuales.') {
    DOM.catalogGrid.innerHTML = `
      <div class="state-placeholder">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M20 7H4a2 2 0 00-2 2v10a2 2 0 002 2h16a2 2 0 002-2V9a2 2 0 00-2-2z"/>
          <path stroke-linecap="round" stroke-linejoin="round" d="M16 3H8a2 2 0 00-2 2v2h12V5a2 2 0 00-2-2z"/>
        </svg>
        <h3>Sin resultados</h3>
        <p>${escHtml(message)}</p>
      </div>
    `;
    if (DOM.paginationNav) DOM.paginationNav.innerHTML = '';
  }

  function renderInitialState() {
    DOM.catalogGrid.innerHTML = `
      <div class="state-placeholder">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
        </svg>
        <h3>Catálogo no sincronizado</h3>
        <p>Haz clic en <strong>Sincronizar Catálogo</strong> para descargar los productos de las 3 tiendas.</p>
      </div>
    `;
    if (DOM.paginationNav) DOM.paginationNav.innerHTML = '';
  }

  // ── Build de una Fila de Variante (Talla/Color en Formato Filas / Tabla) ───

  function buildVariantRow(variant, parentTitle, storesToShow) {
    const statusLabels = {
      active:        'Activo',
      inactive:      'Inactivo',
      deleted:       'Borrado',
      image_missing: 'Sin imagen',
      pending:       'Pendiente',
    };

    const statusClasses = {
      active:        'badge-active',
      inactive:      'badge-inactive',
      deleted:       'badge-deleted',
      image_missing: 'badge-image_missing',
      pending:       'badge-pending',
    };

    const isVariantDeleted = (variant.status === 'deleted' && !variant.has_active && !variant.has_inactive)
                          || variant.seller_sku.includes('_DELETED_');
    const isVariantMixed   = Boolean(variant.is_mixed 
                          || (variant.has_deleted && (variant.has_active || variant.has_inactive)));

    const storesCellsHtml = storesToShow.map(storeName => {
      const storeData = (variant.stores || []).find(s => s.store_name === storeName);

      if (storeData) {
        // La tienda SÍ tiene este producto
        const priceHtml = (() => {
          if (storeData.sale_price != null && storeData.regular_price != null && storeData.sale_price < storeData.regular_price) {
            return `<span class="price-regular">${fmtPrice(storeData.regular_price)}</span>
                    <span class="price-sale">${fmtPrice(storeData.sale_price)}</span>`;
          }
          const p = storeData.sale_price ?? storeData.regular_price;
          return `<span class="price-only">${fmtPrice(p)}</span>`;
        })();

        const storeStockClass = storeData.stock === 0 ? 'stock-zero' : '';
        const falabellaUrl = storeData.url || storeData.falabella_url || storeData.falabella_search_url || '#';

        // Badge ContentScore: >= 70 verde, < 50 rojo, 50-69 ámbar, o no sincronizado
        let scoreHtml = '';
        if (storeData.content_score !== null && storeData.content_score !== undefined) {
          const score = Number(storeData.content_score);
          let scoreClass = 'score-mid';
          if (score >= 70) {
            scoreClass = 'score-high';
          } else if (score < 50) {
            scoreClass = 'score-low';
          }
          scoreHtml = `<span class="store-mini-badge ${scoreClass}" title="Puntaje de contenido Falabella: ${score}/100">Score: ${score}</span>`;
        } else {
          scoreHtml = `<span class="store-mini-badge score-na" title="Puntaje no sincronizado o no disponible en Falabella">Score: –</span>`;
        }

        // Badge QCStatus: approved verde, pending ámbar, rejected rojo, o no disponible
        let qcHtml = '';
        if (storeData.qc_status) {
          const qc = String(storeData.qc_status).toLowerCase();
          let qcClass = 'qc-pending';
          let qcText = 'QC: ' + storeData.qc_status;
          if (qc === 'approved') {
            qcClass = 'qc-approved';
            qcText = 'QC: Aprobado';
          } else if (qc === 'rejected') {
            qcClass = 'qc-rejected';
            qcText = 'QC: Rechazado';
          } else if (qc === 'pending') {
            qcClass = 'qc-pending';
            qcText = 'QC: Pendiente';
          }
          qcHtml = `<span class="store-mini-badge ${qcClass}" title="Control de Calidad: ${qcText}">${qcText}</span>`;
        } else {
          qcHtml = `<span class="store-mini-badge qc-na" title="Estado de QC no sincronizado o no disponible">QC: –</span>`;
        }

        const tagsRowHtml = `<div class="store-cell-tags">${scoreHtml}${qcHtml}</div>`;

        return `
          <td>
            <a class="store-cell-card store-available"
               href="${escHtml(falabellaUrl)}"
               target="_blank"
               rel="noopener noreferrer"
               data-store="${escHtml(storeName)}"
               title="Abrir '${escHtml(parentTitle || variant.seller_sku)}' de ${escHtml(storeName)} en Falabella Chile (abre en nueva pestaña)">
              <div class="store-cell-header">
                <span class="store-cell-name">
                  <span class="store-dot" data-store="${escHtml(storeName)}"></span>
                  ${escHtml(storeName)}
                </span>
                <span class="store-badge-status ${statusClasses[storeData.status] || 'badge-inactive'}">
                  ${escHtml(statusLabels[storeData.status] || storeData.status)}
                </span>
              </div>
              ${tagsRowHtml}
              <div class="store-cell-details">
                <span class="store-cell-stock ${storeStockClass}">
                  Stock: <strong>${fmtNumber(storeData.stock)}</strong>
                </span>
                <span class="store-cell-price">
                  ${priceHtml}
                  <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" class="store-link-icon">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6m4-3h6v6m-11 5L21 3"/>
                  </svg>
                </span>
              </div>
            </a>
          </td>
        `;
      } else {
        // La tienda NO tiene este producto: mostrar deshabilitada y avisar al pasar el mouse
        return `
          <td>
            <div class="store-cell-card store-unavailable"
                 data-store="${escHtml(storeName)}"
                 tabindex="0"
                 title="⚠️ Este producto no está disponible ni publicado en la tienda ${escHtml(storeName)}">
              <div class="store-cell-header">
                <span class="store-cell-name">
                  <span class="store-dot dot-unavailable" data-store="${escHtml(storeName)}"></span>
                  ${escHtml(storeName)}
                </span>
                <span class="store-badge-status badge-not-in-store">No en tienda</span>
              </div>
              <div class="store-cell-details">
                <span class="store-unavailable-hint" title="⚠️ Este producto no está disponible ni publicado en ${escHtml(storeName)}">
                  <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                    <circle cx="12" cy="12" r="10"/><path stroke-linecap="round" d="M12 8v4m0 4h.01"/>
                  </svg>
                  No publicado
                </span>
              </div>
            </div>
          </td>
        `;
      }
    }).join('');

    const directVariantUrl = variant.url || variant.falabella_url || variant.falabella_search_url || '#';

    return `
      <tr class="variant-tr ${isVariantDeleted ? 'variant-deleted-row' : ''}">
        <td class="cell-sku">
          <div style="display:flex; align-items:center; gap:6px;">
            <code class="variant-sku-code" title="${escHtml(variant.seller_sku)}">${escHtml(variant.seller_sku)}</code>
            ${isVariantDeleted ? '<span class="badge-pill badge-pill-deleted" style="font-size:9px; padding:1px 6px;">BORRADO</span>' : (isVariantMixed ? '<span class="badge-pill badge-pill-warning" style="font-size:9px; padding:1px 6px;" title="Estado mixto: borrado en algunas tiendas, activo o inactivo en otras">MIXTO</span>' : '')}
          </div>
        </td>
        <td class="cell-total-stock">
          <span class="stock-pill ${variant.total_stock === 0 ? 'stock-zero' : ''}">
            ${fmtNumber(variant.total_stock)} un.
          </span>
        </td>
        ${storesCellsHtml}
        <td class="cell-action">
          <a class="btn-falabella-direct"
             href="${escHtml(directVariantUrl)}"
             target="_blank"
             rel="noopener noreferrer"
             title="Abrir '${escHtml(variant.seller_sku)}' en Falabella Chile (abre en nueva pestaña)">
            <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M18 13v6a2 2 0 01-2 2H5a2 2 0 01-2-2V8a2 2 0 012-2h6m4-3h6v6m-11 5L21 3"/>
            </svg>
            Falabella
          </a>
        </td>
      </tr>
    `;
  }

  // ── Build de Master Parent Card (SKU Padre con Acordeón) ───────────────────

  function buildParentCard(product) {
    const isExpanded = State.expandedCards.has(product.product_id);
    const baseSku = product.model || product.parent_sku;

    // Desglose de estados de variantes (global o filtrado por tienda)
    let activeCount   = product.active_count   ?? 0;
    let deletedCount  = product.deleted_count  ?? 0;
    let inactiveCount = product.inactive_count ?? 0;
    let otherCount    = product.other_count    ?? 0;

    if (State.selectedStore !== 'all') {
      activeCount   = 0;
      deletedCount  = 0;
      inactiveCount = 0;
      otherCount    = 0;

      (product.variants || []).forEach(v => {
        const st = (v.stores || []).find(s => s.store_name === State.selectedStore);
        if (st) {
          const stStatus = (st.status || '').toLowerCase();
          if (stStatus === 'active') activeCount++;
          else if (stStatus === 'inactive') inactiveCount++;
          else if (stStatus === 'deleted' || v.seller_sku.includes('_DELETED_')) deletedCount++;
          else otherCount++;
        }
      });
    }

    const totalVar      = product.variant_count  || (product.variants || []).length;
    const isAllDeleted  = product.is_all_deleted || (totalVar > 0 && deletedCount === totalVar && activeCount === 0 && inactiveCount === 0);
    const isMixed       = (deletedCount > 0 && (activeCount > 0 || inactiveCount > 0));

    // Thumbnail
    const thumbHtml = product.image_url
      ? `<img
           class="parent-thumb"
           src="${escHtml(product.image_url)}"
           alt="${escHtml(product.title)}"
           loading="lazy"
           onerror="this.outerHTML=\`<div class='product-thumb-placeholder'><svg viewBox='0 0 24 24' fill='none' stroke='currentColor' stroke-width='1.5'><rect x='3' y='3' width='18' height='18' rx='2'/><circle cx='8.5' cy='8.5' r='1.5'/><path stroke-linecap='round' stroke-linejoin='round' d='M21 15l-5-5L5 21'/></svg></div>\`"
         />`
      : `<div class="product-thumb-placeholder" style="width: 100%; height: 100%;">
           <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5">
             <rect x="3" y="3" width="18" height="18" rx="2"/>
             <circle cx="8.5" cy="8.5" r="1.5"/>
             <path stroke-linecap="round" stroke-linejoin="round" d="M21 15l-5-5L5 21"/>
           </svg>
         </div>`;

    // Rango de precio
    const priceRangeHtml = (() => {
      if (product.min_price != null && product.max_price != null) {
        if (product.min_price === product.max_price) {
          return `<span class="badge-pill badge-pill-price">${fmtPrice(product.min_price)}</span>`;
        }
        return `<span class="badge-pill badge-pill-price">${fmtPrice(product.min_price)} – ${fmtPrice(product.max_price)}</span>`;
      }
      return '';
    })();

    // Chips detallados por tienda con estado individual y stock exacto
    const storesPillsHtml = ALL_STORES.map(st => {
      let storeTotalStock = 0;
      let storeActive = 0;
      let storeInactive = 0;
      let storeDeleted = 0;
      let storeOther = 0;
      let storeVariantsCount = 0;

      (product.variants || []).forEach(v => {
        const storeData = (v.stores || []).find(s => s.store_name === st);
        if (storeData) {
          storeVariantsCount++;
          storeTotalStock += (storeData.stock || 0);
          const stStatus = String(storeData.status || '').toLowerCase();
          if (stStatus === 'active') {
            storeActive++;
          } else if (stStatus === 'inactive') {
            storeInactive++;
          } else if (stStatus === 'deleted' || v.seller_sku.includes('_DELETED_')) {
            storeDeleted++;
          } else {
            storeOther++;
          }
        }
      });

      if (storeVariantsCount === 0) {
        return `
          <div class="store-summary-badge store-summary-unpub" data-store="${escHtml(st)}" title="${escHtml(st)}: No publicado en esta tienda">
            <span class="store-summary-head">
              <span class="store-dot dot-unavailable" data-store="${escHtml(st)}"></span>
              ${escHtml(st)}
            </span>
            <span class="store-tag-status tag-unpub">No disp.</span>
            <span class="store-tag-stock">Stock: <strong>0</strong></span>
          </div>
        `;
      }

      const statusPills = [];
      if (storeActive > 0) {
        statusPills.push(`<span class="store-tag-status tag-active" title="${storeActive} variante${storeActive !== 1 ? 's' : ''} activa${storeActive !== 1 ? 's' : ''}">✓ ${storeActive} activa${storeActive !== 1 ? 's' : ''}</span>`);
      }
      if (storeInactive > 0) {
        statusPills.push(`<span class="store-tag-status tag-inactive" title="${storeInactive} variante${storeInactive !== 1 ? 's' : ''} inactiva${storeInactive !== 1 ? 's' : ''}">⏸ ${storeInactive} inactiva${storeInactive !== 1 ? 's' : ''}</span>`);
      }
      if (storeDeleted > 0) {
        statusPills.push(`<span class="store-tag-status tag-deleted" title="${storeDeleted} variante${storeDeleted !== 1 ? 's' : ''} borrada${storeDeleted !== 1 ? 's' : ''}">✕ ${storeDeleted} borrada${storeDeleted !== 1 ? 's' : ''}</span>`);
      }
      if (storeOther > 0) {
        statusPills.push(`<span class="store-tag-status tag-other" title="${storeOther} variante${storeOther !== 1 ? 's' : ''} en otro estado">⚠️ ${storeOther} otro</span>`);
      }

      const stockClass = storeTotalStock === 0 ? 'stock-zero' : '';

      return `
        <div class="store-summary-badge" data-store="${escHtml(st)}" title="${escHtml(st)}: ${storeVariantsCount} variante${storeVariantsCount !== 1 ? 's' : ''} en esta tienda">
          <span class="store-summary-head">
            <span class="store-dot" data-store="${escHtml(st)}"></span>
            ${escHtml(st)}
          </span>
          <div class="store-summary-status-list">
            ${statusPills.join('')}
          </div>
          <span class="store-tag-stock ${stockClass}">Stock: <strong>${fmtNumber(storeTotalStock)}</strong></span>
        </div>
      `;
    }).join('');

    const brandHtml = product.brand
      ? `<span class="parent-brand-tag">${escHtml(product.brand)}</span>`
      : '';

    // Tiendas a mostrar según filtro
    const storesToShow = State.selectedStore === 'all'
      ? ALL_STORES
      : [State.selectedStore];

    const storesHeadersHtml = storesToShow.map(st => `
      <th class="th-store">
        <span class="store-dot" data-store="${escHtml(st)}"></span>
        ${escHtml(st)}
      </th>
    `).join('');

    // Variantes en formato filas de tabla
    const variantsList = product.variants || [];
    const variantsHtml = variantsList
      .map(v => buildVariantRow(v, product.title, storesToShow))
      .join('');

    const toggleText = isExpanded
      ? 'Ocultar variantes'
      : `Ver ${product.variant_count} variante${product.variant_count !== 1 ? 's' : ''}`;

    return `
      <article
        class="parent-card ${isAllDeleted ? 'card-deleted' : (isMixed ? 'card-mixed' : '')} ${isExpanded ? 'expanded' : ''}"
        id="card-${product.product_id}"
        data-id="${product.product_id}"
        data-sku="${escHtml(baseSku)}"
      >
        <!-- Encabezado del modelo padre (Clicable para expandir/colapsar) -->
        <div class="parent-card-header" data-action="toggle-card" data-id="${product.product_id}">
          <div class="parent-thumb-wrap">
            ${thumbHtml}
          </div>

          <div class="parent-info">
            <div class="parent-meta-row">
              <span class="badge-pill badge-pill-parent" title="SKU Padre Común">
                Padre: <strong>${escHtml(baseSku)}</strong>
              </span>
              ${isAllDeleted ? '<span class="badge-pill badge-pill-deleted">BORRADO EN TODAS</span>' : (isMixed ? '<span class="badge-pill badge-pill-warning" title="El producto tiene distintos estados según la tienda">ESTADOS MIXTOS</span>' : '')}
              <span class="badge-pill badge-pill-count">
                ${product.variant_count} variante${product.variant_count !== 1 ? 's' : ''}
              </span>
              <span class="badge-pill badge-pill-stock ${product.total_stock === 0 ? 'stock-zero-pill' : ''}">
                Stock Total: <strong>${fmtNumber(product.total_stock)}</strong>
              </span>
              ${priceRangeHtml}
            </div>

            <h3 class="parent-title" title="${escHtml(product.title)}">${escHtml(product.title)}</h3>

            <div class="parent-sub-meta">
              ${brandHtml}
              <div class="parent-stores-tags">
                ${storesPillsHtml}
              </div>
            </div>
          </div>

          <div class="parent-actions">
            <button
              class="btn-accordion-toggle"
              type="button"
              data-action="toggle-card"
              data-id="${product.product_id}"
              aria-expanded="${isExpanded ? 'true' : 'false'}"
            >
              <span class="accordion-text">${toggleText}</span>
              <svg class="accordion-chevron" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
              </svg>
            </button>
          </div>
        </div>

        <!-- Bandeja Colapsable de Variantes (Filas Horizontales en Tabla) -->
        <div class="variants-collapse" style="${isExpanded ? 'display: block;' : 'display: none;'}">
          <div class="variants-tray-header">
            <span class="tray-title">Variantes de ${escHtml(baseSku)}</span>
            <span class="tray-subtitle">${product.variant_count} tallas/colores con desglose de stock y precios por tienda</span>
          </div>
          <div class="variants-table-responsive">
            <table class="variants-table">
              <thead>
                <tr>
                  <th class="th-sku">SKU Variante</th>
                  <th class="th-stock">Stock Total</th>
                  ${storesHeadersHtml}
                  <th class="th-action">Falabella</th>
                </tr>
              </thead>
              <tbody>
                ${variantsHtml}
              </tbody>
            </table>
          </div>
        </div>
      </article>
    `;
  }

  // ── Toggle Individual de Acordeón ──────────────────────────────────────────

  function toggleCard(productId) {
    const numId = Number(productId);
    const cardEl = $(`card-${numId}`);
    if (!cardEl) return;

    const collapseEl = cardEl.querySelector('.variants-collapse');
    const toggleBtn  = cardEl.querySelector('.btn-accordion-toggle');
    const toggleText = toggleBtn ? toggleBtn.querySelector('.accordion-text') : null;

    const product = State.filtered.find(p => p.product_id === numId);
    const variantCount = product ? product.variant_count : 0;

    if (State.expandedCards.has(numId)) {
      State.expandedCards.delete(numId);
      cardEl.classList.remove('expanded');
      if (collapseEl) collapseEl.style.display = 'none';
      if (toggleBtn)  toggleBtn.setAttribute('aria-expanded', 'false');
      if (toggleText) toggleText.textContent = `Ver ${variantCount} variante${variantCount !== 1 ? 's' : ''}`;
    } else {
      State.expandedCards.add(numId);
      cardEl.classList.add('expanded');
      if (collapseEl) collapseEl.style.display = 'block';
      if (toggleBtn)  toggleBtn.setAttribute('aria-expanded', 'true');
      if (toggleText) toggleText.textContent = 'Ocultar variantes';
    }
  }

  // ── Toggle Global (Desplegar todos / Plegar todos) ─────────────────────────

  function toggleAllCards() {
    if (State.allExpanded) {
      // Plegar todos
      State.expandedCards.clear();
      State.allExpanded = false;
      if (DOM.btnToggleAllText) DOM.btnToggleAllText.textContent = 'Desplegar todos';
    } else {
      // Desplegar todos los productos de la página actual
      const startIndex = (State.currentPage - 1) * State.pageSize;
      const pageItems = State.filtered.slice(startIndex, startIndex + State.pageSize);
      pageItems.forEach(p => State.expandedCards.add(p.product_id));
      State.allExpanded = true;
      if (DOM.btnToggleAllText) DOM.btnToggleAllText.textContent = 'Plegar todos';
    }

    renderCatalog();
  }

  // ── Render de Paginación (30 por página) ───────────────────────────────────

  function renderPagination(totalPages) {
    if (!DOM.paginationNav) return;

    if (totalPages <= 1) {
      DOM.paginationNav.innerHTML = '';
      return;
    }

    const current = State.currentPage;
    const buttons = [];

    // Botón Primera Página
    buttons.push(`
      <button class="page-btn" data-page="1" ${current === 1 ? 'disabled' : ''} title="Ir a la primera página">
        « Primera
      </button>
    `);

    // Botón Anterior
    buttons.push(`
      <button class="page-btn" data-page="${current - 1}" ${current === 1 ? 'disabled' : ''} title="Página anterior">
        ‹ Anterior
      </button>
    `);

    // Ventana inteligente de números de página (máximo 5 botones numéricos visibles)
    const delta = 2;
    const startPage = Math.max(1, current - delta);
    const endPage   = Math.min(totalPages, current + delta);

    if (startPage > 1) {
      buttons.push(`<button class="page-btn" data-page="1">1</button>`);
      if (startPage > 2) {
        buttons.push(`<span class="page-ellipsis">…</span>`);
      }
    }

    for (let p = startPage; p <= endPage; p++) {
      const isActive = p === current;
      buttons.push(`
        <button class="page-btn ${isActive ? 'active' : ''}" data-page="${p}" ${isActive ? 'aria-current="page"' : ''}>
          ${p}
        </button>
      `);
    }

    if (endPage < totalPages) {
      if (endPage < totalPages - 1) {
        buttons.push(`<span class="page-ellipsis">…</span>`);
      }
      buttons.push(`<button class="page-btn" data-page="${totalPages}">${totalPages}</button>`);
    }

    // Botón Siguiente
    buttons.push(`
      <button class="page-btn" data-page="${current + 1}" ${current === totalPages ? 'disabled' : ''} title="Página siguiente">
        Siguiente ›
      </button>
    `);

    // Botón Última Página
    buttons.push(`
      <button class="page-btn" data-page="${totalPages}" ${current === totalPages ? 'disabled' : ''} title="Ir a la última página">
        Última »
      </button>
    `);

    const startItem = Math.min((current - 1) * State.pageSize + 1, State.filtered.length);
    const endItem   = Math.min(current * State.pageSize, State.filtered.length);

    DOM.paginationNav.innerHTML = `
      ${buttons.join('')}
      <div class="pagination-info">
        Página <strong>${current}</strong> de <strong>${totalPages}</strong> · Mostrando ${fmtNumber(startItem)}–${fmtNumber(endItem)} de ${fmtNumber(State.filtered.length)} modelos padres (30 por página)
      </div>
    `;

    // Bind de clics en botones de paginación
    DOM.paginationNav.querySelectorAll('.page-btn[data-page]').forEach(btn => {
      btn.addEventListener('click', () => {
        const targetPage = Number(btn.dataset.page);
        if (targetPage >= 1 && targetPage <= totalPages && targetPage !== State.currentPage) {
          State.currentPage = targetPage;
          renderCatalog();
          window.scrollTo({ top: DOM.catalogGrid.offsetTop - 80, behavior: 'smooth' });
        }
      });
    });
  }

  // ── Ordenamiento ────────────────────────────────────────────────────────────

  function applySorting() {
    State.filtered.sort((a, b) => {
      const skuA = (a.model || a.parent_sku || '').toUpperCase();
      const skuB = (b.model || b.parent_sku || '').toUpperCase();

      switch (State.sortBy) {
        case 'sku-asc':
          return skuA.localeCompare(skuB, undefined, { numeric: true, sensitivity: 'base' });
        case 'sku-desc':
          return skuB.localeCompare(skuA, undefined, { numeric: true, sensitivity: 'base' });
        case 'title-asc':
          return (a.title || '').localeCompare(b.title || '');
        case 'variants-desc':
          return (b.variant_count || 0) - (a.variant_count || 0);
        case 'stock-desc':
          return (b.total_stock || 0) - (a.total_stock || 0);
        case 'stock-asc':
          return (a.total_stock || 0) - (b.total_stock || 0);
        case 'price-desc':
          return (b.max_price || 0) - (a.max_price || 0);
        case 'price-asc':
          return (a.min_price || 999999999) - (b.min_price || 999999999);
        default:
          return 0;
      }
    });
  }

  // ── Filtrado en Cliente ─────────────────────────────────────────────────────

  function applyFilters() {
    const query = State.searchQuery.toLowerCase().trim();

    State.filtered = State.catalog.filter(product => {
      // 1. Filtro de búsqueda (título, sku padre, modelo, marca o sku de variantes)
      if (query) {
        const baseSku  = (product.model || product.parent_sku || '').toLowerCase();
        const inTitle  = product.title?.toLowerCase().includes(query);
        const inSku    = product.parent_sku?.toLowerCase().includes(query);
        const inModel  = baseSku.includes(query);
        const inBrand  = product.brand?.toLowerCase().includes(query);
        const inVariant= product.variants?.some(v => v.seller_sku?.toLowerCase().includes(query));

        if (!inTitle && !inSku && !inModel && !inBrand && !inVariant) {
          return false;
        }
      }

      // 2. Filtro de Tiendas (Exclusivo o Todas)
      if (State.selectedStore !== 'all') {
        const hasStore = (product.stores_summary || []).includes(State.selectedStore);
        if (!hasStore) return false;
      }

      // 3. Filtro de Estados (inclusivo: modelos mixtos aparecen en los filtros correspondientes)
      if (State.selectedStatus !== 'all') {
        let hasActive, hasDeleted, hasInactive, hasOther;

        if (State.selectedStore !== 'all') {
          // Filtro por tienda específica: verificar el estado dentro de ESA tienda
          hasActive = (product.variants || []).some(v => 
            (v.stores || []).some(s => s.store_name === State.selectedStore && s.status === 'active')
          );
          hasDeleted = (product.variants || []).some(v => 
            (v.stores || []).some(s => s.store_name === State.selectedStore && (s.status === 'deleted' || v.seller_sku.includes('_DELETED_')))
          );
          hasInactive = (product.variants || []).some(v => 
            (v.stores || []).some(s => s.store_name === State.selectedStore && s.status === 'inactive')
          );
          hasOther = (product.variants || []).some(v => 
            (v.stores || []).some(s => s.store_name === State.selectedStore && !['active', 'inactive', 'deleted'].includes(s.status))
          );
        } else {
          // Todas las tiendas: inclusivo según los flags y conteos del modelo
          hasActive   = Boolean(product.has_active   || (product.active_count ?? 0) > 0   || (product.variants || []).some(v => v.has_active   || v.status === 'active'));
          hasDeleted  = Boolean(product.has_deleted  || (product.deleted_count ?? 0) > 0  || product.is_deleted || (product.variants || []).some(v => v.has_deleted || v.status === 'deleted' || v.seller_sku.includes('_DELETED_')));
          hasInactive = Boolean(product.has_inactive || (product.inactive_count ?? 0) > 0 || (product.variants || []).some(v => v.has_inactive || v.status === 'inactive'));
          hasOther    = Boolean((product.other_count ?? 0) > 0 || (product.variants || []).some(v => v.has_other));
        }

        if (State.selectedStatus === 'deleted') {
          if (!hasDeleted) return false;
        } else if (State.selectedStatus === 'active') {
          if (!hasActive) return false;
        } else if (State.selectedStatus === 'inactive') {
          if (!hasInactive) return false;
        } else if (State.selectedStatus === 'other') {
          if (!hasOther) return false;
        }
      }

      return true;
    });

    // Resetear a la página 1 al aplicar cualquier nuevo filtro
    State.currentPage = 1;

    // Aplicar ordenamiento
    applySorting();

    // Renderizar
    renderCatalog();
  }

  // ── Render del Catálogo con Paginación de 30 Modelos ────────────────────────

  function renderCatalog() {
    const totalFiltered = State.filtered.length;
    const totalPages = Math.ceil(totalFiltered / State.pageSize) || 1;

    // Asegurar que la página activa esté en rango válido
    if (State.currentPage > totalPages) {
      State.currentPage = totalPages;
    }
    if (State.currentPage < 1) {
      State.currentPage = 1;
    }

    if (totalFiltered === 0) {
      DOM.resultsCount.textContent = '0 modelos';
      if (State.catalog.length === 0) {
        renderInitialState();
      } else {
        renderEmpty();
      }
      return;
    }

    DOM.resultsCount.textContent = `${fmtNumber(totalFiltered)} modelo${totalFiltered !== 1 ? 's' : ''} (Pág. ${State.currentPage}/${totalPages})`;

    // Extraer solo los 30 modelos correspondientes a la página actual
    const startIndex = (State.currentPage - 1) * State.pageSize;
    const endIndex   = startIndex + State.pageSize;
    const pageItems  = State.filtered.slice(startIndex, endIndex);

    const fragment = document.createDocumentFragment();
    const wrapper  = document.createElement('div');
    wrapper.innerHTML = pageItems.map(buildParentCard).join('');
    while (wrapper.firstChild) {
      fragment.appendChild(wrapper.firstChild);
    }

    DOM.catalogGrid.innerHTML = '';
    DOM.catalogGrid.appendChild(fragment);

    // Renderizar barra de paginación
    renderPagination(totalPages);
  }

  // ── Actualizar Stats ────────────────────────────────────────────────────────

  function updateStats() {
    DOM.statModels.textContent   = fmtNumber(State.totalModels);
    DOM.statVariants.textContent = fmtNumber(State.totalVariants);
    DOM.statStock.textContent    = fmtNumber(State.totalStock);
    DOM.statLastSync.textContent = fmtDate(State.lastSyncedAt);

    if (DOM.badgeActive) {
      DOM.badgeActive.textContent = State.statusCounts.active ? `(${fmtNumber(State.statusCounts.active)})` : '';
    }
    if (DOM.badgeInactive) {
      DOM.badgeInactive.textContent = State.statusCounts.inactive ? `(${fmtNumber(State.statusCounts.inactive)})` : '';
    }
    if (DOM.badgeDeleted) {
      DOM.badgeDeleted.textContent = State.statusCounts.deleted ? `(${fmtNumber(State.statusCounts.deleted)})` : '';
    }
  }

  // ── Cargar Catálogo desde la API ────────────────────────────────────────────

  async function loadCatalog() {
    renderSkeletons(6);
    setStatus('syncing', 'Cargando catálogo…');

    try {
      const resp = await fetch(API.getCatalog, { cache: 'no-store' });
      if (!resp.ok) throw new Error(`HTTP ${resp.status}`);

      const data = await resp.json();
      if (!data.success) throw new Error(data.message || 'Error en el servidor');

      State.catalog       = data.catalog        ?? [];
      State.totalModels   = data.total_models   ?? 0;
      State.totalVariants = data.total_variants ?? 0;
      State.totalStock    = data.total_stock    ?? 0;
      State.lastSyncedAt  = data.last_synced_at;
      State.statusCounts  = data.status_counts  ?? { active: 0, inactive: 0, deleted: 0, other: 0 };

      updateStats();
      applyFilters();

      if (State.catalog.length > 0) {
        setStatus('synced', `${fmtNumber(State.totalModels)} modelos · ${fmtNumber(State.totalVariants)} variantes · ${fmtDate(State.lastSyncedAt)}`);
      } else {
        setStatus('', 'Sin datos. Sincroniza el catálogo.');
        renderInitialState();
      }
    } catch (err) {
      setStatus('error', 'Error al cargar el catálogo');
      renderEmpty('No se pudo cargar el catálogo. Verifica la conexión al servidor.');
      console.error('[loadCatalog]', err);
    }
  }

  // ── Sincronizar Tienda por Tienda con Progreso ──────────────────────────────

  async function syncCatalog() {
    if (State.syncing) return;
    State.syncing = true;

    DOM.btnSync.disabled  = true;
    DOM.btnClean.disabled = true;
    DOM.btnSync.querySelector('.spinner').style.display = 'block';
    DOM.btnSync.querySelector('.btn-label').textContent = 'Sincronizando…';
    showProgress();

    const stores = [
      { id: 0, name: 'CrazyFamily' },
      { id: 1, name: 'OfertasImperdibles' },
      { id: 2, name: 'Abizi' }
    ];

    let totalUpserted = 0;
    let totalFetched = 0;
    const allStoreDetails = [];
    const startTime = Date.now();

    try {
      // Sincronizar tienda por tienda, página por página (1.000 productos por lote)
      // para descarga real completa de Falabella sin tiempos de espera ni bypasses.
      for (let s = 0; s < stores.length; s++) {
        const store = stores[s];
        let offset = 0;
        let hasMore = true;
        let storeUpserted = 0;
        let storeFetched = 0;
        let storeTotal = 0;

        while (hasMore) {
          const progressMsg = storeFetched > 0
            ? `Sincronizando ${store.name} (${fmtNumber(storeFetched)} descargados)…`
            : `Sincronizando ${store.name}…`;

          setStatus('syncing', progressMsg);

          // Calcular porcentaje global de progreso estimado (aprox. 7.500 productos por tienda)
          const storeWeight = 1 / stores.length;
          const storeFraction = Math.min(offset / 7500, 0.95);
          const globalPct = Math.round(((s + storeFraction) * storeWeight) * 100);
          if (DOM.progressFill) {
            DOM.progressFill.style.width = `${Math.max(5, Math.min(95, globalPct))}%`;
          }

          const resp = await fetch(`${API.sync}?store=${store.id}&offset=${offset}`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
          });

          if (!resp.ok) {
            throw new Error(`Error HTTP ${resp.status} al sincronizar ${store.name}`);
          }

          const data = await resp.json();
          if (!data.success) {
            throw new Error(data.message || `Error al sincronizar ${store.name}`);
          }

          const fetched = data.fetched ?? 0;
          const upserted = data.upserted ?? 0;
          storeTotal = data.total_count ?? storeTotal;
          storeFetched += fetched;
          storeUpserted += upserted;
          totalFetched += fetched;
          totalUpserted += upserted;

          // Si no hay más productos o fetched es 0, terminamos esta tienda
          if (!data.has_more || fetched === 0 || data.next_offset === offset) {
            hasMore = false;
          } else {
            offset = data.next_offset;
          }
        }

        allStoreDetails.push({
          store: store.name,
          upserted: storeUpserted,
          fetched: storeFetched,
        });
      }

      const duration = ((Date.now() - startTime) / 1000).toFixed(1);
      const storesSummary = allStoreDetails
        .map(s => `${s.store}: ${fmtNumber(s.upserted)}`)
        .join(' · ');

      showToast('success',
        `Sincronización completada en ${duration}s`,
        `${fmtNumber(totalUpserted)} variantes descargadas y actualizadas · ${storesSummary}`
      );

      hideProgress(true);
      await loadCatalog();

    } catch (err) {
      hideProgress(false);
      setStatus('error', 'Error de sincronización');
      showToast('error', 'Error al sincronizar', err.message);
      console.error('[syncCatalog]', err);
    } finally {
      State.syncing = false;
      DOM.btnSync.disabled  = false;
      DOM.btnClean.disabled = false;
      DOM.btnSync.querySelector('.spinner').style.display = 'none';
      DOM.btnSync.querySelector('.btn-label').textContent = 'Sincronizar Catálogo';
    }
  }

  // ── Limpiar Base de Datos ───────────────────────────────────────────────────

  async function cleanDatabase() {
    State.cleaning = true;
    DOM.btnModalConfirm.disabled = true;
    DOM.btnModalConfirm.querySelector('.spinner').style.display = 'block';
    DOM.btnModalConfirm.querySelector('.btn-label').textContent = 'Limpiando…';

    try {
      const resp = await fetch(API.clean, {
        method:  'POST',
        headers: { 'Content-Type': 'application/json' },
        body:    JSON.stringify({ confirm: true }),
      });

      const data = await resp.json();
      closeModal();

      if (data.success) {
        State.catalog       = [];
        State.filtered      = [];
        State.totalModels   = 0;
        State.totalVariants = 0;
        State.totalStock    = 0;
        State.lastSyncedAt  = null;
        State.currentPage   = 1;
        State.statusCounts  = { active: 0, inactive: 0, deleted: 0, other: 0 };
        State.expandedCards.clear();
        updateStats();
        renderInitialState();
        setStatus('', 'Base de datos limpiada');
        showToast('success', 'Base de datos limpiada', 'Todos los productos han sido eliminados.');
      } else {
        throw new Error(data.message);
      }
    } catch (err) {
      closeModal();
      showToast('error', 'Error al limpiar', err.message);
      console.error('[cleanDatabase]', err);
    } finally {
      State.cleaning = false;
      DOM.btnModalConfirm.disabled = false;
      DOM.btnModalConfirm.querySelector('.spinner').style.display = 'none';
      DOM.btnModalConfirm.querySelector('.btn-label').textContent = 'Sí, limpiar';
    }
  }

  // ── Modal ───────────────────────────────────────────────────────────────────

  function openModal() {
    DOM.modalOverlay.classList.add('open');
    DOM.modalOverlay.setAttribute('aria-hidden', 'false');
    DOM.btnModalCancel.focus();
  }

  function closeModal() {
    DOM.modalOverlay.classList.remove('open');
    DOM.modalOverlay.setAttribute('aria-hidden', 'true');
    DOM.btnClean.focus();
  }

  // ── Toggle Filters (Modo Exclusivo de Tienda y Estado) ───────────────────────

  function bindToggleButtons() {
    // Filtro de Tiendas: "Todas" vs tienda individual
    const storeBtns = document.querySelectorAll('[data-store]');
    storeBtns.forEach(btn => {
      if (!btn.classList.contains('toggle-btn')) return;

      btn.addEventListener('click', () => {
        const store = btn.dataset.store;
        State.selectedStore = store;

        document.querySelectorAll('.toggle-btn[data-store]').forEach(b => {
          const isActive = b.dataset.store === store;
          b.classList.toggle('active', isActive);
          b.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        applyFilters();
      });
    });

    // Filtro de Estados: "Todos", "Activos", "Inactivos", "Borrados", "Otros"
    const statusBtns = document.querySelectorAll('.toggle-btn[data-status]');
    statusBtns.forEach(btn => {
      btn.addEventListener('click', () => {
        const status = btn.dataset.status;
        State.selectedStatus = status;

        statusBtns.forEach(b => {
          const isActive = b.dataset.status === status;
          b.classList.toggle('active', isActive);
          b.setAttribute('aria-pressed', isActive ? 'true' : 'false');
        });

        applyFilters();
      });
    });

    // Selector de Ordenamiento
    if (DOM.sortSelect) {
      DOM.sortSelect.addEventListener('change', e => {
        State.sortBy = e.target.value;
        applyFilters();
      });
    }

    // Botón Expandir / Colapsar Todos
    if (DOM.btnToggleAll) {
      DOM.btnToggleAll.addEventListener('click', () => toggleAllCards());
    }
  }

  // ── Event Delegation para Cards y Acordeones ───────────────────────────────

  function bindCatalogInteractions() {
    DOM.catalogGrid.addEventListener('click', e => {
      // Si el clic fue en un enlace de tienda o falabella direct, permitir navegación nativa
      if (e.target.closest('a')) return;

      // Detectar clic en el header o en el botón del acordeón
      const trigger = e.target.closest('[data-action="toggle-card"]');
      if (trigger) {
        const productId = trigger.dataset.id;
        if (productId) {
          toggleCard(productId);
        }
      }
    });
  }

  // ===========================================================================
  // MÓDULOS DE OPERACIONES MASIVAS Y API FEEDS
  // ===========================================================================

  // ── 1. Navegación por Pestañas (3 Tabs) ─────────────────────────────────────
  function bindTabs() {
    const tabs = [
      { btn: DOM.tabBtnCatalog, view: DOM.viewCatalog },
      { btn: DOM.tabBtnStock,   view: DOM.viewStock },
      { btn: DOM.tabBtnStatus,  view: DOM.viewStatus },
      { btn: DOM.tabBtnFeeds,   view: DOM.viewFeeds },
    ];

    // Verificar que todos existen
    if (tabs.some(t => !t.btn || !t.view)) return;

    function activateTab(activeIndex) {
      tabs.forEach((t, i) => {
        const isActive = i === activeIndex;
        t.btn.classList.toggle('active', isActive);
        t.btn.setAttribute('aria-selected', String(isActive));
        t.view.style.display = isActive ? 'block' : 'none';
      });
    }

    tabs.forEach((t, i) => {
      t.btn.addEventListener('click', () => activateTab(i));
    });
  }

  // Helper para leer tiendas marcadas en checkboxes
  function getCheckedStores(selector) {
    const checked = [];
    document.querySelectorAll(selector).forEach(chk => {
      if (chk.checked) checked.push(chk.value);
    });
    return checked.length > 0 ? checked : ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
  }

  // ── 2. Modo de Prueba Individual (1 Producto) ──────────────────────────────
  function bindSingleProductTest() {
    if (!DOM.btnSingleInspect) return;

    if (DOM.btnCloseSingleConsole) {
      DOM.btnCloseSingleConsole.addEventListener('click', () => {
        DOM.singleTestConsole.style.display = 'none';
      });
    }

    // Inspeccionar SKU
    DOM.btnSingleInspect.addEventListener('click', async () => {
      const sku = DOM.singleTestSku.value.trim();
      if (!sku) {
        showToast('warning', 'SKU requerido', 'Por favor ingresa un SKU para inspeccionar.');
        DOM.singleTestSku.focus();
        return;
      }

      DOM.btnSingleInspect.disabled = true;
      try {
        const res = await fetch(`/api/test_single_product.php?action=inspect&sku=${encodeURIComponent(sku)}`);
        const data = await res.json();
        DOM.singleTestConsole.style.display = 'block';
        DOM.singleTestOutput.textContent = JSON.stringify(data, null, 2);

        if (data.found_in_db) {
          showToast('success', 'SKU encontrado', `El SKU '${sku}' se encontró en ${data.stores_count} tiendas.`);
        } else {
          showToast('warning', 'No encontrado en BD', `El SKU '${sku}' no existe en la base de datos local.`);
        }
      } catch (err) {
        showToast('error', 'Error al inspeccionar', err.message);
      } finally {
        DOM.btnSingleInspect.disabled = false;
      }
    });

    // Enviar Feed de Stock para 1 Producto
    DOM.btnSingleStock.addEventListener('click', async () => {
      const sku = DOM.singleTestSku.value.trim();
      const store = DOM.singleTestStore.value;
      const qty = parseInt(DOM.singleTestQty.value, 10);

      if (!sku) {
        showToast('warning', 'SKU requerido', 'Por favor ingresa un SKU.');
        DOM.singleTestSku.focus();
        return;
      }
      if (isNaN(qty) || qty < 0) {
        showToast('warning', 'Stock inválido', 'Ingresa una cantidad válida (0 o mayor).');
        return;
      }

      DOM.btnSingleStock.disabled = true;
      try {
        const res = await fetch('/api/test_single_product.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'set_stock', sku, store, quantity: qty }),
        });
        const data = await res.json();
        DOM.singleTestConsole.style.display = 'block';
        DOM.singleTestOutput.textContent = JSON.stringify(data, null, 2);

        if (data.success) {
          showToast('success', 'Feed de Stock Enviado', data.message);
        } else {
          showToast('error', 'Fallo al enviar Feed', data.error || 'Error de la API de Falabella');
        }
      } catch (err) {
        showToast('error', 'Error de conexión', err.message);
      } finally {
        DOM.btnSingleStock.disabled = false;
      }
    });

    // Enviar Feed de Estado (Activar 1 Producto)
    DOM.btnSingleActivate.addEventListener('click', () => sendSingleStatusTest('active'));
    DOM.btnSingleDeactivate.addEventListener('click', () => sendSingleStatusTest('inactive'));

    async function sendSingleStatusTest(status) {
      const sku = DOM.singleTestSku.value.trim();
      const store = DOM.singleTestStore.value;
      if (!sku) {
        showToast('warning', 'SKU requerido', 'Por favor ingresa un SKU.');
        DOM.singleTestSku.focus();
        return;
      }

      DOM.btnSingleActivate.disabled = true;
      DOM.btnSingleDeactivate.disabled = true;
      try {
        const res = await fetch('/api/test_single_product.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ action: 'set_status', sku, store, status }),
        });
        const data = await res.json();
        DOM.singleTestConsole.style.display = 'block';
        DOM.singleTestOutput.textContent = JSON.stringify(data, null, 2);

        if (data.success) {
          showToast('success', `Estado '${status}' aplicado`, data.message);
        } else {
          showToast('error', 'Fallo al cambiar estado', data.error || 'Error de la API de Falabella');
        }
      } catch (err) {
        showToast('error', 'Error de conexión', err.message);
      } finally {
        DOM.btnSingleActivate.disabled = false;
        DOM.btnSingleDeactivate.disabled = false;
      }
    }
  }

  // ── 3. Módulo A: Carga Masiva de Stock por Archivo (CSV / Excel) ────────────
  function bindFileUpload() {
    if (!DOM.fileDropzone || !DOM.fileStockInput) return;

    let currentFile = null;

    if (DOM.btnCloseFileConsole) {
      DOM.btnCloseFileConsole.addEventListener('click', () => {
        DOM.fileResultsBox.style.display = 'none';
      });
    }

    if (DOM.btnFileSelectAllStores) {
      DOM.btnFileSelectAllStores.addEventListener('click', () => {
        document.querySelectorAll('.store-checkboxes-group input[type="checkbox"]').forEach(c => c.checked = true);
      });
    }

    // Drag & Drop handlers
    DOM.fileDropzone.addEventListener('click', e => {
      if (e.target.closest('#btn-remove-file')) return;
      DOM.fileStockInput.click();
    });

    DOM.fileDropzone.addEventListener('dragover', e => {
      e.preventDefault();
      DOM.fileDropzone.classList.add('dragover');
    });

    DOM.fileDropzone.addEventListener('dragleave', () => {
      DOM.fileDropzone.classList.remove('dragover');
    });

    DOM.fileDropzone.addEventListener('drop', e => {
      e.preventDefault();
      DOM.fileDropzone.classList.remove('dragover');
      if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
        handleSelectedFile(e.dataTransfer.files[0]);
      }
    });

    DOM.fileStockInput.addEventListener('change', () => {
      if (DOM.fileStockInput.files && DOM.fileStockInput.files.length > 0) {
        handleSelectedFile(DOM.fileStockInput.files[0]);
      }
    });

    if (DOM.btnRemoveFile) {
      DOM.btnRemoveFile.addEventListener('click', e => {
        e.stopPropagation();
        currentFile = null;
        DOM.fileStockInput.value = '';
        DOM.selectedFileInfo.style.display = 'none';
        DOM.fileDropzone.querySelector('.dropzone-inner .dropzone-icon').style.display = 'block';
        DOM.fileDropzone.querySelector('.dropzone-text').style.display = 'block';
        DOM.btnProcessFile.disabled = true;
      });
    }

    function handleSelectedFile(file) {
      const ext = file.name.split('.').pop().toLowerCase();
      if (!['csv', 'xlsx', 'txt'].includes(ext)) {
        showToast('error', 'Formato no soportado', 'Por favor selecciona un archivo .csv o .xlsx');
        return;
      }

      currentFile = file;
      DOM.selectedFileName.textContent = file.name;
      DOM.selectedFileSize.textContent = (file.size / 1024).toFixed(1) + ' KB';
      DOM.selectedFileInfo.style.display = 'flex';
      DOM.fileDropzone.querySelector('.dropzone-inner .dropzone-icon').style.display = 'none';
      DOM.fileDropzone.querySelector('.dropzone-text').style.display = 'none';
      DOM.btnProcessFile.disabled = false;
    }

    // Botón Procesar Archivo
    DOM.btnProcessFile.addEventListener('click', async () => {
      if (!currentFile) return;

      const selectedStores = getCheckedStores('#chk-file-crazy, #chk-file-ofertas, #chk-file-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Selecciona al menos una tienda', 'Marca las casillas de las tiendas donde impactará el stock.');
        return;
      }

      DOM.btnProcessFile.disabled = true;
      DOM.btnProcessFile.classList.add('loading');
      showProgress();

      const formData = new FormData();
      formData.append('file', currentFile);
      selectedStores.forEach(s => formData.append('stores[]', s));

      try {
        const res = await fetch('/api/bulk_stock_upload.php', {
          method: 'POST',
          body: formData,
        });
        const data = await res.json();
        hideProgress(data.success);

        DOM.fileResultsBox.style.display = 'block';
        DOM.fileResultsOutput.textContent = JSON.stringify(data, null, 2);

        if (data.success) {
          DOM.fileResultsMetrics.innerHTML = `
            <span class="metric-pill metric-success">Filas leídas: <strong>${data.total_rows_read}</strong></span>
            <span class="metric-pill metric-success">Matches en BD: <strong>${data.matches_found}</strong></span>
            <span class="metric-pill metric-warning">SKUs omitidos: <strong>${data.skus_omitted}</strong></span>
            <span class="metric-pill">Columna SKU: <strong>${data.detected_columns.sku_column}</strong></span>
            <span class="metric-pill">Columna Stock: <strong>${data.detected_columns.stock_column}</strong></span>
          `;
          showToast('success', 'Carga Completada', data.message);
          loadCatalog();
        } else {
          DOM.fileResultsMetrics.innerHTML = `<span class="metric-pill metric-danger">Error: ${data.error}</span>`;
          showToast('error', 'Error en procesamiento', data.error);
        }
      } catch (err) {
        hideProgress(false);
        showToast('error', 'Error de red al subir archivo', err.message);
      } finally {
        DOM.btnProcessFile.disabled = false;
        DOM.btnProcessFile.classList.remove('loading');
      }
    });
  }

  // ── 4. Módulo B: Sincronización Lady Genny ──────────────────────────────────
  function bindLadyGennySync() {
    if (!DOM.btnLadygennySync || !DOM.btnLadygennyDryrun) return;

    if (DOM.btnCloseLadyConsole) {
      DOM.btnCloseLadyConsole.addEventListener('click', () => {
        DOM.ladygennyResultsBox.style.display = 'none';
      });
    }

    DOM.btnLadygennyDryrun.addEventListener('click', () => runLadyGenny(true));
    DOM.btnLadygennySync.addEventListener('click', () => runLadyGenny(false));

    async function runLadyGenny(isDryRun) {
      const selectedStores = getCheckedStores('#chk-lady-crazy, #chk-lady-ofertas, #chk-lady-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Sin tiendas seleccionadas', 'Selecciona al menos una tienda para sincronizar Lady Genny.');
        return;
      }

      const activeBtn = isDryRun ? DOM.btnLadygennyDryrun : DOM.btnLadygennySync;
      const originalHtml = activeBtn.innerHTML;

      DOM.btnLadygennyDryrun.disabled = true;
      DOM.btnLadygennySync.disabled = true;
      activeBtn.classList.add('loading');
      activeBtn.innerHTML = `<span class="spinner" style="display:inline-block"></span> ${isDryRun ? 'Simulando…' : 'Sincronizando…'}`;

      showProgress();

      if (isDryRun) {
        // Modo simulación rápida
        try {
          const res = await fetch('/api/sync_ladygenny.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              dry_run: 1,
              stores: selectedStores,
            }),
          });
          const data = await res.json();
          hideProgress(data.success);

          DOM.ladygennyResultsBox.style.display = 'block';
          DOM.ladygennyResultsOutput.textContent = JSON.stringify(data, null, 2);

          if (data.success) {
            DOM.ladygennyResultsMetrics.innerHTML = `
              <span class="metric-pill metric-warning">Modelos Agotados Web: <strong>${data.scraped_out_of_stock}</strong></span>
              <span class="metric-pill metric-danger">Stock ➔ 0: <strong>${fmtNumber(data.will_set_to_0_stock)}</strong></span>
              <span class="metric-pill metric-success">Stock ➔ 15: <strong>${fmtNumber(data.will_set_to_15_stock)}</strong></span>
              <span class="metric-pill">Tiempo: <strong>${(data.duration_ms / 1000).toFixed(2)}s</strong></span>
            `;
            showToast('warning', 'Simulación Lady Genny', data.message);
          } else {
            DOM.ladygennyResultsMetrics.innerHTML = `<span class="metric-pill metric-danger">Error: ${data.error}</span>`;
            showToast('error', 'Fallo en Lady Genny', data.error);
          }
        } catch (err) {
          hideProgress(false);
          showToast('error', 'Error al simular Lady Genny', err.message);
        } finally {
          DOM.btnLadygennyDryrun.disabled = false;
          DOM.btnLadygennySync.disabled = false;
          activeBtn.classList.remove('loading');
          activeBtn.innerHTML = originalHtml;
        }
        return;
      }

      // Modo ejecución real: progreso paso a paso por tienda
      initLadyGennyProgress(
        'Sincronizando Stock con Lady Genny…',
        'Analizando agotados web por Color/Talla y despachando feeds de stock a Falabella. Mantén esta pestaña abierta.',
        selectedStores
      );

      let totalVariantsUpdated = 0;
      let totalSet0 = 0;
      let totalSet15 = 0;
      const allStoreResults = [];

      try {
        for (let i = 0; i < selectedStores.length; i++) {
          const store = selectedStores[i];
          const step = i + 1;

          setStatus('syncing', `Lady Genny: Sincronizando ${store} (${step}/${selectedStores.length}) · Despachando a Falabella…`);
          updateLadyGennyProgressStore(store, 'running', 'Despachando lotes de stock a Falabella API…', step, selectedStores.length);

          const res = await fetch('/api/sync_ladygenny.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              dry_run: 0,
              stores: [store],
            }),
          });

          const data = await res.json();
          if (!data.success) {
            updateLadyGennyProgressStore(store, 'error', data.error || 'Fallo', step, selectedStores.length);
            throw new Error(`Error en ${store}: ` + (data.error || 'Fallo al sincronizar'));
          }

          totalVariantsUpdated += (data.total_variants_updated ?? 0);
          totalSet0 += (data.set_to_0_stock ?? 0);
          totalSet15 += (data.set_to_15_stock ?? 0);
          if (data.stores_updated) allStoreResults.push(...data.stores_updated);

          const store0 = data.set_to_0_stock ?? 0;
          const store15 = data.set_to_15_stock ?? 0;
          updateLadyGennyProgressStore(
            store,
            'success',
            `${fmtNumber(data.total_variants_updated ?? 0)} variantes (Agotados: ${store0} | Disponibles: ${store15})`,
            step,
            selectedStores.length
          );

          // Consola en vivo tienda a tienda
          DOM.ladygennyResultsBox.style.display = 'block';
          DOM.ladygennyResultsOutput.textContent = JSON.stringify({
            progreso: `${step}/${selectedStores.length} tiendas procesadas`,
            tiendas: allStoreResults,
          }, null, 2);
        }

        finishLadyGennyProgress(
          true,
          'Sincronización Lady Genny Completada con Éxito',
          `Se actualizaron ${fmtNumber(totalVariantsUpdated)} variantes (${fmtNumber(totalSet0)} a Stock 0 y ${fmtNumber(totalSet15)} a Stock 15) en ${selectedStores.join(', ')}.`
        );

        DOM.ladygennyResultsMetrics.innerHTML = `
          <span class="metric-pill metric-danger">Stock ➔ 0: <strong>${fmtNumber(totalSet0)}</strong></span>
          <span class="metric-pill metric-success">Stock ➔ 15: <strong>${fmtNumber(totalSet15)}</strong></span>
          <span class="metric-pill">Variantes: <strong>${fmtNumber(totalVariantsUpdated)}</strong></span>
          <span class="metric-pill metric-success">Tiendas: <strong>${allStoreResults.length}</strong></span>
        `;
        DOM.ladygennyResultsOutput.textContent = JSON.stringify({
          success: true,
          action: 'sync_ladygenny',
          total_variants_updated: totalVariantsUpdated,
          total_set_to_0: totalSet0,
          total_set_to_15: totalSet15,
          stores_updated: allStoreResults,
        }, null, 2);

        setStatus('', 'Lady Genny sincronizado');
        showToast('success', 'Sincronización Exitosa', `Se actualizaron ${fmtNumber(totalVariantsUpdated)} variantes de Lady Genny en Falabella.`, 8000);
        if (typeof loadCatalog === 'function') {
          await loadCatalog();
        }

      } catch (err) {
        finishLadyGennyProgress(false, 'Error en Sincronización Lady Genny', err.message);
        setStatus('error', 'Error en Lady Genny');
        showToast('error', 'Fallo en Lady Genny', err.message);
      } finally {
        DOM.btnLadygennyDryrun.disabled = false;
        DOM.btnLadygennySync.disabled = false;
        activeBtn.classList.remove('loading');
        activeBtn.innerHTML = originalHtml;
      }
    }
  }

  // ── 5. Módulo C: Activación / Desactivación Masiva de SKUs ──────────────────
  function bindBulkStatus() {
    if (!DOM.btnActivateSelection || !DOM.btnDeactivateSelection) return;

    if (DOM.btnCloseStatusConsole) {
      DOM.btnCloseStatusConsole.addEventListener('click', () => {
        DOM.statusResultsBox.style.display = 'none';
      });
    }

    DOM.skusListInput.addEventListener('input', () => {
      const lines = DOM.skusListInput.value
        .split(/[\r\n,;]+/)
        .map(s => s.trim())
        .filter(s => s !== '');
      DOM.skusCounterBadge.textContent = `${lines.length} SKU${lines.length !== 1 ? 's' : ''}`;
    });

    DOM.btnActivateSelection.addEventListener('click', () => executeBulkStatus('activate'));
    DOM.btnDeactivateSelection.addEventListener('click', () => executeBulkStatus('deactivate'));

    async function executeBulkStatus(action) {
      const skus = DOM.skusListInput.value.trim();
      if (!skus) {
        showToast('warning', 'Lista vacía', 'Pega al menos un SKU en el área de texto.');
        DOM.skusListInput.focus();
        return;
      }

      const selectedStores = getCheckedStores('#chk-status-crazy, #chk-status-ofertas, #chk-status-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Sin tiendas', 'Selecciona al menos una tienda.');
        return;
      }

      const activeBtn = action === 'activate' ? DOM.btnActivateSelection : DOM.btnDeactivateSelection;
      const skuCount = skus.split(/[\r\n,;]+/).map(s => s.trim()).filter(s => s !== '').length;

      activeBtn.disabled = true;
      activeBtn.classList.add('loading');
      if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = true;
      if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = true;

      showProgress();
      initBulkProgress(
        `${action === 'activate' ? 'Activando' : 'Desactivando'} Selección (${skuCount} SKUs)…`,
        'Enviando actualización de estado a Falabella Seller Center. Por favor espera…',
        selectedStores
      );

      try {
        selectedStores.forEach((store, idx) => {
          updateBulkProgressStore(store, 'running', 'Despachando feed…', idx + 1, selectedStores.length);
        });

        const res = await fetch('/api/bulk_status.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            action,
            skus,
            stores: selectedStores,
          }),
        });

        const data = await res.json();
        if (!data.success) {
          selectedStores.forEach((store, idx) => {
            updateBulkProgressStore(store, 'error', data.error || 'Fallo', idx + 1, selectedStores.length);
          });
          throw new Error(data.error || 'Error al cambiar estado');
        }

        selectedStores.forEach((store, idx) => {
          updateBulkProgressStore(store, 'success', 'Feed procesado', idx + 1, selectedStores.length);
        });

        finishBulkProgress(
          true,
          `Selección ${action === 'activate' ? 'Activada' : 'Desactivada'} con Éxito`,
          data.message || `${skuCount} SKUs procesados.`
        );

        DOM.statusResultsBox.style.display = 'block';
        DOM.statusResultsOutput.textContent = JSON.stringify(data, null, 2);

        showToast('success', action === 'activate' ? 'SKUs Activados' : 'SKUs Desactivados', data.message);
        loadCatalog();

      } catch (err) {
        finishBulkProgress(false, 'Error en Operación de Selección', err.message);
        showToast('error', 'Error al cambiar estado', err.message);
      } finally {
        activeBtn.disabled = false;
        activeBtn.classList.remove('loading');
        if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = false;
        if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = false;
      }
    }
  }

  // ── 6. Modal de Emergencia (Desactivar Catálogo Completo) ───────────────────
  function bindEmergencyModal() {
    if (!DOM.btnOpenEmergency || !DOM.modalEmergencyConfirm) return;

    DOM.btnOpenEmergency.addEventListener('click', () => {
      DOM.modalEmergencyConfirm.classList.add('open');
      DOM.emergencyConfirmInput.value = '';
      if (DOM.chkEmergencyZeroStock) DOM.chkEmergencyZeroStock.checked = false;
      DOM.btnEmergencyExecute.disabled = true;
      DOM.emergencyConfirmInput.focus();
    });

    DOM.btnEmergencyCancel.addEventListener('click', () => {
      DOM.modalEmergencyConfirm.classList.remove('open');
    });

    DOM.modalEmergencyConfirm.addEventListener('click', e => {
      if (e.target === DOM.modalEmergencyConfirm) {
        DOM.modalEmergencyConfirm.classList.remove('open');
      }
    });

    DOM.emergencyConfirmInput.addEventListener('input', e => {
      const isConfirmed = e.target.value.trim().toUpperCase() === 'CONFIRMAR';
      DOM.btnEmergencyExecute.disabled = !isConfirmed;
    });

    DOM.btnEmergencyExecute.addEventListener('click', async () => {
      DOM.btnEmergencyExecute.disabled = true;
      DOM.modalEmergencyConfirm.classList.remove('open');

      const selectedStores = getCheckedStores('#chk-status-crazy, #chk-status-ofertas, #chk-status-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Sin tiendas seleccionadas', 'Selecciona al menos una tienda para desactivar.');
        return;
      }

      const setZero = Boolean(DOM.chkEmergencyZeroStock && DOM.chkEmergencyZeroStock.checked);
      const allResults = [];
      let totalDeactivated = 0;

      // Estado de carga en los botones principales
      const originalEmergencyHtml = DOM.btnOpenEmergency.innerHTML;
      DOM.btnOpenEmergency.disabled = true;
      DOM.btnOpenEmergency.innerHTML = `<span class="spinner danger" style="display:inline-block"></span> Desactivando…`;
      if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = true;
      if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = true;
      if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = true;

      showProgress();
      initBulkProgress(
        'Desactivando Catálogo Completo (Feriados / Emergencia)…',
        'Despachando lotes de desactivación a Falabella Seller Center. Por favor mantén esta pestaña abierta.',
        selectedStores
      );

      try {
        for (let i = 0; i < selectedStores.length; i++) {
          const store = selectedStores[i];
          const step = i + 1;
          setStatus('syncing', `Desactivando ${store} (${step}/${selectedStores.length}) · Despachando a Falabella…`);
          updateBulkProgressStore(store, 'running', 'Despachando lotes a Falabella…', step, selectedStores.length);

          const res = await fetch('/api/bulk_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              action: 'deactivate_all',
              confirm_token: 'CONFIRMAR',
              stores: [store],
              set_zero_stock: setZero,
            }),
          });

          const data = await res.json();
          if (!data.success) {
            updateBulkProgressStore(store, 'error', data.error || 'Fallo', step, selectedStores.length);
            throw new Error(`Error en ${store}: ` + (data.error || 'Fallo al desactivar'));
          }

          const count = data.total_deactivated ?? 0;
          totalDeactivated += count;
          if (data.stores_updated) allResults.push(...data.stores_updated);

          updateBulkProgressStore(store, 'success', `${fmtNumber(count)} SKUs desactivados`, step, selectedStores.length);

          // Consola en vivo tienda a tienda
          DOM.statusResultsBox.style.display = 'block';
          DOM.statusResultsOutput.textContent = JSON.stringify({
            progreso: `${step}/${selectedStores.length} tiendas`,
            action: 'deactivate_all',
            tiendas_procesadas: allResults,
          }, null, 2);
        }

        finishBulkProgress(
          true,
          'Catálogo Desactivado con Éxito',
          `Se desactivaron ${fmtNumber(totalDeactivated)} productos en ${allResults.map(s => s.store).join(', ')}.`
        );
        setStatus('', 'Catálogo desactivado');
        DOM.statusResultsOutput.textContent = JSON.stringify({
          success: true,
          action: 'deactivate_all',
          total_deactivated: totalDeactivated,
          stores_updated: allResults,
        }, null, 2);

        showToast('warning', 'Catálogo Desactivado', `Se desactivaron ${fmtNumber(totalDeactivated)} productos en ${allResults.map(s => s.store).join(', ')}.`, 8000);
        await loadCatalog();

      } catch (err) {
        finishBulkProgress(false, 'Error en Desactivación Masiva', err.message);
        setStatus('error', 'Error en desactivación');
        showToast('error', 'Error de desactivación', err.message);
      } finally {
        DOM.btnEmergencyExecute.disabled = false;
        DOM.btnOpenEmergency.disabled = false;
        DOM.btnOpenEmergency.innerHTML = originalEmergencyHtml;
        if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = false;
        if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = false;
        if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = false;
      }
    });
  }

  // ── 7. Modal de Reactivación (Activar Catálogo Completo / Feriados) ──────────
  function bindActivateAllModal() {
    if (!DOM.btnOpenActivateAll || !DOM.modalActivateAllConfirm) return;

    // Toggle input de stock según checkbox
    if (DOM.chkActivateStock && DOM.wrapActivateStockInput) {
      DOM.chkActivateStock.addEventListener('change', () => {
        DOM.wrapActivateStockInput.style.display = DOM.chkActivateStock.checked ? 'flex' : 'none';
      });
    }

    DOM.btnOpenActivateAll.addEventListener('click', () => {
      DOM.modalActivateAllConfirm.classList.add('open');
      DOM.activateAllConfirmInput.value = '';
      if (DOM.chkActivateStock) {
        DOM.chkActivateStock.checked = false;
        if (DOM.wrapActivateStockInput) DOM.wrapActivateStockInput.style.display = 'none';
      }
      DOM.btnActivateAllExecute.disabled = true;
      DOM.activateAllConfirmInput.focus();
    });

    DOM.btnActivateAllCancel.addEventListener('click', () => {
      DOM.modalActivateAllConfirm.classList.remove('open');
    });

    DOM.modalActivateAllConfirm.addEventListener('click', e => {
      if (e.target === DOM.modalActivateAllConfirm) {
        DOM.modalActivateAllConfirm.classList.remove('open');
      }
    });

    DOM.activateAllConfirmInput.addEventListener('input', e => {
      const isConfirmed = e.target.value.trim().toUpperCase() === 'CONFIRMAR';
      DOM.btnActivateAllExecute.disabled = !isConfirmed;
    });

    DOM.btnActivateAllExecute.addEventListener('click', async () => {
      DOM.btnActivateAllExecute.disabled = true;
      DOM.modalActivateAllConfirm.classList.remove('open');

      const selectedStores = getCheckedStores('#chk-status-crazy, #chk-status-ofertas, #chk-status-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Sin tiendas seleccionadas', 'Selecciona al menos una tienda para reactivar.');
        return;
      }

      const assignStock = DOM.chkActivateStock ? DOM.chkActivateStock.checked : false;
      const stockVal = (assignStock && DOM.numActivateStock) ? parseInt(DOM.numActivateStock.value, 10) : null;
      const allResults = [];
      let totalActivated = 0;

      // Estado de carga en los botones principales
      const originalActivateHtml = DOM.btnOpenActivateAll.innerHTML;
      DOM.btnOpenActivateAll.disabled = true;
      DOM.btnOpenActivateAll.innerHTML = `<span class="spinner" style="display:inline-block; border-top-color:#16A34A; border-color:rgba(22,163,74,0.25);"></span> Reactivando…`;
      if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = true;
      if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = true;
      if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = true;

      showProgress();
      initBulkProgress(
        'Reactivando Catálogo Completo (Feriados / Reactivación)…',
        'Despachando lotes de activación a Falabella Seller Center. Por favor mantén esta pestaña abierta.',
        selectedStores
      );

      try {
        for (let i = 0; i < selectedStores.length; i++) {
          const store = selectedStores[i];
          const step = i + 1;
          setStatus('syncing', `Reactivando ${store} (${step}/${selectedStores.length}) · Despachando a Falabella…`);
          updateBulkProgressStore(store, 'running', 'Despachando lotes a Falabella…', step, selectedStores.length);

          const res = await fetch('/api/bulk_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              action: 'activate_all',
              confirm_token: 'CONFIRMAR',
              stores: [store],
              stock_qty: (stockVal != null && !isNaN(stockVal)) ? stockVal : null,
            }),
          });

          const data = await res.json();
          if (!data.success) {
            updateBulkProgressStore(store, 'error', data.error || 'Fallo', step, selectedStores.length);
            throw new Error(`Error en ${store}: ` + (data.error || 'Fallo al activar'));
          }

          const count = data.total_activated ?? 0;
          totalActivated += count;
          if (data.stores_updated) allResults.push(...data.stores_updated);

          updateBulkProgressStore(store, 'success', `${fmtNumber(count)} SKUs activados`, step, selectedStores.length);

          // Consola en vivo tienda a tienda
          DOM.statusResultsBox.style.display = 'block';
          DOM.statusResultsOutput.textContent = JSON.stringify({
            progreso: `${step}/${selectedStores.length} tiendas`,
            action: 'activate_all',
            tiendas_procesadas: allResults,
          }, null, 2);
        }

        const stockMsg = (stockVal != null && !isNaN(stockVal)) ? ` con stock ${stockVal}` : ' manteniendo el stock actual';
        finishBulkProgress(
          true,
          'Catálogo Reactivado con Éxito',
          `Se activaron ${fmtNumber(totalActivated)} productos en ${allResults.map(s => s.store).join(', ')}${stockMsg}.`
        );
        setStatus('', 'Catálogo reactivado con éxito');
        DOM.statusResultsOutput.textContent = JSON.stringify({
          success: true,
          action: 'activate_all',
          total_activated: totalActivated,
          stores_updated: allResults,
        }, null, 2);

        showToast('success', 'Catálogo Reactivado', `Se activaron ${fmtNumber(totalActivated)} productos en ${allResults.map(s => s.store).join(', ')}${stockMsg}.`, 8000);
        await loadCatalog();

      } catch (err) {
        finishBulkProgress(false, 'Error en Reactivación Masiva', err.message);
        setStatus('error', 'Error en reactivación masiva');
        showToast('error', 'Error en reactivación masiva', err.message);
      } finally {
        DOM.btnActivateAllExecute.disabled = false;
        DOM.btnOpenActivateAll.disabled = false;
        DOM.btnOpenActivateAll.innerHTML = originalActivateHtml;
        if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = false;
        if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = false;
        if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = false;
      }
    });
  }

  // ── Event Listeners Principales ─────────────────────────────────────────────

  function escapeText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }[character]));
  }

  function formatFeedDate(value) {
    if (!value) return '—';
    const date = new Date(value.replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return String(value);
    const pad = n => String(n).padStart(2, '0');
    return `${pad(date.getDate())}-${pad(date.getMonth() + 1)}-${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
  }

  function formatFeedSource(value) {
    if (value == null || value === '') return '—';
    const normalized = String(value).trim().toLowerCase();
    const map = {
      xlsx: 'XLSX',
      api: 'API',
      csv: 'CSV',
    };
    return map[normalized] || String(value).trim();
  }

  function getFeedStatusBadge(status) {
    const labelMap = {
      Finished: ['Finalizado', 'status-badge status-success'],
      Processing: ['Procesando', 'status-badge status-processing'],
      Queued: ['En cola', 'status-badge status-queued'],
      Canceled: ['Cancelado', 'status-badge status-canceled'],
      Error: ['Error', 'status-badge status-error'],
    };

    const entry = labelMap[status] || ['Desconocido', 'status-badge status-queued'];
    return `<span class="${entry[1]}">${escapeText(entry[0])}</span>`;
  }

  function classifyFeedAction(action) {
    const value = String(action || '').trim();
    const normalized = value.toLowerCase();
    if (normalized === 'productcreate') return { key: 'ProductCreate', label: 'Carga Prod' };
    if (normalized === 'productupdate') return { key: 'ProductUpdate', label: 'Actualización' };
    if (normalized === 'productremove') return { key: 'ProductRemove', label: 'Eliminación' };
    if (normalized === 'image') return { key: 'Image', label: 'Imágenes' };
    if (normalized === 'updatestock') return { key: 'UpdateStock', label: 'Carga Stock' };
    return { key: 'Other', label: value || 'Otros' };
  }

  function getFeedCreationTimestamp(value) {
    if (value == null || String(value).trim() === '') return Number.NEGATIVE_INFINITY;
    const rawValue = String(value).trim();
    const parsedDate = new Date(rawValue.includes(' ') ? rawValue.replace(' ', 'T') : rawValue);
    const timestamp = parsedDate.getTime();
    return Number.isFinite(timestamp) ? timestamp : Number.NEGATIVE_INFINITY;
  }

  function getFeedDisplayStatus(feed) {
    const hasFailures = Number(feed.failed_records || 0) > 0 || (Array.isArray(feed.errors) && feed.errors.length > 0);
    if (feed.status === 'Finished' && !hasFailures) return ['Exitoso', 'status-badge status-success'];
    if (feed.status === 'Processing') return ['Procesando', 'status-badge status-processing'];
    if (feed.status === 'Queued') return ['En cola', 'status-badge status-queued'];
    if (feed.status === 'Canceled') return ['Cancelado', 'status-badge status-canceled'];
    if (feed.status === 'Error' || hasFailures) return ['Fallido', 'status-badge status-error'];
    return [String(feed.status || 'Desconocido'), 'status-badge status-queued'];
  }

  function getFeedStatusBadgeForFeed(feed) {
    const [label, className] = getFeedDisplayStatus(feed);
    return `<span class="${className}">${escapeText(label)}</span>`;
  }

  function getFeedStatusLabel(feed) {
    return getFeedDisplayStatus(feed)[0];
  }

  function sortFeedRows(feeds) {
    const direction = State.feedSortDirection === 'asc' ? 1 : -1;
    return feeds
      .map((feed, index) => ({ feed, index }))
      .sort((first, second) => {
        let result = 0;

        if (State.feedSortKey === 'created') {
          const firstDate = getFeedCreationTimestamp(first.feed.creation_date);
          const secondDate = getFeedCreationTimestamp(second.feed.creation_date);
          const firstValid = firstDate !== Number.NEGATIVE_INFINITY;
          const secondValid = secondDate !== Number.NEGATIVE_INFINITY;
          if (firstValid !== secondValid) return firstValid ? -1 : 1;
          result = firstDate - secondDate;
        } else if (State.feedSortKey === 'total') {
          const firstTotal = Number(first.feed.total_records);
          const secondTotal = Number(second.feed.total_records);
          const firstValid = Number.isFinite(firstTotal) && firstTotal >= 0;
          const secondValid = Number.isFinite(secondTotal) && secondTotal >= 0;
          if (firstValid !== secondValid) return firstValid ? -1 : 1;
          if (firstValid) result = firstTotal - secondTotal;
        } else if (State.feedSortKey === 'status') {
          result = getFeedStatusLabel(first.feed).localeCompare(getFeedStatusLabel(second.feed), 'es', { sensitivity: 'base' });
        }

        return result === 0 ? first.index - second.index : result * direction;
      })
      .map(item => item.feed);
  }

  function updateFeedSortIndicators() {
    document.querySelectorAll('[data-feed-sort]').forEach(button => {
      const isActive = button.dataset.feedSort === State.feedSortKey;
      button.classList.toggle('active', isActive);
      const indicator = button.querySelector('.feed-sort-indicator');
      if (indicator) indicator.textContent = isActive ? (State.feedSortDirection === 'asc' ? '↑' : '↓') : '↕';
    });
  }

  function formatFeedTotal(value) {
    if (value == null || value === '') return '-';
    const total = Number(value);
    if (!Number.isFinite(total) || total < 0) return '-';
    return `${total.toLocaleString('es-CL')} ${total === 1 ? 'producto' : 'productos'}`;
  }

  function getFeedErrorMessage(feed) {
    if (!feed) return '';
    if (Array.isArray(feed.errors) && feed.errors.length > 0) {
      return feed.errors.join(' | ');
    }
    if (feed.failed_records > 0) {
      return 'Falabella reportó errores en este envío';
    }
    return '';
  }

  function openFeedDetailModal(store, feedId) {
    if (!DOM.modalFeedDetail || !DOM.feedDetailContent) return;

    DOM.modalFeedDetail.classList.add('open');
    DOM.modalFeedDetail.setAttribute('aria-hidden', 'false');
    DOM.feedDetailContent.innerHTML = '<div class="feed-loading-state">Cargando detalle del feed…</div>';

    fetch(`${API.getFeedDetail}?store=${encodeURIComponent(store)}&feed_id=${encodeURIComponent(feedId)}`)
      .then(async response => {
        const data = await response.json();

        if (!data.success) {
          DOM.feedDetailContent.innerHTML = `
            <div class="feed-empty-state">
              <h3>Error al cargar detalle</h3>
              <p>${escapeText(data.message || 'No se pudo cargar el detalle del feed.')}</p>
            </div>
          `;
          return;
        }

        const feed = data;
        const hasErrors = Number(feed.failed_records || 0) > 0 || Array.isArray(feed.errors) && feed.errors.length > 0;

        DOM.feedDetailContent.innerHTML = `
          <div class="feed-detail-grid">
            <div class="feed-detail-row"><span class="label">Tienda</span><strong>${escapeText(feed.store || store)}</strong></div>
            <div class="feed-detail-row"><span class="label">Feed ID</span><strong>${escapeText(feed.feed_id || feedId)}</strong></div>
            <div class="feed-detail-row"><span class="label">Acción</span><strong>${escapeText(feed.action || '—')}</strong></div>
            <div class="feed-detail-row"><span class="label">Fuente</span><strong>${escapeText(formatFeedSource(feed.source))}</strong></div>
            <div class="feed-detail-row"><span class="label">Estado</span>${getFeedStatusBadgeForFeed(feed)}</div>
            <div class="feed-detail-row"><span class="label">Fecha creación</span><strong>${escapeText(formatFeedDate(feed.creation_date))}</strong></div>
            <div class="feed-detail-row"><span class="label">Fecha actualización</span><strong>${escapeText(formatFeedDate(feed.updated_date))}</strong></div>
            <div class="feed-detail-row"><span class="label">Total</span><strong>${Number(feed.total_records || 0)}</strong></div>
            <div class="feed-detail-row"><span class="label">Procesados</span><strong>${Number(feed.processed_records || 0)}</strong></div>
            <div class="feed-detail-row"><span class="label">Fallidos</span><strong>${Number(feed.failed_records || 0)}</strong></div>
          </div>
          ${hasErrors ? `
            <div class="feed-alert-box">
              <strong>Falabella reportó errores en este envío</strong>
              <ul>
                ${(Array.isArray(feed.errors) ? feed.errors : [getFeedErrorMessage(feed)]).filter(Boolean).map(item => `<li>${escapeText(item)}</li>`).join('') || '<li>Sin errores detallados.</li>'}
              </ul>
            </div>
          ` : ''}
        `;
      })
      .catch(error => {
        DOM.feedDetailContent.innerHTML = `
          <div class="feed-empty-state">
            <h3>Error al cargar detalle</h3>
            <p>${escapeText(error.message || 'No se pudo consultar el detalle del feed.')}</p>
          </div>
        `;
      });
  }

  function closeFeedDetailModal() {
    if (!DOM.modalFeedDetail) return;
    DOM.modalFeedDetail.classList.remove('open');
    DOM.modalFeedDetail.setAttribute('aria-hidden', 'true');
  }

  function renderFeedHistory() {
    if (!DOM.feedHistoryBody || !DOM.feedHistoryStatus) return;

    const feeds = State.feedHistoryFeeds;
    const selectedStore = document.querySelector('.toggle-btn[data-feed-store].active')
      ? document.querySelector('.toggle-btn[data-feed-store].active').dataset.feedStore
      : 'all';
    const searchQuery = State.feedSearchQuery.trim().toLowerCase();
    const filteredFeeds = feeds.filter(feed => {
      const actionType = classifyFeedAction(feed.action);
      const sameStore = selectedStore === 'all' || feed.store === selectedStore;
      const sameFeedId = !searchQuery || String(feed.feed_id || '').toLowerCase().includes(searchQuery);
      return sameStore && sameFeedId && actionType.key === State.feedType;
    });
    const sortedFeeds = sortFeedRows(filteredFeeds);
    updateFeedSortIndicators();

    if (filteredFeeds.length === 0 && searchQuery) {
      DOM.feedHistoryStatus.textContent = 'No se encontraron feeds con esa búsqueda.';
      DOM.feedHistoryStatus.className = 'feed-history-status info';
    } else if (State.feedHistoryStoreFailures.length > 0) {
      const failuresText = State.feedHistoryStoreFailures.map(([name, info]) => `${name}: ${info.error || 'Error desconocido'}`).join(' • ');
      DOM.feedHistoryStatus.textContent = `Se muestran los feeds disponibles. Hubo errores en: ${failuresText}`;
      DOM.feedHistoryStatus.className = 'feed-history-status warning';
    } else if (filteredFeeds.length === 0) {
      DOM.feedHistoryStatus.textContent = 'Sin feeds recientes';
      DOM.feedHistoryStatus.className = 'feed-history-status info';
    } else {
      DOM.feedHistoryStatus.textContent = 'Actualización correcta';
      DOM.feedHistoryStatus.className = 'feed-history-status success';
    }

    if (filteredFeeds.length === 0) {
      DOM.feedHistoryBody.innerHTML = `
        <tr>
          <td colspan="7">
            <div class="feed-empty-state">
              <h3>${searchQuery ? 'No se encontraron feeds con esa búsqueda.' : 'Sin feeds recientes'}</h3>
              <p>${searchQuery ? 'Prueba con otro Feed ID o limpia la búsqueda.' : 'No hay resultados para la combinación de filtros elegida.'}</p>
            </div>
          </td>
        </tr>
      `;
      return;
    }

    DOM.feedHistoryBody.innerHTML = sortedFeeds.map(feed => {
        const feedId = String(feed.feed_id || '—');
        const shortId = feedId.length > 18 ? `${feedId.slice(0, 8)}…${feedId.slice(-8)}` : feedId;
        const hasAlerts = Number(feed.failed_records || 0) > 0 || (Array.isArray(feed.errors) && feed.errors.length > 0);
        const rowClass = hasAlerts ? 'feed-row-alert' : '';
        const failedRecords = Number(feed.failed_records || 0);
        const technicalError = feed.status === 'Error' && failedRecords === 0;
        const detailMessage = failedRecords > 0
          ? `${failedRecords} ${failedRecords === 1 ? 'falló' : 'fallaron'} por algunos errores`
          : technicalError
            ? 'El envío reportó un error'
            : '';

        return `
          <tr class="${rowClass}">
            <td>${getFeedStatusBadgeForFeed(feed)}</td>
            <td class="feed-detail-cell">
              <strong>Feed ID: <span class="feed-id-cell" title="${escapeText(feedId)}">${escapeText(shortId)}</span></strong>
              ${detailMessage ? `<span class="feed-error-summary">${hasAlerts ? '⚠ ' : ''}${escapeText(detailMessage)}</span>` : ''}
            </td>
            <td>${escapeText(formatFeedTotal(feed.total_records))}</td>
            <td>${escapeText(feed.store || '—')}</td>
            <td>${escapeText(formatFeedSource(feed.source))}</td>
            <td>${escapeText(formatFeedDate(feed.creation_date))}</td>
            <td><button class="btn btn-ghost btn-detail" type="button" data-store="${escapeText(feed.store || '')}" data-feed-id="${escapeText(feedId)}">${hasAlerts ? 'Ver errores' : 'Ver detalle'}</button></td>
          </tr>
        `;
      }).join('');

      DOM.feedHistoryBody.querySelectorAll('.btn-detail').forEach(button => {
        button.addEventListener('click', () => {
          openFeedDetailModal(button.dataset.store, button.dataset.feedId);
        });
      });
  }

  async function loadFeedHistory() {
    if (!DOM.feedHistoryBody || !DOM.feedHistoryStatus) return;

    DOM.feedHistoryStatus.textContent = 'Cargando historial…';
    DOM.feedHistoryStatus.className = 'feed-history-status loading';
    DOM.feedHistoryBody.innerHTML = '<tr><td colspan="7"><div class="feed-loading-state">Cargando historial…</div></td></tr>';

    try {
      const response = await fetch(API.getFeeds, { cache: 'no-store' });
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }
      const data = await response.json();

      State.feedHistoryFeeds = Array.isArray(data.feeds) ? data.feeds : [];
      State.feedHistoryStoreFailures = data.stores
        ? Object.entries(data.stores).filter(([, value]) => value && value.status === 'error')
        : [];
      renderFeedHistory();

      if (data.success === false) {
        DOM.feedHistoryStatus.textContent = 'Error al cargar';
        DOM.feedHistoryStatus.className = 'feed-history-status error';
      }
    } catch (error) {
      DOM.feedHistoryStatus.textContent = 'Error al cargar';
      DOM.feedHistoryStatus.className = 'feed-history-status error';
      DOM.feedHistoryBody.innerHTML = `
        <tr>
          <td colspan="7">
            <div class="feed-empty-state">
              <h3>Error al cargar</h3>
              <p>${escapeText(error.message || 'No se pudo consultar el historial de feeds.')}</p>
            </div>
          </td>
        </tr>
      `;
      console.error('[loadFeedHistory]', error);
    }
  }

  function bindFeedHistory() {
    if (!DOM.btnFeedRefresh || !DOM.feedHistoryBody) return;

    DOM.btnFeedRefresh.addEventListener('click', () => {
      DOM.btnFeedRefresh.disabled = true;
      const spinner = DOM.btnFeedRefresh.querySelector('.spinner');
      if (spinner) spinner.style.display = 'block';
      loadFeedHistory().finally(() => {
        DOM.btnFeedRefresh.disabled = false;
        if (spinner) spinner.style.display = 'none';
      });
    });

    document.querySelectorAll('[data-feed-store]').forEach(button => {
      button.addEventListener('click', () => {
        document.querySelectorAll('[data-feed-store]').forEach(item => item.classList.toggle('active', item === button));
        renderFeedHistory();
      });
    });

    document.querySelectorAll('[data-feed-type]').forEach(button => {
      button.addEventListener('click', () => {
        document.querySelectorAll('[data-feed-type]').forEach(item => item.classList.toggle('active', item === button));
        State.feedType = button.dataset.feedType;
        renderFeedHistory();
      });
    });

    document.querySelectorAll('[data-feed-sort]').forEach(button => {
      button.addEventListener('click', () => {
        const sortKey = button.dataset.feedSort;
        if (State.feedSortKey === sortKey) {
          State.feedSortDirection = State.feedSortDirection === 'asc' ? 'desc' : 'asc';
        } else {
          State.feedSortKey = sortKey;
          State.feedSortDirection = sortKey === 'created' ? 'desc' : 'asc';
        }
        renderFeedHistory();
      });
    });

    if (DOM.feedSearchInput) {
      DOM.feedSearchInput.addEventListener('input', event => {
        State.feedSearchQuery = event.target.value;
        renderFeedHistory();
      });
    }

    if (DOM.btnClearFeedSearch) {
      DOM.btnClearFeedSearch.addEventListener('click', () => {
        State.feedSearchQuery = '';
        if (DOM.feedSearchInput) DOM.feedSearchInput.value = '';
        renderFeedHistory();
        if (DOM.feedSearchInput) DOM.feedSearchInput.focus();
      });
    }

    if (DOM.btnCloseFeedDetail) {
      DOM.btnCloseFeedDetail.addEventListener('click', closeFeedDetailModal);
    }

    if (DOM.modalFeedDetail) {
      DOM.modalFeedDetail.addEventListener('click', event => {
        if (event.target === DOM.modalFeedDetail) closeFeedDetailModal();
      });
    }

    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && DOM.modalFeedDetail && DOM.modalFeedDetail.classList.contains('open')) {
        closeFeedDetailModal();
      }
    });

    loadFeedHistory();
  }

  function bindEvents() {
    DOM.btnSync.addEventListener('click', () => syncCatalog());
    DOM.btnClean.addEventListener('click', () => openModal());
    DOM.btnModalCancel.addEventListener('click', () => closeModal());

    document.addEventListener('keydown', e => {
      if (e.key === 'Escape') {
        if (DOM.modalOverlay.classList.contains('open')) closeModal();
        if (DOM.modalEmergencyConfirm && DOM.modalEmergencyConfirm.classList.contains('open')) {
          DOM.modalEmergencyConfirm.classList.remove('open');
        }
        if (DOM.modalActivateAllConfirm && DOM.modalActivateAllConfirm.classList.contains('open')) {
          DOM.modalActivateAllConfirm.classList.remove('open');
        }
        if (DOM.modalFeedDetail && DOM.modalFeedDetail.classList.contains('open')) {
          closeFeedDetailModal();
        }
      }
    });

    DOM.modalOverlay.addEventListener('click', e => {
      if (e.target === DOM.modalOverlay) closeModal();
    });

    DOM.btnModalConfirm.addEventListener('click', () => cleanDatabase());

    DOM.searchInput.addEventListener('input', debounce(e => {
      State.searchQuery = e.target.value;
      applyFilters();
    }, 200));

    bindToggleButtons();
    bindCatalogInteractions();

    // Eventos de Operaciones Masivas y Modo Prueba
    bindTabs();
    bindSingleProductTest();
    bindFileUpload();
    bindLadyGennySync();
    bindBulkStatus();
    bindEmergencyModal();
    bindActivateAllModal();
    bindFeedHistory();
  }

  // ── Inicialización ──────────────────────────────────────────────────────────

  function init() {
    bindEvents();
    updateStats();
    loadCatalog();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }

})();
