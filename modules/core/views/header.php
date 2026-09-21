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

      <!-- Botón Sincronizar con Opciones (Rápida / Completa) -->
      <div class="btn-group-sync" style="display:inline-flex;position:relative;align-items:stretch;">
        <button
          id="btn-sync"
          class="btn btn-primary"
          type="button"
          aria-label="Sincronizar novedades del catálogo"
          title="Sincronización Rápida: descarga novedades y cambios recientes en segundos"
          style="border-top-right-radius:0;border-bottom-right-radius:0;padding-right:10px;"
        >
          <!-- Ícono Refresh -->
          <svg width="15" height="15" viewBox="0 0 24 24" fill="none"
               stroke="currentColor" stroke-width="2.5" aria-hidden="true">
            <path stroke-linecap="round" stroke-linejoin="round"
              d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9
                 m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
          </svg>
          <span class="spinner" aria-hidden="true"></span>
          <span class="btn-label">Sincronizar</span>
        </button>

        <button
          id="btn-sync-toggle"
          class="btn btn-primary"
          type="button"
          aria-label="Opciones de sincronización"
          title="Opciones de sincronización"
          style="border-top-left-radius:0;border-bottom-left-radius:0;border-left:1px solid rgba(255,255,255,0.25);padding:0 8px;display:inline-flex;align-items:center;justify-content:center;"
        >
          <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5">
            <path stroke-linecap="round" stroke-linejoin="round" d="M19 9l-7 7-7-7"/>
          </svg>
        </button>

        <!-- Menú desplegable de opciones -->
        <div id="sync-menu" style="display:none;position:absolute;top:calc(100% + 6px);right:0;background:#1e293b;border:1px solid #334155;border-radius:8px;box-shadow:0 12px 30px rgba(0,0,0,0.5);z-index:9999;min-width:280px;overflow:hidden;">
          <button type="button" id="btn-sync-quick-opt" style="display:flex;align-items:flex-start;gap:10px;width:100%;padding:10px 14px;background:none;border:none;color:#f8fafc;cursor:pointer;text-align:left;transition:background 0.15s ease;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#38bdf8" stroke-width="2" style="margin-top:2px;flex-shrink:0;">
              <polygon points="13 2 3 14 12 14 11 22 21 10 12 10 13 2"/>
            </svg>
            <div>
              <div style="font-weight:600;font-size:13px;color:#f8fafc;">Sincronización Rápida (Recomendada)</div>
              <div style="font-size:11px;color:#94a3b8;line-height:1.3;margin-top:2px;">Detecta solo productos nuevos o modificados (~2s)</div>
            </div>
          </button>
          <div style="height:1px;background:#334155;margin:0;"></div>
          <button type="button" id="btn-sync-full-opt" style="display:flex;align-items:flex-start;gap:10px;width:100%;padding:10px 14px;background:none;border:none;color:#f8fafc;cursor:pointer;text-align:left;transition:background 0.15s ease;">
            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="#f59e0b" stroke-width="2" style="margin-top:2px;flex-shrink:0;">
              <path stroke-linecap="round" stroke-linejoin="round" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
            </svg>
            <div>
              <div style="font-weight:600;font-size:13px;color:#f8fafc;">Sincronización Completa</div>
              <div style="font-size:11px;color:#94a3b8;line-height:1.3;margin-top:2px;">Fuerza la descarga de los ~23.000 productos (~2-3 min)</div>
            </div>
          </button>
        </div>
      </div>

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
