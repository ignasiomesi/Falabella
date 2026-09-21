/**
 * stock.js — Módulo de Gestión de Stock
 * Maneja subida masiva de stock (CSV/XLSX) y sincronización con Lady Genny.
 */
window.Falabella = window.Falabella || {};

Falabella.Stock = (function () {
  'use strict';
  const {
    ALL_STORES, API, State, DOM, $,
    escHtml, cleanTitle, fmtPrice, fmtNumber, fmtDate,
    showProgress, hideProgress,
    initLadyGennyProgress, updateLadyGennyProgressStore, finishLadyGennyProgress,
    showToast, setStatus, getCheckedStores
  } = Falabella.Core;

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
          if (window.Falabella?.Catalog?.loadCatalog) {
            Falabella.Catalog.loadCatalog();
          } else if (typeof window.loadCatalog === 'function') {
            window.loadCatalog();
          }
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
        if (window.Falabella?.Catalog?.loadCatalog) {
          await Falabella.Catalog.loadCatalog();
        } else if (typeof window.loadCatalog === 'function') {
          await window.loadCatalog();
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


  function init() {
    bindFileUpload();
    bindLadyGennySync();
  }

  return {
    init,
    bindFileUpload,
    bindLadyGennySync,
  };
})();