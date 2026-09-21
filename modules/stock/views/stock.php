    <!-- ══════════════════════════════════════════════════════════════
         VISTA 2: CARGA DE STOCK & LADY GENNY
         ══════════════════════════════════════════════════════════════ -->
    <div id="view-stock" class="tab-view" style="display: none;">

      <!-- ── BLOQUE A: CARGA DE STOCK POR ARCHIVO (CSV / EXCEL) ───── -->
      <section class="bulk-card" aria-label="Carga Masiva de Stock por Archivo">
        <div class="bulk-card-header">
          <div class="bulk-card-icon icon-file">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
            </svg>
          </div>
          <div>
            <h2 class="bulk-card-title">A. Carga de Stock por Archivo (CSV / Excel)</h2>
            <p class="bulk-card-desc">
              Sube un archivo con columnas <strong>SKU</strong> (o Variante) y <strong>Cantidad Disponible</strong> (o Stock). Cruza directamente por SKU, actualiza la base de datos y despacha los feeds de stock a Falabella Seller Center.
            </p>
          </div>
        </div>

        <!-- Selector de Tiendas con Checkboxes -->
        <div class="bulk-section-row">
          <label class="form-label">Tiendas a las que se aplicará el stock:</label>
          <div class="store-checkboxes-group">
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-file-crazy" value="CrazyFamily" checked />
              <span class="store-dot" data-store="CrazyFamily"></span> CrazyFamily
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-file-ofertas" value="OfertasImperdibles" checked />
              <span class="store-dot" data-store="OfertasImperdibles"></span> OfertasImperdibles
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-file-abizi" value="Abizi" checked />
              <span class="store-dot" data-store="Abizi"></span> Abizi
            </label>
            <button id="btn-file-select-all-stores" class="btn-link-sm" type="button">Marcar todas</button>
          </div>
        </div>

        <!-- Zona Drag & Drop -->
        <div id="file-dropzone" class="file-dropzone" tabindex="0" role="button" aria-label="Arrastra un archivo CSV o Excel aquí o haz clic para seleccionarlo">
          <input type="file" id="file-stock-input" accept=".csv, .xlsx, .txt" style="display: none;" />
          <div class="dropzone-inner">
            <svg class="dropzone-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
              <path stroke-linecap="round" stroke-linejoin="round" d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/>
            </svg>
            <div class="dropzone-text">
              <span class="dropzone-prompt"><strong>Haz clic para examinar</strong> o arrastra tu archivo aquí</span>
              <span class="dropzone-hint">Formatos compatibles: .CSV (delimitado por comas, punto y coma o tab) y Excel .XLSX</span>
            </div>
            <div id="selected-file-info" class="selected-file-info" style="display: none;">
              <span id="selected-file-name" class="file-name-badge">archivo.csv</span>
              <span id="selected-file-size" class="file-size-badge">12 KB</span>
              <button id="btn-remove-file" class="btn-remove-file" type="button" title="Quitar archivo">✕</button>
            </div>
          </div>
        </div>

        <div class="bulk-actions-footer">
          <button id="btn-process-file" class="btn btn-primary btn-lg" type="button" disabled>
            <span class="spinner" aria-hidden="true"></span>
            <span class="btn-label">Procesar Archivo y Enviar Feeds a Falabella</span>
          </button>
        </div>

        <!-- Consola de Resultados Carga de Archivo -->
        <div id="file-results-box" class="result-console" style="display: none;">
          <div class="result-console-header">
            <span class="console-title">Resultado de la Carga de Archivo</span>
            <button class="btn-close-console" id="btn-close-file-console" type="button">✕</button>
          </div>
          <div id="file-results-metrics" class="metrics-row"></div>
          <pre id="file-results-output" class="console-code"></pre>
        </div>
      </section>

      <!-- ── BLOQUE B: SCRAPING Y SINCRONIZACIÓN LADY GENNY ────────── -->
      <section class="bulk-card" aria-label="Sincronización Automática Lady Genny">
        <div class="bulk-card-header">
          <div class="bulk-card-icon icon-ladygenny">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
            </svg>
          </div>
          <div>
            <div class="bulk-card-title-wrap">
              <h2 class="bulk-card-title">B. Scraping y Sincronización Automática Lady Genny</h2>
              <a class="source-link" href="https://www.ladygenny.com/productos-agotados-0/" target="_blank" rel="noopener noreferrer">
                Ver fuente web ↗
              </a>
            </div>
            <p class="bulk-card-desc">
              Scrapea en tiempo real la página oficial de agotados de Lady Genny. Aplica la regla:
              <strong>Modelos agotados en la web ➔ Stock = 0</strong> |
              <strong>Modelos NO listados en agotados ➔ Stock = 15</strong>.
              Actualiza MySQL e impacta de inmediato a Falabella Seller Center.
            </p>
          </div>
        </div>

        <!-- Selector de Tiendas -->
        <div class="bulk-section-row">
          <label class="form-label">Tiendas a sincronizar:</label>
          <div class="store-checkboxes-group">
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-lady-crazy" value="CrazyFamily" checked />
              <span class="store-dot" data-store="CrazyFamily"></span> CrazyFamily
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-lady-ofertas" value="OfertasImperdibles" checked />
              <span class="store-dot" data-store="OfertasImperdibles"></span> OfertasImperdibles
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-lady-abizi" value="Abizi" checked />
              <span class="store-dot" data-store="Abizi"></span> Abizi
            </label>
          </div>
        </div>

        <div class="bulk-actions-footer">
          <!-- Botón Simulación (Dry Run) -->
          <button id="btn-ladygenny-dryrun" class="btn btn-secondary btn-lg" type="button" title="Revisa cuántos productos cambiarán sin aplicar cambios reales">
            <span class="spinner" aria-hidden="true"></span>
            <span class="btn-label">🧪 Simular sin Modificar (Dry Run)</span>
          </button>
          <!-- Botón Ejecución Real -->
          <button id="btn-ladygenny-sync" class="btn btn-primary btn-lg" type="button">
            <span class="spinner" aria-hidden="true"></span>
            <span class="btn-label">⚡ Ejecutar Scraping y Actualizar Stock (0 / 15)</span>
          </button>
        </div>

        <!-- Tarjeta de Progreso en Vivo para Lady Genny -->
        <div id="ladygenny-progress-card" class="bulk-progress-card" style="display: none;">
          <div class="bulk-progress-header">
            <div class="bulk-progress-title-wrap">
              <span id="ladygenny-progress-spinner" class="bulk-progress-spinner" aria-hidden="true"></span>
              <h4 id="ladygenny-progress-title" class="bulk-progress-title">Sincronizando Lady Genny…</h4>
            </div>
            <span id="ladygenny-progress-badge" class="bulk-progress-badge">En curso</span>
          </div>

          <p id="ladygenny-progress-subtitle" class="bulk-progress-subtitle">
            Consultando productos en Lady Genny y despachando feeds XML a Falabella. Por favor mantén esta pestaña abierta.
          </p>

          <!-- Barra de progreso gruesa y animada -->
          <div class="bulk-progress-bar-track">
            <div id="ladygenny-progress-bar-fill" class="bulk-progress-bar-fill" style="width: 0%;"></div>
          </div>
          <div class="bulk-progress-meta">
            <span id="ladygenny-progress-step-text" class="bulk-progress-step">Iniciando…</span>
            <span id="ladygenny-progress-percent" class="bulk-progress-percent">0%</span>
          </div>

          <!-- Pasos por tienda en vivo -->
          <div id="ladygenny-progress-stores" class="bulk-progress-stores"></div>
        </div>

        <!-- Consola de Resultados Lady Genny -->
        <div id="ladygenny-results-box" class="result-console" style="display: none;">
          <div class="result-console-header">
            <span class="console-title">Resultado de Sincronización Lady Genny</span>
            <button class="btn-close-console" id="btn-close-lady-console" type="button">✕</button>
          </div>
          <div id="ladygenny-results-metrics" class="metrics-row"></div>
          <pre id="ladygenny-results-output" class="console-code"></pre>
        </div>
      </section>

    </div><!-- /#view-stock -->
