const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(path.resolve(process.env.PLAYWRIGHT_MODULE || './temp/browser-tools/node_modules/playwright'));
(async () => {
  let checks = 0;
  const check = (ok, label) => { assert(ok, label); checks++; };
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage();
    await page.addInitScript(() => {
      const original = AbortSignal.timeout.bind(AbortSignal);
      window.publicationTimeouts = [];
      AbortSignal.timeout = ms => { window.publicationTimeouts.push(ms); return original(ms); };
    });
    const stores = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
    const id = (store, phase) => `${stores.indexOf(store) + 1}${phase === 'Image' ? '2' : '1'}000000-1234-1234-1234-123456789abc`;
    let profile = 'new', posts = [], gets = [], plans = 0, dialogs = 0, errors = [];
    const participantCount = () => profile === 'new_one' ? 1 : profile === 'new_two' ? 2 : 3;
    const isNew = () => profile.startsWith('new');
    const readiness = replace => Object.fromEntries(stores.map(store => [store, {
      status: stores.indexOf(store) >= participantCount() ? 'blocked' : profile === 'complete' ? 'complete' : profile === 'unverified' && !replace ? 'blocked' : 'ready',
      reasons: profile === 'unverified' ? ['Reemplazo requiere autorización'] : [],
      phases: { ProductCreate: isNew() ? 'pending' : 'skipped', Image: profile === 'complete' ? 'skipped' : 'pending' }
    }]));
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', async dialog => { errors.push('Native dialog forbidden'); await dialog.dismiss(); });
    await page.route('**/api/**', async route => {
      const req = route.request(), url = new URL(req.url());
      if (url.pathname === '/api/get_catalog.php') return route.fulfill({ json: { success: true, products: [], stores: [], total: 0 } });
      if (url.pathname === '/api/get_feeds.php') return route.fulfill({ json: { success: true, feeds: [], stores: [] } });
      if (url.pathname === '/api/publication_preview.php') return route.fulfill({ json: { success: true, filename: 'test.csv', detected_sheet: 'CSV', header_row: 1, total_rows: 1, valid_rows: 1, invalid_rows: 0, detected_categories: ['2898'], rows: [{ row_number: 2, seller_sku: 'TEST', category: '2898', valid: true, errors: [], warnings: [], normalized_data: { base: { Name: 'Test' } }, store_checks: {} }] } });
      if (url.pathname === '/api/publication_prepare.php') return route.fulfill({ json: {
        success: true, products_count: 1, categories: ['2898'], integration_status: 'active',
        products: [{ SellerSku: 'TEST', images: { MainImage: 'https://example.invalid/a.jpg' } }],
        xml_by_store: { CrazyFamily: '<Request/>' }, image_preview: { xml: '<Request><ProductImage/></Request>' },
        store_readiness: Object.fromEntries(stores.map(s => [s, { status: isNew() ? 'ready' : 'blocked', existing_sku_count: isNew() ? 0 : 1, existing_skus: [], reasons: [], operator_code: 'facl' }])),
        publication_readiness: readiness(false), replacement_readiness: readiness(true)
      } });
      if (url.pathname === '/api/publication_publish_all.php') {
        plans++;
        if (profile === 'invalid_plan') return route.fulfill({ status: 422, json: { success: false } });
        const replace = req.postData().includes('REEMPLAZAR_IMAGENES');
        check(req.postData().includes('PUBLICAR_TODAS') && !req.postData().includes('name="xml"'), 'Plan solo archivo y confirmación');
        const states = readiness(replace), queue = stores.filter(s => states[s].status === 'ready');
        return route.fulfill({ json: { success: true, operation: 'queue_prepared', products_count: 1, queue, stores: Object.fromEntries(stores.map(s => [s, { ...states[s], status: queue.includes(s) ? 'pending' : states[s].status }])) } });
      }
      if (['/api/publication_publish.php', '/api/publication_image.php'].includes(url.pathname)) {
        const phase = url.pathname.includes('_image.') ? 'Image' : 'ProductCreate';
        const body = req.postData(), store = /name="store"\r\n\r\n([^\r]+)/.exec(body)?.[1];
        check(!/name="(?:xml|Action|Signature|api_key|images)"/.test(body), 'Sin datos técnicos manipulables');
        if (phase === 'Image' && isNew()) check(body.includes(id(store, 'ProductCreate')) && gets.includes(`${store}/ProductCreate`), 'Image después de FeedStatus ProductCreate y con su RequestId');
        if (phase === 'Image' && !isNew()) check(!body.includes('product_feed_id'), 'Recuperación sin ProductCreate');
        if (profile === 'unverified') check(body.includes('REEMPLAZAR_IMAGENES'), 'Reemplazo explícito llega al backend');
        posts.push(`${store}/${phase}`);
        if (profile === 'new_failure' && phase === 'Image' && store === 'OfertasImperdibles') return route.fulfill({ status: 502, json: { success: false, status: 'submission_unknown', diagnostic_code: 'http_error', http_status: 429, error: 'Recepción incierta.' } });
        await new Promise(resolve => setTimeout(resolve, 60));
        return route.fulfill({ status: 202, json: { success: true, store, request_id: id(store, phase), request_action: phase, status: 'recibido_pendiente' } });
      }
      if (url.pathname === '/api/publication_feed_status.php') {
        const store = url.searchParams.get('store'), phase = url.searchParams.get('phase');
        check(url.searchParams.get('feed_id') === id(store, phase) && req.method() === 'GET', 'GET asociado a fase y tienda');
        gets.push(`${store}/${phase}`);
        return route.fulfill({ json: { success: true, store, action: phase, feed_id: id(store, phase), status: 'Finished', total_records: 1, processed_records: 1, failed_records: 0, errors: [], has_errors: false, finished_without_errors: true } });
      }
      throw new Error('API no permitida: ' + url.pathname);
    });
    await page.goto('http://localhost:8080/', { waitUntil: 'networkidle' });
    await page.locator('#tab-btn-publication').click();
    const prepare = async () => {
      await page.locator('#publication-file').setInputFiles({ name: profile + '.csv', mimeType: 'text/csv', buffer: Buffer.from('mock') });
      await page.locator('#publication-validate').click();
      await page.locator('#publication-prepare').waitFor({ state: 'visible' });
      await page.locator('#publication-prepare').click();
      await page.locator('#publication-prepared').waitFor({ state: 'visible' });
      await page.waitForFunction(() => !document.querySelector('#publication-prepare').disabled);
      await page.evaluate(() => Falabella.Publication.init());
    };
    await prepare();

    await page.locator('#publication-all-form').dispatchEvent('submit');
    check(plans === 0 && posts.length === 0 && await page.locator('#publication-publish-all').isDisabled(), 'Sin confirmacion: cero fases');
    profile = 'invalid_plan';
    await prepare();
    await page.locator('#publication-all-confirm').check();
    await page.locator('#publication-publish-all').click();
      await page.locator('#publication-confirm-dialog').waitFor({ state: 'visible' });
      dialogs++;
      await page.locator('#publication-confirm-send').click();
    await page.waitForFunction(() => document.querySelector('#publication-all-receipt').textContent.includes('queue_response_http_422'));
    check(posts.length === 0, 'Plan invalido rechazado: cero fases');
    check(await page.evaluate(() => window.publicationTimeouts.includes(600000)), 'Preparacion de tres cuentas dispone de presupuesto separado de 90 segundos');
    check((await page.locator('#publication-all-receipt').textContent()).includes('No se obtuvo un plan'), 'Diagnostico distingue respuesta invalida');
    for (profile of ['new_one', 'new_two', 'new', 'missing', 'unverified', 'complete', 'new_failure']) {
      posts = []; gets = []; plans = 0; dialogs = 0;
      await prepare();
      check(await page.locator('#publication-all-stores article').count() === 3, 'Prepare no duplica tarjetas');
      check(await page.locator('#publication-replace-label').isVisible() === (profile === 'unverified'), 'Consentimiento visible solo cuando cambia elegibilidad');
      if (profile === 'unverified') {
        check((await page.locator('#publication-publish-all').textContent()).includes('0 tiendas'), 'No reemplazo silencioso');
        await page.locator('#publication-replace-images').check();
      }
      if (profile === 'complete') {
        await page.locator('#publication-all-confirm').check();
        await page.locator('#publication-all-form').dispatchEvent('submit');
        check(posts.length === 0 && plans === 0 && await page.locator('#publication-publish-all').isDisabled(), 'Imágenes completas: cero feeds');
        continue;
      }
      check((await page.locator('#publication-publish-all').textContent()).includes(`${participantCount()} ${participantCount() === 1 ? 'tienda' : 'tiendas'}`), 'Tres tiendas para fases pendientes');
      check(await page.locator('#publication-live-form').count() === 0, 'Sin modo individual');
      await page.locator('#publication-all-confirm').check();
      await page.locator('#publication-publish-all').click();
      await page.locator('#publication-confirm-dialog').waitFor({ state: 'visible' });
      dialogs++;
      check(await page.locator('#publication-confirm-replacement').isVisible() === (profile === 'unverified'), 'Modal explica reemplazo autorizado');
      await page.locator('#publication-confirm-send').click();
      await page.locator('#publication-all-form').dispatchEvent('submit');
      if (profile === 'new_failure') {
        await page.waitForFunction(() => document.querySelector('#publication-all-receipt').textContent.startsWith('Cola detenida'));
        check(posts.length === 4 && !posts.some(p => p.startsWith('Abizi')), 'Image incierto detiene tercera tienda');
        check((await page.locator('#publication-all-cards [data-store="OfertasImperdibles"] [data-phase="ProductCreate"]').textContent()).includes(id('OfertasImperdibles', 'ProductCreate')), 'RequestId ProductCreate conservado tras Image sin RequestId');
        await page.locator('#publication-all-refresh').click();
        await page.waitForFunction(() => !document.querySelector('#publication-all-refresh').disabled);
        check(gets.filter(p => p === 'OfertasImperdibles/ProductCreate').length === 2, 'Refresh consulta ProductCreate aunque Image no tenga RequestId');
        check(posts.length === 4, 'Refresh no reintenta Image incierto');
        continue;
      }
      await page.waitForFunction(() => document.querySelector('#publication-all-receipt').textContent.startsWith('Cola completada'));
      if (profile === 'new') {
        await page.locator('#publication-all-results').scrollIntoViewIfNeeded();
        await page.screenshot({ path: 'temp/publication-results.png', fullPage: true });
      }
      check(dialogs === 1 && plans === 1, 'Una confirmación y una cola, sin doble evento');
      const expected = stores.slice(0,participantCount()).flatMap(s => isNew() ? [`${s}/ProductCreate`, `${s}/Image`] : [`${s}/Image`]);
      check(posts.join(',') === expected.join(','), 'Orden de fases y recuperación sin ProductCreate');
      for (const store of stores.slice(0,participantCount())) {
        const card = page.locator(`#publication-all-cards [data-store="${store}"]`);
        check(await card.locator('[data-phase]').count() === 2, 'Dos fases visibles');
        check((await card.locator('[data-phase="Image"]').textContent()).includes(id(store, 'Image')), 'RequestId Image visible');
        if (isNew()) check((await card.locator('[data-phase="ProductCreate"]').textContent()).includes(id(store, 'ProductCreate')), 'RequestId ProductCreate separado');
      }
      await page.locator('#publication-all-refresh').click();
      await page.waitForFunction(() => !document.querySelector('#publication-all-refresh').disabled);
      check(posts.length === expected.length, 'Refrescar fases no repite feeds');
    }
    check(errors.length === 0, 'Sin errores JS');
    console.log(`${checks} comprobaciones browser Image correctas. APIs completamente simuladas.`);
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
