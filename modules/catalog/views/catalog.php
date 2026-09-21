    <!-- ══════════════════════════════════════════════════════════════
         VISTA 1: CATÁLOGO UNIFICADO
         ══════════════════════════════════════════════════════════════ -->
    <div id="view-catalog" class="tab-view active">

      <!-- ── Stats Cards ───────────────────────────────────────────── -->
      <div class="stats-row" role="region" aria-label="Estadísticas del catálogo">
        <div class="stat-card">
          <div id="stat-models" class="stat-value">–</div>
          <div class="stat-label">Modelos únicos (SKU Padre)</div>
        </div>
        <div class="stat-card">
          <div id="stat-variants" class="stat-value">–</div>
          <div class="stat-label">Variantes totales</div>
        </div>
        <div class="stat-card">
          <div id="stat-stock" class="stat-value">–</div>
          <div class="stat-label">Stock total vendible</div>
        </div>
        <div class="stat-card" style="flex:1.5">
          <div id="stat-last-sync" class="stat-value" style="font-size:18px">–</div>
          <div class="stat-label">Última sincronización</div>
        </div>
      </div><!-- /.stats-row -->

      <!-- ── Sección de Filtros ─────────────────────────────────────── -->
      <section class="filters-section" role="search" aria-label="Filtros del catálogo">
        <!-- Búsqueda -->
        <div class="search-wrap">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <circle cx="11" cy="11" r="8"/>
            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-4.35-4.35"/>
          </svg>
          <input
            id="search-input"
            class="search-input"
            type="search"
            placeholder="Buscar por título, SKU o modelo…"
            aria-label="Buscar productos por título, SKU o modelo"
            autocomplete="off"
            spellcheck="false"
          />
        </div>

        <div class="filter-divider" aria-hidden="true"></div>

        <!-- Filtro Tiendas -->
        <div class="filter-group" role="group" aria-label="Filtrar por tienda">
          <span class="filter-label" id="label-stores">Tiendas</span>
          <button class="toggle-btn active" data-store="all" id="btn-store-all" type="button">Todas</button>
          <button class="toggle-btn" data-store="CrazyFamily" type="button">CrazyFamily</button>
          <button class="toggle-btn" data-store="OfertasImperdibles" type="button">OfertasImperdibles</button>
          <button class="toggle-btn" data-store="Abizi" type="button">Abizi</button>
        </div>

        <div class="filter-divider" aria-hidden="true"></div>

        <!-- Filtro Estados -->
        <div class="filter-group" role="group" aria-label="Filtrar por estado">
          <span class="filter-label" id="label-status">Estado</span>
          <button class="toggle-btn active" data-status="all" id="btn-status-all" type="button">Todos</button>
          <button class="toggle-btn" data-status="active" type="button">Activos <span id="badge-count-active" class="chip-badge"></span></button>
          <button class="toggle-btn" data-status="inactive" type="button">Inactivos <span id="badge-count-inactive" class="chip-badge"></span></button>
          <button class="toggle-btn btn-deleted" data-status="deleted" type="button">Borrados <span id="badge-count-deleted" class="chip-badge badge-deleted"></span></button>
          <button class="toggle-btn" data-status="other" type="button">Otros</button>
        </div>

        <div class="filter-divider" aria-hidden="true"></div>

        <!-- Ordenamiento -->
        <div class="filter-group" role="group" aria-label="Ordenar productos">
          <span class="filter-label" id="label-sort">Ordenar</span>
          <div class="select-wrap">
            <select id="sort-select" class="sort-select" aria-labelledby="label-sort">
              <option value="sku-asc">SKU Padre (A - Z)</option>
              <option value="sku-desc">SKU Padre (Z - A)</option>
              <option value="title-asc">Nombre (A - Z)</option>
              <option value="variants-desc">Más Variantes</option>
              <option value="stock-desc">Mayor Stock</option>
              <option value="stock-asc">Menor Stock</option>
              <option value="price-desc">Mayor Precio</option>
              <option value="price-asc">Menor Precio</option>
            </select>
          </div>
        </div>

        <!-- Toggle Expandir / Colapsar Todos -->
        <div class="filter-group">
          <button
            id="btn-toggle-all"
            class="btn-toggle-all"
            type="button"
            title="Desplegar o replegar las variantes de todos los modelos mostrados"
          >
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
              <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
            </svg>
            <span id="btn-toggle-all-text">Desplegar todos</span>
          </button>
        </div>

        <!-- Contador de resultados -->
        <span id="results-count" class="filter-results-count" aria-live="polite">–</span>
      </section><!-- /.filters-section -->

      <!-- ── Catálogo Grid ──────────────────────────────────────────── -->
      <div id="catalog-grid" class="catalog-grid" role="list" aria-label="Catálogo de productos">
        <!-- Los productos se renderizan dinámicamente desde catalog.js -->
      </div>

      <!-- ── Paginación (30 modelos por página) ─────────────────────── -->
      <nav id="pagination-nav" class="pagination-nav" role="navigation" aria-label="Paginación de catálogo">
        <!-- Se renderiza dinámicamente desde catalog.js -->
      </nav>

    </div><!-- /#view-catalog -->

<!-- ================================================================
     MODAL DE CONFIRMACIÓN DE LIMPIEZA
     ================================================================ -->
<div
  id="modal-confirm"
  class="modal-overlay"
  role="dialog"
  aria-modal="true"
  aria-labelledby="modal-title"
  aria-describedby="modal-desc"
  aria-hidden="true"
>
  <div class="modal">
    <div class="modal-icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
        <path stroke-linecap="round" stroke-linejoin="round"
          d="M12 9v4m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/>
      </svg>
    </div>

    <h2 id="modal-title">¿Limpiar la base de datos?</h2>

    <p id="modal-desc">
      Esta acción eliminará <strong>todos los productos e inventarios</strong> de las 3 tiendas.
      No se puede deshacer. La configuración de tiendas y el historial de sincronizaciones se conservarán.
    </p>

    <div class="modal-actions">
      <button id="btn-modal-cancel" class="btn btn-ghost" type="button">
        Cancelar
      </button>
      <button id="btn-modal-confirm" class="btn btn-danger" type="button"
              aria-describedby="modal-desc">
        <span class="spinner danger" aria-hidden="true"></span>
        <span class="btn-label">Sí, limpiar</span>
      </button>
    </div>
  </div>
</div>
