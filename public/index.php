<?php
/**
 * index.php — Catálogo Unificado Multi-Tienda Falabella
 * Punto de entrada principal modular. Ensambla las vistas y scripts de cada módulo.
 */
declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
?>
<!DOCTYPE html>
<html lang="es">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <meta name="description" content="Dashboard unificado de catálogos multi-tienda para Falabella Seller Center. Consulta stock, precios y estados de CrazyFamily, OfertasImperdibles y Abizi en una sola vista." />
  <meta name="robots" content="noindex, nofollow" />
  <meta name="x-admin-token" content="<?php echo htmlspecialchars(env('ADMIN_TOKEN', ''), ENT_QUOTES); ?>" />
  <title>Catálogo Unificado · Falabella Seller Center</title>

  <!-- Estilos Globales del Sistema -->
  <link rel="stylesheet" href="/css/styles.css?v=3.2" />

  <!-- Estilos Específicos por Módulo -->
  <link rel="stylesheet" href="/modules/core/frontend/core.css" />
  <link rel="stylesheet" href="/modules/catalog/frontend/catalog.css" />
  <link rel="stylesheet" href="/modules/stock/frontend/stock.css" />
  <link rel="stylesheet" href="/modules/status/frontend/status.css" />
  <link rel="stylesheet" href="/modules/feeds/frontend/feeds.css" />
  <link rel="stylesheet" href="/modules/orders/frontend/orders.css" />
  <link rel="stylesheet" href="/modules/publication/frontend/publication.css?v=2.0" />
  <link rel="stylesheet" href="/modules/precios/frontend/precios.css?v=1.0" />

  <!-- Favicon minimalista SVG data-URI -->
  <link rel="icon" type="image/svg+xml"
    href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'><rect width='32' height='32' rx='8' fill='%231A6B3C'/><path d='M8 22V10h10a4 4 0 010 8H8' stroke='white' stroke-width='2.5' fill='none' stroke-linecap='round' stroke-linejoin='round'/></svg>">
</head>
<body>
<div class="app-wrapper">

  <!-- Core: Barra de Progreso y Toolbar -->
  <?php include __DIR__ . '/../modules/core/views/header.php'; ?>

  <!-- Core: Pestañas de Navegación -->
  <?php include __DIR__ . '/../modules/core/views/nav.php'; ?>

  <!-- Contenido Principal: Vistas de cada Módulo -->
  <main class="main-content" id="main-content" role="main">
    <!-- Módulo 1: Catálogo Unificado -->
    <?php include __DIR__ . '/../modules/catalog/views/catalog.php'; ?>

    <!-- Módulo 2: Carga de Stock & Lady Genny -->
    <?php include __DIR__ . '/../modules/stock/views/stock.php'; ?>

    <!-- Módulo 3: Activación Masiva, Emergencia & Pruebas -->
    <?php include __DIR__ . '/../modules/status/views/status.php'; ?>

    <!-- Módulo 4: Historial de Envíos (Feeds) -->
    <?php include __DIR__ . '/../modules/feeds/views/feeds.php'; ?>
    <?php include __DIR__ . '/../modules/orders/views/orders.php'; ?>
    <?php include __DIR__ . '/../modules/publication/views/publication.php'; ?>

    <!-- Módulo 7: Actualización de Precios (protegido: solo admin/owner) -->
    <?php include __DIR__ . '/../modules/precios/views/precios.php'; ?>
  </main>

</div><!-- /.app-wrapper -->

<!-- Core: Notificaciones y Modales Compartidos -->
<?php include __DIR__ . '/../modules/core/views/modals.php'; ?>

<!-- ── Scripts Modulares ────────────────────────────────────────── -->
<script src="/modules/core/frontend/core.js?v=3.8"></script>
<script src="/modules/catalog/frontend/catalog.js?v=3.8"></script>
<script src="/modules/catalog/frontend/duplicate.js?v=1.0"></script>
<script src="/modules/stock/frontend/stock.js?v=3.8"></script>
<script src="/modules/status/frontend/status.js?v=3.9"></script>
<script src="/modules/feeds/frontend/feeds.js?v=3.8"></script>
<script src="/modules/orders/frontend/orders.js?v=1.0"></script>
<script src="/modules/publication/frontend/publication-queue.js?v=1.1"></script>
<script src="/modules/publication/frontend/publication.js?v=2.7"></script>
<script src="/modules/precios/frontend/precios.js?v=1.0"></script>
<script src="/modules/core/frontend/init.js?v=3.8"></script>

</body>
</html>
