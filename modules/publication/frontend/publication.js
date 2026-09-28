window.Falabella = window.Falabella || {};

Falabella.Publication = (() => {
  'use strict';

  function init() {
    const $ = id => document.getElementById(id);

    const form = $('publication-form');

    if (!form || form.dataset.publicationInitialized === 'true') {
      return;
    }

    form.dataset.publicationInitialized = 'true';

    const input = $('publication-file');
    const drop = $('publication-dropzone');
    const error = $('publication-error');
    const button = $('publication-validate');
    const prepareButton = $('publication-prepare');

    const STORE_NAMES = [
      'CrazyFamily',
      'OfertasImperdibles',
      'Abizi'
    ];

    let validatedFile = null;
    let preparedXml = {};
    let file = null;
    let busy = false;
    let prepared = null;
    let sendAttempted = false;
    let allResults = {};
    let refreshingAll = false;

    const element = (tag, text, className) => {
      const node = document.createElement(tag);

      if (text !== undefined) {
        node.textContent = text;
      }

      if (className) {
        node.className = className;
      }

      return node;
    };

    // =========================================================
    // TIENDAS DISPONIBLES PARA PUBLICACIÓN REAL
    // =========================================================

    function publicationReadiness() {
      return ($('publication-replace-images').checked ? prepared?.replacement_readiness : prepared?.publication_readiness) || prepared?.store_readiness || {};
    }

    function liveSummary() {
      const replacementNeeded = STORE_NAMES.some(store => prepared?.publication_readiness?.[store]?.status !== 'ready' && prepared?.replacement_readiness?.[store]?.status === 'ready');
      $('publication-replace-label').hidden = !replacementNeeded;
      if (!replacementNeeded) $('publication-replace-images').checked = false;
      const readiness = publicationReadiness();
      const targets = STORE_NAMES.filter(store => readiness[store]?.status === 'ready');
      $('publication-replace-images').disabled = busy || !replacementNeeded;
      $('publication-all-confirm').disabled = busy;
      $('publication-all-summary').replaceChildren(...(prepared ? [
        ['Productos', prepared.products_count], ['Categorías', (prepared.categories || []).join(', ')],
        ['Imágenes', imageCount()], ['Tiendas participantes', targets.length]
      ].map(([label, value]) => { const card = element('div', undefined, 'publication-metric'); card.append(element('span', label), element('strong', String(value))); return card; }) : []));
      $('publication-all-stores').replaceChildren(...STORE_NAMES.map(store => {
        const state = readiness[store];
        const phases = state?.phases;
        const card = element('article', undefined, 'publication-store-card');
        card.dataset.store = store;
        const willSend = targets.includes(store);
        card.append(element('h4', store), element('strong', willSend ? 'Se publicará' : state?.status === 'complete' ? 'No se enviará: imágenes equivalentes presentes' : 'Bloqueada', willSend ? 'publication-valid' : 'publication-warning'));
        card.append(element('p', `Producto: ${phases?.ProductCreate === 'skipped' ? 'Existente / no enviar' : phases?.ProductCreate === 'pending' || (!phases && willSend) ? 'Listo para crear' : 'Bloqueado'}`));
        card.append(element('p', `Imágenes: ${phases?.Image === 'pending' ? 'Listas para enviar' : phases?.Image === 'skipped' ? 'Completas / no requerido' : prepared?.replacement_readiness?.[store]?.status === 'ready' ? 'Requieren autorización de reemplazo' : 'Bloqueadas o sin preparación'}`));
        if (!willSend) (state?.reasons || []).forEach(reason => card.append(element('p', reason, 'publication-warning')));
        return card;
      }));
      $('publication-publish-all').textContent = `Publicar en ${targets.length} ${targets.length === 1 ? 'tienda' : 'tiendas'}`;
      $('publication-publish-all').disabled = busy || sendAttempted || !prepared || !targets.length || !$('publication-all-confirm').checked;

    }

    function imageCount() { return (prepared?.products || []).reduce((n, p) => n + Object.keys(p.images || {}).length, 0); }

    function confirmPublication(targets, replaceImages) {
      const dialog = $('publication-confirm-dialog');
      $('publication-confirm-summary').textContent = `Se procesarán ${prepared.products_count} productos y ${imageCount()} imágenes por tienda. Orden de ejecución:`;
      $('publication-confirm-stores').replaceChildren(...targets.map(store => element('li', store)));
      $('publication-confirm-replacement').hidden = !replaceImages;
      dialog.returnValue = '';
      return new Promise(resolve => {
        dialog.addEventListener('close', () => resolve(dialog.returnValue === 'publish'), { once: true });
        dialog.showModal();
        $('publication-confirm-cancel').focus();
      });
    }
    $('publication-confirm-cancel').addEventListener('click', () => $('publication-confirm-dialog').close('cancel'));
    $('publication-confirm-send').addEventListener('click', () => $('publication-confirm-dialog').close('publish'));

    // =========================================================
    // ARCHIVO
    // =========================================================

    function select(candidate) {
      if (busy) {
        return;
      }

      file = candidate || null;
      prepared = null;
      sendAttempted = false;

      $('publication-all-confirm').checked = false;
      $('publication-replace-images').checked = false;

      liveSummary();

      validatedFile = null;

      prepareButton.hidden = true;
      $('publication-prepared').hidden = true;

      error.textContent = '';

      $('publication-results').hidden = true;

      $('publication-filename').textContent =
        file
          ? file.name
          : 'Ningún archivo seleccionado';

      if (
        file &&
        (
          !/\.(xlsx|csv)$/i.test(file.name) ||
          file.size > 10 * 1024 * 1024
        )
      ) {
        error.textContent =
          'Selecciona un XLSX o CSV de hasta 10 MB. XLS no está soportado.';

        file = null;
      }
    }

    input.addEventListener(
      'change',
      () => select(input.files[0])
    );

    ['dragenter', 'dragover'].forEach(event => {
      drop.addEventListener(event, e => {
        e.preventDefault();

        if (!busy) {
          drop.classList.add('dragging');
        }
      });
    });

    ['dragleave', 'drop'].forEach(event => {
      drop.addEventListener(event, e => {
        e.preventDefault();
        drop.classList.remove('dragging');
      });
    });

    drop.addEventListener('drop', e => {
      if (!busy) {
        input.value = '';
        select(e.dataTransfer.files[0]);
      }
    });

    // =========================================================
    // PREVIEW
    // =========================================================

    function render(data) {
      $('publication-source').textContent =
        `${data.filename} · ` +
        `Hoja: ${data.detected_sheet} · ` +
        `Encabezados: fila ${data.header_row} · ` +
        `Atributos consultados con ${
          data.metadata_store || 'cuenta no disponible'
        }`;

      const summary = $('publication-summary');

      summary.replaceChildren();

      [
        ['Productos detectados', data.total_rows],
        ['Válidos', data.valid_rows],
        ['Con errores', data.invalid_rows],
        [
          'Categorías detectadas',
          data.detected_categories.join(', ') || '—'
        ]
      ].forEach(([label, value]) => {
        const card = element(
          'div',
          undefined,
          'stat-card'
        );

        card.append(
          element(
            'div',
            String(value),
            'stat-value'
          ),
          element(
            'div',
            label,
            'stat-label'
          )
        );

        summary.append(card);
      });

      const fragment = document.createDocumentFragment();

      data.rows.forEach(row => {
        const tr = element('tr');

        [
          row.row_number,
          row.seller_sku || '—',
          row.normalized_data.base.Name || '—',
          row.category_name
            ? `${row.category_name} (${row.category})`
            : row.category || '—'
        ].forEach(value => {
          tr.append(
            element(
              'td',
              String(value)
            )
          );
        });

        tr.append(
          element(
            'td',
            row.valid
              ? 'Válido'
              : 'Con errores',
            row.valid
              ? 'publication-valid'
              : 'publication-invalid'
          )
        );

        const cell = element('td');

        const details = element('details');

        details.append(
          element(
            'summary',
            `${row.errors.length} errores · ${row.warnings.length} advertencias`
          )
        );

        const list = element('ul');

        row.errors.forEach(message => {
          list.append(
            element(
              'li',
              message,
              'publication-error'
            )
          );
        });

        row.warnings.forEach(message => {
          list.append(
            element(
              'li',
              message,
              'publication-warning'
            )
          );
        });

        details.append(list);

        const values = element('details');

        values.append(
          element(
            'summary',
            'Ver datos y columnas originales'
          ),
          element(
            'pre',
            JSON.stringify(
              row.normalized_data,
              null,
              2
            )
          )
        );

        details.append(values);

        cell.append(details);

        const labels = {
          existente: 'Existente',
          eliminado: 'Eliminado previamente',
          disponible: 'Disponible',
          no_comprobado: 'No comprobado'
        };

        Object.entries(row.store_checks).forEach(
          ([store, check]) => {
            cell.append(
              element(
                'span',
                `${store}: ${
                  labels[check.status] ||
                  'No comprobado'
                }`,
                'publication-store'
              )
            );
          }
        );

        tr.append(cell);

        fragment.append(tr);
      });

      $('publication-rows').replaceChildren(fragment);

      $('publication-results').hidden = false;

      validatedFile =
        data.invalid_rows === 0 &&
        data.total_rows > 0
          ? file
          : null;

      prepareButton.hidden = !validatedFile;
    }

    form.addEventListener('submit', async e => {
      e.preventDefault();

      if (busy) {
        return;
      }

      if (!file) {
        error.textContent =
          'Selecciona una plantilla XLSX o CSV.';

        return;
      }

      busy = true;

      button.disabled = true;
      input.disabled = true;

      validatedFile = null;

      prepareButton.hidden = true;

      $('publication-prepared').hidden = true;

      prepared = null;

      liveSummary();

      form.setAttribute(
        'aria-busy',
        'true'
      );

      error.textContent = '';

      $('publication-results').hidden = true;
      $('publication-loading').hidden = false;

      try {
        const body = new FormData();

        body.append(
          'file',
          file
        );

        const response = await fetch(
          '/api/publication_preview.php',
          {
            method: 'POST',
            body
          }
        );

        let data;

        try {
          data = await response.json();
        } catch (_) {
          throw new Error(
            'El servidor no devolvió una previsualización válida. Revisa el límite de carga o vuelve a intentar.'
          );
        }

        if (
          !response.ok ||
          !data.success
        ) {
          throw new Error(
            data.error ||
            'No se pudo validar la plantilla.'
          );
        }

        render(data);
      } catch (failure) {
        error.textContent =
          failure.message;
      } finally {
        busy = false;

        button.disabled = false;
        input.disabled = false;

        form.removeAttribute(
          'aria-busy'
        );

        $('publication-loading').hidden =
          true;
      }
    });

    // =========================================================
    // XML POR TIENDA
    // =========================================================

    $('publication-xml-store').addEventListener(
      'change',
      () => {
        $('publication-xml').textContent =
          preparedXml[
            $('publication-xml-store').value
          ] || '';
      }
    );

    // =========================================================
    // PREPARE
    // =========================================================

    prepareButton.addEventListener(
      'click',
      async () => {
        if (
          busy ||
          !file ||
          file !== validatedFile
        ) {
          return;
        }

        busy = true;

        button.disabled = true;
        prepareButton.disabled = true;
        input.disabled = true;

        error.textContent = '';

        $('publication-loading').hidden =
          false;

        $('publication-prepared').hidden =
          true;

        try {
          const body = new FormData();

          body.append(
            'file',
            file
          );

          const response = await fetch(
            '/api/publication_prepare.php',
            {
              method: 'POST',
              body
            }
          );

          let data;

          try {
            data = await response.json();
          } catch (_) {
            throw new Error(
              'El servidor no devolvió una preparación válida.'
            );
          }

          if (
            !response.ok ||
            !data.success
          ) {
            throw new Error(
              data.error ||
              'No se pudo preparar XML.'
            );
          }

          prepared = data;
          $('publication-replace-images').checked = false;
          $('publication-all-confirm').checked = false;


          // -----------------------------------------
          // TIENDAS READY
          // -----------------------------------------



          $('publication-prepared-summary').textContent =
            `${data.products_count} productos preparados · ` +
            `Status: ${data.integration_status} ` +
            '(agregado por la integración, no leído del Excel)';

          // -----------------------------------------
          // READINESS
          // -----------------------------------------

          const stores =
            $('publication-readiness');

          stores.replaceChildren();

          Object.entries(
            data.store_readiness
          ).forEach(
            ([store, readiness]) => {
              const block = element(
                'div',
                undefined,
                'publication-preparation-card'
              );

              block.append(
                element(
                  'strong',
                  `${store}: ${readiness.status} · ` +
                  `${readiness.existing_sku_count} SKU existentes · ` +
                  `${readiness.deleted_sku_count || 0} con historial eliminado · ` +
                  `OperatorCode: ${
                    readiness.operator_code ||
                    'sin configuración'
                  }`
                )
              );

              (
                readiness.reasons || []
              ).forEach(reason => {
                block.append(
                  element(
                    'p',
                    reason,
                    'publication-warning'
                  )
                );
              });

              if (
                readiness.existing_skus?.length
              ) {
                block.append(
                  element(
                    'p',
                    readiness.existing_skus.join(
                      ', '
                    )
                  )
                );
              }

              if (
                readiness.deleted_skus?.length
              ) {
                block.append(
                  element(
                    'p',
                    readiness.deleted_skus.join(
                      ', '
                    )
                  )
                );
              }

              stores.append(block);
            }
          );

          // -----------------------------------------
          // PRODUCTOS
          // -----------------------------------------

          const products =
            $('publication-prepared-products');

          products.replaceChildren();

          data.products.forEach(product => {
            const detail = element(
              'details',
              undefined,
              'publication-preparation-card'
            );

            detail.append(
              element(
                'summary',
                `${product.SellerSku} · ` +
                `ParentSku: ${
                  product.ParentSku_original ||
                  '(vacío)'
                } → ${
                  product.ParentSku ||
                  '(omitido: producto sin grupo)'
                } · ` +
                `${
                  Object.keys(
                    product.images || {}
                  ).length
                } imágenes separadas`
              )
            );

            detail.append(
              element(
                'pre',
                JSON.stringify(
                  product,
                  null,
                  2
                )
              )
            );

            products.append(detail);
          });

          // -----------------------------------------
          // XML
          // -----------------------------------------

          preparedXml =
            data.xml_by_store || {};

          const xmlSelect =
            $('publication-xml-store');

          xmlSelect.replaceChildren();

          Object.keys(
            preparedXml
          ).forEach(store => {
            const option = element(
              'option',
              store
            );

            option.value = store;

            xmlSelect.append(option);
          });

          $('publication-xml').textContent =
            preparedXml[
              xmlSelect.value
            ] ||
            'No hay XML: revisa los bloqueos de configuración.';
          $('publication-image-xml').textContent = data.image_preview?.xml || data.image_preview?.error || 'Sin XML Image preparado.';

          $('publication-prepared').hidden =
            false;
        } catch (failure) {
          error.textContent =
            failure.message;
        } finally {
          busy = false;

          button.disabled = false;
          prepareButton.disabled = false;
          input.disabled = false;

          $('publication-loading').hidden =
            true;

          liveSummary();
        }
      }
    );

    // =========================================================
    // SELECT TIENDA
    // =========================================================

    function renderAllResults() {
      $('publication-all-results').hidden = false;
      $('publication-all-cards').replaceChildren(...STORE_NAMES.filter(store => allResults[store]).map(store => {
        const result = allResults[store];
        const card = element('article', undefined, 'publication-preparation-card');
        card.dataset.store = store;
        const labels = { pending: 'En espera', submitting: 'Enviando / esperando FeedStatus', queued: 'En cola', processing: 'Procesando', finished_success: 'Completado sin errores reportados', finished_error: 'Error / resultado no exitoso', submission_unknown: 'Resultado incierto: revisión manual', skipped: 'No enviada por seguridad', blocked: 'Bloqueada' };
        card.append(element('h4', store), element('p', labels[result.status] || 'Revision necesaria'), element('small', result.status, 'publication-technical-state'));
        if (result.request_id) card.append(element('p', `RequestId: ${result.request_id}`));
        card.append(element('p', result.error || result.message || (result.reasons || []).join('; ')));
        if (result.diagnostic_code) card.append(element('p', `Diagnóstico: ${result.diagnostic_code}${result.http_status ? ' · HTTP ' + result.http_status : ''}`));
        if (result.feed) {
          const feed = result.feed;
          card.append(element('p', `${feed.status} · Total: ${feed.total_records ?? '?'} · Procesados: ${feed.processed_records ?? '?'} · Fallidos: ${feed.failed_records ?? '?'}`));
          card.append(element('p', feed.message));
          (feed.errors || []).forEach(message => card.append(element('p', message, 'publication-error')));
        }
        if (result.refresh_error) card.append(element('p', result.refresh_error, 'publication-error'));
        for (const [phase, detail] of Object.entries(result.phases || {})) {
          const block = element('section');
          block.dataset.phase = phase;
          block.append(element('h5', phase === 'Image' ? 'Imágenes' : 'Producto'), element('p', detail.status === 'skipped' && result.status !== 'skipped' ? 'No requerido' : labels[detail.status] || 'Revision necesaria'), element('small', detail.status, 'publication-technical-state'));
          if (detail.request_id) block.append(element('p', `RequestId ${phase}: ${detail.request_id}`));
          if (detail.feed) {
            block.append(element('p', detail.feed.message || ''), element('small', `${detail.feed.status} - Total: ${detail.feed.total_records ?? '?'}`, 'publication-technical-state'));
            block.append(element('p', `Procesados: ${detail.feed.processed_records ?? '?'} · Fallidos: ${detail.feed.failed_records ?? '?'}`));
            (detail.feed.errors || []).forEach(message => block.append(element('p', message, 'publication-error')));
          }
          block.append(element('p', detail.error || detail.message || ''));
          if (detail.refresh_error) block.append(element('p', detail.refresh_error, 'publication-error'));
          if (detail.diagnostic_code) block.append(element('p', `Diagnóstico: ${detail.diagnostic_code}${detail.http_status ? ' · HTTP ' + detail.http_status : ''}`));
          card.append(block);
        }
        return card;
      }));
      $('publication-all-refresh').disabled = busy || refreshingAll || !Object.values(allResults).some(result => Object.values(result.phases || { ProductCreate: result }).some(phase => phase.request_id));
    }

    $('publication-all-confirm').addEventListener('change', liveSummary);
    $('publication-replace-images').addEventListener('change', () => {
      $('publication-all-confirm').checked = false;
      liveSummary();
    });
    $('publication-all-form').addEventListener('submit', async event => {
      event.preventDefault();
      const targets = STORE_NAMES.filter(store => publicationReadiness()[store]?.status === 'ready');
      if (busy || sendAttempted || !prepared || !targets.length || !file || file !== validatedFile || !$('publication-all-confirm').checked) return;
      const replaceImages = $('publication-replace-images').checked;
      busy = true;
      liveSummary();
      button.disabled = prepareButton.disabled = input.disabled = true;
      if (!await confirmPublication(targets, replaceImages)) {
        busy = false;
        button.disabled = prepareButton.disabled = input.disabled = false;
        liveSummary();
        $('publication-publish-all').focus();
        return;
      }
      sendAttempted = true;
      liveSummary();
      button.disabled = prepareButton.disabled = input.disabled = true;
      allResults = {};
      renderAllResults();
      $('publication-all-receipt').textContent = 'Preparando cola. No cierres esta pantalla: se esperará el resultado final de cada tienda.';
      const body = new FormData();
      body.append('file', file);
      body.append('confirm', 'PUBLICAR_TODAS');
      if (replaceImages) body.append('replace_images', 'REEMPLAZAR_IMAGENES');
      let queueStarted = false;
      try {
        // This request only revalidates three accounts; it never submits a feed.
        // Keep a bounded planning budget separate from individual submission timeouts.
        const response = await fetch('/api/publication_publish_all.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1' }, body, signal: AbortSignal.timeout(600000) });
        const data = await response.json();
        if (!response.ok || !data.success || !data.stores || data.operation !== 'queue_prepared') {
          const code = `queue_response_http_${response.status}`;
          throw Object.assign(new Error('El servidor no devolvió un plan de cola válido.'), { diagnostic_code: code });
        }
        allResults = data.stores;
        // Never add a newly-ready store that was absent from the user's confirmation.
        if (!Array.isArray(data.queue) || data.queue.some(store => !targets.includes(store))) throw new Error('Las tiendas cambiaron; vuelve a preparar y confirmar.');
        const readJson = async response => {
          const result = await response.json();
          if (!response.ok || !result.success) throw Object.assign(new Error(result.message || result.error || 'Respuesta no verificable.'), { diagnostic_code: result.diagnostic_code, http_status: result.http_status });
          return result;
        };
        const queue = Falabella.PublicationQueue.create({
          submit: async (store, signal) => {
            const upload = new FormData();
            upload.append('file', file);
            upload.append('store', store);
            upload.append('confirm', 'PUBLICAR');
            return readJson(await fetch('/api/publication_publish.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1' }, body: upload, signal }));
          },
          submitImage: async (store, signal, productFeedId) => {
            const upload = new FormData();
            upload.append('file', file);
            upload.append('store', store);
            upload.append('confirm', 'PUBLICAR_IMAGENES');
            if (productFeedId) upload.append('product_feed_id', productFeedId);
            if (replaceImages) upload.append('replace_images', 'REEMPLAZAR_IMAGENES');
            return readJson(await fetch('/api/publication_image.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1' }, body: upload, signal }));
          },
          feedStatus: async (store, id, signal, phase) => readJson(await fetch('/api/publication_feed_status.php?' + new URLSearchParams({ store, feed_id: id, phase }), { signal })),
          onChange: results => {
            allResults = results;
            renderAllResults();
          }
        });
        queueStarted = true;
        const result = await queue.run(data);
        $('publication-all-receipt').textContent = result.completed
          ? (data.queue.length ? 'Cola completada: todos los feeds participantes terminaron sin errores reportados.' : 'No hay tiendas disponibles. No se envió ningún producto.')
          : 'Cola detenida. Las tiendas posteriores no fueron enviadas. Revisa los resultados antes de una nueva carga; no hay retry automático.';
      } catch (error) {
        if (!queueStarted) {
          const code = error.name === 'TimeoutError' ? 'queue_preparation_timeout' : error.diagnostic_code || 'queue_verification_failed';
          const detail = code === 'queue_preparation_timeout' ? 'La revalidación del servidor superó el tiempo de espera.' : 'No se obtuvo un plan válido; revisa la respuesta de preparación.';
          targets.forEach(store => { allResults[store] = { status: 'skipped', diagnostic_code: code, message: `No enviada: ${detail} (${code})` }; });
          $('publication-all-receipt').textContent = `No se pudo iniciar la cola. ${detail} (${code}). No se envió ProductCreate.`;
        } else {
          $('publication-all-receipt').textContent = 'Cola interrumpida. Revisa los RequestId y Seller Center antes de una nueva carga; no se repetirá ningún envío automáticamente.';
        }
      } finally {
        busy = false;
        button.disabled = prepareButton.disabled = input.disabled = false;
        renderAllResults();
        liveSummary();
      }
    });

    $('publication-all-refresh').addEventListener('click', async () => {
      if (busy || refreshingAll) return;
      refreshingAll = true;
      renderAllResults();
      try {
        for (const store of STORE_NAMES) {
          const result = allResults[store];
          if (!result) continue;
          for (const [phase, detail] of Object.entries(result.phases || { ProductCreate: result })) {
          if (!detail.request_id) continue;
          try {
            const query = new URLSearchParams({ store, feed_id: detail.request_id, phase });
            const response = await fetch('/api/publication_feed_status.php?' + query);
            const feed = await response.json();
            if (!response.ok || !feed.success || feed.action !== phase || feed.feed_id !== detail.request_id || feed.store !== store) throw new Error('Consulta no verificable');
            detail.feed = feed;
            detail.refresh_error = '';
            detail.status = Falabella.PublicationQueue.successful(feed) ? 'finished_success' : feed.has_errors || feed.status === 'Canceled' ? 'finished_error' : feed.status;
          } catch (_) {
            detail.refresh_error = 'No se pudo actualizar FeedStatus. El resultado anterior se conserva; no se reenvía ninguna fase.';
          }
          }
          // Manual GET never restarts a stopped queue or an Image phase.
          if (Object.entries(result.phases || {}).every(([phase,p]) => p.status === 'finished_success' || (p.status === 'skipped' && (phase === 'ProductCreate' || p.verified_complete)))) result.status = 'finished_success';
          renderAllResults();
        }
      } finally {
        refreshingAll = false;
        renderAllResults();
      }
    });

    $('publication-feed-form').addEventListener(
      'submit',
      async e => {
        e.preventDefault();

        const refresh =
          $('publication-feed-refresh');

        if (refresh.disabled) {
          return;
        }

        refresh.disabled = true;

        $('publication-feed-errors').replaceChildren();

        $('publication-feed-result').textContent =
          'Consultando FeedStatus…';

        try {
          const params =
            new URLSearchParams({
              store:
                $('publication-feed-store').value,

              feed_id:
                $('publication-feed-id')
                  .value
                  .trim()
            });

          const response = await fetch(
            `/api/publication_feed_status.php?${params}`
          );

          let data;

          try {
            data = await response.json();
          } catch (_) {
            throw new Error(
              'FeedStatus no devolvió una respuesta válida.'
            );
          }

          if (
            !response.ok ||
            !data.success
          ) {
            throw new Error(
              data.error ||
              'FeedStatus no verificable.'
            );
          }

          $('publication-feed-result').textContent =
            `${data.status}: ${data.message} ` +
            `Total: ${data.total_records ?? 'no informado'} · ` +
            `Procesados: ${data.processed_records ?? 'no informado'} · ` +
            `Fallidos: ${data.failed_records ?? 'no informado'}`;

          (
            data.errors || []
          ).forEach(message => {
            $('publication-feed-errors').append(
              element(
                'li',
                message
              )
            );
          });
        } catch (failure) {
          $('publication-feed-result').textContent =
            failure.message;
        } finally {
          refresh.disabled = false;
        }
      }
    );
  }

  return {
    init
  };
})();
