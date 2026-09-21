  <!-- ── Barra de Progreso Global ────────────────────────────────── -->
  <div id="progress-bar-wrap" class="progress-bar-wrap" role="progressbar" aria-label="Progreso de sincronización">
    <div id="progress-bar-fill" class="progress-bar-fill"></div>
  </div>

  <!-- ================================================================
       TOOLBAR
       ================================================================ -->
  <header class="toolbar" role="banner">

    <!-- Logo + Título -->
    <div class="toolbar-brand">
      <div class="brand-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24">
          <path d="M3 3h18v4H3zM3 11h12v2H3zM3 17h8v2H3z"/>
        </svg>
      </div>
      <div>
        <h1>Catálogo Unificado</h1>
        <span>Falabella Seller Center · 3 Tiendas</span>
      </div>
    </div>

    <!-- Estado de sincronización -->
    <div class="status-bar" role="status" aria-live="polite">
      <span id="status-dot" class="status-dot" aria-hidden="true"></span>
      <span id="status-text" class="status-text">Iniciando…</span>
    </div>

    <!-- Acciones -->
    <div class="toolbar-actions">

      <!-- Botón Sincronizar -->
      <button
        id="btn-sync"
        class="btn btn-primary"
        type="button"
        aria-label="Sincronizar catálogo de las 3 tiendas"
        title="Descarga y actualiza el catálogo completo de CrazyFamily, OfertasImperdibles y Abizi"
      >
        <!-- Ícono Refresh -->
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9
               m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
        </svg>
        <span class="spinner" aria-hidden="true"></span>
        <span class="btn-label">Sincronizar Catálogo</span>
      </button>

      <!-- Botón Limpiar -->
      <button
        id="btn-clean"
        class="btn btn-danger"
        type="button"
        aria-label="Limpiar la base de datos de productos"
        title="Elimina todos los productos e inventarios de la base de datos"
      >
        <!-- Ícono Trash -->
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none"
             stroke="currentColor" stroke-width="2.5" aria-hidden="true">
          <path stroke-linecap="round" stroke-linejoin="round"
            d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
        </svg>
        <span class="btn-label">Limpiar BD</span>
      </button>

    </div><!-- /.toolbar-actions -->
  </header><!-- /.toolbar -->
