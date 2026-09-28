    <!-- ══════════════════════════════════════════════════════════════
         VISTA 3: ACTIVACIÓN, DESACTIVACIÓN & PRUEBAS
         ══════════════════════════════════════════════════════════════ -->
    <div id="view-status" class="tab-view" style="display: none;">

      <!-- ── BLOQUE 0: MODO PRUEBA / TEST INDIVIDUAL (1 PRODUCTO) ──── -->
      <section class="bulk-card test-single-card" aria-label="Modo de Prueba Individual">
        <div class="bulk-card-header">
          <div class="bulk-card-icon icon-test">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M19.428 15.428a2 2 0 00-1.022-.547l-2.387-.477a6 6 0 00-3.86.517l-.318.158a6 6 0 01-3.86.517L6.05 15.21a2 2 0 00-1.806.547M8 4h8l-1 1v5.172a2 2 0 00.586 1.414l5 5c1.26 1.26.367 3.414-1.415 3.414H4.828c-1.782 0-2.674-2.154-1.414-3.414l5-5A2 2 0 009 10.172V5L8 4z"/>
            </svg>
          </div>
          <div>
            <div class="bulk-card-title-wrap">
              <h2 class="bulk-card-title">🧪 Modo de Prueba (1 Producto)</h2>
              <span class="badge-pill badge-pill-test">Seguridad</span>
            </div>
            <p class="bulk-card-desc">
              Prueba la conexión real con Falabella Seller Center sobre un solo SKU antes de realizar operaciones masivas. Inspecciona datos, ajusta stock o cambia estado viendo el XML y el Feed ID de respuesta.
            </p>
          </div>
        </div>

        <div class="single-test-grid">
          <!-- Input SKU -->
          <div class="form-group">
            <label for="single-test-sku" class="form-label">SKU Vendedor a Probar:</label>
            <div class="input-with-button">
              <input
                type="text"
                id="single-test-sku"
                class="text-input"
                placeholder="Ej: RIP-101-1-XS o 10-NEG-34"
                autocomplete="off"
                spellcheck="false"
              />
              <button id="btn-single-inspect" class="btn btn-secondary" type="button" title="Consultar SKU en la BD local">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><circle cx="11" cy="11" r="8"/><path stroke-linecap="round" d="M21 21l-4.35-4.35"/></svg>
                Inspeccionar
              </button>
            </div>
          </div>

          <!-- Selector de Tienda -->
          <div class="form-group">
            <label for="single-test-store" class="form-label">Tienda Objetivo:</label>
            <select id="single-test-store" class="select-input">
              <option value="CrazyFamily">CrazyFamily</option>
              <option value="OfertasImperdibles">OfertasImperdibles</option>
              <option value="Abizi">Abizi</option>
            </select>
          </div>

          <!-- Ajuste de Stock -->
          <div class="form-group">
            <label for="single-test-qty" class="form-label">Probar Stock (Enviar Feed):</label>
            <div class="input-with-button">
              <input
                type="number"
                id="single-test-qty"
                class="text-input input-number"
                placeholder="Ej: 10"
                min="0"
                max="9999"
                value="15"
              />
              <button id="btn-single-stock" class="btn btn-primary" type="button">
                Enviar Feed Stock
              </button>
            </div>
          </div>

          <!-- Cambio de Estado -->
          <div class="form-group">
            <label class="form-label">Probar Estado (Enviar Feed):</label>
            <div class="btn-group-actions">
              <button id="btn-single-activate" class="btn btn-success-sm" type="button">
                🟢 Activar SKU
              </button>
              <button id="btn-single-deactivate" class="btn btn-warning-sm" type="button">
                🟡 Desactivar SKU
              </button>
            </div>
          </div>
        </div>

        <!-- Consola de Resultados del Test Individual -->
        <div id="single-test-console" class="result-console" style="display: none;">
          <div class="result-console-header">
            <span class="console-title">Respuesta de Falabella Seller Center &amp; Base de Datos</span>
            <button class="btn-close-console" id="btn-close-single-console" type="button">✕</button>
          </div>
          <pre id="single-test-output" class="console-code"></pre>
        </div>
      </section>

      <!-- ── BLOQUE C: ACTIVACIÓN Y DESACTIVACIÓN MASIVA ───────────── -->
      <section class="bulk-card" aria-label="Activación y Desactivación Masiva de SKUs">
        <div class="bulk-card-header">
          <div class="bulk-card-icon icon-power">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M18.364 5.636a9 9 0 11-12.728 0M12 2v10"/>
            </svg>
          </div>
          <div>
            <h2 class="bulk-card-title">C. Activación y Desactivación Masiva de SKUs</h2>
            <p class="bulk-card-desc">
              Pega una lista de SKUs vendedor (uno por línea o separados por coma). Activa o desactiva su estado en la base de datos y despacha el feed de ProductUpdate a Falabella Seller Center.
            </p>
          </div>
        </div>

        <!-- Selector de Tiendas -->
        <div class="bulk-section-row">
          <label class="form-label">Tiendas objetivo:</label>
          <div class="store-checkboxes-group">
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-status-crazy" value="CrazyFamily" checked />
              <span class="store-dot" data-store="CrazyFamily"></span> CrazyFamily
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-status-ofertas" value="OfertasImperdibles" checked />
              <span class="store-dot" data-store="OfertasImperdibles"></span> OfertasImperdibles
            </label>
            <label class="store-checkbox-label">
              <input type="checkbox" id="chk-status-abizi" value="Abizi" checked />
              <span class="store-dot" data-store="Abizi"></span> Abizi
            </label>
          </div>
        </div>

        <!-- Textarea de SKUs -->
        <div class="form-group">
          <div class="textarea-header">
            <label for="skus-list-input" class="form-label">Pegar lista de SKUs (uno por línea):</label>
            <span id="skus-counter-badge" class="badge-count">0 SKUs</span>
          </div>
          <textarea
            id="skus-list-input"
            class="skus-textarea"
            rows="6"
            placeholder="RIP-101-1-XS&#10;RIP-101-1-S&#10;10-NEG-34&#10;AC-103-FUC-10-12"
            spellcheck="false"
          ></textarea>
        </div>

        <div class="bulk-actions-footer status-actions-split">
          <div class="actions-left">
            <button id="btn-activate-selection" class="btn btn-success btn-lg" type="button">
              <span class="spinner" aria-hidden="true"></span>
              <span class="btn-label">🟢 Activar Selección (Active)</span>
            </button>
            <button id="btn-deactivate-selection" class="btn btn-warning btn-lg" type="button">
              <span class="spinner" aria-hidden="true"></span>
              <span class="btn-label">🟡 Desactivar Selección (Inactive + Stock 0)</span>
            </button>
          </div>

          <!-- Botones de Acción Global (Feriados / Emergencia / Por Marca) -->
          <div class="actions-right" style="display:flex; gap:8px; flex-wrap:wrap;">
            <button id="btn-open-brand-stock" class="btn btn-warning-outline" type="button" title="Poner en Stock 0 a una marca específica (ej: Ripholia)">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/></svg>
              🚫 Stock 0 por Marca
            </button>
            <button id="btn-open-activate-all" class="btn btn-success-outline" type="button" title="Activar todo el catálogo en las tiendas seleccionadas (Feriados / Reactivación)">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
              Activar Catálogo Completo
            </button>
            <button id="btn-open-emergency" class="btn btn-danger-outline" type="button" title="Desactivar todo el catálogo en caso de emergencia o feriados">
              <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
              Desactivar Catálogo Completo
            </button>
          </div>
        </div>

        <!-- Tarjeta de Progreso en Vivo para Operaciones Masivas (Reactivación / Emergencia / Selección) -->
        <div id="bulk-status-live-card" class="bulk-progress-card" style="display: none;">
          <div class="bulk-progress-header">
            <div class="bulk-progress-title-wrap">
              <span id="bulk-progress-spinner" class="bulk-progress-spinner" aria-hidden="true"></span>
              <h4 id="bulk-progress-title" class="bulk-progress-title">Procesando Operación Masiva…</h4>
            </div>
            <span id="bulk-progress-badge" class="bulk-progress-badge">En curso</span>
          </div>

          <p id="bulk-progress-subtitle" class="bulk-progress-subtitle">
            Despachando lotes de productos a Falabella Seller Center. Por favor mantén esta pestaña abierta.
          </p>

          <!-- Barra de progreso gruesa y animada -->
          <div class="bulk-progress-bar-track">
            <div id="bulk-progress-bar-fill" class="bulk-progress-bar-fill" style="width: 0%;"></div>
          </div>
          <div class="bulk-progress-meta">
            <span id="bulk-progress-step-text" class="bulk-progress-step">Iniciando…</span>
            <span id="bulk-progress-percent" class="bulk-progress-percent">0%</span>
          </div>

          <!-- Pasos por tienda en vivo -->
          <div id="bulk-progress-stores" class="bulk-progress-stores"></div>
        </div>

        <!-- Consola de Resultados Estados -->
        <div id="status-results-box" class="result-console" style="display: none;">
          <div class="result-console-header">
            <span class="console-title">Resultado de Activación / Desactivación</span>
            <button class="btn-close-console" id="btn-close-status-console" type="button">✕</button>
          </div>
          <pre id="status-results-output" class="console-code"></pre>
        </div>
      </section>

      <?php include __DIR__ . '/../../catalog/views/duplicate.html'; ?>

    </div><!-- /#view-status -->

<!-- ================================================================
     MODAL DE EMERGENCIA: DESACTIVAR CATÁLOGO COMPLETO
     ================================================================ -->
<div
  id="modal-emergency-confirm"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="emergency-modal-title"
  aria-hidden="true"
>
  <div class="modal modal-danger-border">
    <div class="modal-icon" style="background:#FEE2E2;" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" color="#DC2626">
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
      </svg>
    </div>

    <h2 id="emergency-modal-title" style="color:#B91C1C;">⚠️ ¿Desactivar el Catálogo Completo?</h2>

    <p style="font-size:13px; color:#475569; line-height:1.5; margin-bottom:16px;">
      Esta función cambiará el estado a <strong>inactive</strong> a <u>todos los productos activos</u> de las tiendas seleccionadas en Falabella Seller Center.
    </p>

    <!-- Opción stock 0 en desactivación -->
    <div style="background:#FFF1F2; border:1px solid #FECDD3; border-radius:8px; padding:12px; margin-bottom:16px;">
      <label style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:#9F1239; cursor:pointer;">
        <input type="checkbox" id="chk-emergency-zero-stock" />
        También cambiar stock a 0 (opcional)
      </label>
      <p style="font-size:11px; color:#BE123C; margin:4px 0 0 24px; line-height:1.4;">
        ℹ️ <strong>Recomendado para feriados (desmarcado):</strong> Mantiene intacto el stock actual de cada producto para que al volver a activar no pierdas las cantidades.
      </p>
    </div>

    <div class="emergency-confirm-wrap" style="margin-bottom:20px;">
      <label for="emergency-confirm-input" style="font-size:12px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
        Escribe <code style="background:#F1F5F9; padding:2px 6px; border-radius:4px; color:#DC2626; font-weight:800;">CONFIRMAR</code> para autorizar:
      </label>
      <input
        type="text"
        id="emergency-confirm-input"
        class="text-input"
        placeholder="Escribe CONFIRMAR aquí"
        autocomplete="off"
        style="border-color:#FCA5A5;"
      />
    </div>

    <div class="modal-actions">
      <button id="btn-emergency-cancel" class="btn btn-ghost" type="button">
        Cancelar
      </button>
      <button id="btn-emergency-execute" class="btn btn-danger" type="button" disabled>
        <span class="spinner danger" aria-hidden="true"></span>
        <span class="btn-label">Sí, Desactivar Catálogo</span>
      </button>
    </div>
  </div>
</div>

<!-- ================================================================
     MODAL DE ACTIVACIÓN: ACTIVAR CATÁLOGO COMPLETO
     ================================================================ -->
<div
  id="modal-activate-all-confirm"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="activate-all-modal-title"
  aria-hidden="true"
>
  <div class="modal modal-success-border">
    <div class="modal-icon" style="background:#DCFCE7;" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" color="#16A34A">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/>
      </svg>
    </div>

    <h2 id="activate-all-modal-title" style="color:#15803D;">🟢 ¿Activar el Catálogo Completo?</h2>

    <p style="font-size:13px; color:#475569; line-height:1.5; margin-bottom:16px;">
      Esta función cambiará el estado a <strong>active</strong> a <u>todos los productos</u> de las tiendas seleccionadas en Falabella Seller Center.
    </p>

    <!-- Asignación de Stock opcional -->
    <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:12px; margin-bottom:16px;">
      <label style="display:flex; align-items:center; gap:8px; font-size:13px; font-weight:600; color:#1E293B; cursor:pointer;">
        <input type="checkbox" id="chk-activate-stock" />
        Sobreescribir stock de los productos al activar (opcional)
      </label>
      <div id="wrap-activate-stock-input" style="display:none; align-items:center; gap:8px; margin-top:8px; padding-left:24px;">
        <span style="font-size:12px; color:#64748B;">Cantidad de stock a fijar:</span>
        <input
          type="number"
          id="num-activate-stock"
          class="text-input"
          value="15"
          min="0"
          max="9999"
          style="width:90px; height:32px; padding:4px 8px; font-weight:700; text-align:center;"
        />
        <span style="font-size:11px; color:#94A3B8;">(unidades)</span>
      </div>
      <p style="font-size:11px; color:#64748B; margin:6px 0 0 24px; line-height:1.4;">
        ℹ️ <strong>Por defecto (casilla desmarcada):</strong> Se mantiene exactamente el stock que ya tiene cada producto, solo se cambia el estado a <em>active</em>.
      </p>
    </div>

    <div class="emergency-confirm-wrap" style="margin-bottom:20px;">
      <label for="activate-all-confirm-input" style="font-size:12px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
        Escribe <code style="background:#F1F5F9; padding:2px 6px; border-radius:4px; color:#16A34A; font-weight:800;">CONFIRMAR</code> para autorizar:
      </label>
      <input
        type="text"
        id="activate-all-confirm-input"
        class="text-input"
        placeholder="Escribe CONFIRMAR aquí"
        autocomplete="off"
        style="border-color:#86EFAC;"
      />
    </div>

    <div class="modal-actions">
      <button id="btn-activate-all-cancel" class="btn btn-ghost" type="button">
        Cancelar
      </button>
      <button id="btn-activate-all-execute" class="btn btn-success" type="button" disabled>
        <span class="spinner" aria-hidden="true"></span>
        <span class="btn-label">Sí, Activar Catálogo</span>
      </button>
    </div>
  </div>
</div>

<!-- ======================================================================= -->
<!-- Modal: Stock 0 / Modificar Stock por Marca                             -->
<!-- ======================================================================= -->
<div
  id="modal-brand-stock-confirm"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="brand-stock-modal-title"
  aria-hidden="true"
>
  <div class="modal modal-warning-border" style="max-width: 520px;">
    <div class="modal-icon" style="background:#FEF3C7;" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" color="#D97706" width="28" height="28">
        <path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
      </svg>
    </div>

    <h2 id="brand-stock-modal-title" style="color:#B45309; font-size: 1.25rem;">🚫 Modificar Stock por Marca</h2>

    <p style="font-size:13px; color:#475569; line-height:1.5; margin-bottom:16px;">
      Esta herramienta permite actualizar el stock de <strong>todos los productos de una marca</strong> en las tiendas seleccionadas y sincronizarlos con Falabella Seller Center.
    </p>

    <!-- Parámetros de la Operación -->
    <div style="background:#F8FAFC; border:1px solid #E2E8F0; border-radius:8px; padding:14px; margin-bottom:16px;">
      <!-- Marca -->
      <div style="margin-bottom:12px;">
        <label for="select-brand-target" style="display:block; font-size:12px; font-weight:700; color:#1E293B; margin-bottom:4px;">
          Selecciona la Marca:
        </label>
        <select id="select-brand-target" class="text-input" style="width:100%; height:36px; font-size:13px; font-weight:600; background:#FFF; border-color:#CBD5E1;">
          <option value="RIPHOLIA" selected>Ripholia (prefijo RIP-*)</option>
          <option value="LADY GENNY">Lady Genny</option>
          <option value="ROCHESTER">Rochester</option>
          <option value="IBERIA">Iberia</option>
          <option value="SNOOPY">Snoopy</option>
          <option value="TERRASANTA">Terrasanta</option>
          <option value="GENERICO">Genérico (sin RIP)</option>
        </select>
      </div>

      <!-- Cantidad de Stock -->
      <div style="display:flex; align-items:center; justify-content:space-between; margin-bottom:12px;">
        <label for="num-brand-target-stock" style="font-size:12px; font-weight:700; color:#1E293B;">
          Stock a establecer:
        </label>
        <div style="display:flex; align-items:center; gap:6px;">
          <input
            type="number"
            id="num-brand-target-stock"
            class="text-input"
            value="0"
            min="0"
            max="9999"
            style="width:85px; height:32px; padding:4px 8px; font-weight:700; text-align:center; font-size:14px;"
          />
          <span style="font-size:12px; color:#64748B;">unidades</span>
        </div>
      </div>

      <!-- Checkbox Desactivar -->
      <label style="display:flex; align-items:center; gap:8px; font-size:12px; font-weight:600; color:#475569; cursor:pointer;">
        <input type="checkbox" id="chk-brand-set-inactive" />
        También cambiar estado a Inactivo (inactive) en Falabella
      </label>
    </div>

    <!-- Confirmación Token -->
    <div class="emergency-confirm-wrap" style="margin-bottom:20px;">
      <label for="brand-stock-confirm-input" style="font-size:12px; font-weight:700; color:#1E293B; display:block; margin-bottom:6px;">
        Escribe <code style="background:#FEF3C7; padding:2px 6px; border-radius:4px; color:#B45309; font-weight:800;">CONFIRMAR</code> para autorizar la actualización real:
      </label>
      <input
        type="text"
        id="brand-stock-confirm-input"
        class="text-input"
        placeholder="Escribe CONFIRMAR aquí"
        autocomplete="off"
        style="border-color:#FCD34D;"
      />
    </div>

    <div class="modal-actions" style="display:flex; gap:8px; justify-content:flex-end;">
      <button id="btn-brand-stock-cancel" class="btn btn-ghost" type="button">
        Cancelar
      </button>
      <button id="btn-brand-stock-dryrun" class="btn btn-secondary" type="button" title="Ver cuántos productos se modificarían sin tocar nada">
        🔍 Simular (Dry Run)
      </button>
      <button id="btn-brand-stock-execute" class="btn btn-warning" type="button" disabled>
        <span class="spinner" aria-hidden="true"></span>
        <span class="btn-label">Sí, Aplicar a la Marca</span>
      </button>
    </div>
  </div>
</div>

