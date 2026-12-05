<?php
use App\Helpers\Csrf;

$__v = static fn (string $f): string => htmlspecialchars((string) ($old[$f] ?? ''));
$__err = static fn (string $f): string => isset($errors[$f]) ? '<small class="form-field-error">' . htmlspecialchars($errors[$f]) . '</small>' : '';
?>
<div class="card card-register" data-register-form>
  <?php if (!empty($brand)): // D-431: the division the applicant joins (name only) ?>
  <h1 data-register-brand>Register as a <?= htmlspecialchars((string) $brand['name']) ?> associate</h1>
  <p class="muted small"><?= htmlspecialchars((string) $brand['name']) ?> — <?= htmlspecialchars((string) $brand['tagline']) ?>. Your agreement and your payments are with NexaCrest International Private Limited.</p>
  <?php else: ?>
  <h1>Register as a NexaCrest associate</h1>
  <?php endif; ?>
  <p class="muted">A few details to start. Once NexaCrest accepts them, you get your own portal. There you finish your registration with your ID proof and address proof (and your PAN in India), and then you receive your agreement to sign. Bank details and the video KYC come later, before your first payment.</p>
  <?php if (!empty($errors['form'])): ?><div class="alert alert-error"><?= htmlspecialchars($errors['form']) ?></div><?php endif; ?>
  <form method="post" action="/associate-register/<?= htmlspecialchars($token) ?>">
    <?= Csrf::field() ?>
    <div class="field-grid">
      <label>Full name *<input type="text" name="name" required minlength="2" maxlength="150" value="<?= $__v('name') ?>" placeholder="e.g. Full name as on your passport or ID" autocomplete="name"><?= $__err('name') ?></label>
      <label>E-mail * <small class="muted">(your portal login)</small><input type="email" name="email" required maxlength="190" value="<?= $__v('email') ?>" placeholder="e.g. name@email.com" autocomplete="email"><?= $__err('email') ?></label>
      <label>Phone *<input type="tel" name="phone" required minlength="6" maxlength="40" pattern="[0-9 +\(\)\-]{6,40}" value="<?= $__v('phone') ?>" placeholder="Country code and number, e.g. +[code] [number]" autocomplete="tel"><?= $__err('phone') ?></label>
      <label>Based in *
        <select name="based_in" required>
          <option value="">Choose…</option>
          <option value="india"<?= ($old['based_in'] ?? '') === 'india' ? ' selected' : '' ?>>India</option>
          <option value="abroad"<?= ($old['based_in'] ?? '') === 'abroad' ? ' selected' : '' ?>>Outside India</option>
        </select><?= $__err('based_in') ?></label>
      <label>Country *<input type="text" name="country" required minlength="2" maxlength="80" value="<?= $__v('country') ?>" placeholder="The country you live in" autocomplete="country-name"><?= $__err('country') ?></label>
      <label>City *<input type="text" name="city" required minlength="2" maxlength="100" value="<?= $__v('city') ?>" placeholder="The city you live in" autocomplete="address-level2"><?= $__err('city') ?></label>
      <label class="full">Full address *<textarea name="address" required minlength="10" maxlength="1000" rows="2" placeholder="House / flat no., street, city, postal code, country" autocomplete="street-address"><?= $__v('address') ?></textarea><?= $__err('address') ?><span class="help-line">Used in your agreement with NexaCrest.</span></label>
    </div>
    <label class="checkbox-label"><input type="checkbox" name="consent" value="1" required<?= ($old['consent'] ?? '') === '1' ? ' checked' : '' ?>> I agree that NexaCrest may use these details to review my registration and contact me. *<?= $__err('consent') ?></label>
    <button type="submit" class="btn">Send my registration</button>
  </form>
</div>
