// Run after installing Playwright outside the source tree:
// $env:PLAYWRIGHT_MODULE = './temp/browser-tools/node_modules/playwright'; node tests/publication_browser.cjs
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE ? path.resolve(process.env.PLAYWRIGHT_MODULE) : 'playwright');
(async () => {
  const browser = await chromium.launch({ channel: 'msedge', headless: true });
  try {
    const page = await browser.newPage();
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    // Existing read endpoints use fixtures; all writes other than the preview are blocked.
    await page.route('**/api/**', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/api/publication_preview.php') return route.continue();
      if (route.request().method() !== 'GET') throw new Error(`Unexpected mutation: ${url.pathname}`);
      if (url.pathname === '/api/get_feeds.php') return route.fulfill({ json: { success: true, feeds: [], stores: [] } });
      if (url.pathname === '/api/get_orders.php') return route.fulfill({ json: { success: true, orders: [], stores: [] } });
      if (url.pathname === '/api/get_catalog.php') return route.continue(); // Local database SELECT only.
      throw new Error(`Unexpected API request: ${url.pathname}`);
    });
    await page.goto('http://localhost:8080/', { waitUntil: 'networkidle' });
    for (const tab of ['stock', 'status', 'feeds', 'orders', 'publication', 'catalog']) {
      await page.locator(`#tab-btn-${tab}`).click();
      assert.equal(await page.locator(`#view-${tab}`).isVisible(), true, `${tab} visible`);
      assert.equal(await page.locator(`#tab-btn-${tab}`).getAttribute('aria-selected'), 'true');
    }
    await page.locator('#tab-btn-publication').click();
    assert.equal(await page.getByText('Validar y preparar solo generan una vista previa. El envío real requiere una confirmación independiente.', { exact: true }).isVisible(), true);
    await page.locator('#publication-file').setInputFiles({ name: 'corrupt.xlsx', mimeType: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', buffer: Buffer.from('not a zip') });
    await page.locator('#publication-validate').click();
    await page.waitForFunction(() => document.getElementById('publication-error').textContent.includes('XLSX corrupto'));
    // Real upload error handling above; successful rendering below uses a simulated response.
    await page.route('**/api/publication_preview.php', route => route.fulfill({ json: {
      success: true, filename: 'test.csv', detected_sheet: 'CSV', header_row: 3, metadata_store: 'CrazyFamily',
      total_rows: 1, valid_rows: 0, invalid_rows: 1, detected_categories: ['1'],
      rows: [{ row_number: 4, seller_sku: '<script>bad()</script>', category: '1', category_name: 'Prueba', valid: false,
        errors: ['Atributo obligatorio ausente'], warnings: ['SKU existente'],
        normalized_data: { base: { Name: '<img src=x onerror=bad()>' }, attributes: {}, columns: [] },
        store_checks: { CrazyFamily: { status: 'existente' }, OfertasImperdibles: { status: 'disponible' }, Abizi: { status: 'no_comprobado' } } }]
    } }));
    await page.locator('#publication-file').setInputFiles({ name: 'test.csv', mimeType: 'text/csv', buffer: Buffer.from('SellerSku,Name\nx,Product') });
    await page.locator('#publication-validate').click();
    await page.locator('#publication-results').waitFor({ state: 'visible' });
    assert.equal(await page.locator('#publication-rows tr').count(), 1);
    assert.equal(await page.locator('#publication-rows script, #publication-rows img').count(), 0, 'File content rendered as text');
    await page.locator('#publication-rows summary').first().click();
    assert.equal(await page.getByText('Atributo obligatorio ausente', { exact: true }).isVisible(), true);
    assert.equal(await page.getByText('Abizi: No comprobado', { exact: true }).isVisible(), true);
    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await page.locator('#publication-validate').isVisible(), true);
    assert.deepEqual(errors, [], 'No JavaScript errors');
    console.log('OK: six tabs, local catalog, stock panel, simulated history/orders, real corrupt upload, preview details, store checks, XSS escaping and mobile view.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
