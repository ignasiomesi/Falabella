window.Falabella = window.Falabella || {};
Falabella.Orders = (function () {
  'use strict';
  const labels = { pending: 'Pendiente', ready_to_ship: 'Listo para envío', shipped: 'Enviado', delivered: 'Entregado', canceled: 'Cancelado' };
  const state = { orders: [], store: 'all', status: 'all', search: '', loaded: false, loading: false };
  const $ = id => document.getElementById(id);
  const esc = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[char]));
  const present = value => value !== null && value !== undefined && String(value).trim() !== '';
  const statuses = order => [...new Set((Array.isArray(order.Statuses) ? order.Statuses : []).map(s => s.Status).filter(s => typeof s === 'string' && s))];
  const timestamp = value => typeof value === 'string' && value.trim() ? Date.parse(value.replace(' ', 'T')) : NaN;
  const date = value => Number.isFinite(timestamp(value)) ? new Date(timestamp(value)).toLocaleString('es-CL') : (present(value) ? String(value) : '—');
  function money(value, currency = 'CLP') {
    // GetOrders entrega GrandTotal como "8,990.00"; GetOrderItems usa "8990.00".
    const amount = typeof value === 'string' && /^-?\d{1,3}(,\d{3})+(\.\d+)?$/.test(value) ? value.replaceAll(',', '') : value;
    if (!present(amount) || !Number.isFinite(Number(amount))) return '—';
    try { return new Intl.NumberFormat('es-CL', { style: 'currency', currency }).format(Number(amount)); }
    catch { return `${value} ${currency}`; }
  }
  function variation(value) {
    try {
      const parsed = JSON.parse(value);
      const parts = [];
      if (typeof parsed?.color?.name === 'string') parts.push(`Color: ${parsed.color.name}`);
      if (typeof parsed?.size === 'string') parts.push(`Talla: ${parsed.size}`);
      return parts.length ? parts.join(' · ') : value;
    } catch { return value; }
  }
  const badge = status => `<span class="orders-badge orders-badge-${Object.hasOwn(labels, status) ? status : 'unknown'}">${esc(labels[status] || status)}</span>`;
  const badges = order => statuses(order).map(badge).join('') || '—';
  const field = (label, value) => `<div class="orders-detail-field"><dt>${esc(label)}</dt><dd>${esc(value)}</dd></div>`;
  let controller, returnFocus, oldOverflow;

  function render() {
    const orders = state.orders;
    $('orders-total').textContent = orders.length;
    $('orders-pending').textContent = orders.filter(o => { const s = statuses(o); return !s.includes('canceled') && (s.includes('pending') || s.includes('ready_to_ship')); }).length;
    $('orders-shipped').textContent = orders.filter(o => statuses(o).includes('shipped')).length;
    $('orders-delivered').textContent = orders.filter(o => statuses(o).includes('delivered')).length;
    const query = state.search.trim().toLowerCase();
    const filtered = orders.filter(o => (state.store === 'all' || o.store === state.store)
      && (state.status === 'all' || statuses(o).includes(state.status))
      && (!query || [o.OrderNumber, o.OrderId].some(v => String(v ?? '').toLowerCase().includes(query))));
    const canceled = orders.filter(o => statuses(o).includes('canceled')).length;
    $('orders-summary').textContent = `${filtered.length} de ${orders.length} órdenes cargadas · ${canceled} canceladas en la carga.`;
    $('orders-body').innerHTML = filtered.map(o => `<tr data-order-index="${orders.indexOf(o)}">
      <td><strong>${esc(o.OrderNumber || o.OrderId)}</strong><small>ID ${esc(o.OrderId)}</small></td>
      <td>${esc(o.store)}</td><td>${esc(date(o.CreatedAt))}</td><td>${badges(o)}</td>
      <td>${esc(o.ItemsCount ?? '—')}</td><td>${esc(money(o.GrandTotal))}</td><td>${esc(o.ShippingType || '—')}</td>
      <td>${esc(date(o.PromisedShippingTime))}</td><td><button class="btn btn-secondary" type="button" aria-label="Ver detalle de orden ${esc(o.OrderNumber || o.OrderId)}">Ver detalle</button></td></tr>`).join('')
      || '<tr><td colspan="9" class="orders-empty">No hay órdenes para los filtros seleccionados.</td></tr>';
  }

  async function load() {
    if (state.loading) return;
    state.loading = true;
    $('orders-refresh').disabled = true;
    $('view-orders').setAttribute('aria-busy', 'true');
    $('orders-summary').textContent = 'Cargando órdenes de las tres tiendas…';
    $('orders-warning').hidden = true;
    try {
      const response = await fetch('/api/get_orders.php', { cache: 'no-store' });
      const data = await response.json();
      if (!response.ok || !data.success || !Array.isArray(data.orders)) throw new Error('No se pudieron cargar las órdenes. Intenta actualizar nuevamente.');
      state.orders = data.orders.slice().sort((a, b) => (timestamp(b.CreatedAt) || 0) - (timestamp(a.CreatedAt) || 0));
      state.loaded = true;
      render();
      const failed = Object.entries(data.stores || {}).filter(([, result]) => !result.success).map(([store]) => store);
      if (failed.length) {
        $('orders-warning').textContent = `Carga incompleta de: ${failed.join(', ')}. Se muestran las órdenes disponibles.`;
        $('orders-warning').hidden = false;
      }
    } catch {
      if (state.loaded) {
        render();
        $('orders-warning').textContent = 'No se pudo actualizar. Se conservan los datos de la carga anterior.';
        $('orders-warning').hidden = false;
      } else {
        $('orders-summary').textContent = 'No se pudieron cargar las órdenes. Usa Actualizar para reintentar.';
        $('orders-body').innerHTML = '<tr><td colspan="9" class="orders-empty">No hay datos disponibles.</td></tr>';
      }
    } finally {
      state.loading = false;
      $('orders-refresh').disabled = false;
      $('view-orders').setAttribute('aria-busy', 'false');
    }
  }

  function closeDetail() {
    controller?.abort();
    $('orders-modal').classList.remove('open');
    $('orders-modal').setAttribute('aria-hidden', 'true');
    document.body.style.overflow = oldOverflow || '';
    returnFocus?.focus();
  }

  async function openDetail(order) {
    controller?.abort();
    const request = new AbortController();
    controller = request;
    returnFocus = document.activeElement;
    oldOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    $('orders-modal').classList.add('open');
    $('orders-modal').setAttribute('aria-hidden', 'false');
    $('orders-close').focus();
    $('orders-detail-title').textContent = `Orden ${order.OrderNumber || order.OrderId}`;
    $('orders-detail-summary').innerHTML = `<dl class="orders-detail-grid">${field('Tienda', order.store)}${field('ID de orden', order.OrderId)}${field('Estado', statuses(order).map(s => labels[s] || s).join(', ') || '—')}${field('Fecha', date(order.CreatedAt))}${field('Total', money(order.GrandTotal))}${field('Tipo de envío', order.ShippingType || '—')}${field('Despacho prometido', date(order.PromisedShippingTime))}</dl>`;
    $('orders-items').textContent = 'Cargando productos…';
    try {
      const params = new URLSearchParams({ store: order.store, order_id: order.OrderId });
      const response = await fetch(`/api/get_order_detail.php?${params}`, { signal: request.signal, cache: 'no-store' });
      const data = await response.json();
      if (!response.ok || !data.success || !Array.isArray(data.items)) throw new Error();
      if (request.signal.aborted) return;
      $('orders-items').innerHTML = data.items.map(item => {
        const fields = [['Sku', 'SKU'], ['ShopSku', 'SKU tienda'], ['Variation', 'Variación'], ['ItemPrice', 'Precio del ítem'], ['PaidPrice', 'Precio pagado'], ['Status', 'Estado'], ['DeliveryMethod', 'Método de entrega'], ['ShipmentProvider', 'Transportista']];
        return `<article class="orders-item">${present(item.Name) ? `<h4>${esc(item.Name)}</h4>` : ''}<dl class="orders-item-fields">${fields.filter(([key]) => present(item[key])).map(([key, label]) => field(label, key.endsWith('Price') ? money(item[key], item.Currency || 'CLP') : key === 'Status' ? labels[item[key]] || item[key] : key === 'Variation' ? variation(item[key]) : item[key])).join('')}</dl></article>`;
      }).join('') || '<p class="orders-empty">Esta orden no tiene productos disponibles.</p>';
    } catch {
      if (!request.signal.aborted) $('orders-items').textContent = 'No se pudieron cargar los productos. Cierra y vuelve a abrir el detalle para reintentar.';
    }
  }

  function init() {
    if (!$('view-orders')) return;
    $('tab-btn-orders').addEventListener('click', () => { if (!state.loaded) load(); });
    $('orders-refresh').addEventListener('click', load);
    $('orders-search').addEventListener('input', event => { state.search = event.target.value; if (state.loaded && !state.loading) render(); });
    for (const [attribute, key] of [['data-orders-store', 'store'], ['data-orders-status', 'status']]) {
      document.querySelectorAll(`[${attribute}]`).forEach(button => button.addEventListener('click', () => {
        state[key] = button.getAttribute(attribute);
        document.querySelectorAll(`[${attribute}]`).forEach(peer => { const active = peer === button; peer.classList.toggle('active', active); peer.setAttribute('aria-pressed', String(active)); });
        if (state.loaded && !state.loading) render();
      }));
    }
    $('orders-body').addEventListener('click', event => {
      const row = event.target.closest('[data-order-index]');
      if (row) openDetail(state.orders[Number(row.dataset.orderIndex)]);
    });
    $('orders-close').addEventListener('click', closeDetail);
    $('orders-modal').addEventListener('click', event => { if (event.target === $('orders-modal')) closeDetail(); });
    document.addEventListener('keydown', event => {
      if (!$('orders-modal').classList.contains('open')) return;
      if (event.key === 'Escape') closeDetail();
      if (event.key === 'Tab') { event.preventDefault(); $('orders-close').focus(); }
    });
  }
  return { init };
})();
