<?php
/**
 * Owner decision 11 Nov 2026, point 18 (D-293): the associate confirms new bank details —
 * current vs new, re-type the last 4 digits of the NEW account, a fresh 6-digit code sent to
 * the registered e-mail, "These are my bank details". Or "This is not me — cancel it".
 * Node twin: views/associate_portal/bank_confirm.njk.
 */
use App\Helpers\Csrf;
use App\Helpers\Dates;
use App\Repositories\AssociateBankRepository;

$__d = static fn ($v): string => $v ? Dates::short(substr((string) $v, 0, 10)) : '—';
$__row = static fn (?array $x, string $k): string => $x === null ? '—' : htmlspecialchars((string) ($x[$k] ?? '') !== '' ? (string) $x[$k] : '—');
?>
<div class="card page-wide">
  <h1>Please confirm your new bank details</h1>
  <p>Requested on <b><?= $__d($b['requested_at']) ?></b> by <b><?= htmlspecialchars($byName) ?></b>.</p>
  <table class="list" data-bank-compare>
    <tr><th></th><th>Current (paid to now)</th><th>New (waiting for you)</th></tr>
    <tr><th>Bank</th><td><?= $__row($current, 'bank_name') ?></td><td><b><?= htmlspecialchars((string) $b['bank_name']) ?></b></td></tr>
    <tr><th>Account holder</th><td><?= $__row($current, 'holder_name') ?></td><td><b><?= htmlspecialchars((string) $b['holder_name']) ?></b></td></tr>
    <tr><th>Account number</th><td><?= $current !== null ? '••••••••' . htmlspecialchars((string) $current['account_last4']) : '—' ?></td><td><b>••••••••<?= htmlspecialchars((string) $b['account_last4']) ?></b></td></tr>
    <tr><th>IFSC / SWIFT</th><td><?= $current !== null ? htmlspecialchars(trim((string) $current['ifsc'] . ' ' . (string) $current['swift']) ?: '—') : '—' ?></td><td><b><?= htmlspecialchars(trim((string) $b['ifsc'] . ' ' . (string) $b['swift'])) ?></b></td></tr>
    <tr><th>Currency</th><td><?= $__row($current, 'account_currency') ?></td><td><b><?= htmlspecialchars((string) $b['account_currency']) ?></b></td></tr>
  </table>

  <form method="post" action="/associate/bank/confirm/code" class="inline-form">
    <?= Csrf::field() ?>
    <button type="submit" class="btn-sm btn-secondary"><?= empty($b['confirm_code_hash']) ? 'E-mail me a code' : 'Send a new code' ?></button>
    <span class="muted small">to <?= htmlspecialchars($maskedEmail) ?> — valid <?= \App\Services\BankDetailsCheck::CODE_MINUTES ?> minutes</span>
  </form>
  <?php if (!empty($devCode)): ?><p class="alert alert-info">Development only — the code is <?= htmlspecialchars((string) $devCode) ?>.</p><?php endif; ?>

  <form method="post" action="/associate/bank/confirm">
    <?= Csrf::field() ?>
    <div class="field-grid">
      <label>Type the last 4 characters of the NEW account number *<input type="text" name="last4" required minlength="4" maxlength="4" pattern="[A-Za-z0-9]{4}" autocomplete="off" placeholder="e.g. 6789 (an IBAN may end in letters)" title="The last 4 characters of the new account number, letters or digits"></label>
      <label>Code we e-mailed to <?= htmlspecialchars($maskedEmail) ?> *<input type="text" name="code" required minlength="6" maxlength="6" pattern="[0-9]{6}" inputmode="numeric" autocomplete="one-time-code" placeholder="6 digits, e.g. 123456" title="The 6-digit code from the e-mail"></label>
    </div>
    <label class="checkbox-label"><input type="checkbox" name="mine" value="1" required> These are my bank details and I want my commission paid to them.</label>
    <div class="btn-row"><button type="submit">Confirm new bank details</button></div>
  </form>
  <form method="post" action="/associate/bank/not-me" data-confirm="Cancel these new bank details? NexaCrest's Managing Director and Finance team will be told.">
    <?= Csrf::field() ?>
    <button type="submit" class="btn-danger">This is not me — cancel it</button>
  </form>
  <p class="muted small">Not confirmed by <b><?= $__d($b['confirm_by']) ?></b>? The request is cancelled automatically and your current account stays in use.</p>
</div>
