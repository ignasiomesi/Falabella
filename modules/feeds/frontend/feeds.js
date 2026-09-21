/**
 * feeds.js — Módulo de Historial de Feeds
 * Maneja consulta de envíos recientes a Falabella Seller Center y visualización de detalles.
 */
window.Falabella = window.Falabella || {};

Falabella.Feeds = (function () {
  'use strict';
  const {
    ALL_STORES, API, State, DOM, $,
    escHtml, cleanTitle, fmtPrice, fmtNumber, fmtDate,
    showToast, setStatus
  } = Falabella.Core;

  // ── Event Listeners Principales ─────────────────────────────────────────────

  function escapeText(value) {
    return String(value ?? '').replace(/[&<>"']/g, character => ({
      '&': '&amp;',
      '<': '&lt;',
      '>': '&gt;',
      '"': '&quot;',
      "'": '&#39;'
    }[character]));
  }

  function formatFeedDate(value) {
    if (!value) return '—';
    const date = new Date(value.replace(' ', 'T'));
    if (Number.isNaN(date.getTime())) return String(value);
    const pad = n => String(n).padStart(2, '0');
    return `${pad(date.getDate())}-${pad(date.getMonth() + 1)}-${date.getFullYear()} ${pad(date.getHours())}:${pad(date.getMinutes())}:${pad(date.getSeconds())}`;
  }

  function formatFeedSource(value) {
    if (value == null || value === '') return '—';
    const normalized = String(value).trim().toLowerCase();
    const map = {
      xlsx: 'XLSX',
      api: 'API',
      csv: 'CSV',
    };
    return map[normalized] || String(value).trim();
  }

  function getFeedStatusBadge(status) {
    const labelMap = {
      Finished: ['Finalizado', 'status-badge status-success'],
      Processing: ['Procesando', 'status-badge status-processing'],
      Queued: ['En cola', 'status-badge status-queued'],
      Canceled: ['Cancelado', 'status-badge status-canceled'],
      Error: ['Error', 'status-badge status-error'],
    };

    const entry = labelMap[status] || ['Desconocido', 'status-badge status-queued'];
    return `<span class="${entry[1]}">${escapeText(entry[0])}</span>`;
  }

  function classifyFeedAction(action) {
    const value = String(action || '').trim();
    const normalized = value.toLowerCase();
    if (normalized === 'productcreate') return { key: 'ProductCreate', label: 'Carga Prod' };
    if (normalized === 'productupdate') return { key: 'ProductUpdate', label: 'Actualización' };
    if (normalized === 'productremove') return { key: 'ProductRemove', label: 'Eliminación' };
    if (normalized === 'image') return { key: 'Image', label: 'Imágenes' };
    if (normalized === 'updatestock') return { key: 'UpdateStock', label: 'Carga Stock' };
    return { key: 'Other', label: value || 'Otros' };
  }

  function getFeedCreationTimestamp(value) {
    if (value == null || String(value).trim() === '') return Number.NEGATIVE_INFINITY;
    const rawValue = String(value).trim();
    const parsedDate = new Date(rawValue.includes(' ') ? rawValue.replace(' ', 'T') : rawValue);
    const timestamp = parsedDate.getTime();
    return Number.isFinite(timestamp) ? timestamp : Number.NEGATIVE_INFINITY;
  }

  function getFeedDisplayStatus(feed) {
    const hasFailures = Number(feed.failed_records || 0) > 0 || (Array.isArray(feed.errors) && feed.errors.length > 0);
    if (feed.status === 'Finished' && !hasFailures) return ['Exitoso', 'status-badge status-success'];
    if (feed.status === 'Processing') return ['Procesando', 'status-badge status-processing'];
    if (feed.status === 'Queued') return ['En cola', 'status-badge status-queued'];
    if (feed.status === 'Canceled') return ['Cancelado', 'status-badge status-canceled'];
    if (feed.status === 'Error' || hasFailures) return ['Fallido', 'status-badge status-error'];
    return [String(feed.status || 'Desconocido'), 'status-badge status-queued'];
  }

  function getFeedStatusBadgeForFeed(feed) {
    const [label, className] = getFeedDisplayStatus(feed);
    return `<span class="${className}">${escapeText(label)}</span>`;
  }

  function getFeedStatusLabel(feed) {
    return getFeedDisplayStatus(feed)[0];
  }

  function sortFeedRows(feeds) {
    const direction = State.feedSortDirection === 'asc' ? 1 : -1;
    return feeds
      .map((feed, index) => ({ feed, index }))
      .sort((first, second) => {
        let result = 0;

        if (State.feedSortKey === 'created') {
          const firstDate = getFeedCreationTimestamp(first.feed.creation_date);
          const secondDate = getFeedCreationTimestamp(second.feed.creation_date);
          const firstValid = firstDate !== Number.NEGATIVE_INFINITY;
          const secondValid = secondDate !== Number.NEGATIVE_INFINITY;
          if (firstValid !== secondValid) return firstValid ? -1 : 1;
          result = firstDate - secondDate;
        } else if (State.feedSortKey === 'total') {
          const firstTotal = Number(first.feed.total_records);
          const secondTotal = Number(second.feed.total_records);
          const firstValid = Number.isFinite(firstTotal) && firstTotal >= 0;
          const secondValid = Number.isFinite(secondTotal) && secondTotal >= 0;
          if (firstValid !== secondValid) return firstValid ? -1 : 1;
          if (firstValid) result = firstTotal - secondTotal;
        } else if (State.feedSortKey === 'status') {
          result = getFeedStatusLabel(first.feed).localeCompare(getFeedStatusLabel(second.feed), 'es', { sensitivity: 'base' });
        }

        return result === 0 ? first.index - second.index : result * direction;
      })
      .map(item => item.feed);
  }

  function updateFeedSortIndicators() {
    document.querySelectorAll('[data-feed-sort]').forEach(button => {
      const isActive = button.dataset.feedSort === State.feedSortKey;
      button.classList.toggle('active', isActive);
      const indicator = button.querySelector('.feed-sort-indicator');
      if (indicator) indicator.textContent = isActive ? (State.feedSortDirection === 'asc' ? '↑' : '↓') : '↕';
    });
  }

  function formatFeedTotal(value) {
    if (value == null || value === '') return '-';
    const total = Number(value);
    if (!Number.isFinite(total) || total < 0) return '-';
    return `${total.toLocaleString('es-CL')} ${total === 1 ? 'producto' : 'productos'}`;
  }

  function getFeedErrorMessage(feed) {
    if (!feed) return '';
    if (Array.isArray(feed.errors) && feed.errors.length > 0) {
      return feed.errors.join(' | ');
    }
    if (feed.failed_records > 0) {
      return 'Falabella reportó errores en este envío';
    }
    return '';
  }

  function openFeedDetailModal(store, feedId) {
    if (!DOM.modalFeedDetail || !DOM.feedDetailContent) return;

    DOM.modalFeedDetail.classList.add('open');
    DOM.modalFeedDetail.setAttribute('aria-hidden', 'false');
    DOM.feedDetailContent.innerHTML = '<div class="feed-loading-state">Cargando detalle del feed…</div>';

    fetch(`${API.getFeedDetail}?store=${encodeURIComponent(store)}&feed_id=${encodeURIComponent(feedId)}`)
      .then(async response => {
        const data = await response.json();

        if (!data.success) {
          DOM.feedDetailContent.innerHTML = `
            <div class="feed-empty-state">
              <h3>Error al cargar detalle</h3>
              <p>${escapeText(data.message || 'No se pudo cargar el detalle del feed.')}</p>
            </div>
          `;
          return;
        }

        const feed = data;
        const hasErrors = Number(feed.failed_records || 0) > 0 || Array.isArray(feed.errors) && feed.errors.length > 0;

        DOM.feedDetailContent.innerHTML = `
          <div class="feed-detail-grid">
            <div class="feed-detail-row"><span class="label">Tienda</span><strong>${escapeText(feed.store || store)}</strong></div>
            <div class="feed-detail-row"><span class="label">Feed ID</span><strong>${escapeText(feed.feed_id || feedId)}</strong></div>
            <div class="feed-detail-row"><span class="label">Acción</span><strong>${escapeText(feed.action || '—')}</strong></div>
            <div class="feed-detail-row"><span class="label">Fuente</span><strong>${escapeText(formatFeedSource(feed.source))}</strong></div>
            <div class="feed-detail-row"><span class="label">Estado</span>${getFeedStatusBadgeForFeed(feed)}</div>
            <div class="feed-detail-row"><span class="label">Fecha creación</span><strong>${escapeText(formatFeedDate(feed.creation_date))}</strong></div>
            <div class="feed-detail-row"><span class="label">Fecha actualización</span><strong>${escapeText(formatFeedDate(feed.updated_date))}</strong></div>
            <div class="feed-detail-row"><span class="label">Total</span><strong>${Number(feed.total_records || 0)}</strong></div>
            <div class="feed-detail-row"><span class="label">Procesados</span><strong>${Number(feed.processed_records || 0)}</strong></div>
            <div class="feed-detail-row"><span class="label">Fallidos</span><strong>${Number(feed.failed_records || 0)}</strong></div>
          </div>
          ${hasErrors ? `
            <div class="feed-alert-box">
              <strong>Falabella reportó errores en este envío</strong>
              <ul>
                ${(Array.isArray(feed.errors) ? feed.errors : [getFeedErrorMessage(feed)]).filter(Boolean).map(item => `<li>${escapeText(item)}</li>`).join('') || '<li>Sin errores detallados.</li>'}
              </ul>
            </div>
          ` : ''}
        `;
      })
      .catch(error => {
        DOM.feedDetailContent.innerHTML = `
          <div class="feed-empty-state">
            <h3>Error al cargar detalle</h3>
            <p>${escapeText(error.message || 'No se pudo consultar el detalle del feed.')}</p>
          </div>
        `;
      });
  }

  function closeFeedDetailModal() {
    if (!DOM.modalFeedDetail) return;
    DOM.modalFeedDetail.classList.remove('open');
    DOM.modalFeedDetail.setAttribute('aria-hidden', 'true');
  }

  function renderFeedHistory() {
    if (!DOM.feedHistoryBody || !DOM.feedHistoryStatus) return;

    const feeds = State.feedHistoryFeeds;
    const selectedStore = document.querySelector('.toggle-btn[data-feed-store].active')
      ? document.querySelector('.toggle-btn[data-feed-store].active').dataset.feedStore
      : 'all';
    const searchQuery = State.feedSearchQuery.trim().toLowerCase();
    const filteredFeeds = feeds.filter(feed => {
      const actionType = classifyFeedAction(feed.action);
      const sameStore = selectedStore === 'all' || feed.store === selectedStore;
      const sameFeedId = !searchQuery || String(feed.feed_id || '').toLowerCase().includes(searchQuery);
      return sameStore && sameFeedId && actionType.key === State.feedType;
    });
    const sortedFeeds = sortFeedRows(filteredFeeds);
    updateFeedSortIndicators();

    if (filteredFeeds.length === 0 && searchQuery) {
      DOM.feedHistoryStatus.textContent = 'No se encontraron feeds con esa búsqueda.';
      DOM.feedHistoryStatus.className = 'feed-history-status info';
    } else if (State.feedHistoryStoreFailures.length > 0) {
      const failuresText = State.feedHistoryStoreFailures.map(([name, info]) => `${name}: ${info.error || 'Error desconocido'}`).join(' • ');
      DOM.feedHistoryStatus.textContent = `Se muestran los feeds disponibles. Hubo errores en: ${failuresText}`;
      DOM.feedHistoryStatus.className = 'feed-history-status warning';
    } else if (filteredFeeds.length === 0) {
      DOM.feedHistoryStatus.textContent = 'Sin feeds recientes';
      DOM.feedHistoryStatus.className = 'feed-history-status info';
    } else {
      DOM.feedHistoryStatus.textContent = 'Actualización correcta';
      DOM.feedHistoryStatus.className = 'feed-history-status success';
    }

    if (filteredFeeds.length === 0) {
      DOM.feedHistoryBody.innerHTML = `
        <tr>
          <td colspan="7">
            <div class="feed-empty-state">
              <h3>${searchQuery ? 'No se encontraron feeds con esa búsqueda.' : 'Sin feeds recientes'}</h3>
              <p>${searchQuery ? 'Prueba con otro Feed ID o limpia la búsqueda.' : 'No hay resultados para la combinación de filtros elegida.'}</p>
            </div>
          </td>
        </tr>
      `;
      return;
    }

    DOM.feedHistoryBody.innerHTML = sortedFeeds.map(feed => {
        const feedId = String(feed.feed_id || '—');
        const shortId = feedId.length > 18 ? `${feedId.slice(0, 8)}…${feedId.slice(-8)}` : feedId;
        const hasAlerts = Number(feed.failed_records || 0) > 0 || (Array.isArray(feed.errors) && feed.errors.length > 0);
        const rowClass = hasAlerts ? 'feed-row-alert' : '';
        const failedRecords = Number(feed.failed_records || 0);
        const technicalError = feed.status === 'Error' && failedRecords === 0;
        const detailMessage = failedRecords > 0
          ? `${failedRecords} ${failedRecords === 1 ? 'falló' : 'fallaron'} por algunos errores`
          : technicalError
            ? 'El envío reportó un error'
            : '';

        return `
          <tr class="${rowClass}">
            <td>${getFeedStatusBadgeForFeed(feed)}</td>
            <td class="feed-detail-cell">
              <strong>Feed ID: <span class="feed-id-cell" title="${escapeText(feedId)}">${escapeText(shortId)}</span></strong>
              ${detailMessage ? `<span class="feed-error-summary">${hasAlerts ? '⚠ ' : ''}${escapeText(detailMessage)}</span>` : ''}
            </td>
            <td>${escapeText(formatFeedTotal(feed.total_records))}</td>
            <td>${escapeText(feed.store || '—')}</td>
            <td>${escapeText(formatFeedSource(feed.source))}</td>
            <td>${escapeText(formatFeedDate(feed.creation_date))}</td>
            <td><button class="btn btn-ghost btn-detail" type="button" data-store="${escapeText(feed.store || '')}" data-feed-id="${escapeText(feedId)}">${hasAlerts ? 'Ver errores' : 'Ver detalle'}</button></td>
          </tr>
        `;
      }).join('');

      DOM.feedHistoryBody.querySelectorAll('.btn-detail').forEach(button => {
        button.addEventListener('click', () => {
          openFeedDetailModal(button.dataset.store, button.dataset.feedId);
        });
      });
  }

  async function loadFeedHistory() {
    if (!DOM.feedHistoryBody || !DOM.feedHistoryStatus) return;

    DOM.feedHistoryStatus.textContent = 'Cargando historial…';
    DOM.feedHistoryStatus.className = 'feed-history-status loading';
    DOM.feedHistoryBody.innerHTML = '<tr><td colspan="7"><div class="feed-loading-state">Cargando historial…</div></td></tr>';

    try {
      const response = await fetch(API.getFeeds, { cache: 'no-store' });
      if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
      }
      const data = await response.json();

      State.feedHistoryFeeds = Array.isArray(data.feeds) ? data.feeds : [];
      State.feedHistoryStoreFailures = data.stores
        ? Object.entries(data.stores).filter(([, value]) => value && value.status === 'error')
        : [];
      renderFeedHistory();

      if (data.success === false) {
        DOM.feedHistoryStatus.textContent = 'Error al cargar';
        DOM.feedHistoryStatus.className = 'feed-history-status error';
      }
    } catch (error) {
      DOM.feedHistoryStatus.textContent = 'Error al cargar';
      DOM.feedHistoryStatus.className = 'feed-history-status error';
      DOM.feedHistoryBody.innerHTML = `
        <tr>
          <td colspan="7">
            <div class="feed-empty-state">
              <h3>Error al cargar</h3>
              <p>${escapeText(error.message || 'No se pudo consultar el historial de feeds.')}</p>
            </div>
          </td>
        </tr>
      `;
      console.error('[loadFeedHistory]', error);
    }
  }

  function bindFeedHistory() {
    if (!DOM.btnFeedRefresh || !DOM.feedHistoryBody) return;

    DOM.btnFeedRefresh.addEventListener('click', () => {
      DOM.btnFeedRefresh.disabled = true;
      const spinner = DOM.btnFeedRefresh.querySelector('.spinner');
      if (spinner) spinner.style.display = 'block';
      loadFeedHistory().finally(() => {
        DOM.btnFeedRefresh.disabled = false;
        if (spinner) spinner.style.display = 'none';
      });
    });

    document.querySelectorAll('[data-feed-store]').forEach(button => {
      button.addEventListener('click', () => {
        document.querySelectorAll('[data-feed-store]').forEach(item => item.classList.toggle('active', item === button));
        renderFeedHistory();
      });
    });

    document.querySelectorAll('[data-feed-type]').forEach(button => {
      button.addEventListener('click', () => {
        document.querySelectorAll('[data-feed-type]').forEach(item => item.classList.toggle('active', item === button));
        State.feedType = button.dataset.feedType;
        renderFeedHistory();
      });
    });

    document.querySelectorAll('[data-feed-sort]').forEach(button => {
      button.addEventListener('click', () => {
        const sortKey = button.dataset.feedSort;
        if (State.feedSortKey === sortKey) {
          State.feedSortDirection = State.feedSortDirection === 'asc' ? 'desc' : 'asc';
        } else {
          State.feedSortKey = sortKey;
          State.feedSortDirection = sortKey === 'created' ? 'desc' : 'asc';
        }
        renderFeedHistory();
      });
    });

    if (DOM.feedSearchInput) {
      DOM.feedSearchInput.addEventListener('input', event => {
        State.feedSearchQuery = event.target.value;
        renderFeedHistory();
      });
    }

    if (DOM.btnClearFeedSearch) {
      DOM.btnClearFeedSearch.addEventListener('click', () => {
        State.feedSearchQuery = '';
        if (DOM.feedSearchInput) DOM.feedSearchInput.value = '';
        renderFeedHistory();
        if (DOM.feedSearchInput) DOM.feedSearchInput.focus();
      });
    }

    if (DOM.btnCloseFeedDetail) {
      DOM.btnCloseFeedDetail.addEventListener('click', closeFeedDetailModal);
    }

    if (DOM.modalFeedDetail) {
      DOM.modalFeedDetail.addEventListener('click', event => {
        if (event.target === DOM.modalFeedDetail) closeFeedDetailModal();
      });
    }

    document.addEventListener('keydown', event => {
      if (event.key === 'Escape' && DOM.modalFeedDetail && DOM.modalFeedDetail.classList.contains('open')) {
        closeFeedDetailModal();
      }
    });

    loadFeedHistory();
  }


  function init() {
    bindFeedHistory();
  }

  return {
    init,
    loadFeedHistory,
    renderFeedHistory,
    openFeedDetailModal,
    closeFeedDetailModal,
  };
})();