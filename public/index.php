<?php
declare(strict_types=1);
require dirname(__DIR__) . '/src/bootstrap.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: strict-origin-when-cross-origin');
header("Content-Security-Policy: default-src 'self'; script-src 'self' https://unpkg.com; worker-src blob:; style-src 'self' 'unsafe-inline' https://unpkg.com; img-src 'self' data: blob: https://tiles.openfreemap.org; connect-src 'self' https://nominatim.openstreetmap.org https://tiles.openfreemap.org; font-src 'self' data:; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
?>
<!doctype html>
<html lang="ru">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="csrf-token" content="<?= htmlspecialchars((string) $_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
  <meta name="theme-color" content="#f6f7f9">
  <title>Где мы — география команды</title>
  <link rel="preload" href="/assets/Onest.ttf" as="font" type="font/ttf" crossorigin>
  <link rel="preconnect" href="https://unpkg.com">
  <link rel="preconnect" href="https://tiles.openfreemap.org">
  <link rel="stylesheet" href="https://unpkg.com/maplibre-gl@5.9.0/dist/maplibre-gl.css">
  <link rel="stylesheet" href="/assets/styles.css">
  <script defer src="https://unpkg.com/maplibre-gl@5.9.0/dist/maplibre-gl.js"></script>
  <script defer src="/assets/qrcode-generator.js"></script>
  <script defer src="/assets/common.js"></script>
  <script defer src="/assets/auth.js"></script>
  <script defer src="/assets/team.js"></script>
  <script defer src="/assets/map.js"></script>
  <script defer src="/assets/profile.js"></script>
  <script defer src="/assets/two-factor.js"></script>
  <script defer src="/assets/admin.js"></script>
  <script defer src="/assets/app.js"></script>
</head>
<body>
  <div id="app"><div class="loading-screen"><span class="brand-mark">г</span><span>Загружаем сервис…</span></div></div>
  <div id="toast" class="toast" role="status" aria-live="polite"></div>
</body>
</html>
