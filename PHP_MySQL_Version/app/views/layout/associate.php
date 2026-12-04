<?php use App\Helpers\Flash; $__viewAs = \App\Services\AssociatePortalService::viewAsStaffId() !== null;
// D-431: the associate's brand (name only); before login the brand of the login address used or remembered. No brand = NexaCrest, as before.
$__brand = !empty($me) ? \App\Services\AssociateBrands::forAssociate($me) : \App\Services\AssociateBrands::loginBrand(); ?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $__brand !== null ? htmlspecialchars((string) $__brand['name']) . ' — Associate Portal' : 'NexaCrest International — Associate Portal' ?></title>
<link rel="icon" href="/assets/img/favicon.ico?v=2" sizes="any">
<link rel="stylesheet" href="<?= \App\Helpers\View::asset('/assets/css/app.css') ?>">
<script src="<?= \App\Helpers\View::asset('/assets/js/app.js') ?>" defer></script>
<?= \App\Services\SessionTimeouts::metaTag() // D-283: idle warning popup (app.js) ?>
</head>
<body>
<?php if (\App\Config\Env::isDevServer()): ?>
  <div class="dev-server-banner">&#9888; DEV / TEST ENVIRONMENT — this is not the production server &#9888;</div>
<?php endif; ?>
<?php if ($__viewAs): ?>
  <div class="impersonation-banner">&#128100; Staff view of this associate's portal — read-only.
    <form method="post" action="/associate/logout" style="display:inline"><?= \App\Helpers\Csrf::field() ?><button type="submit" class="impersonation-banner-end">End staff view</button></form></div>
<?php endif; ?>
<header class="client-topbar">
  <div class="topbar-brand">
    <span class="bare-brand-mark" aria-hidden="true"><img src="/assets/img/logo.jpg" alt=""></span>
    <?php if ($__brand !== null): ?>
    <span data-portal-brand><?= htmlspecialchars((string) $__brand['name']) ?> <span>Associate Portal</span><small class="topbar-brand-line"><?= htmlspecialchars((string) $__brand['tagline']) ?></small></span>
    <?php else: ?>
    NexaCrest <span>Associate Portal</span>
    <?php endif; ?>
  </div>
  <?php if (!empty($me)): ?>
  <nav class="topbar-nav">
    <?php // D-467: the page you are on is marked in the menu.
      $__path = rtrim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), '/');
      $__cur = static fn (string $href): string => ($href === '/associate' ? $__path === '/associate' : ($__path === $href || str_starts_with($__path, $href . '/'))) ? ' class="is-current" aria-current="page"' : ''; ?>
    <a href="/associate"<?= $__cur('/associate') ?>>Home<?= !empty($unread) ? ' (' . (int) $unread . ' new)' : '' ?></a>
    <?php $__can = static fn (string $f): bool => \App\Services\AssociateAccess::allows($me, $f); // D-261: only what the access level shows ?>
    <?php if ($__can('clients')): ?><a href="/associate/clients"<?= $__cur('/associate/clients') ?>>My clients</a><?php endif; ?>
    <?php if ($__can('orders')): ?><a href="/associate/orders"<?= $__cur('/associate/orders') ?>>Orders</a><?php endif; ?>
    <?php if ($__can('catalogue')): ?><a href="/associate/catalogue"<?= $__cur('/associate/catalogue') ?>>Catalogue</a><?php endif; ?>
    <?php if ($__can('commission') || $__can('tds_certificates')): ?><a href="/associate/commission"<?= $__cur('/associate/commission') ?>>Commission</a><?php endif; ?>
    <?php if ($__can('messages')): ?><a href="/associate/messages"<?= $__cur('/associate/messages') ?>>Messages</a><?php endif; ?>
    <a href="/associate/profile"<?= $__cur('/associate/profile') ?>>My profile</a>
    <?php if ($__viewAs): ?><form method="post" action="/associate/logout" style="margin-left:auto"><?= \App\Helpers\Csrf::field() ?><button type="submit" class="topbar-nav-logout">End staff view</button></form><?php else: ?>
    <form method="post" action="/associate/logout" style="margin-left:auto"><?= \App\Helpers\Csrf::field() ?><button type="submit" class="topbar-nav-logout">Log out</button></form><?php endif; ?>
  </nav>
  <?php endif; ?>
</header>
<main class="page">
  <?php if (\App\Services\AssociatePortalService::isSuspended($me ?? null)): ?>
    <div class="alert alert-warning" role="status" data-associate-suspended><?= htmlspecialchars(\App\Services\AssociatePortalService::SUSPENDED_BANNER) ?></div>
  <?php endif; ?>
  <?php if (!empty($me['id']) && ($__bankWaiting = \App\Services\AssociateBankConfirmation::open((int) $me['id'])) !== null): // D-293: on every page until they confirm or refuse ?>
    <div class="alert alert-warning" role="status" data-bank-confirm-bar><b>New bank details are waiting for your confirmation.</b> Your commission will only be paid to them after you confirm. If you did not ask for this, tell us now.
      <a class="btn-sm" href="/associate/bank/confirm">Review now</a></div>
  <?php endif; ?>
  <?php foreach (Flash::pull() as $f): ?>
    <div class="alert alert-<?= htmlspecialchars($f['type']) ?>"><?= htmlspecialchars($f['message']) ?><?php if (!empty($f['copy_link'])) { $__copyLink = $f['copy_link']; $__copyNote = null; require dirname(__DIR__) . '/partials/copy_link.php'; } // D-280 ?></div>
  <?php endforeach; ?>
  <?= $content ?>
</main>
<?php if ($__brand !== null): ?>
<footer class="portal-brand-footer" data-portal-brand-footer><?= htmlspecialchars(\App\Services\AssociateBrands::legalLine($__brand)) ?></footer>
<?php endif; ?>
</body>
</html>
