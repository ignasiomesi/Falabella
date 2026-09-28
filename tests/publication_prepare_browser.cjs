const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ? path.resolve(process.env.PLAYWRIGHT_MODULE) : 'playwright');
(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage(); const errors = []; let preparations = 0;
    page.on('pageerror', e => errors.push(e.message));
    const row = { row_number: 5, seller_sku: 'TEST-XS', category: '273', category_name: 'Prueba', valid: true, errors: [], warnings: [], normalized_data: { base: { Name: 'Producto' } }, store_checks: { CrazyFamily: { status: 'eliminado' } } };
    let valid = true;
    await page.route('**/api/**', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/api/publication_preview.php') return route.fulfill({ json: { success: true, filename: 'test.csv', detected_sheet: 'CSV', header_row: 4, metadata_store: 'CrazyFamily', total_rows: 1, valid_rows: valid ? 1 : 0, invalid_rows: valid ? 0 : 1, detected_categories: ['273'], rows: [{ ...row, valid, errors: valid ? [] : ['Falta dato'] }] } });
      if (url.pathname === '/api/publication_prepare.php') {
        preparations++;
        assert(!route.request().postData().includes('name="OperatorCode"'));
        return route.fulfill({ json: { success: true, products_count: 1, integration_status: 'active',
          store_readiness: { CrazyFamily: { status: 'blocked', existing_sku_count: 0, deleted_sku_count: 1, deleted_skus: ['TEST-XS'], operator_code: 'facl', reasons: ['Historial eliminado detectado; reutilización no confirmada'], existing_skus: [] } },
          products: [{ SellerSku: 'TEST-XS', ParentSku_original: '913', ParentSku: 'TEST-XS', images: { MainImage: 'https://example.invalid/test.jpg' } }],
          xml_by_store: { CrazyFamily: '<Request><Product><Name>&lt;script&gt;bad()&lt;/script&gt;</Name></Product></Request>' } } });
      }
      if (route.request().method() !== 'GET') throw new Error('Unexpected write');
      if (url.pathname === '/api/get_feeds.php') return route.fulfill({ json: { success: true, feeds: [], stores: [] } });
      if (url.pathname === '/api/get_catalog.php') return route.continue();
      throw new Error('Unexpected API: ' + url.pathname);
    });
    await page.goto('http://localhost:8080/', { waitUntil: 'networkidle' });
    await page.locator('#tab-btn-publication').click();
    assert.equal(await page.locator('#publication-prepare').isVisible(), false);
    await page.locator('#publication-file').setInputFiles({ name: 'test.csv', mimeType: 'text/csv', buffer: Buffer.from('test') });
    await page.locator('#publication-validate').click();
    await page.locator('#publication-prepare').waitFor({ state: 'visible' });
    assert((await page.locator('#publication-rows').textContent()).includes('CrazyFamily: Eliminado previamente'));
    await page.locator('#publication-prepare').click();
    await page.locator('#publication-prepared').waitFor({ state: 'visible' });
    assert.equal(preparations, 1);
    assert((await page.locator('#publication-prepared-summary').textContent()).includes('active (agregado por la integración'));
    assert((await page.locator('#publication-readiness').textContent()).includes('blocked'));
    assert((await page.locator('#publication-readiness').textContent()).includes('1 con historial eliminado'));
    assert((await page.locator('#publication-readiness').textContent()).includes('TEST-XS'));
    assert((await page.locator('#publication-readiness').textContent()).includes('facl'));
    assert((await page.locator('#publication-prepared-products').textContent()).includes('913 → TEST-XS'));
    await page.locator('#publication-technical > summary').click();
    await page.locator('#publication-xml-panel > summary').click();
    assert((await page.locator('#publication-xml').textContent()).startsWith('<Request>'));
    assert.equal(await page.locator('#publication-xml script, #publication-xml Product').count(), 0);
    assert.equal(await page.getByText('Vista previa técnica: preparar el XML no envía productos a Falabella.', { exact: true }).isVisible(), true);
    await page.locator('#publication-file').setInputFiles({ name: 'changed.csv', mimeType: 'text/csv', buffer: Buffer.from('changed') });
    assert.equal(await page.locator('#publication-prepare').isVisible(), false);
    assert.equal(await page.locator('#publication-prepared').isVisible(), false);
    valid = false;
    await page.locator('#publication-validate').click();
    await page.locator('#publication-results').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#publication-prepare').isVisible(), false);
    assert.deepEqual(errors, []);
    // Actual endpoint boundary checks, rejected before any Falabella lookup.
    const get = await page.request.get('http://localhost:8080/api/publication_prepare.php');
    assert.equal(get.status(), 405);
    for (const parameter of ['OperatorCode', 'UserID', 'api_key', 'Signature', 'xml', 'preview']) {
      const response = await page.request.post('http://localhost:8080/api/publication_prepare.php', { multipart: { [parameter]: 'untrusted' } });
      assert.equal(response.status(), 422);
      assert.equal((await response.json()).success, false);
    }
    console.log('OK: prepare visibility, local diagnostic action, transformed parent, backend status/operator, blocks, XML text, changed/invalid file invalidation; HTTP method and six forbidden parameters rejected.');
  } finally { await browser.close(); }
})().catch(e => { console.error(e); process.exitCode = 1; });
