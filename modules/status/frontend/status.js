/**
 * status.js — Módulo de Estados, Emergencia y Test Individual
 * Maneja inspección individual de SKU, activación/desactivación masiva y desactivación de emergencia.
 */
window.Falabella = window.Falabella || {};

Falabella.Status = (function () {
  'use strict';
  const {
    ALL_STORES, API, State, DOM, $,
    escHtml, cleanTitle, fmtPrice, fmtNumber, fmtDate,
    showProgress, hideProgress,
    initBulkProgress, updateBulkProgressStore, finishBulkProgress,
    showToast, setStatus, getCheckedStores
  } = Falabella.Core;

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
        if (window.Falabella?.Catalog?.loadCatalog) {
          Falabella.Catalog.loadCatalog();
        } else if (typeof window.loadCatalog === 'function') {
          window.loadCatalog();
        }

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
        if (window.Falabella?.Catalog?.loadCatalog) {
          await Falabella.Catalog.loadCatalog();
        } else if (typeof window.loadCatalog === 'function') {
          await window.loadCatalog();
        }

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
        if (window.Falabella?.Catalog?.loadCatalog) {
          await Falabella.Catalog.loadCatalog();
        } else if (typeof window.loadCatalog === 'function') {
          await window.loadCatalog();
        }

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



  // ── 8. Modal: Modificar / Poner en 0 Stock por Marca (Ripholia, etc.) ───────
  function bindBrandStockModal() {
    if (!DOM.btnOpenBrandStock || !DOM.modalBrandStockConfirm) return;

    // Abrir Modal
    DOM.btnOpenBrandStock.addEventListener('click', () => {
      DOM.modalBrandStockConfirm.classList.add('open');
      DOM.brandStockConfirmInput.value = '';
      if (DOM.numBrandTargetStock) DOM.numBrandTargetStock.value = '0';
      if (DOM.chkBrandSetInactive) DOM.chkBrandSetInactive.checked = false;
      DOM.btnBrandStockExecute.disabled = true;
      DOM.brandStockConfirmInput.focus();
    });

    // Cerrar Modal
    DOM.btnBrandStockCancel.addEventListener('click', () => {
      DOM.modalBrandStockConfirm.classList.remove('open');
    });

    DOM.modalBrandStockConfirm.addEventListener('click', e => {
      if (e.target === DOM.modalBrandStockConfirm) {
        DOM.modalBrandStockConfirm.classList.remove('open');
      }
    });

    // Habilitar botón de ejecución sólo cuando el token sea CONFIRMAR
    DOM.brandStockConfirmInput.addEventListener('input', e => {
      const isConfirmed = e.target.value.trim().toUpperCase() === 'CONFIRMAR';
      DOM.btnBrandStockExecute.disabled = !isConfirmed;
    });

    // Acción: Simular (Dry Run)
    if (DOM.btnBrandStockDryrun) {
      DOM.btnBrandStockDryrun.addEventListener('click', async () => {
        const selectedStores = getCheckedStores('#chk-status-crazy, #chk-status-ofertas, #chk-status-abizi');
        if (selectedStores.length === 0) {
          showToast('warning', 'Sin tiendas seleccionadas', 'Selecciona al menos una tienda para simular.');
          return;
        }

        const brand = DOM.selectBrandTarget ? DOM.selectBrandTarget.value : 'RIPHOLIA';
        const targetStock = DOM.numBrandTargetStock ? parseInt(DOM.numBrandTargetStock.value, 10) : 0;
        const setInactive = DOM.chkBrandSetInactive ? DOM.chkBrandSetInactive.checked : false;

        const originalBtnHtml = DOM.btnBrandStockDryrun.innerHTML;
        DOM.btnBrandStockDryrun.disabled = true;
        DOM.btnBrandStockDryrun.innerHTML = `<span class="spinner" style="display:inline-block; border-top-color:#475569;"></span> Simulando…`;

        try {
          const res = await fetch('/api/bulk_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              action: 'zero_stock_brand',
              dry_run: 1,
              brand,
              target_stock: targetStock,
              set_inactive: setInactive,
              stores: selectedStores,
            }),
          });

          const data = await res.json();
          if (!data.success) {
            throw new Error(data.error || 'Error al simular la operación');
          }

          DOM.statusResultsBox.style.display = 'block';
          DOM.statusResultsOutput.textContent = JSON.stringify(data, null, 2);

          const storeList = data.stores || data.stores_preview || [];
          const totalCount = data.total_variants ?? data.total_affected ?? 0;
          const summaryStores = storeList
            .map(s => `${s.store}: ${fmtNumber(s.variants_count ?? s.count ?? 0)} SKUs`)
            .join(' | ');

          showToast(
            'info',
            `Dry Run (${brand})`,
            `Se encontraron ${fmtNumber(totalCount)} productos (${summaryStores}). No se modificó nada.`,
            9000
          );

        } catch (err) {
          showToast('error', 'Fallo en simulación', err.message);
        } finally {
          DOM.btnBrandStockDryrun.disabled = false;
          DOM.btnBrandStockDryrun.innerHTML = originalBtnHtml;
        }
      });
    }

    // Acción: Ejecutar Real
    DOM.btnBrandStockExecute.addEventListener('click', async () => {
      DOM.btnBrandStockExecute.disabled = true;
      DOM.modalBrandStockConfirm.classList.remove('open');

      const selectedStores = getCheckedStores('#chk-status-crazy, #chk-status-ofertas, #chk-status-abizi');
      if (selectedStores.length === 0) {
        showToast('warning', 'Sin tiendas seleccionadas', 'Selecciona al menos una tienda para aplicar los cambios.');
        return;
      }

      const brand = DOM.selectBrandTarget ? DOM.selectBrandTarget.value : 'RIPHOLIA';
      const targetStock = DOM.numBrandTargetStock ? parseInt(DOM.numBrandTargetStock.value, 10) : 0;
      const setInactive = DOM.chkBrandSetInactive ? DOM.chkBrandSetInactive.checked : false;

      const allResults = [];
      let totalUpdated = 0;

      const originalBtnHtml = DOM.btnOpenBrandStock.innerHTML;
      DOM.btnOpenBrandStock.disabled = true;
      DOM.btnOpenBrandStock.innerHTML = `<span class="spinner" style="display:inline-block; border-top-color:#D97706;"></span> Procesando ${brand}…`;
      if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = true;
      if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = true;
      if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = true;
      if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = true;

      showProgress();
      initBulkProgress(
        `Ajustando Stock de ${brand} a ${targetStock}…`,
        `Actualizando stock local y despachando lotes de sincronización a Falabella Seller Center…`,
        selectedStores
      );

      try {
        for (let i = 0; i < selectedStores.length; i++) {
          const store = selectedStores[i];
          const step = i + 1;
          setStatus('syncing', `Procesando ${brand} en ${store} (${step}/${selectedStores.length})…`);
          updateBulkProgressStore(store, 'running', 'Despachando lotes a Falabella…', step, selectedStores.length);

          const res = await fetch('/api/bulk_status.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
              action: 'zero_stock_brand',
              confirm_token: 'CONFIRMAR',
              dry_run: 0,
              brand,
              target_stock: targetStock,
              set_inactive: setInactive,
              stores: [store],
            }),
          });

          const data = await res.json();
          if (!data.success) {
            updateBulkProgressStore(store, 'error', data.error || 'Fallo', step, selectedStores.length);
            throw new Error(`Error en ${store}: ` + (data.error || 'Fallo al procesar'));
          }

          const count = data.total_updated ?? 0;
          totalUpdated += count;
          if (data.stores_updated) allResults.push(...data.stores_updated);

          updateBulkProgressStore(store, 'success', `${fmtNumber(count)} SKUs sincronizados`, step, selectedStores.length);

          DOM.statusResultsBox.style.display = 'block';
          DOM.statusResultsOutput.textContent = JSON.stringify({
            progreso: `${step}/${selectedStores.length} tiendas`,
            action: 'zero_stock_brand',
            brand,
            target_stock: targetStock,
            set_inactive: setInactive,
            tiendas_procesadas: allResults,
          }, null, 2);
        }

        finishBulkProgress(
          true,
          `Stock de ${brand} Actualizado con Éxito`,
          `Se ajustó el stock a ${targetStock} en ${fmtNumber(totalUpdated)} productos (${allResults.map(s => s.store).join(', ')}).`
        );
        setStatus('', `Stock de ${brand} actualizado`);
        DOM.statusResultsOutput.textContent = JSON.stringify({
          success: true,
          action: 'zero_stock_brand',
          brand,
          target_stock: targetStock,
          set_inactive: setInactive,
          total_updated: totalUpdated,
          stores_updated: allResults,
        }, null, 2);

        showToast('success', `Marca ${brand} Actualizada`, `Se ajustaron ${fmtNumber(totalUpdated)} productos a stock ${targetStock}.`, 8000);
        if (window.Falabella?.Catalog?.loadCatalog) {
          await Falabella.Catalog.loadCatalog();
        } else if (typeof window.loadCatalog === 'function') {
          await window.loadCatalog();
        }

      } catch (err) {
        finishBulkProgress(false, `Error al actualizar ${brand}`, err.message);
        setStatus('error', `Error al actualizar ${brand}`);
        showToast('error', `Error al actualizar ${brand}`, err.message);
      } finally {
        DOM.btnBrandStockExecute.disabled = false;
        DOM.btnOpenBrandStock.disabled = false;
        DOM.btnOpenBrandStock.innerHTML = originalBtnHtml;
        if (DOM.btnOpenActivateAll) DOM.btnOpenActivateAll.disabled = false;
        if (DOM.btnOpenEmergency) DOM.btnOpenEmergency.disabled = false;
        if (DOM.btnActivateSelection) DOM.btnActivateSelection.disabled = false;
        if (DOM.btnDeactivateSelection) DOM.btnDeactivateSelection.disabled = false;
      }
    });
  }

  function init() {
    bindSingleProductTest();
    bindBulkStatus();
    bindEmergencyModal();
    bindActivateAllModal();
    bindBrandStockModal();
  }

  return {
    init,
    bindSingleProductTest,
    bindBulkStatus,
    bindEmergencyModal,
    bindActivateAllModal,
    bindBrandStockModal,
  };
})();