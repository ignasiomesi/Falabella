/**
 * duplicate.js — Módulo de Duplicación Masiva de Productos
 *
 * Responsabilidades:
 *  1. Validar el formulario #dup-form en el cliente antes del submit.
 *  2. Parsear los textareas (SKUs y precios) limpiando espacios y líneas vacías.
 *  3. Armar el payload JSON y enviarlo vía fetch POST a duplicate.php.
 *  4. Manejar estados de carga (spinner, barra de progreso, bloqueo del botón).
 *  5. Renderizar la respuesta del backend en la consola de resultados.
 *  6. Gestionar el Dry-Run badge visual y el resumen de configuración.
 *
 * No usa dependencias externas. ES2020+. Integrado con el diseño del sistema.
 *
 * @module duplicate
 */

'use strict';

// ─────────────────────────────────────────────────────────────────────────────
// 0. REFERENCIAS AL DOM
// ─────────────────────────────────────────────────────────────────────────────

const dupForm            = document.getElementById('dup-form');
const dupPrefixInput     = document.getElementById('dup-prefix');
const dupPreviewText     = document.getElementById('dup-preview-text');
const dupSkusInput       = document.getElementById('dup-skus');
const dupPricesInput     = document.getElementById('dup-prices');
const dupSkuCount        = document.getElementById('dup-sku-count');
const dupPricesCount     = document.getElementById('dup-prices-count');
const dupDryRunChk       = document.getElementById('dup-dryrun');
const dupDryRunBadge     = document.getElementById('dup-dryrun-badge');
const dupConfigSummary   = document.getElementById('dup-config-summary');
const btnDupSubmit       = document.getElementById('btn-dup-submit');
const dupSubmitLabel     = document.getElementById('dup-submit-label');
const btnSelectAllStores = document.getElementById('dup-btn-select-all-stores');

// Progreso
const dupProgressCard    = document.getElementById('dup-progress-card');
const dupProgressTitle   = document.getElementById('dup-progress-title');
const dupProgressSubtitle= document.getElementById('dup-progress-subtitle');
const dupProgressBar     = document.getElementById('dup-progress-bar');
const dupProgressStep    = document.getElementById('dup-progress-step');
const dupProgressPercent = document.getElementById('dup-progress-percent');
const dupProgressBadge   = document.getElementById('dup-progress-badge');

// Consola de resultados
const dupResultsBox      = document.getElementById('dup-results-box');
const dupResultsMetrics  = document.getElementById('dup-results-metrics');
const dupResultsOutput   = document.getElementById('dup-results-output');
const btnCloseConsole    = document.getElementById('btn-close-dup-console');
const btnDupCopy         = document.getElementById('btn-dup-copy');

// ─────────────────────────────────────────────────────────────────────────────
// 1. HELPERS DE PARSING
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Parsea el textarea de SKUs:
 * - Divide por salto de línea.
 * - Filtra líneas vacías o que empiezan con '#'.
 * - Trim de cada token.
 * @param {string} raw - Contenido crudo del textarea.
 * @returns {string[]} Lista limpia de SKUs.
 */
function parseSkuList(raw) {
  return raw
    .split(/\r?\n/)
    .map(s => s.trim())
    .filter(s => s !== '' && !s.startsWith('#'));
}

/**
 * Parsea el textarea de precios (formato SKU=PRECIO):
 * - Ignora líneas malformadas o sin '='.
 * - Valida que el precio sea un entero positivo.
 * @param {string} raw - Contenido crudo del textarea.
 * @returns {Object.<string, number>} Mapa SKU → precio.
 */
function parsePriceMap(raw) {
  const map = {};
  const lines = raw.split(/\r?\n/).map(s => s.trim()).filter(s => s !== '' && !s.startsWith('#'));

  for (const line of lines) {
    const eqIdx = line.indexOf('=');
    if (eqIdx < 1) continue;

    const sku   = line.slice(0, eqIdx).trim();
    const price = parseInt(line.slice(eqIdx + 1).trim(), 10);

    if (sku && !isNaN(price) && price > 0) {
      map[sku] = price;
    }
  }

  return map;
}

/**
 * Obtiene las tiendas seleccionadas desde los checkboxes [name=dup_stores].
 * @returns {string[]} Lista de nombres de tienda.
 */
function getSelectedStores() {
  return [...document.querySelectorAll('input[name="dup_stores"]:checked')]
    .map(cb => cb.value);
}

/**
 * Obtiene la modalidad de stock seleccionada.
 * @returns {'mirror'|'independent'}
 */
function getStockMode() {
  const radio = document.querySelector('input[name="dup_stock_mode"]:checked');
  return /** @type {'mirror'|'independent'} */ (radio?.value ?? 'independent');
}

// ─────────────────────────────────────────────────────────────────────────────
// 2. ACTUALIZACIONES REACTIVAS DE LA UI
// ─────────────────────────────────────────────────────────────────────────────

/** Actualiza la vista previa del nuevo SKU según el prefijo ingresado. */
function updatePrefixPreview() {
  if (!dupPreviewText) return;
  const prefix = dupPrefixInput?.value.trim() ?? '';
  const firstSku = parseSkuList(dupSkusInput?.value ?? '')[0] ?? 'C-333';
  dupPreviewText.textContent = prefix ? `${prefix}${firstSku}` : `(prefijo)${firstSku}`;
}

/** Actualiza el badge con el conteo de SKUs ingresados. */
function updateSkuCount() {
  const skus = parseSkuList(dupSkusInput?.value ?? '');
  if (dupSkuCount) {
    dupSkuCount.textContent = `${skus.length} SKU${skus.length !== 1 ? 's' : ''}`;
  }
  updatePrefixPreview();
  updateConfigSummary();
}

/** Actualiza el badge con el conteo de overrides de precio. */
function updatePricesCount() {
  const map = parsePriceMap(dupPricesInput?.value ?? '');
  const count = Object.keys(map).length;
  if (dupPricesCount) {
    dupPricesCount.textContent = `${count} override${count !== 1 ? 's' : ''}`;
  }
  updateConfigSummary();
}

/** Sincroniza el badge y el estilo visual del Dry-Run checkbox. */
function updateDryRunBadge() {
  if (!dupDryRunBadge) return;
  const active = dupDryRunChk?.checked ?? true;

  dupDryRunBadge.textContent = active ? 'ACTIVO' : 'DESACTIVADO';
  dupDryRunBadge.style.background = active ? '#FEF9C3' : '#FEE2E2';
  dupDryRunBadge.style.color      = active ? '#713F12' : '#991B1B';
  dupDryRunBadge.style.border     = active ? '1px solid #FDE68A' : '1px solid #FECACA';

  if (dupSubmitLabel) {
    dupSubmitLabel.textContent = active ? '🧪 Simular Duplicación (Dry-Run)' : '🚀 Procesar y Enviar a Falabella';
  }

  updateConfigSummary();
}

/** Renderiza el resumen de configuración sobre el botón submit. */
function updateConfigSummary() {
  if (!dupConfigSummary) return;

  const skus    = parseSkuList(dupSkusInput?.value ?? '');
  const stores  = getSelectedStores();
  const dryRun  = dupDryRunChk?.checked ?? true;
  const mode    = getStockMode();
  const prefix  = dupPrefixInput?.value.trim() ?? '';

  if (skus.length === 0 || !prefix || stores.length === 0) {
    dupConfigSummary.innerHTML = '';
    return;
  }

  const totalOps = skus.length * stores.length;
  const modeLabel = mode === 'mirror' ? '🪞 Stock espejo' : '📦 Stock 0';
  const dryLabel  = dryRun
    ? '<span style="color:#92400E;background:#FEF9C3;padding:1px 6px;border-radius:4px;font-size:11px;">DRY-RUN</span>'
    : '<span style="color:#166534;background:#DCFCE7;padding:1px 6px;border-radius:4px;font-size:11px;">REAL</span>';

  dupConfigSummary.innerHTML = `
    <span>
      Generará <strong>${skus.length} duplicado${skus.length !== 1 ? 's'  : ''}</strong>
      en <strong>${stores.length} tienda${stores.length !== 1 ? 's' : ''}</strong>
      = <strong>${totalOps} operación${totalOps !== 1 ? 'es' : ''}</strong> ·
      ${modeLabel} · ${dryLabel}
    </span>
  `;
}

// ─────────────────────────────────────────────────────────────────────────────
// 3. ESTADO DE CARGA / PROGRESO
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Muestra u oculta el estado de carga del formulario.
 * @param {boolean} loading
 */
function setLoadingState(loading) {
  if (!btnDupSubmit) return;

  btnDupSubmit.disabled = loading;
  const spinner = btnDupSubmit.querySelector('.spinner');
  if (spinner) spinner.style.display = loading ? 'inline-block' : 'none';
}

/**
 * Actualiza la barra de progreso animada.
 * @param {number} percent - Valor entre 0 y 100.
 * @param {string} stepText - Texto de la etapa actual.
 */
function setProgress(percent, stepText = '') {
  if (dupProgressBar) dupProgressBar.style.width = `${Math.min(100, percent)}%`;
  if (dupProgressPercent) dupProgressPercent.textContent = `${Math.round(percent)}%`;
  if (stepText && dupProgressStep) dupProgressStep.textContent = stepText;
}

/** Muestra la tarjeta de progreso. */
function showProgressCard(title = 'Procesando duplicación…', subtitle = '') {
  if (!dupProgressCard) return;
  if (dupProgressTitle) dupProgressTitle.textContent = title;
  if (dupProgressSubtitle && subtitle) dupProgressSubtitle.textContent = subtitle;
  if (dupProgressBadge) dupProgressBadge.textContent = 'En curso';
  setProgress(5, 'Iniciando…');
  dupProgressCard.style.display = 'block';
  dupProgressCard.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

/** Oculta la tarjeta de progreso. */
function hideProgressCard() {
  if (dupProgressCard) dupProgressCard.style.display = 'none';
}

// ─────────────────────────────────────────────────────────────────────────────
// 4. RENDERIZADO DE RESULTADOS
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Renderiza las métricas rápidas (chips) en la consola.
 * @param {Object} data - Datos del backend.
 */
function renderMetrics(data) {
  if (!dupResultsMetrics) return;

  const chips = [];

  if (typeof data.total_skus === 'number') {
    chips.push({ label: 'SKUs procesados', value: data.total_skus, color: '#3B82F6' });
  }
  if (typeof data.success_count === 'number') {
    chips.push({ label: 'Éxitos', value: data.success_count, color: '#22C55E' });
  }
  if (typeof data.error_count === 'number' && data.error_count > 0) {
    chips.push({ label: 'Errores', value: data.error_count, color: '#EF4444' });
  }
  if (Array.isArray(data.feed_ids) && data.feed_ids.length > 0) {
    chips.push({ label: 'Feed IDs', value: data.feed_ids.length, color: '#8B5CF6' });
  }
  if (data.dry_run) {
    chips.push({ label: 'Modo Dry-Run', value: 'Activo', color: '#F59E0B' });
  }

  dupResultsMetrics.innerHTML = chips.map(c => `
    <div class="metric-chip" style="border-color:${c.color}20;background:${c.color}10;">
      <span class="metric-chip-value" style="color:${c.color};">${c.value}</span>
      <span class="metric-chip-label">${c.label}</span>
    </div>
  `).join('');
}

/**
 * Muestra la consola de resultados con el output formateado.
 * @param {Object} data - Respuesta completa del backend.
 * @param {boolean} isError - Si es un error a nivel de red/HTTP.
 */
function showResults(data, isError = false) {
  hideProgressCard();

  if (!dupResultsBox || !dupResultsOutput) return;

  // Métricas rápidas
  if (!isError) renderMetrics(data);

  // Contenido principal
  let output;
  if (data.payload_xml && typeof data.payload_xml === 'string') {
    // Mostrar el XML formateado como texto plano
    output = data.payload_xml;
  } else {
    output = JSON.stringify(data, null, 2);
  }

  dupResultsOutput.textContent = output;
  dupResultsBox.style.display  = 'block';
  dupResultsBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
}

// ─────────────────────────────────────────────────────────────────────────────
// 5. VALIDACIÓN DEL FORMULARIO
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Valida el formulario antes del submit.
 * @returns {{ valid: boolean, message: string }}
 */
function validateForm() {
  const prefix = dupPrefixInput?.value.trim() ?? '';
  const skus   = parseSkuList(dupSkusInput?.value ?? '');
  const stores = getSelectedStores();

  if (!prefix) {
    dupPrefixInput?.focus();
    return { valid: false, message: 'El campo "Prefijo del nuevo SKU" es obligatorio.' };
  }
  if (prefix.length > 20) {
    return { valid: false, message: 'El prefijo no puede superar los 20 caracteres.' };
  }
  if (skus.length === 0) {
    dupSkusInput?.focus();
    return { valid: false, message: 'Debes ingresar al menos un SKU original.' };
  }
  if (skus.length > 500) {
    return { valid: false, message: 'Máximo 500 SKUs por operación.' };
  }
  if (stores.length === 0) {
    return { valid: false, message: 'Selecciona al menos una tienda objetivo.' };
  }

  return { valid: true, message: '' };
}

// ─────────────────────────────────────────────────────────────────────────────
// 6. ENVÍO AL BACKEND
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Construye el payload JSON y lo envía al backend duplicate.php.
 */
async function submitDuplication() {
  // ── Validación ────────────────────────────────────────────────────────────
  const { valid, message } = validateForm();
  if (!valid) {
    alert(message);
    return;
  }

  // ── Construir payload ─────────────────────────────────────────────────────
  const prefix    = dupPrefixInput.value.trim();
  const skus      = parseSkuList(dupSkusInput.value);
  const priceMap  = parsePriceMap(dupPricesInput?.value ?? '');
  const stores    = getSelectedStores();
  const stockMode = getStockMode();
  const dryRun    = dupDryRunChk?.checked ?? true;

  /** @type {Object} */
  const payload = {
    prefix,
    skus,
    price_overrides: priceMap,
    stores,
    stock_mode: stockMode,
    dry_run: dryRun,
  };

  // ── Actualizar UI → estado de carga ──────────────────────────────────────
  setLoadingState(true);
  dupResultsBox && (dupResultsBox.style.display = 'none');
  dupResultsMetrics && (dupResultsMetrics.innerHTML = '');

  const dryLabel = dryRun ? 'Simulando (Dry-Run)' : 'Enviando a Falabella';
  showProgressCard(
    `${dryLabel} · ${skus.length} SKU${skus.length !== 1 ? 's' : ''}…`,
    `Consultando ${skus.length} producto${skus.length !== 1 ? 's' : ''} en ${stores.length} tienda${stores.length !== 1 ? 's' : ''}. Por favor mantén esta pestaña abierta.`
  );

  // Simular progreso visual durante la petición
  let simulatedPercent = 5;
  const progressInterval = setInterval(() => {
    simulatedPercent = Math.min(simulatedPercent + Math.random() * 8, 88);
    setProgress(simulatedPercent, simulatedPercent < 30 ? 'Extrayendo datos de productos…' : simulatedPercent < 60 ? 'Generando payload XML…' : 'Despachando feeds…');
  }, 600);

  // ── Fetch POST ────────────────────────────────────────────────────────────
  let responseData;
  try {
    const response = await fetch('/modules/catalog/backend/duplicate.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept':        'application/json',
        'X-Requested-With': 'XMLHttpRequest',
      },
      body: JSON.stringify(payload),
    });

    clearInterval(progressInterval);
    setProgress(95, 'Procesando respuesta…');

    // Intentar parsear JSON; si falla, mostrar el texto crudo
    let rawText = '';
    try {
      rawText = await response.text();
      responseData = JSON.parse(rawText);
    } catch {
      responseData = {
        success: false,
        message: `Error parseando respuesta del servidor (HTTP ${response.status})`,
        raw: rawText,
      };
    }

    setProgress(100, 'Completado');
    await new Promise(r => setTimeout(r, 300)); // pequeña pausa visual

    showResults(responseData, !responseData.success);

  } catch (networkError) {
    clearInterval(progressInterval);
    setProgress(0, 'Error de red');

    responseData = {
      success: false,
      message: `Error de red: ${networkError.message}`,
    };
    showResults(responseData, true);
  } finally {
    setLoadingState(false);
    if (dupProgressBadge) {
      dupProgressBadge.textContent = responseData?.success ? 'Completado' : 'Error';
      dupProgressBadge.style.background = responseData?.success ? '#DCFCE7' : '#FEE2E2';
      dupProgressBadge.style.color      = responseData?.success ? '#166534' : '#991B1B';
    }
  }
}

// ─────────────────────────────────────────────────────────────────────────────
// 7. EVENT LISTENERS
// ─────────────────────────────────────────────────────────────────────────────

// Submit del formulario
dupForm?.addEventListener('submit', (e) => {
  e.preventDefault();
  submitDuplication();
});

// Actualización reactiva del preview de prefijo
dupPrefixInput?.addEventListener('input', updatePrefixPreview);

// Contador de SKUs
dupSkusInput?.addEventListener('input', updateSkuCount);

// Contador de precios
dupPricesInput?.addEventListener('input', updatePricesCount);

// Badge del Dry-Run
dupDryRunChk?.addEventListener('change', updateDryRunBadge);

// Marcar/desmarcar todas las tiendas
btnSelectAllStores?.addEventListener('click', () => {
  const checkboxes = document.querySelectorAll('input[name="dup_stores"]');
  const allChecked = [...checkboxes].every(cb => cb.checked);
  checkboxes.forEach(cb => { cb.checked = !allChecked; });
  btnSelectAllStores.textContent = allChecked ? 'Marcar todas' : 'Desmarcar todas';
  updateConfigSummary();
});

// Cierre de consola
btnCloseConsole?.addEventListener('click', () => {
  if (dupResultsBox) dupResultsBox.style.display = 'none';
  if (dupResultsMetrics) dupResultsMetrics.innerHTML = '';
});

// Copiar output al portapapeles
btnDupCopy?.addEventListener('click', async () => {
  const text = dupResultsOutput?.textContent ?? '';
  try {
    await navigator.clipboard.writeText(text);
    const original = btnDupCopy.textContent;
    btnDupCopy.textContent = '✅ Copiado';
    setTimeout(() => { btnDupCopy.textContent = original; }, 1800);
  } catch {
    btnDupCopy.textContent = '❌ Error';
    setTimeout(() => { btnDupCopy.textContent = '📋 Copiar'; }, 1800);
  }
});

// Radios de stock mode → actualizar resumen
document.querySelectorAll('input[name="dup_stock_mode"]').forEach(r => {
  r.addEventListener('change', updateConfigSummary);
});

// Checkboxes de tiendas → actualizar resumen
document.querySelectorAll('input[name="dup_stores"]').forEach(cb => {
  cb.addEventListener('change', updateConfigSummary);
});

// ─────────────────────────────────────────────────────────────────────────────
// 8. INICIALIZACIÓN
// ─────────────────────────────────────────────────────────────────────────────

/** Inicializa la UI con los valores por defecto. */
function initDuplicateModule() {
  updateDryRunBadge();
  updateSkuCount();
  updatePricesCount();
  updateConfigSummary();

  // Placeholder de prefijo vacío → mostrar ejemplo
  if (dupPrefixInput && !dupPrefixInput.value) {
    updatePrefixPreview();
  }
}

// Ejecutar inicialización cuando el DOM esté listo
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initDuplicateModule);
} else {
  initDuplicateModule();
}
