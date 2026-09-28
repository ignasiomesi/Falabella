const assert = require('node:assert/strict');
const Queue = require('../modules/publication/frontend/publication-queue.js');
const stores = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
const id = (store, phase) => `${stores.indexOf(store) + 1}${phase === 'Image' ? '2' : '1'}000000-1234-1234-1234-123456789abc`;
let checks = 0;
const check = (ok, label) => { assert(ok, label); checks++; };
async function scenario({ recovery = false, badPhase, badStatus, badSubmit, badAction = false, complete = false } = {}) {
  const posts = [], done = [], polls = {}, snapshots = [];
  const targets = complete ? [] : stores;
  const plan = { operation: 'queue_prepared', queue: targets, stores: Object.fromEntries(stores.map(store => [store, {
    status: complete ? 'complete' : 'pending', phases: { ProductCreate: recovery || complete ? 'skipped' : 'pending', Image: complete ? 'skipped' : 'pending' }
  }])) };
  const send = async (store, phase, productId) => {
    if (phase === 'Image' && !recovery) check(done.includes(`${store}/ProductCreate`) && productId === id(store, 'ProductCreate'), 'Image solo tras éxito de ProductCreate de su tienda');
    if (stores.indexOf(store) > 0) check(done.includes(`${stores[stores.indexOf(store) - 1]}/Image`), 'Siguiente tienda espera éxito de Image');
    posts.push(`${store}/${phase}`);
    if (store === 'OfertasImperdibles' && phase === badPhase && badSubmit) throw Object.assign(new Error('Simulado'), { diagnostic_code: badSubmit });
    return { success: true, store, request_id: id(store, phase), request_action: phase };
  };
  const runner = Queue.create({
    sleep: async ms => check(ms === 5000, 'Polling moderado reutilizado'),
    submit: store => send(store, 'ProductCreate'),
    submitImage: (store, _signal, productId) => send(store, 'Image', productId),
    onChange: results => snapshots.push(JSON.parse(JSON.stringify(results))),
    feedStatus: async (store, requestId, _signal, phase) => {
      check(requestId === id(store, phase), 'RequestId separado por tienda y fase');
      const key = `${store}/${phase}`;
      const status = ['Queued', 'Processing', 'Finished'][Math.min(polls[key] || 0, 2)];
      polls[key] = (polls[key] || 0) + 1;
      const failing = store === 'OfertasImperdibles' && phase === badPhase && status === 'Finished';
      const finalStatus = failing && badStatus ? badStatus : status;
      const failed = failing && badStatus === 'Finished' ? 7 : 0;
      const success = finalStatus === 'Finished' && failed === 0;
      if (success) done.push(key);
      else {
        if (phase === 'ProductCreate') check(!posts.includes(`${store}/Image`), 'Processing/error de producto: no Image');
        check(!posts.includes(`${stores[stores.indexOf(store) + 1]}/ProductCreate`), 'Processing/error de fase: no siguiente tienda');
      }
      return { success: true, store, feed_id: requestId, action: failing && badAction ? 'ProductCreate' : phase, status: finalStatus,
        total_records: 7, processed_records: 7, failed_records: failed, errors: failed ? ['Error de imágenes'] : [], has_errors: failed > 0, finished_without_errors: success };
    }
  });
  const result = await runner.run(plan);
  return { result, posts, polls, snapshots };
}
(async () => {
  const ok = await scenario();
  check(ok.result.completed && ok.posts.join(',') === stores.flatMap(s => [`${s}/ProductCreate`, `${s}/Image`]).join(','), 'Seis feeds en orden PC → Image → tienda');
  for (const store of stores) {
    const phases = ok.result.stores[store].phases;
    check(phases.ProductCreate.request_id !== phases.Image.request_id, 'Dos RequestId conservados');
    check(phases.ProductCreate.status === 'finished_success' && phases.Image.status === 'finished_success', 'Éxito solo de ambas fases');
  }
  for (const phase of ['ProductCreate', 'Image']) {
    for (const status of ['Finished', 'Error', 'Canceled', 'Unknown']) {
      const r = await scenario({ badPhase: phase, badStatus: status });
      check(!r.result.completed && !r.posts.some(p => p.startsWith('Abizi')), 'Fallo de fase detiene siguiente tienda');
      if (phase === 'ProductCreate') check(!r.posts.includes('OfertasImperdibles/Image'), 'Fallo ProductCreate: cero Image');
      else check(r.result.stores.OfertasImperdibles.phases.ProductCreate.status === 'finished_success', 'Fallo Image conserva producto creado');
      check(r.result.stores.Abizi.phases.Image.status === 'skipped', 'Imagen posterior no enviada');
    }
  }
  for (const code of ['transport_error', 'http_error', 'falabella_error_response', 'missing_request_id', 'invalid_success_response', 'unexpected_exception']) {
    const r = await scenario({ badPhase: 'Image', badSubmit: code });
    check(r.result.stores.OfertasImperdibles.phases.Image.status === 'submission_unknown', 'Incertidumbre Image explícita');
    check(!r.posts.some(p => p.startsWith('Abizi')) && r.posts.filter(p => p === 'OfertasImperdibles/Image').length === 1, 'Sin retry Image ni siguiente tienda');
  }
  const mismatch = await scenario({ badPhase: 'Image', badAction: true });
  check(!mismatch.result.completed && !mismatch.posts.some(p => p.startsWith('Abizi')), 'Feed ProductCreate no satisface fase Image');
  const recovery = await scenario({ recovery: true });
  check(recovery.result.completed && recovery.posts.join(',') === stores.map(s => s + '/Image').join(','), '2514: solo tres Image y cero ProductCreate');
  const complete = await scenario({ complete: true });
  check(complete.result.completed && complete.posts.length === 0, 'Todas las imágenes completas: cero feeds');
  check(new Set(ok.posts).size === ok.posts.length, 'Polling no duplica Image');
  console.log(`${checks} comprobaciones de cola ProductCreate/Image correctas. Sin HTTP.`);
})().catch(e => { console.error(e); process.exitCode = 1; });
