/**
 * init.js — Orquestador de arranque de módulos Falabella
 */
document.addEventListener('DOMContentLoaded', () => {
  // Manejo global de tecla Escape para modales
  document.addEventListener('keydown', e => {
    if (e.key === 'Escape') {
      const Core = Falabella.Core;
      if (Core && Core.DOM) {
        if (Core.DOM.modalOverlay && Core.DOM.modalOverlay.classList.contains('open')) {
          Falabella.Catalog && Falabella.Catalog.closeModal && Falabella.Catalog.closeModal();
        }
        if (Core.DOM.modalEmergencyConfirm && Core.DOM.modalEmergencyConfirm.classList.contains('open')) {
          Core.DOM.modalEmergencyConfirm.classList.remove('open');
        }
        if (Core.DOM.modalActivateAllConfirm && Core.DOM.modalActivateAllConfirm.classList.contains('open')) {
          Core.DOM.modalActivateAllConfirm.classList.remove('open');
        }
        if (Core.DOM.modalFeedDetail && Core.DOM.modalFeedDetail.classList.contains('open')) {
          Falabella.Feeds && Falabella.Feeds.closeFeedDetailModal && Falabella.Feeds.closeFeedDetailModal();
        }
      }
    }
  });

  // Inicializar Core y Módulos
  if (window.Falabella) {
    if (Falabella.Core && typeof Falabella.Core.init === 'function') Falabella.Core.init();
    if (Falabella.Catalog && typeof Falabella.Catalog.init === 'function') Falabella.Catalog.init();
    if (Falabella.Stock && typeof Falabella.Stock.init === 'function') Falabella.Stock.init();
    if (Falabella.Status && typeof Falabella.Status.init === 'function') Falabella.Status.init();
    if (Falabella.Feeds && typeof Falabella.Feeds.init === 'function') Falabella.Feeds.init();
    if (Falabella.Orders && typeof Falabella.Orders.init === 'function') Falabella.Orders.init();
    if (Falabella.Publication && typeof Falabella.Publication.init === 'function') Falabella.Publication.init();
  }
});
