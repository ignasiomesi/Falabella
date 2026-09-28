const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(path.resolve(process.env.PLAYWRIGHT_MODULE || './temp/browser-tools/node_modules/playwright'));
(async () => {
  let checks = 0;
  const check = (ok, label) => { assert(ok, label); checks++; };
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage();
    const stores = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
    const ids = Object.fromEntries(stores.map((s, i) => [s, `${i + 1}`.repeat(8) + '-1234-1234-1234-123456789abc']));
    let ready = [...stores], sends = 0, plans = 0, gets = [], errors = [];
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', d => { errors.push('Native dialog forbidden'); return d.dismiss(); });
    await page.route('**/api/**', async route => {
      const request = route.request(), url = new URL(request.url());
      if (url.pathname === '/api/get_catalog.php') return route.fulfill({ json: { success: true, products: [], stores: [], total: 0 } });
      if (url.pathname === '/api/get_feeds.php') return route.fulfill({ json: { success: true, feeds: [], stores: [] } });
      if (url.pathname === '/api/publication_preview.php') return route.fulfill({ json: { success: true, filename: 'test.csv', detected_sheet: 'CSV', header_row: 1, total_rows: 1, valid_rows: 1, invalid_rows: 0, detected_categories: ['1'], rows: [{ row_number: 2, seller_sku: 'NEW', category: '1', valid: true, errors: [], warnings: [], normalized_data: { base: { Name: 'Test' } }, store_checks: {} }] } });
      if (url.pathname === '/api/publication_prepare.php') return route.fulfill({ json: { success: true, products_count: 1, categories: ['1'], integration_status: 'active', products: [{ SellerSku: 'NEW', images: { MainImage: 'https://example.invalid/a.jpg' } }], xml_by_store: { CrazyFamily: '<Request/>' }, store_readiness: Object.fromEntries(stores.map(s => [s, { status: ready.includes(s) ? 'ready' : 'blocked', reasons: ['SKU existente'], existing_skus: [], operator_code: 'facl' }])) } });
      if (url.pathname === '/api/publication_publish_all.php') {
        plans++;
        const body = request.postData();
        check(request.headers()['x-publication-confirm'] === '1' && body.includes('PUBLICAR_TODAS'), 'Confirmación específica');
        check(!/name="(?:store|stores|xml|Action|readiness)"/.test(body), 'Sin tiendas ni XML del cliente');
        await new Promise(resolve => setTimeout(resolve, 100));
        return route.fulfill({ json: { success: true, operation: 'queue_prepared', products_count: 1, queue: ready, stores: Object.fromEntries(stores.map(s => [s, { status: ready.includes(s) ? 'pending' : 'blocked' }])) } });
      }
      if (url.pathname === '/api/publication_publish.php') {
        const body = request.postData();
        const store = /name="store"\r\n\r\n([^\r]+)/.exec(body)?.[1];
        sends++;
        check(body.includes('PUBLICAR') && !/name="(?:xml|Action|readiness)"/.test(body), 'Revalidación individual sin datos manipulables');
        if (store === 'OfertasImperdibles') {
          check(gets.filter(s => s === 'CrazyFamily').length === 3, 'Segunda tienda solo después de Finished');
          return route.fulfill({ status: 502, json: { success: false, status: 'submission_unknown', diagnostic_code: 'http_error', http_status: 429, error: 'Revisa Seller Center.' } });
        }
        check(store === 'CrazyFamily', 'Nunca se envía Abizi tras incertidumbre');
        return route.fulfill({ status: 202, json: { success: true, store, request_id: ids[store], request_action: 'ProductCreate' } });
      }
      if (url.pathname === '/api/publication_feed_status.php') {
        const store = url.searchParams.get('store');
        check(request.method() === 'GET' && url.searchParams.get('feed_id') === ids[store], 'FeedStatus asociado a tienda');
        gets.push(store);
        const status = gets.length === 1 ? 'Queued' : gets.length === 2 ? 'Processing' : 'Finished';
        if (status !== 'Finished') check(sends === 1, status + ': siguiente tienda sin POST');
        return route.fulfill({ json: { success: true, store, feed_id: ids[store], action: 'ProductCreate', status, total_records: 1, processed_records: status === 'Finished' ? 1 : 0, failed_records: 0, finished_without_errors: status === 'Finished', has_errors: false, message: 'Resultado final', errors: [] } });
      }
      throw new Error('API no permitida: ' + url.pathname);
    });
    await page.goto('http://localhost:8080/', { waitUntil: 'networkidle' });
    check(await page.locator('script[src*="/publication.js"]').getAttribute('src') === '/modules/publication/frontend/publication.js?v=2.7', 'Cache-buster actualizado para cargar UI multitienda');
    await page.locator('#tab-btn-publication').click();
    await page.locator('#publication-file').setInputFiles({ name: 'test.csv', mimeType: 'text/csv', buffer: Buffer.from('mock') });
    await page.locator('#publication-validate').click();
    await page.locator('#publication-prepare').waitFor({ state: 'visible' });
    const prepare = async () => {
      await page.locator('#publication-prepare').click();
      await page.locator('#publication-prepared').waitFor({ state: 'visible' });
      await page.waitForFunction(() => !document.querySelector('#publication-prepare').disabled);
    };
    await prepare();
    check(await page.locator('#publication-all-stores article').count() === 3, 'Tres tarjetas presentes');
    check(await page.locator('#publication-publish-all').textContent() === 'Publicar en 3 tiendas', 'Tres ready con sin flag conserva conteo');
    check((await page.locator('#publication-all-stores').textContent()).includes('Se publicar'), 'Tiendas participantes visibles');
    check(await page.locator('#publication-publish-all').isDisabled(), 'Sin confirmacion bloquea antes del checkbox');

    await page.locator('#publication-all-form').dispatchEvent('submit');
    check(sends === 0 && await page.locator('#publication-publish-all').isDisabled(), 'Sin confirmacion: cero solicitudes');
    check(await page.locator('#publication-publish-all').textContent() === 'Publicar en 3 tiendas', 'Conteo independiente de confirmacion');
    await prepare();
    await page.evaluate(() => Falabella.Publication.init());
    check(await page.locator('#publication-publish-all').textContent() === 'Publicar en 3 tiendas', 'Prepare repetido y reinicialización conservan conteo con sin flag');
    check(await page.locator('#publication-all-stores article').count() === 3 && await page.locator('#publication-publish-all').isDisabled(), 'Prepare repetido sin duplicados y envío bloqueado');
    for (const count of [3, 2, 1, 0, 3]) {
      ready = stores.slice(0, count);
      await prepare();
      await page.evaluate(() => Falabella.Publication.init());
      check(await page.locator('#publication-publish-all').textContent() === `Publicar en ${count} ${count === 1 ? 'tienda' : 'tiendas'}`, 'Cantidad exacta de tiendas ' + count);
      check(await page.locator('#publication-all-stores article').count() === 3, 'Prepare no duplica tarjetas');
      check(await page.locator('#publication-live-form').count() === 0, 'Sin formulario individual');
      check(await page.locator('#publication-publish-all').isDisabled(), 'Checkbox requerido');
      await page.locator('#publication-all-confirm').check();
      check(await page.locator('#publication-publish-all').isEnabled() === (count > 0), 'Solo ready habilita botón');
    }
    await page.locator('#publication-publish-all').click();
    check(sends === 0, 'Cancelar no envía');
    await page.locator('#publication-confirm-cancel').click();

    await page.locator('#publication-publish-all').click();
    await page.locator('#publication-confirm-send').click();
    await page.locator('#publication-all-form').dispatchEvent('submit');
    await page.waitForFunction(() => document.querySelector('#publication-all-cards').textContent.includes('queued'));
    check(await page.locator('#publication-prepare').isDisabled() && await page.locator('#publication-file').isDisabled(), 'Cola bloquea carga y Prepare');
    await page.locator('#publication-all-form').dispatchEvent('submit');
    await page.waitForFunction(() => document.querySelector('#publication-all-receipt').textContent.includes('Cola detenida'));
    check(plans === 1 && sends === 2, 'Doble evento sin segunda cola ni reintento');
    check(await page.locator('#publication-publish-all').isDisabled(), 'Publicacion bloqueada tras intento');
    check(await page.locator('#publication-all-cards article').count() === 3, 'Un resultado por tienda');
    check((await page.locator('#publication-all-cards [data-store="OfertasImperdibles"]').textContent()).includes('submission_unknown'), 'Resultado ambiguo visible');
    await page.locator('#publication-all-refresh').click();
    await page.waitForFunction(() => !document.querySelector('#publication-all-refresh').disabled);
    check(gets.length === 4 && gets.every(s => s === 'CrazyFamily'), 'Solo RequestId confirmados; refrescar no reanuda cola');
    check((await page.locator('#publication-all-cards [data-store="CrazyFamily"]').textContent()).includes('finished_success'), 'Finished sin fallos');
    check((await page.locator('#publication-all-cards [data-store="Abizi"]').textContent()).includes('skipped'), 'Abizi no enviada por seguridad');
    check(!(await page.locator('#publication-all-cards [data-store="CrazyFamily"]').textContent()).includes('Error exclusivo'), 'Errores separados');
    check(sends === 2 && errors.length === 0, 'Sin retry, Image ni errores JS');
    console.log(`${checks} comprobaciones de navegador multitienda correctas. APIs simuladas.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
