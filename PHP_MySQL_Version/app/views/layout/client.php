<?php use App\Helpers\Flash; ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>NexaCrest International — My Orders</title>
<link rel="icon" href="/assets/img/favicon.ico?v=2" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="/assets/img/favicon-32x32.png?v=2">
<link rel="icon" type="image/png" sizes="16x16" href="/assets/img/favicon-16x16.png?v=2">
<link rel="apple-touch-icon" sizes="180x180" href="/assets/img/apple-touch-icon.png?v=2">
<link rel="stylesheet" href="<?= \App\Helpers\View::asset('/assets/css/app.css') ?>">
<script src="<?= \App\Helpers\View::asset('/assets/js/app.js') ?>" defer></script>
<?= \App\Services\SessionTimeouts::metaTag() // D-283: idle warning popup (app.js) ?>
</head>
<body>
<?php if (\App\Config\Env::isDevServer()): ?>
  <div class="dev-server-banner">&#9888; DEV / TEST ENVIRONMENT — this is not the production server &#9888;</div>
<?php endif; ?>
<?php if (\App\Services\ClientPortalService::isImpersonating()): ?>
  <div class="impersonation-banner">
    &#128100; A staff member is viewing this portal on this client's behalf.
    <form method="post" action="/client/end-impersonation" style="margin:0">
      <?= \App\Helpers\Csrf::field() ?>
      <button type="submit" class="impersonation-banner-end">End impersonation</button>
    </form>
  </div>
<?php endif; ?>
<header class="client-topbar">
  <div class="topbar-brand">
    <span class="bare-brand-mark" aria-hidden="true"><img src="/assets/img/logo.jpg" alt=""></span>
    NexaCrest <span>International</span>
  </div>
  <nav class="topbar-nav">
    <?php // D-471: the page you are on is marked (an order counts as My orders).
      $__path = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
      $__onAccount = str_starts_with($__path, '/client/account'); ?>
    <a href="/client"<?= $__onAccount ? '' : ' class="is-current" aria-current="page"' ?>>My orders</a>
    <a href="/client/account"<?= $__onAccount ? ' class="is-current" aria-current="page"' : '' ?>>My account</a>
    <form method="post" action="/client/logout" style="margin-left:auto"><?= \App\Helpers\Csrf::field() ?><button type="submit" class="topbar-nav-logout">Log out</button></form>
  </nav>
</header>
<main class="page">
  <?php foreach (Flash::pull() as $f): ?>
    <div class="alert alert-<?= htmlspecialchars($f['type']) ?>"><?= htmlspecialchars($f['message']) ?><?php if (!empty($f['copy_link'])) { $__copyLink = $f['copy_link']; $__copyNote = null; require dirname(__DIR__) . '/partials/copy_link.php'; } // D-280 ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
</body>
</html>
