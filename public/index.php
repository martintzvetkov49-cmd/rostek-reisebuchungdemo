<?php
declare(strict_types=1);

/**
 * Eigenständige Demo-Seite "Reisen". Im CMS wird nur der Teil zwischen den Kommentaren gebraucht.
 */
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/src/frontend.php';

rr_frontend_handle_post();
$module = rr_frontend_render();
?><!doctype html>
<html lang="de">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Reisen – Valentin Rostek Reisen</title>
<link rel="stylesheet" href="assets/rostek.css">
<style>body { margin: 0; background: #F7F9FC; }</style>
</head>
<body>
<!-- Modul "Reisen" START -->
<?= $module ?>
<script src="assets/booking.js" defer></script>
<!-- Modul "Reisen" ENDE -->
</body>
</html>
