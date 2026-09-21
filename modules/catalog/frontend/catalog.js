/**
 * catalog.js — Módulo de Catálogo Unificado
 * Maneja renderizado de productos, variantes, paginación, filtros y sincronización.
 */
window.Falabella = window.Falabella || {};

Falabella.Catalog = (function () {
  'use strict';
  const {
    ALL_STORES, PAGE_SIZE, API, State, DOM, $,
    escHtml, cleanTitle, fmtPrice, fmtNumber, fmtDate, debounce,
    showProgress, hideProgress,
    showToast, setStatus
  } = Falabella.Core;

  // Estado del modal de confirmación
  function openModal() {
    if (DOM.modalOverlay) {
      DOM.modalOverlay.classList.add('open');
      DOM.modalOverlay.setAttribute('aria-hidden', 'false');
      if (DOM.btnModalCancel) DOM.btnModalCancel.focus();
    }
  }

  function closeModal() {
    if (DOM.modalOverlay) {
      DOM.modalOverlay.classList.remove('open');
      DOM.modalOverlay.setAttribute('aria-hidden', 'true');
      if (DOM.btnClean) DOM.btnClean.focus();
    }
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

  async function syncCatalog(force = false) {
    if (State.syncing) return;
    State.syncing = true;

    DOM.btnSync.disabled  = true;
    if (DOM.btnSyncToggle) DOM.btnSyncToggle.disabled = true;
    DOM.btnClean.disabled = true;
    DOM.btnSync.querySelector('.spinner').style.display = 'block';
    DOM.btnSync.querySelector('.btn-label').textContent = force ? 'Descargando…' : 'Sincronizando…';
    showProgress();

    const stores = [
      { id: 0, name: 'CrazyFamily' },
      { id: 1, name: 'OfertasImperdibles' },
      { id: 2, name: 'Abizi' }
    ];

    let totalUpserted = 0;
    let totalFetched = 0;
    let wasFullSync = Boolean(force);
    const allStoreDetails = [];
    const startTime = Date.now();

    try {
      for (let s = 0; s < stores.length; s++) {
        const store = stores[s];
        let offset = 0;
        let hasMore = true;
        let storeUpserted = 0;
        let storeFetched = 0;
        let storeTotal = 0;
        let currentUpdatedAfter = undefined;

        while (hasMore) {
          const isIncrementalRun = (currentUpdatedAfter !== null && !force);
          const progressMsg = !isIncrementalRun
            ? (storeFetched > 0
                ? `Descargando ${store.name} (${fmtNumber(storeFetched)} descargados)…`
                : `Descargando ${store.name}…`)
            : (storeFetched > 0
                ? `Buscando novedades en ${store.name} (${fmtNumber(storeFetched)} encontradas)…`
                : `Buscando novedades en ${store.name}…`);

          setStatus('syncing', progressMsg);

          if (!isIncrementalRun) {
            const storeWeight = 1 / stores.length;
            const storeFraction = Math.min(offset / 7500, 0.95);
            const globalPct = Math.round(((s + storeFraction) * storeWeight) * 100);
            if (DOM.progressFill) {
              DOM.progressFill.style.width = `${Math.max(5, Math.min(95, globalPct))}%`;
            }
          } else {
            const pct = Math.round(((s + 1) / stores.length) * 90);
            if (DOM.progressFill) {
              DOM.progressFill.style.width = `${pct}%`;
            }
          }

          const forceParam = force ? '&force=1' : '';
          const uaParam = (currentUpdatedAfter !== undefined)
            ? `&updated_after=${encodeURIComponent(currentUpdatedAfter || '')}`
            : '';
          const resp = await fetch(`${API.sync}?store=${store.id}&offset=${offset}${forceParam}${uaParam}`, {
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

          if (currentUpdatedAfter === undefined) {
            currentUpdatedAfter = data.updated_after ?? null;
            if (currentUpdatedAfter === null) {
              wasFullSync = true;
            }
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

      if (wasFullSync) {
        showToast('success',
          `Sincronización completa en ${duration}s`,
          `${fmtNumber(totalUpserted)} variantes descargadas · ${storesSummary}`
        );
      } else if (totalUpserted === 0) {
        showToast('success',
          `Catálogo al día (${duration}s)`,
          `No hubo cambios recientes en las 3 tiendas de Falabella.`
        );
      } else {
        showToast('success',
          `Sincronización rápida en ${duration}s`,
          `${fmtNumber(totalUpserted)} variantes actualizadas · ${storesSummary}`
        );
      }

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
      if (DOM.btnSyncToggle) DOM.btnSyncToggle.disabled = false;
      DOM.btnClean.disabled = false;
      DOM.btnSync.querySelector('.spinner').style.display = 'none';
      DOM.btnSync.querySelector('.btn-label').textContent = 'Sincronizar';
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



  function init() {
    if (DOM.btnSync) DOM.btnSync.addEventListener('click', () => syncCatalog(false));

    // Menú de opciones de sincronización
    if (DOM.btnSyncToggle && DOM.syncMenu) {
      DOM.btnSyncToggle.addEventListener('click', (e) => {
        e.stopPropagation();
        const isHidden = DOM.syncMenu.style.display === 'none' || !DOM.syncMenu.style.display;
        DOM.syncMenu.style.display = isHidden ? 'block' : 'none';
      });

      document.addEventListener('click', (e) => {
        if (DOM.syncMenu && !DOM.syncMenu.contains(e.target) && e.target !== DOM.btnSyncToggle) {
          DOM.syncMenu.style.display = 'none';
        }
      });
    }

    if (DOM.btnSyncQuickOpt) {
      DOM.btnSyncQuickOpt.addEventListener('click', () => {
        if (DOM.syncMenu) DOM.syncMenu.style.display = 'none';
        syncCatalog(false);
      });
    }

    if (DOM.btnSyncFullOpt) {
      DOM.btnSyncFullOpt.addEventListener('click', () => {
        if (DOM.syncMenu) DOM.syncMenu.style.display = 'none';
        if (confirm('¿Deseas forzar la descarga de los ~23.000 productos del catálogo de las 3 tiendas? Este proceso puede demorar de 2 a 3 minutos.')) {
          syncCatalog(true);
        }
      });
    }

    if (DOM.btnClean) DOM.btnClean.addEventListener('click', () => openModal());
    if (DOM.btnModalCancel) DOM.btnModalCancel.addEventListener('click', () => closeModal());
    if (DOM.btnModalConfirm) DOM.btnModalConfirm.addEventListener('click', () => cleanDatabase());

    if (DOM.modalOverlay) {
      DOM.modalOverlay.addEventListener('click', e => {
        if (e.target === DOM.modalOverlay) closeModal();
      });
    }

    if (DOM.searchInput) {
      DOM.searchInput.addEventListener('input', debounce(e => {
        State.searchQuery = e.target.value;
        applyFilters();
      }, 200));
    }

    bindToggleButtons();
    bindCatalogInteractions();
    updateStats();
    loadCatalog();
  }

  window.loadCatalog = loadCatalog;

  return {
    init,
    loadCatalog,
    syncCatalog,
    cleanDatabase,
    applyFilters,
    renderCatalog,
    openModal,
    closeModal,
  };
})();