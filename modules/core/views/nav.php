  <!-- ── Barra de Navegación por Pestañas ────────────────────────── -->
  <nav class="main-tabs" role="tablist" aria-label="Secciones del sistema">
    <button class="tab-btn active" id="tab-btn-catalog" role="tab" aria-selected="true" aria-controls="view-catalog" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"/>
      </svg>
      <span>Catálogo Unificado</span>
    </button>

    <button class="tab-btn" id="tab-btn-stock" role="tab" aria-selected="false" aria-controls="view-stock" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
      </svg>
      <span>Carga de Stock &amp; Lady Genny</span>
      <span class="tab-badge-new" style="background:#DCFCE7; color:#166534;">Stock</span>
    </button>

    <button class="tab-btn" id="tab-btn-status" role="tab" aria-selected="false" aria-controls="view-status" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M18.364 5.636a9 9 0 11-12.728 0M12 2v10"/>
      </svg>
      <span>Activación Masiva &amp; Pruebas</span>
      <span class="tab-badge-new">Feeds &amp; Test</span>
    </button>

    <button class="tab-btn" id="tab-btn-feeds" role="tab" aria-selected="false" aria-controls="view-feeds" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2">
        <path stroke-linecap="round" stroke-linejoin="round" d="M4 7.5A2.5 2.5 0 016.5 5h11A2.5 2.5 0 0120 7.5v9A2.5 2.5 0 0117.5 19h-11A2.5 2.5 0 014 16.5v-9zm2 0h12M8 9h8M8 13h5"/>
      </svg>
      <span>Historial de envíos</span>
      <span class="tab-badge-new" style="background:#F0FDF4; color:#166534;">Feeds</span>
    </button>
    <button class="tab-btn" id="tab-btn-orders" role="tab" aria-selected="false" aria-controls="view-orders" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
        <path stroke-linecap="round" stroke-linejoin="round" d="M3 7l9-4 9 4v10l-9 4-9-4V7zm0 0l9 4 9-4M12 11v10M7.5 5l9 4"/>
      </svg>
      <span>Órdenes y pedidos</span>
    </button>
    <button class="tab-btn" id="tab-btn-publication" role="tab" aria-selected="false" aria-controls="view-publication" type="button"><span>Publicación Masiva</span></button>

    <button class="tab-btn tab-btn--admin" id="tab-btn-precios" role="tab" aria-selected="false" aria-controls="view-precios" type="button">
      <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true">
        <circle cx="12" cy="12" r="10"/>
        <path stroke-linecap="round" stroke-linejoin="round" d="M12 6v2m0 8v2M9.5 9.5A2.5 2.5 0 0112 7c1.38 0 2.5.89 2.5 2s-1.12 2-2.5 2-2.5.89-2.5 2 1.12 2 2.5 2a2.5 2.5 0 002.5-2.5"/>
      </svg>
      <span>Precios</span>
      <span class="tab-badge-new" style="background:#FEF3C7; color:#92400E;">Admin</span>
    </button>
  </nav>
