// Local endpoint rejections only. No uploaded file: missing uploads cannot send.
const assert = require('node:assert/strict');
(async () => {
  const base = 'http://localhost:8080/api/'; let checks = 0;
  const check = (value, message) => { assert(value, message); checks++; };
  let r = await fetch(base + 'publication_publish.php');
  check(r.status === 405, 'publish requires POST');
  r = await fetch(base + 'publication_publish.php', { method: 'POST' });
  check(r.status === 403, 'publish requires confirmation header');
  const post = body => fetch(base + 'publication_publish.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1' }, body: new URLSearchParams(body) });
  for (const key of ['xml', 'Action', 'OperatorCode', 'API_URL', 'UserID', 'api_key', 'Signature', 'Status', 'normalized_data']) {
    r = await post({ store: 'CrazyFamily', confirm: 'PUBLICAR', [key]: 'untrusted' });
    check(r.status === 422 && (await r.json()).success === false, key + ' rejected');
  }
  r = await post({ 'store[]': 'CrazyFamily', confirm: 'PUBLICAR' });
  check(r.status === 422, 'store array rejected');
  r = await post({ store: 'CrazyFamily', confirm: 'PUBLICAR' });
  const missingFile = await r.json();
  check(r.status === 422 && missingFile.success === false, 'Uploaded file required before any transport');
  r = await fetch(base + 'publication_feed_status.php', { method: 'POST' });
  check(r.status === 405, 'FeedStatus read only');
  r = await fetch(base + 'publication_feed_status.php?store=CrazyFamily&feed_id=invalid');
  check(r.status === 422, 'invalid FeedID rejected before HTTP');
  r = await fetch(base + 'publication_publish_all.php');
  check(r.status === 405, 'mass requires POST');
  r = await fetch(base + 'publication_publish_all.php', { method: 'POST' });
  check(r.status === 403, 'mass requires confirmation header');
  const postAll = (body, headers = {}) => fetch(base + 'publication_publish_all.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1', ...headers }, body: new URLSearchParams(body) });
  for (const key of ['stores', 'store', 'xml', 'Action', 'readiness', 'OperatorCode']) {
    r = await postAll({ confirm: 'PUBLICAR_TODAS', [key]: 'untrusted' });
    check(r.status === 422, 'mass rejects ' + key);
  }
  r = await postAll({ confirm: 'PUBLICAR' });
  check(r.status === 422, 'mass token differs');
  r = await postAll({ confirm: 'PUBLICAR_TODAS' }, { Origin: 'https://foreign.invalid' });
  check(r.status === 403, 'mass rejects foreign origin');
  r = await postAll({ confirm: 'PUBLICAR_TODAS' });
  check(r.status === 422 && (await r.json()).error.includes('plantilla'), 'mass requires uploaded file');
  r = await fetch(base + 'publication_image.php');
  check(r.status === 405, 'Image requires POST');
  r = await fetch(base + 'publication_image.php', { method: 'POST' });
  check(r.status === 403, 'Image requires confirmation header');
  const imagePost = body => fetch(base + 'publication_image.php', { method: 'POST', headers: { 'X-Publication-Confirm': '1' }, body: new URLSearchParams(body) });
  for (const key of ['xml', 'Action', 'OperatorCode', 'api_key', 'Signature', 'images', 'ready']) {
    r = await imagePost({ store: 'CrazyFamily', confirm: 'PUBLICAR_IMAGENES', [key]: 'bad' });
    check(r.status === 422, 'Image rejects ' + key);
  }
  r = await imagePost({ store: 'CrazyFamily', confirm: 'PUBLICAR_IMAGENES' });
  check(r.status === 422 && (await r.json()).success === false, 'Image requires uploaded file; zero transport');
  console.log(`${checks} comprobaciones de límites HTTP locales correctas. Sin archivo ni envíos externos.`);
})().catch(error => { console.error(error); process.exitCode = 1; });
