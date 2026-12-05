<?php use App\Helpers\Csrf;
/* App redesign (owner "approve all", 5 Dec 2026, mockup a11): one card, D-472 tabs, one job per tab. Every POST comes back
   to its tab: the redirects point at an id inside the tab (#departments, #user-division, #user-brand, #sop-extras,
   #report-extras, #user-security), and app.js opens the tab that holds it. A tab whose cards this person may not see
   is left out. */
$__me = \App\Services\AuthService::currentUser();
$__showDivision = \App\Services\DivisionService::isMulti(); // D-257: shown only with two or more active divisions
$__brandsAll = \App\Repositories\AssociateBrandRepository::all();
$__showBrand = $__brandsAll !== [] && \App\Services\PermissionService::can((int) $__me['id'], $__me['role_id'] !== null ? (int) $__me['role_id'] : null, 'manage_divisions') && \App\Services\AssociateBrands::userBrandId() === null; // D-432
ob_start();
$__partyType = 'staff'; $__partyId = (int) $target['id']; require __DIR__ . '/../agreements/_party_card.php';
$__agreementsHtml = trim((string) ob_get_clean());
ob_start();
require __DIR__ . '/_sop_extras.php'; // D-266
require __DIR__ . '/_report_extras.php'; // D-379
$__accessHtml = trim((string) ob_get_clean());
$__tabs = [['user-details', 'Details'], ['departments', 'Departments']];
if ($__showDivision || $__showBrand) { $__tabs[] = ['user-placement', $__showDivision && $__showBrand ? 'Division & brand' : ($__showDivision ? 'Division' : 'Brand')]; }
if ($__accessHtml !== '') { $__tabs[] = ['user-access', 'Extra access']; }
$__tabs[] = ['user-security', 'Security'];
if ($__agreementsHtml !== '') { $__tabs[] = ['user-agreements', 'Agreements']; }
?>
<div class="card page-wide" data-page-tabs data-user-edit>
  <h1>Edit user — <?= htmlspecialchars($target['name']) ?></h1>
  <p class="muted"><?= htmlspecialchars($target['email']) ?><?= !empty($target['role_name']) ? ' · ' . htmlspecialchars((string) $target['role_name']) : '' ?></p>

  <div class="tabs-nav" role="tablist">
    <?php foreach ($__tabs as $__i => $__t): ?>
      <button type="button" class="tab-btn" data-tab-target="<?= $__t[0] ?>" aria-selected="<?= $__i === 0 ? 'true' : 'false' ?>"><?= htmlspecialchars($__t[1]) ?></button>
    <?php endforeach; ?>
  </div>

  <div class="tab-panel" id="user-details" data-page-tab-panel role="tabpanel">
  <form method="post" action="/users/<?= (int) $target['id'] ?>/update">
    <?= Csrf::field() ?>
    <div class="field-grid">
      <label>Name *
        <input type="text" name="name" value="<?= htmlspecialchars($target['name']) ?>" placeholder="e.g., Export Executive" required>
      </label>
      <label>Email *
        <input type="email" name="email" value="<?= htmlspecialchars($target['email']) ?>" placeholder="e.g., name@example.com" required>
      </label>
      <label>Phone
        <input type="text" name="phone" value="<?= htmlspecialchars($target['phone'] ?? '') ?>" placeholder="e.g., +91-0000000000">
      </label>
      <?php // Owner decision D-378: the joining date — a new joiner's sales target builds up from it. ?>
      <input type="hidden" name="joined_on_present" value="1">
      <label>Joined on
        <input type="date" name="joined_on" value="<?= htmlspecialchars((string) ($target['joined_on'] ?? '')) ?>">
      </label>
      <label>Role
        <select name="role_id">
          <option value="">— none —</option>
          <?php foreach ($roles as $r): ?>
            <option value="<?= (int) $r['id'] ?>" <?= (int) $r['id'] === (int) ($target['role_id'] ?? 0) ? 'selected' : '' ?>><?= htmlspecialchars($r['name']) ?></option>
          <?php endforeach; ?>
        </select>
      </label>
    </div>
    <?php // D-259 (owner approval 6 Nov 2026): the team incentive switch; only the MD changes it.
    $__first = explode(' ', (string) $target['name'])[0]; ?>
    <fieldset id="incentive-eligible"><legend>Team incentive</legend>
      <?php if (!empty($incentiveCanEdit)): ?><input type="hidden" name="incentive_eligible_present" value="1"><?php endif; ?>
      <label><input type="checkbox" name="incentive_eligible" value="1"<?= !empty($incentiveEligible) ? ' checked' : '' ?><?= !empty($incentiveCanEdit) ? '' : ' disabled' ?>> Eligible for team incentive</label>
      <p class="muted small">On by default. Off: <?= htmlspecialchars($__first) ?> gets no share of any order's team incentive; the share stays with the company.
        <?php if (!empty($incentiveDesignation)): ?>Their designation (<?= htmlspecialchars($incentiveDesignation['title']) ?>) is <?= $incentiveDesignation['eligible'] ? 'eligible' : 'not eligible' ?> — this switch overrides it for them only.<?php endif; ?>
        Applies to orders whose incentive is not locked yet; locked and paid orders never change.<?= !empty($incentiveCanEdit) ? '' : ' <strong>Only the MD can change this.</strong>' ?></p>
    </fieldset>
    <div class="btn-row">
      <button type="submit" class="btn-sm">Save changes</button>
      <a href="/users" class="btn-sm btn-secondary">Cancel</a>
    </div>
  </form>
  </div>

  <div class="tab-panel" id="departments" data-page-tab-panel role="tabpanel">
  <h2>Departments</h2>
  <p class="muted small"><?= htmlspecialchars($target['name']) ?> chooses one of these at "Log in as". Add or end a membership here — that is the only day-to-day change. With no department, the role on the Details tab applies.</p>
  <div class="table-scroll">
  <table class="list">
    <tr><th>Department</th><th>Designation (role)</th><th>From</th><th>Until</th><th></th></tr>
    <?php foreach ($memberships as $m): $ended = $m['ends_on'] !== null && $m['ends_on'] < date('Y-m-d'); ?>
    <tr<?= $ended ? ' class="muted"' : '' ?>>
      <td><span class="dept-tag<?= $ended ? ' off' : '' ?>" style="--dept-color:<?= htmlspecialchars((string) $m['department_color']) ?>"><?= htmlspecialchars((string) $m['department_name']) ?></span></td>
      <td><?= htmlspecialchars((string) $m['designation_title']) ?> <span class="muted small">(<?= htmlspecialchars((string) $m['role_name']) ?>)</span><?= (int) $m['is_default'] === 1 ? ' <span class="badge badge-active">starts here</span>' : '' ?></td>
      <td><?= htmlspecialchars(\App\Helpers\Dates::short((string) $m['starts_on'])) ?></td>
      <td><?= $m['ends_on'] !== null ? htmlspecialchars(\App\Helpers\Dates::short((string) $m['ends_on'])) : '—' ?></td>
      <td>
        <?php if (!$ended): ?>
        <form method="post" action="/users/<?= (int) $target['id'] ?>/memberships/<?= (int) $m['id'] ?>/end" class="dept-end" onsubmit="return confirm('End this membership on the date given?');">
          <?= Csrf::field() ?>
          <input type="hidden" name="starts_on" value="<?= htmlspecialchars((string) $m['starts_on']) ?>">
          <input type="date" name="ends_on" value="<?= date('Y-m-d') ?>" required aria-label="Last day" data-not-before="[name=starts_on]" data-not-before-message="The last day cannot be before the membership started.">
          <button type="submit" class="btn-sm btn-danger-outline">End</button>
        </form>
        <?php endif; ?>
      </td>
    </tr>
    <?php endforeach; ?>
    <?php if ($memberships === []): ?><tr><td colspan="5" class="muted">No department yet — this person works with the role on the Details tab. Add a membership below.</td></tr><?php endif; ?>
  </table>
  </div>
  <form method="post" action="/users/<?= (int) $target['id'] ?>/memberships" class="field-grid" style="margin-top:12px">
    <?= Csrf::field() ?>
    <label>Department and designation *
      <select name="designation_id" required>
        <option value="">Choose…</option>
        <?php $group = null; foreach ($designations as $d): ?>
          <?php if ($group !== $d['department_name']): ?><?= $group !== null ? '</optgroup>' : '' ?><optgroup label="<?= htmlspecialchars((string) $d['department_name']) ?>"><?php $group = $d['department_name']; endif; ?>
          <option value="<?= (int) $d['id'] ?>"><?= htmlspecialchars((string) $d['title']) ?></option>
        <?php endforeach; ?><?= $group !== null ? '</optgroup>' : '' ?>
      </select>
    </label>
    <label>From *
      <input type="date" name="starts_on" value="<?= date('Y-m-d') ?>" required>
    </label>
    <div class="btn-row"><button type="submit" class="btn-sm">+ Add membership</button></div>
  </form>
  </div>

  <?php if ($__showDivision || $__showBrand): ?>
  <div class="tab-panel" id="user-placement" data-page-tab-panel role="tabpanel">
  <?php if ($__showDivision): ?>
  <div class="section" id="user-division" data-testid="user-division">
    <h2>Division</h2>
    <p class="muted">The division this person works in; they see only its orders, clients and reports. Company level: sees every division (needs "See all divisions").</p>
    <form method="post" action="/users/<?= (int) $target['id'] ?>/division" class="field-grid">
      <?= Csrf::field() ?>
      <label>Division
          <select name="division_id">
            <option value=""<?= ($target['division_id'] ?? null) === null ? ' selected' : '' ?>>Company level (all divisions)</option>
            <?php foreach (\App\Services\DivisionService::all() as $__div): ?>
              <option value="<?= (int) $__div['id'] ?>"<?= (int) ($target['division_id'] ?? 0) === (int) $__div['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $__div['name']) ?><?= $__div['status'] === 'active' ? '' : ' (planned)' ?></option>
            <?php endforeach; ?>
          </select>
      </label>
      <div class="btn-row"><button type="submit" class="btn-sm">Save division</button></div>
    </form>
  </div>
  <?php endif; ?>
  <?php if ($__showBrand): ?>
  <div class="section" id="user-brand" data-testid="user-brand">
    <h2>Brand</h2>
    <p class="muted">A brand manager looks after one brand only: they see and change only that brand's associates, rules and ladder, and never company-wide settings. All brands = as today.</p>
    <form method="post" action="/users/<?= (int) $target['id'] ?>/brand" class="field-grid">
      <?= Csrf::field() ?>
      <label>Brand
        <select name="brand_id">
          <option value="">All brands</option>
          <?php foreach ($__brandsAll as $__b): ?><option value="<?= (int) $__b['id'] ?>"<?= (int) ($target['brand_id'] ?? 0) === (int) $__b['id'] ? ' selected' : '' ?>><?= htmlspecialchars((string) $__b['name']) ?></option><?php endforeach; ?>
        </select>
      </label>
      <div class="btn-row"><button type="submit" class="btn-sm">Save brand</button></div>
    </form>
  </div>
  <?php endif; ?>
  </div>
  <?php endif; ?>

  <?php if ($__accessHtml !== ''): ?>
  <div class="tab-panel" id="user-access" data-page-tab-panel role="tabpanel">
    <?= $__accessHtml ?>
  </div>
  <?php endif; ?>

  <?php // Owner decision D-283 (11 Nov 2026): Admin can forget every computer remembered for this person's login code. ?>
  <div class="tab-panel" id="user-security" data-page-tab-panel role="tabpanel">
  <div class="section" data-testid="user-remembered-computers">
    <h2>Remembered computers</h2>
    <p class="muted">Computers where this person ticked "This is my own office computer" skip the e-mailed login code. Remembered now: <b><?= (int) \App\Services\RememberBrowserService::countFor((int) $target['id']) ?></b>.</p>
    <form method="post" action="/users/<?= (int) $target['id'] ?>/forget-computers" data-confirm="Forget all computers remembered for this person? They enter the e-mailed login code again at the next login.">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-sm btn-secondary">Forget all remembered computers</button>
    </form>
    <p class="muted small" style="margin-top:10px">To give this person a new temporary password, use <strong>More &#9662; › Force reset</strong> on their row in <a href="/users">Users</a>.</p>
  </div>
  </div>

  <?php if ($__agreementsHtml !== ''): ?>
  <div class="tab-panel" id="user-agreements" data-page-tab-panel role="tabpanel">
    <?= $__agreementsHtml ?>
  </div>
  <?php endif; ?>
</div>
