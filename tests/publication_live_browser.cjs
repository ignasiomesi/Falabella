const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ? path.resolve(process.env.PLAYWRIGHT_MODULE) : 'playwright');
(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  let checks = 0;
  const check = (value, label) => { assert(value, label); checks++; };
  try {
    const page = await browser.newPage(); const errors = []; let sends = 0;
    const id = '12345678-1234-1234-1234-123456789abc';
    const stores = ['CrazyFamily', 'OfertasImperdibles', 'Abizi'];
    let readyStores = [...stores];
    let status = 'Queued'; let failed = 0;
    page.on('pageerror', e => errors.push(e.message));
    page.on('dialog', dialog => { errors.push('Native dialog forbidden'); return dialog.dismiss(); });
    // Every API call is fulfilled locally; none can reach Falabella or the DB.
    await page.route('**/api/**', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/api/get_catalog.php') return route.fulfill({ json: { success: true, products: [], stores: [], total: 0 } });
      if (url.pathname === '/api/get_feeds.php') return route.fulfill({ json: { success: true, feeds: [], stores: [] } });
      if (url.pathname === '/api/publication_preview.php') return route.fulfill({ json: {
        success: true, filename: 'test.csv', detected_sheet: 'CSV', header_row: 1, metadata_store: 'CrazyFamily', total_rows: 1, valid_rows: 1, invalid_rows: 0, detected_categories: ['1'],
        rows: [{ row_number: 2, seller_sku: 'NEW', category: '1', valid: true, errors: [], warnings: [], normalized_data: { base: { Name: 'Test' } }, store_checks: { CrazyFamily: { status: 'disponible' } } }]
      } });
      if (url.pathname === '/api/publication_prepare.php') return route.fulfill({ json: {
        success: true, products_count: 1, categories: ['1'], integration_status: 'active',
        store_readiness: Object.fromEntries(stores.map(store => [store, { status: readyStores.includes(store) ? 'ready' : 'blocked', existing_sku_count: 0, existing_skus: [], reasons: readyStores.includes(store) ? [] : ['Tienda bloqueada'], operator_code: 'facl' }])),
        products: [{ SellerSku: 'NEW', ParentSku_original: '', ParentSku: '', images: { MainImage: 'https://example.invalid/image.jpg' } }], xml_by_store: { CrazyFamily: '<Request/>' }
      } });
      if (url.pathname === '/api/publication_publish.php') {
        sends++;
        check(route.request().headers()['x-publication-confirm'] === '1', 'Header de confirmación');
        const body = route.request().postData();
        check(body.includes('name="store"\r\n\r\nCrazyFamily') && body.includes('PUBLICAR') && !body.includes('name="xml"') && !body.includes('name="Action"'), 'Solo archivo, tienda y confirmación');
        await new Promise(resolve => setTimeout(resolve, 100));
        return route.fulfill({ status: 202, json: { success: true, request_id: id, request_action: 'ProductCreate', store: 'CrazyFamily', products_count: 1, status: 'recibido_pendiente', message: 'Feed recibido por Falabella. Procesamiento pendiente.' } });
      }
      if (url.pathname === '/api/publication_feed_status.php') {
        check(route.request().method() === 'GET' && url.searchParams.get('feed_id') === id, 'FeedStatus GET del RequestId recibido');
        return route.fulfill({ json: { success: true, status, total_records: 1, processed_records: failed ? 0 : 1, failed_records: failed,
          message: status === 'Finished' ? (failed ? 'Feed terminado con errores.' : 'Feed terminado sin errores reportados.') : 'Estado del feed: ' + status,
          errors: failed ? ['SKU: atributo inválido <script>bad()</script>'] : [] } });
      }
      throw new Error('Unexpected API: ' + url.pathname);
    });
    await page.goto('http://localhost:8080/', { waitUntil: 'networkidle' });
    await page.locator('#tab-btn-publication').click();
    await page.evaluate(() => Falabella.Publication.init());
    check(await page.locator('#publication-publish-all').isDisabled(), 'Inicialmente bloqueado antes de Preview/Prepare');
    await page.locator('#publication-all-form').dispatchEvent('submit');
    check(sends === 0, 'Evento sin Preview/Prepare no envía');
    await page.locator('#publication-file').setInputFiles({ name: 'test.csv', mimeType: 'text/csv', buffer: Buffer.from('mock') });
    await page.locator('#publication-validate').click();
    await page.locator('#publication-prepare').waitFor({ state: 'visible' });
    const prepare = async () => {
      await page.locator('#publication-prepare').click();
      await page.locator('#publication-prepared').waitFor({ state: 'visible' });
      await page.waitForFunction(() => !document.querySelector('#publication-prepare').disabled);
    };
    await prepare();
    check(await page.locator('#publication-live-form').count() === 0, 'Individual UI removed');
    check(!/\b(?:window\.)?confirm\s*\(/.test(require('fs').readFileSync('modules/publication/frontend/publication.js','utf8')), 'No native confirmation');
    await page.locator('#publication-all-form').dispatchEvent('submit');
    check(sends === 0, 'Without checkbox zero requests');
    await page.locator('#publication-all-confirm').check();
    await page.locator('#publication-publish-all').click();
    check(await page.locator('#publication-confirm-dialog').isVisible(), 'Custom modal');
    check(await page.locator('#publication-confirm-stores li').count() === 3, 'Three participants');
    await page.locator('#publication-all-form').dispatchEvent('submit');
    check(sends === 0, 'Duplicate event does not bypass modal');
    await page.keyboard.press('Escape');
    await page.waitForFunction(()=>!document.querySelector('#publication-publish-all').disabled);
    check(sends === 0, 'Escape sends nothing');
    await page.locator('#publication-publish-all').click();
    await page.locator('#publication-confirm-cancel').click();
    await page.waitForFunction(()=>!document.querySelector('#publication-publish-all').disabled);
    check(sends === 0, 'Cancel sends nothing');
    await page.locator('#publication-technical > summary').click();
    await page.locator('#publication-xml-panel > summary').click();
    check(await page.locator('#publication-xml').isVisible(), 'XML retained');
    await page.locator('details:has(> #publication-image-xml) > summary').click();
    check(await page.locator('#publication-image-xml').isVisible(), 'Image XML inspection retained');
    check((await page.locator('#publication-readiness').textContent()).includes('facl'), 'OperatorCode retained');
    await page.locator('#publication-technical > summary').click();
    await page.locator('#publication-publish-all').click();
    await page.screenshot({path:'temp/publication-confirmation.png',fullPage:false});
    await page.locator('#publication-confirm-cancel').click();
    await page.setViewportSize({width:390,height:844});
    check(await page.evaluate(()=>Array.from(document.querySelectorAll('#publication-all-stores article, #publication-all-summary')).every(e=>e.getBoundingClientRect().right<=innerWidth)), 'Publication cards fit mobile viewport');
    await page.screenshot({path:'temp/publication-mobile.png',fullPage:true});
    await page.locator('#publication-feed-id').fill(id);
    for (const next of ['Queued', 'Processing', 'Finished', 'Canceled', 'Error', 'estado_desconocido']) {
      status = next;
      await page.locator('#publication-feed-refresh').click();
      await page.waitForFunction(s => document.querySelector('#publication-feed-result').textContent.startsWith(s + ':'), status);
      check((await page.locator('#publication-feed-result').textContent()).startsWith(status), 'UI ' + status);
    }
    status = 'Finished'; failed = 1;
    await page.locator('#publication-feed-refresh').click();
    await page.waitForFunction(() => document.querySelector('#publication-feed-result').textContent.includes('con errores'));
    check((await page.locator('#publication-feed-errors').textContent()).includes('atributo inválido'), 'Errores de Finished visibles');
    check(await page.locator('#publication-feed-errors script').count() === 0, 'Errores mostrados como texto');
    check(!JSON.stringify(errors).includes('bad') && errors.length === 0, 'Sin errores JavaScript');
    console.log(`${checks} comprobaciones browser live correctas. Todas las API simuladas; ${sends} envío simulado.`);
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
