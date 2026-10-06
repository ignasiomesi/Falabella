<?php
/**
 * modules/precios/views/precios.php
 * Vista del Módulo de Actualización de Precios.
 * Diseño alineado con el sistema global (clases bulk-card, file-dropzone, btn, etc.)
 */
?>
<!-- ================================================================
     MÓDULO: ACTUALIZACIÓN DE PRECIOS
     ================================================================ -->
<div id="view-precios" class="tab-view" style="display:none;">
<div class="precios-layout">

  <!-- ── ENCABEZADO ──────────────────────────────────────────────── -->
  <div class="precios-header">
    <div class="precios-header-left">
      <div class="precios-icon-wrap" aria-hidden="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
          <circle cx="12" cy="12" r="10"/>
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M12 6v2m0 8v2M9.5 9.5A2.5 2.5 0 0112 7c1.38 0 2.5.89 2.5 2s-1.12 2-2.5 2-2.5.89-2.5 2 1.12 2 2.5 2a2.5 2.5 0 002.5-2.5"/>
        </svg>
      </div>
      <div>
        <h2 class="precios-title">Actualización de Precios</h2>
        <p class="precios-subtitle">Gestión unitaria y masiva · Falabella Seller Center (facl)</p>
      </div>
    </div>

    <!-- Toggle Dry-Run -->
    <label class="dryrun-toggle" id="precios-dryrun-label"
           title="En modo simulación no se envía nada a Falabella">
      <input type="checkbox" id="precios-dryrun" checked
             aria-label="Activar modo simulación (Dry-Run)">
      <span class="dryrun-track"><span class="dryrun-thumb"></span></span>
      <span class="dryrun-text">
        <svg width="12" height="12" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
        Modo Simulación
      </span>
    </label>
  </div>

  <!-- Alerta visible solo en modo REAL -->
  <div id="precios-alert-real" class="precios-alert-real" hidden>
    <svg width="16" height="16" viewBox="0 0 24 24" fill="none"
         stroke="currentColor" stroke-width="2" aria-hidden="true">
      <path stroke-linecap="round" stroke-linejoin="round"
        d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
    </svg>
    <span>
      <strong>Modo Real activo:</strong> los cambios se enviarán a Falabella Seller Center y afectarán precios en vivo.
    </span>
  </div>

  <!-- ================================================================
       CONTENEDOR PRINCIPAL CON TABS INTERNOS
       ================================================================ -->
  <div class="precios-tabs-wrap">

    <!-- Tabs de navegación interna -->
    <nav class="precios-inner-tabs" role="tablist" aria-label="Tipo de actualización">
      <button class="precios-tab active"
              id="ptab-unit" role="tab" aria-selected="true"
              aria-controls="ptab-panel-unit" type="button">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.2" aria-hidden="true">
          <circle cx="12" cy="12" r="3"/>
          <path stroke-linecap="round"
            d="M12 2v3m0 14v3M4.22 4.22l2.12 2.12m11.32 11.32 2.12 2.12M2 12h3m14 0h3M4.22 19.78l2.12-2.12m11.32-11.32 2.12-2.12"/>
        </svg>
        Actualización Unitaria
      </button>

      <button class="precios-tab"
              id="ptab-bulk" role="tab" aria-selected="false"
              aria-controls="ptab-panel-bulk" type="button">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.2" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
        </svg>
        Carga Masiva
        <span class="ptab-badge">XLSX / CSV</span>
      </button>
    </nav>

    <!-- ================================================================
         PANEL: ACTUALIZACIÓN UNITARIA
         ================================================================ -->
    <div id="ptab-panel-unit" class="precios-panel" role="tabpanel"
         aria-labelledby="ptab-unit">

      <!-- Descripción (patrón bulk-card-desc) -->
      <p class="bulk-card-desc">
        Introduce el SKU de la variante o el <strong>SKU Padre</strong>.
        Si es un padre, el sistema replicará el precio a <strong>todas sus variantes hijas</strong>
        automáticamente.
      </p>

      <form id="form-precio-unit" class="precio-unit-form" novalidate autocomplete="off">

        <!-- SKU — ancho completo -->
        <div class="pform-field-group pform-field-group--full">
          <label for="pu-sku" class="pform-label form-label">
            SKU
            <span class="pform-required" aria-label="obligatorio">*</span>
            <span class="pform-hint">SKU hijo (variante) o padre. Ej: C-501 ó C-501-M-ROJO</span>
          </label>
          <div class="pform-input-wrap">
            <svg class="pform-input-icon" width="15" height="15" viewBox="0 0 24 24"
                 fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round"
                d="M7 7h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z"/>
            </svg>
            <input type="text" id="pu-sku" name="sku"
                   class="pform-input"
                   placeholder="Ej: C-501-M-ROJO"
                   required aria-required="true">
          </div>
        </div>

        <!-- Precio Normal -->
        <div class="pform-field-group">
          <label for="pu-price" class="pform-label form-label">
            Precio Normal
            <span class="pform-required" aria-label="obligatorio">*</span>
            <span class="pform-hint">Mínimo $1.990 CLP</span>
          </label>
          <div class="pform-input-wrap">
            <span class="pform-currency" aria-hidden="true">$</span>
            <input type="number" id="pu-price" name="price"
                   class="pform-input pform-input--currency"
                   placeholder="29990"
                   min="1990" step="1"
                   required aria-required="true">
          </div>
        </div>

        <!-- Precio Oferta -->
        <div class="pform-field-group">
          <label for="pu-sale-price" class="pform-label form-label">
            Precio Oferta
            <span class="pform-optional">(opcional)</span>
            <span class="pform-hint">Mín. 40% del precio normal</span>
          </label>
          <div class="pform-input-wrap">
            <span class="pform-currency" aria-hidden="true">$</span>
            <input type="number" id="pu-sale-price" name="sale_price"
                   class="pform-input pform-input--currency"
                   placeholder="19990"
                   min="1990" step="1">
          </div>
        </div>

        <!-- Fecha Inicio Oferta -->
        <div class="pform-field-group pform-field-group--date">
          <label for="pu-date-from" class="pform-label form-label">
            Inicio Oferta
            <span class="pform-hint">Auto: hoy si se omite</span>
          </label>
          <input type="datetime-local" id="pu-date-from" name="date_from"
                 class="pform-input pform-input--date">
        </div>

        <!-- Fecha Fin Oferta -->
        <div class="pform-field-group pform-field-group--date">
          <label for="pu-date-to" class="pform-label form-label">
            Fin Oferta
            <span class="pform-hint">Auto: +7 días si se omite</span>
          </label>
          <input type="datetime-local" id="pu-date-to" name="date_to"
                 class="pform-input pform-input--date">
        </div>

        <!-- Indicador de descuento en tiempo real -->
        <div class="pform-field-group pform-field-group--full"
             id="pu-discount-preview" hidden>
          <div class="discount-pill" id="pu-discount-pill">
            <svg width="12" height="12" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round"
                d="M7 7h.01M17 17h.01M7.01 17L17 7"/>
              <circle cx="7" cy="7" r="2.5"/>
              <circle cx="17" cy="17" r="2.5"/>
            </svg>
            <span id="pu-discount-text">—</span>
          </div>
        </div>

        <!-- Botón de acción -->
        <div class="pform-actions pform-field-group--full bulk-actions-footer"
             style="margin-top:0">
          <button type="submit" id="btn-precio-unit-submit"
                  class="btn-precio-submit">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none"
                 stroke="currentColor" stroke-width="2.5" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round"
                d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
            </svg>
            <span id="btn-precio-unit-label">Simular Actualización</span>
            <span class="btn-spinner" aria-hidden="true" hidden></span>
          </button>
        </div>
      </form>

      <!-- Caja de resultado unitario -->
      <div id="precio-unit-result" class="precio-result-box" hidden>
        <div class="precio-result-inner" id="precio-unit-result-inner"></div>
      </div>
    </div><!-- /ptab-panel-unit -->

    <!-- ================================================================
         PANEL: CARGA MASIVA
         ================================================================ -->
    <div id="ptab-panel-bulk" class="precios-panel" role="tabpanel"
         aria-labelledby="ptab-bulk" hidden>

      <!-- Descripción -->
      <p class="bulk-card-desc">
        Sube la planilla <strong>precios_15.xlsx</strong> o <strong>precios_35.xlsx</strong>.
        Columnas requeridas: <code>SKU</code>, <code>Precio Normal</code>.
        Opcionales: <code>Precio Oferta</code>, <code>Fecha Inicio Oferta</code>, <code>Fecha Fin Oferta</code>.
      </p>

      <!-- Zona Drag & Drop — reutiliza clase .file-dropzone del sistema -->
      <div id="precios-dropzone"
           class="precios-dropzone file-dropzone"
           role="button" tabindex="0"
           aria-label="Zona de carga: arrastra tu planilla de precios o haz clic para seleccionarla">

        <input type="file" id="precios-file-input" name="file"
               accept=".xlsx,.csv,.xls"
               class="dropzone-file-input"
               aria-label="Seleccionar planilla de precios">

        <div class="dropzone-inner">
          <!-- Ícono upload -->
          <svg class="dropzone-icon" viewBox="0 0 24 24" fill="none"
               stroke="currentColor" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M7 16a4 4 0 01-.88-7.903A5 5 0 1115.9 6L16 6a5 5 0 011 9.9M15 13l-3-3m0 0l-3 3m3-3v12"/>
          </svg>

          <div class="dropzone-text">
            <span class="dropzone-prompt">
              <strong>Arrastra aquí</strong> o
              <button type="button" class="dropzone-browse-btn"
                      id="btn-precios-browse">selecciona el archivo</button>
            </span>
            <span class="dropzone-hint">
              Formatos: precios_15.xlsx · precios_35.xlsx · .csv
            </span>
          </div>

          <!-- Preview del archivo (visible tras selección) -->
          <div id="selected-file-info" class="selected-file-info" style="display:none;">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
                 stroke="#059669" stroke-width="2" aria-hidden="true">
              <path stroke-linecap="round" stroke-linejoin="round"
                d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
            </svg>
            <span id="precios-file-name" class="file-name-badge"></span>
            <span id="precios-file-size" class="file-size-badge"></span>
            <button type="button" id="btn-precios-file-clear"
                    class="btn-remove-file" title="Quitar archivo"
                    aria-label="Eliminar archivo seleccionado">✕</button>
          </div>
        </div>
      </div>

      <!-- Acciones de la carga masiva — patrón bulk-actions-footer -->
      <div class="precios-bulk-actions bulk-actions-footer" style="margin-top:0">
        <button type="button" id="btn-precio-bulk-preview"
                class="btn-precio-preview" disabled>
          <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
               stroke="currentColor" stroke-width="2.2" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/>
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/>
          </svg>
          Analizar Planilla
          <span class="btn-spinner btn-spinner--preview" aria-hidden="true" hidden></span>
        </button>

        <button type="button" id="btn-precio-bulk-submit"
                class="btn-precio-submit" disabled hidden>
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none"
               stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/>
          </svg>
          <span id="btn-precio-bulk-label">Enviar a Falabella</span>
          <span class="btn-spinner btn-spinner--bulk" aria-hidden="true" hidden></span>
        </button>
      </div>

      <!-- Caja de resultado masivo -->
      <div id="precio-bulk-result" class="precio-result-box" hidden>
        <div class="precio-result-inner" id="precio-bulk-result-inner"></div>
      </div>

    </div><!-- /ptab-panel-bulk -->
  </div><!-- /.precios-tabs-wrap -->

</div><!-- /.precios-layout -->
</div><!-- /#view-precios -->

<!-- ================================================================
     MODAL DE DOBLE CONFIRMACIÓN (Envío Real)
     ================================================================ -->
<div id="modal-precio-confirm"
     class="pmodal-backdrop"
     hidden
     role="dialog"
     aria-modal="true"
     aria-labelledby="pmodal-title">

  <div class="pmodal-box" role="document">

    <!-- Cabecera del modal -->
    <div class="pmodal-header">
      <div class="pmodal-icon-wrap" aria-hidden="true">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
        </svg>
      </div>
      <div>
        <h3 id="pmodal-title" class="pmodal-title">Confirmar Envío Real</h3>
        <p class="pmodal-subtitle">Esta acción actualizará precios en Falabella Seller Center</p>
      </div>
    </div>

    <!-- Resumen estadístico -->
    <div class="pmodal-summary">
      <div class="pmodal-stat">
        <div class="pmodal-stat-value" id="pmodal-skus-count">—</div>
        <div class="pmodal-stat-label">SKUs a actualizar</div>
      </div>
      <div class="pmodal-divider" aria-hidden="true"></div>
      <div class="pmodal-stat">
        <div class="pmodal-stat-value" id="pmodal-min-price">—</div>
        <div class="pmodal-stat-label">Precio mínimo</div>
      </div>
      <div class="pmodal-divider" aria-hidden="true"></div>
      <div class="pmodal-stat">
        <div class="pmodal-stat-value" id="pmodal-max-discount">—</div>
        <div class="pmodal-stat-label">Descuento máximo</div>
      </div>
    </div>

    <!-- Rechazados por el Escudo Anti-Fraude -->
    <div id="pmodal-rejected-wrap" class="pmodal-rejected-wrap" hidden>
      <div class="pmodal-rejected-title">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5">
          <circle cx="12" cy="12" r="10"/>
          <line x1="12" y1="8" x2="12" y2="12"/>
          <line x1="12" y1="16" x2="12.01" y2="16"/>
        </svg>
        <span id="pmodal-rejected-count"></span> filas rechazadas por el Escudo Anti-Fraude
      </div>
      <ul class="pmodal-rejected-list" id="pmodal-rejected-list"></ul>
    </div>

    <!-- Checkbox de segunda confirmación -->
    <label class="pmodal-confirm-check" for="pmodal-confirm-check-input">
      <input type="checkbox" id="pmodal-confirm-check-input" aria-required="true">
      <span class="pmodal-check-text">
        Entiendo que esta acción enviará los precios en tiempo real a Falabella Seller Center y no es reversible de forma automática.
      </span>
    </label>

    <!-- Botones -->
    <div class="pmodal-footer">
      <button type="button" id="btn-pmodal-cancel" class="btn-pmodal-cancel">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5">
          <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
        </svg>
        Cancelar
      </button>
      <button type="button" id="btn-pmodal-confirm"
              class="btn-pmodal-confirm" disabled>
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/>
        </svg>
        Confirmar y Enviar
      </button>
    </div>

  </div><!-- /.pmodal-box -->
</div><!-- /#modal-precio-confirm -->
