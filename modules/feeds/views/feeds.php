    <!-- ══════════════════════════════════════════════════════════════
         VISTA 4: HISTORIAL DE ENVIOS
         ══════════════════════════════════════════════════════════════ -->
    <div id="view-feeds" class="tab-view" style="display: none;">
      <section class="bulk-card feed-history-card" aria-label="Historial de envíos Falabella">
        <div class="bulk-card-header feed-history-header">
          <div class="bulk-card-icon icon-file">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
              <path stroke-linecap="round" stroke-linejoin="round" d="M4 7.5A2.5 2.5 0 016.5 5h11A2.5 2.5 0 0120 7.5v9A2.5 2.5 0 0117.5 19h-11A2.5 2.5 0 014 16.5v-9zm2 0h12M8 9h8M8 13h5"/>
            </svg>
          </div>
          <div>
            <h2 class="bulk-card-title">Historial de envíos</h2>
            <p class="bulk-card-desc">
              Consulta el historial reciente de los feeds de las 3 tiendas de Falabella Seller Center y revisa el detalle de cada envío.
            </p>
          </div>
        </div>

        <div class="feed-history-toolbar feed-history-main-toolbar">
          <div class="feed-type-tabs" role="tablist" aria-label="Tipo de carga">
            <button class="feed-type-tab active" data-feed-type="ProductCreate" type="button">Carga Prod</button>
            <button class="feed-type-tab" data-feed-type="ProductUpdate" type="button">Actualización</button>
            <button class="feed-type-tab" data-feed-type="ProductRemove" type="button">Eliminación</button>
            <button class="feed-type-tab" data-feed-type="Image" type="button">Imágenes</button>
            <button class="feed-type-tab" data-feed-type="UpdateStock" type="button">Carga Stock</button>
            <button class="feed-type-tab" data-feed-type="Other" type="button">Otros</button>
          </div>

          <div class="feed-search-wrap">
            <label class="filter-label" for="feed-search-input">Buscar</label>
            <div class="feed-search-control">
              <input id="feed-search-input" class="feed-search-input" type="search" placeholder="Buscar por Feed ID..." autocomplete="off" spellcheck="false" />
              <button id="btn-clear-feed-search" class="feed-search-clear" type="button" aria-label="Limpiar búsqueda" title="Limpiar búsqueda">×</button>
            </div>
          </div>

          <button id="btn-feed-refresh" class="btn btn-primary" type="button">
            <span class="spinner" aria-hidden="true"></span>
            <span class="btn-label">Actualizar</span>
          </button>
        </div>

        <div class="feed-history-toolbar feed-history-secondary-toolbar">
          <div class="filter-group" role="group" aria-label="Filtrar feeds por tienda">
            <span class="filter-label">Tiendas</span>
            <button class="toggle-btn active" data-feed-store="all" id="btn-feed-store-all" type="button">Todas</button>
            <button class="toggle-btn" data-feed-store="CrazyFamily" type="button">CrazyFamily</button>
            <button class="toggle-btn" data-feed-store="OfertasImperdibles" type="button">OfertasImperdibles</button>
            <button class="toggle-btn" data-feed-store="Abizi" type="button">Abizi</button>
          </div>
        </div>

        <div id="feed-history-status" class="feed-history-status" aria-live="polite">Cargando historial…</div>

        <div class="feed-history-table-wrap">
          <table class="feed-history-table">
            <thead>
              <tr>
                <th><button class="feed-sort-button" data-feed-sort="status" type="button">Estado <span class="feed-sort-indicator">↕</span></button></th>
                <th>Detalle del envío</th>
                <th><button class="feed-sort-button" data-feed-sort="total" type="button">Total <span class="feed-sort-indicator">↕</span></button></th>
                <th>Tienda</th>
                <th>Fuente</th>
                <th><button class="feed-sort-button active" data-feed-sort="created" type="button">Creado <span class="feed-sort-indicator">↓</span></button></th>
                <th>Acciones</th>
              </tr>
            </thead>
            <tbody id="feed-history-body"></tbody>
          </table>
        </div>
      </section>
    </div><!-- /#view-feeds -->

<div id="modal-feed-detail" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true">
  <div class="modal feed-detail-modal">
    <div class="modal-icon" aria-hidden="true" style="background:#EEF2FF;">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" color="#4F46E5">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 7.5A2.5 2.5 0 016.5 5h11A2.5 2.5 0 0120 7.5v9A2.5 2.5 0 0117.5 19h-11A2.5 2.5 0 014 16.5v-9zm2 0h12M8 9h8M8 13h5"/>
      </svg>
    </div>

    <div class="feed-detail-header">
      <h2>Detalle del envío</h2>
      <button id="btn-close-feed-detail" class="btn-close-console" type="button">✕</button>
    </div>

    <div id="feed-detail-content" class="feed-detail-content"></div>
  </div>
</div>
