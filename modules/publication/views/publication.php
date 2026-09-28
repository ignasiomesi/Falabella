<div
  id="view-publication"
  class="tab-view"
  role="tabpanel"
  aria-labelledby="tab-btn-publication"
  style="display:none"
>
  <section class="bulk-card publication-card">
    <h2 class="bulk-card-title">Publicación Masiva</h2>

    <p class="bulk-card-desc">
      Descarga y completa tu plantilla desde Falabella Seller Center y súbela aquí.
    </p>

    <p class="publication-notice">
      <strong>
        Validar y preparar solo generan una vista previa.
        El envío real requiere una confirmación independiente.
      </strong>
    </p>

    <form id="publication-form">
      <label
        id="publication-dropzone"
        class="publication-dropzone"
        for="publication-file"
      >
        <strong>Selecciona tu plantilla o arrástrala aquí</strong>

        <span>
          XLSX Express / Full o CSV compatible · Hasta 2000 filas y 10 MB
          (sujeto al límite del servidor)
        </span>

        <input
          id="publication-file"
          type="file"
          accept=".xlsx,.csv"
        />
      </label>

      <p id="publication-filename" aria-live="polite">
        Ningún archivo seleccionado
      </p>

      <button
        id="publication-validate"
        type="submit"
        class="btn btn-primary"
      >
        Validar plantilla
      </button>
    </form>

    <div
      id="publication-loading"
      hidden
      role="status"
    >
      <progress aria-label="Validando plantilla"></progress>
      Leyendo plantilla y consultando Falabella…
    </div>

    <p
      id="publication-error"
      role="alert"
      class="publication-error"
    ></p>
  </section>

  <section
    id="publication-results"
    hidden
    aria-label="Previsualización de productos"
  >
    <p id="publication-source"></p>

    <div
      id="publication-summary"
      class="stats-row"
      aria-live="polite"
    ></div>

    <p>
      “Válido” significa sin errores detectados en esta prevalidación.
      Revisa también las advertencias y comprobaciones pendientes.
    </p>

    <button
      id="publication-prepare"
      class="btn btn-primary"
      type="button"
      hidden
    >
      Preparar publicación
    </button>

    <div class="publication-table-wrap">
      <table class="publication-table">
        <thead>
          <tr>
            <th>Fila</th>
            <th>SKU</th>
            <th>Producto</th>
            <th>Categoría</th>
            <th>Validación</th>
            <th>Errores / advertencias y tiendas</th>
          </tr>
        </thead>

        <tbody id="publication-rows"></tbody>
      </table>
    </div>
  </section>

  <section id="publication-prepared" hidden aria-label="Preparación de publicación">
    <form id="publication-all-form" class="publication-preparation-card">
      <h3>Publicar en tiendas disponibles</h3>
      <div id="publication-all-summary" class="publication-overview" aria-live="polite"></div>
      <div id="publication-all-stores" class="publication-grid"></div>
      <details class="publication-process" open>
        <summary>Cómo funciona la publicación</summary>
        <p>Producto → Finished sin errores → Imágenes → Finished sin errores.</p>
        <p>Si el producto ya existe, ProductCreate no se repite. La siguiente tienda comienza después de terminar la actual. Image reemplaza las imágenes cuando corresponde y requiere autorización si no se confirma su equivalencia.</p>
        <p>Ante error o incertidumbre, la cola se detiene. No hay retries automáticos. Consultas cada 5 segundos, hasta 10 minutos por cola; la preparación tiene un límite separado de 10 minutos.</p>
        <p>Mantén esta pantalla abierta. Cerrar o recargar no cancela feeds ya recibidos por Falabella y la cola no se reanuda automáticamente.</p>
      </details>
      <label id="publication-replace-label" class="publication-consent" hidden><input id="publication-replace-images" type="checkbox"> He revisado las imágenes actuales y autorizo reemplazarlas por las del Excel cuando no pueda confirmarse su equivalencia. Esta autorización no omite errores de consulta ni productos no comprobados.</label>
      <p class="publication-notice">Esta acción enviará productos e imágenes reales a Falabella Seller Center mediante solicitudes independientes por tienda.</p>
      <label class="publication-consent"><input id="publication-all-confirm" type="checkbox" required> Confirmo la publicación en todas las tiendas disponibles.</label>
      <button id="publication-publish-all" type="submit" class="btn btn-primary" disabled>Publicar en 0 tiendas</button>
    </form>
    <details id="publication-technical" class="publication-preparation-card">
      <summary>Detalles técnicos</summary>
      <p>Vista previa técnica: preparar el XML no envía productos a Falabella.</p>
      <p id="publication-prepared-summary" aria-live="polite"></p>
      <div id="publication-readiness"></div>
      <div id="publication-prepared-products"></div>
      <details id="publication-xml-panel"><summary>Ver XML ProductCreate</summary>
        <label for="publication-xml-store">Tienda</label><select id="publication-xml-store"></select>
        <pre id="publication-xml"></pre>
      </details>
      <details><summary>Ver XML Image</summary><pre id="publication-image-xml"></pre></details>
      <p>Se valida la estructura de las URLs, no su descarga ni contenido. Falabella exige PNG/JPG y resolución entre 500×500 y 2000×2000; su accesibilidad y aceptación quedan pendientes de comprobación.</p>
    </details>
  </section>
  <dialog id="publication-confirm-dialog" aria-labelledby="publication-confirm-title" aria-describedby="publication-confirm-warning">
    <h3 id="publication-confirm-title">Confirmar publicación</h3>
    <p id="publication-confirm-summary"></p>
    <ol id="publication-confirm-stores"></ol>
    <p>Flujo por tienda: Producto → Finished sin errores → Imágenes → Finished sin errores.</p>
    <p>Si el producto ya existe, ProductCreate no se repite.</p>
    <p id="publication-confirm-replacement" class="publication-warning" hidden>Has autorizado reemplazar las imágenes existentes no equivalentes o no verificables por las del Excel.</p>
    <p id="publication-confirm-warning">Ante cualquier error o incertidumbre, la cola se detendrá. No habrá reintentos automáticos.</p>
    <div class="publication-modal-actions">
      <button id="publication-confirm-cancel" type="button" class="btn" autofocus>Cancelar</button>
      <button id="publication-confirm-send" type="button" class="btn btn-primary">Confirmar y publicar</button>
    </div>
  </dialog>
  <section id="publication-all-results" class="publication-preparation-card" hidden>
    <h3>Resultados por tienda</h3>
    <p id="publication-all-receipt" role="status"></p>
    <div id="publication-all-cards"></div>
    <button id="publication-all-refresh" type="button" class="btn btn-primary" disabled>Actualizar estados</button>
  </section>

  <section
    class="publication-preparation-card"
    aria-label="Seguimiento de ProductCreate"
  >
    <h3>Consultar FeedStatus</h3>

    <p
      id="publication-receipt"
      role="status"
    ></p>

    <form id="publication-feed-form">
      <label for="publication-feed-store">
        Tienda
      </label>

      <select id="publication-feed-store">
        <option value="CrazyFamily">CrazyFamily</option>
        <option value="OfertasImperdibles">OfertasImperdibles</option>
        <option value="Abizi">Abizi</option>
      </select>

      <label for="publication-feed-id">
        RequestId / FeedID
      </label>

      <input
        id="publication-feed-id"
        type="text"
        required
        maxlength="64"
      >

      <button
        id="publication-feed-refresh"
        type="submit"
        class="btn btn-primary"
      >
        Consultar / actualizar FeedStatus
      </button>
    </form>

    <p
      id="publication-feed-result"
      role="status"
    ></p>

    <ul
      id="publication-feed-errors"
      class="publication-error"
    ></ul>
  </section>
</div>
