<div id="view-orders" class="tab-view" role="tabpanel" aria-labelledby="tab-btn-orders" style="display: none;">
  <div class="stats-row" aria-label="Resumen de órdenes cargadas">
    <div class="stat-card"><div id="orders-total" class="stat-value">—</div><div class="stat-label">Total órdenes</div></div>
    <div class="stat-card"><div id="orders-pending" class="stat-value">—</div><div class="stat-label">Pendientes de despacho</div></div>
    <div class="stat-card"><div id="orders-shipped" class="stat-value">—</div><div class="stat-label">Enviadas</div></div>
    <div class="stat-card"><div id="orders-delivered" class="stat-value">—</div><div class="stat-label">Entregadas</div></div>
  </div>
  <section class="bulk-card orders-card" aria-label="Panel de órdenes y pedidos unificado">
    <div class="orders-heading">
      <div><h2 class="bulk-card-title">Órdenes y pedidos</h2><p class="bulk-card-desc">Consulta unificada de las tres tiendas. Resumen de todas las órdenes cargadas.</p></div>
      <button id="orders-refresh" class="btn btn-primary" type="button">Actualizar</button>
    </div>
    <div class="orders-filters">
      <label class="orders-search"><span class="filter-label">Buscar orden</span><input id="orders-search" class="search-input" type="search" placeholder="Número de orden o ID…" autocomplete="off" /></label>
      <div class="filter-group" role="group" aria-label="Filtrar órdenes por tienda">
        <span class="filter-label">Tienda</span>
        <button class="toggle-btn active" data-orders-store="all" aria-pressed="true" type="button">Todas</button>
        <button class="toggle-btn" data-orders-store="CrazyFamily" aria-pressed="false" type="button">CrazyFamily</button>
        <button class="toggle-btn" data-orders-store="OfertasImperdibles" aria-pressed="false" type="button">OfertasImperdibles</button>
        <button class="toggle-btn" data-orders-store="Abizi" aria-pressed="false" type="button">Abizi</button>
      </div>
      <div class="filter-group" role="group" aria-label="Filtrar órdenes por estado">
        <span class="filter-label">Estado</span>
        <button class="toggle-btn active" data-orders-status="all" aria-pressed="true" type="button">Todos</button>
        <button class="toggle-btn" data-orders-status="pending" aria-pressed="false" type="button">Pendientes</button>
        <button class="toggle-btn" data-orders-status="ready_to_ship" aria-pressed="false" type="button">Listos para envío</button>
        <button class="toggle-btn" data-orders-status="shipped" aria-pressed="false" type="button">Enviados</button>
        <button class="toggle-btn" data-orders-status="delivered" aria-pressed="false" type="button">Entregados</button>
        <button class="toggle-btn" data-orders-status="canceled" aria-pressed="false" type="button">Cancelados</button>
      </div>
    </div>
    <div id="orders-warning" class="orders-warning" role="status" hidden></div>
    <div id="orders-summary" class="orders-summary" aria-live="polite">Abre esta pestaña para consultar las órdenes.</div>
    <div class="orders-table-wrap" tabindex="0" role="region" aria-label="Listado de órdenes; desplazamiento horizontal disponible">
      <table class="orders-table"><thead><tr><th scope="col">Orden</th><th scope="col">Tienda</th><th scope="col">Fecha</th><th scope="col">Estado</th><th scope="col">Ítems</th><th scope="col">Total</th><th scope="col">Tipo de envío</th><th scope="col">Despacho prometido</th><th scope="col">Detalle</th></tr></thead><tbody id="orders-body"></tbody></table>
    </div>
  </section>
</div>
<div id="orders-modal" class="modal-overlay" role="dialog" aria-modal="true" aria-hidden="true" aria-labelledby="orders-detail-title">
  <div class="modal orders-modal">
    <div class="orders-heading"><h2 id="orders-detail-title">Detalle de orden</h2><button id="orders-close" class="btn-close-console" type="button" aria-label="Cerrar detalle">✕</button></div>
    <div id="orders-detail-summary"></div>
    <h3>Productos de la orden</h3>
    <div id="orders-items" aria-live="polite"></div>
  </div>
</div>
