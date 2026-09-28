/* One browser session, one queue. No POST retry and no persistence/resume. */
((root) => {
  'use strict';
  const STORES = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
  const POLL_MS = 5000;
  const TIMEOUT_MS = 10 * 60 * 1000;
  const REQUEST_MS = 90000;
  const validId = id => typeof id === 'string' && id.length <= 64 && /^[a-f0-9]{8}(?:-[a-f0-9]{4,12}){2,4}$/i.test(id);
  const successful = feed => feed?.status === 'Finished' && feed.failed_records === 0
    && Array.isArray(feed.errors) && feed.errors.length === 0
    && feed.has_errors === false && feed.finished_without_errors === true;

  function create({ submit, submitImage, feedStatus, onChange = () => {}, now = () => performance.now(),
    sleep = ms => new Promise(resolve => setTimeout(resolve, ms)),
    pollMs = POLL_MS, timeoutMs = TIMEOUT_MS, requestMs = REQUEST_MS }) {
    let active = false;
    return {
      async run(plan) {
        if (active) throw new Error('Ya existe una cola activa.');
        const targets = STORES.filter(store => plan.stores?.[store]?.status === 'pending');
        if (plan.operation !== 'queue_prepared' || JSON.stringify(plan.queue) !== JSON.stringify(targets)) throw new Error('Cola no verificable.');
        active = true;
        const results = Object.fromEntries(STORES.map(store => [store, { ...plan.stores[store], phases: Object.fromEntries(Object.entries(plan.stores[store].phases || { ProductCreate: plan.stores[store].status }).map(([phase, status]) => [phase, { status }])) }]));
        const deadline = now() + timeoutMs;
        let current = null;
        let currentStore = null;
        const emit = () => {
          if (currentStore && current) {
            currentStore.status = current.status;
            for (const key of ['request_id','feed','error','diagnostic_code','http_status','message']) {
              if (current[key] !== undefined) currentStore[key] = current[key];
              else delete currentStore[key];
            }
          }
          onChange(results);
        };
        const bounded = async fn => {
          const remaining = deadline - now();
          if (remaining <= 0) throw Object.assign(new Error('Tiempo límite de la cola alcanzado. Revisión manual requerida.'), { diagnostic_code: 'queue_timeout' });
          const controller = new AbortController();
          let timer;
          try {
            return await Promise.race([
              fn(controller.signal),
              new Promise((_, reject) => { timer = setTimeout(() => {
                controller.abort();
                reject(Object.assign(new Error('Tiempo límite de consulta o envío. Revisión manual requerida.'), { diagnostic_code: 'request_timeout' }));
              }, Math.min(remaining, requestMs)); })
            ]);
          } finally { clearTimeout(timer); }
        };
        try {
          emit();
          for (const store of targets) {
            currentStore = results[store];
            for (const phase of ['ProductCreate', 'Image']) {
            current = currentStore.phases[phase];
            if (!current || current.status === 'skipped') continue;
            if (current.status !== 'pending') throw new Error('Fase no autorizada en la cola.');
            if (now() >= deadline) throw Object.assign(new Error('Tiempo límite global alcanzado.'), { diagnostic_code: 'queue_timeout' });
            current.status = 'submitting';
            current.message = 'Enviando una sola solicitud; no se reintentará automáticamente.';
            emit();
            const receipt = await bounded(signal => phase === 'ProductCreate' ? submit(store, signal) : submitImage(store, signal, currentStore.phases.ProductCreate?.request_id));
            if (phase === 'Image' && receipt?.success && receipt.store === store && receipt.request_action === 'Image' && receipt.status === 'skipped') {
              current.status = 'skipped'; current.verified_complete = true; current.message = receipt.message; emit(); continue;
            }
            if (!receipt?.success || receipt.store !== store || receipt.request_action !== phase || !validId(receipt.request_id)) {
              throw Object.assign(new Error('Respuesta sin RequestId verificable. Revisa Seller Center antes de reintentar.'), { diagnostic_code: 'invalid_success_response' });
            }
            current.request_id = receipt.request_id;
            current.message = 'Feed recibido por Falabella. Esperando resultado final.';
            emit();
            while (true) {
              const feed = await bounded(signal => feedStatus(store, current.request_id, signal, phase));
              if (!feed?.success || feed.store !== store || feed.feed_id !== current.request_id || feed.action !== phase) throw new Error('FeedStatus no verificable para esta tienda, fase y RequestId.');
              current.feed = feed;
              if (successful(feed)) {
                current.status = 'finished_success';
                current.message = 'Feed terminado sin errores reportados.';
                emit();
                break;
              }
              if (['Finished', 'Canceled', 'Error'].includes(feed.status) || feed.has_errors || (feed.errors || []).length) {
                current.status = 'finished_error';
                current.message = 'La cola se detuvo: el feed no terminó con éxito verificable.';
                emit();
                throw new Error('Revisa los errores de la tienda antes de una nueva carga.');
              }
              if (!['Queued', 'Processing'].includes(feed.status)) throw Object.assign(new Error('Estado desconocido. Cola detenida para revisión manual.'), { diagnostic_code: 'unknown_feed_status' });
              current.status = feed.status === 'Queued' ? 'queued' : 'processing';
              emit();
              const remaining = deadline - now();
              if (remaining <= 0) throw Object.assign(new Error('Tiempo límite global alcanzado.'), { diagnostic_code: 'queue_timeout' });
              await sleep(Math.min(pollMs, remaining));
            }
            }
            currentStore.status = 'finished_success';
            current = null;
            onChange(results);
          }
          return { completed: true, stores: results };
        } catch (error) {
          if (current && !['pending', 'finished_error', 'finished_success'].includes(current.status)) {
            current.status = 'submission_unknown';
            current.error = current.request_id
              ? 'RequestId recibido, pero el resultado final no se pudo confirmar. Revisa FeedStatus; la cola no continuará automáticamente.'
              : 'No se pudo confirmar si Falabella recibió esta solicitud. Revisa Seller Center / historial antes de reintentar.';
          }
          if (current) {
            current.diagnostic_code = error.diagnostic_code || 'feed_or_submission_error';
            current.message = error.message;
            if (Number.isInteger(error.http_status)) current.http_status = error.http_status;
          }
          for (const result of Object.values(results)) {
            if (result.status === 'pending') {
              result.status = 'skipped';
              result.message = 'No enviada por seguridad: la cola se detuvo.';
            }
            for (const value of Object.values(result.phases)) if (value.status === 'pending') {
              value.status = 'skipped'; value.message = 'No enviada por seguridad: la cola se detuvo.';
            }
          }
          emit();
          return { completed: false, stores: results };
        } finally { active = false; }
      }
    };
  }
  const api = { create, successful, POLL_MS, TIMEOUT_MS, REQUEST_MS };
  if (typeof module !== 'undefined' && module.exports) module.exports = api;
  else { root.Falabella = root.Falabella || {}; root.Falabella.PublicationQueue = api; }
})(globalThis);
