const assert = require('node:assert/strict');
const Queue = require('../modules/publication/frontend/publication-queue.js');
const stores = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
const ids = Object.fromEntries(stores.map((s, i) => [s, `${i + 1}`.repeat(8) + '-1234-1234-1234-123456789abc']));
let checks = 0;
const check = (ok, label) => { assert(ok, label); checks++; };
const plan = (targets = stores) => ({ operation: 'queue_prepared', queue: targets, stores: Object.fromEntries(stores.map(s => [s, { status: targets.includes(s) ? 'pending' : 'blocked' }])) });
const receipt = store => ({ success: true, store, request_id: ids[store], request_action: 'ProductCreate' });
const feed = (store, status = 'Finished', extra = {}) => ({ success: true, store, feed_id: ids[store], action: 'ProductCreate', status, total_records: 7, processed_records: 7, failed_records: 0, errors: [], has_errors: false, finished_without_errors: status === 'Finished', ...extra });
async function scenario({ targets = stores, failure = null, statuses = ['Queued', 'Processing', 'Finished'] } = {}) {
  const posts = [], events = [], snapshots = [], polls = {};
  let time = 0;
  const engine = Queue.create({
    now: () => time,
    sleep: async ms => { check(ms === 5000, 'Polling moderado de 5s'); time += ms; },
    onChange: results => snapshots.push(JSON.parse(JSON.stringify(results))),
    submit: async store => {
      const previous = targets[targets.indexOf(store) - 1];
      if (previous) check(events.includes(`finished:${previous}`), 'No avanza antes de Finished exitoso');
      posts.push(store); events.push('post:' + store);
      if (failure?.store === store && failure.submit) throw Object.assign(new Error('Diagnóstico simulado'), { diagnostic_code: failure.submit });
      if (failure?.store === store && failure.receipt) return failure.receipt;
      return receipt(store);
    },
    feedStatus: async (store, id) => {
      check(id === ids[store], 'Cada RequestId pertenece a su tienda');
      if (failure?.store === store && failure.getError) throw new Error('GET falló');
      const status = statuses[Math.min(polls[store] || 0, statuses.length - 1)];
      polls[store] = (polls[store] || 0) + 1;
      const result = failure?.store === store && failure.feed ? feed(store, 'Finished', failure.feed) : feed(store, status);
      if (Queue.successful(result)) events.push('finished:' + store);
      else check(!posts.includes(targets[targets.indexOf(store) + 1]), 'Queued/Processing/error no anticipa POST siguiente');
      return result;
    }
  });
  const result = await engine.run(plan(targets));
  return { result, posts, snapshots, polls, events };
}
(async () => {
  for (const targets of [stores, stores.slice(1), stores.slice(2), []]) {
    const r = await scenario({ targets });
    check(JSON.stringify(r.posts) === JSON.stringify(targets), `${targets.length} ready: orden y número exactos`);
    check(r.result.completed, 'Finaliza cola exitosa');
    check(new Set(r.posts).size === r.posts.length, 'Polling no duplica POST');
    for (const store of stores) check(r.result.stores[store].status === (targets.includes(store) ? 'finished_success' : 'blocked'), 'Estado final por tienda');
  }
  for (const status of ['Error', 'Canceled', 'Finished', 'Unknown']) {
    const r = await scenario({ failure: { store: 'OfertasImperdibles', feed: status === 'Finished' ? { status, failed_records: 7, has_errors: true, finished_without_errors: false, errors: ['Inválido'] } : { status, finished_without_errors: false } } });
    check(r.posts.join(',') === 'CrazyFamily,OfertasImperdibles', 'Fallo terminal/desconocido detiene tercera');
    check(!r.result.completed && r.result.stores.Abizi.status === 'skipped', 'Posterior no enviada por seguridad');
    check(r.result.stores.CrazyFamily.status === 'finished_success', 'Éxito parcial conservado');
  }
  for (const code of ['transport_error', 'http_error', 'falabella_error_response', 'missing_request_id', 'invalid_success_response', 'unexpected_exception']) {
    const r = await scenario({ failure: { store: 'OfertasImperdibles', submit: code } });
    check(r.posts.join(',') === 'CrazyFamily,OfertasImperdibles', code + ': sin retry ni tercera');
    check(r.result.stores.OfertasImperdibles.status === 'submission_unknown' && r.result.stores.OfertasImperdibles.diagnostic_code === code, 'Diagnóstico conservado');
    check(r.result.stores.Abizi.status === 'skipped', 'No enviada');
  }
  for (const bad of [{ failed_records: null }, { errors: ['Error aunque failed=0'] }, { has_errors: true }, { finished_without_errors: false }, { store: 'Abizi' }, { feed_id: ids.Abizi }, { action: 'Image' }]) {
    const r = await scenario({ failure: { store: 'OfertasImperdibles', feed: bad }, statuses: ['Finished'] });
    check(!r.result.completed && !r.posts.includes('Abizi'), 'No acepta éxito incompleto o de otra tienda');
  }
  const noId = await scenario({ failure: { store: 'OfertasImperdibles', receipt: { success: true, store: 'OfertasImperdibles' } }, statuses: ['Finished'] });
  check(noId.result.stores.OfertasImperdibles.status === 'submission_unknown' && noId.result.stores.Abizi.status === 'skipped', 'Sin RequestId no avanza');
  const getError = await scenario({ failure: { store: 'OfertasImperdibles', getError: true }, statuses: ['Finished'] });
  check(getError.result.stores.OfertasImperdibles.request_id === ids.OfertasImperdibles && !getError.posts.includes('Abizi'), 'Error GET conserva RequestId y detiene');
  let time = 0, sends = 0;
  const timeout = Queue.create({ now: () => time, sleep: async ms => { time += ms; }, timeoutMs: 12000,
    submit: async store => { sends++; return receipt(store); }, feedStatus: async store => feed(store, 'Processing') });
  const timed = await timeout.run(plan());
  check(sends === 1 && timed.stores.Abizi.status === 'skipped', 'Timeout global detiene toda la cola');
  check(timed.stores.CrazyFamily.diagnostic_code === 'queue_timeout', 'Timeout explícito');
  let aborted = false;
  const hung = Queue.create({ requestMs: 5, submit: (_store, signal) => new Promise(() => { signal.addEventListener('abort', () => { aborted = true; }); }), feedStatus: async () => { throw new Error('No debe consultar'); } });
  const stalled = await hung.run(plan());
  check(aborted && stalled.stores.CrazyFamily.status === 'submission_unknown' && stalled.stores.Abizi.status === 'skipped', 'HTTP sin respuesta: aborta espera, no afirma que no se envió');
  let release, calls = 0;
  const simultaneous = Queue.create({ submit: store => { calls++; return new Promise(resolve => { release = () => resolve(receipt(store)); }); }, feedStatus: async store => feed(store) });
  const first = simultaneous.run(plan(['CrazyFamily']));
  await assert.rejects(simultaneous.run(plan(['CrazyFamily'])), /activa/); checks++;
  release(); await first;
  check(calls === 1, 'Doble ejecución no duplica POST');
  check(Queue.POLL_MS === 5000 && Queue.TIMEOUT_MS === 600000 && Queue.REQUEST_MS === 90000, 'Límites de producción explícitos');
  console.log(`${checks} comprobaciones de cola con reloj y transporte simulados correctas.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
