<?php
/**
 * D-504 (owner 5 Dec 2026: light start, "at the time of registration only we should ask for ID and address proof";
 * mockup docs/mockups/2026-12-05-associate-light-start/registration.png): his details, ID proof and address proof on one
 * page. Bank proof, video KYC, PAN card and GST certificate come later, before his first payment.
 * Node twin: views/associate_portal/registration.njk.
 *
 * @var array<string,mixed> $me
 * @var ?array<string,mixed> $idDoc
 * @var ?array<string,mixed> $addressDoc
 * @var ?array<string,mixed> $panDoc
 * @var bool $needed
 */
use App\Helpers\Csrf;
use App\Services\AssociateKyc;

$__india = ($me['based_in'] ?? 'india') === 'india';
$__v = static fn (string $k): string => htmlspecialchars((string) ($me[$k] ?? ''));
$__status = static fn (array $d): string => $d['status'] === 'accepted' ? 'accepted' : 'received — being checked';
?>
<div class="portal-page" data-registration>
  <h1>Finish your registration</h1>
  <p class="portal-help">A few minutes: your details, your ID proof and your address proof. NexaCrest checks them and then sends you your agreement to sign. Once it is signed by both, you can invite buyers.</p>
  <?php if (!$needed): ?><p class="review-banner small" data-registration-sent>Everything needed to start is with NexaCrest. You can still correct your details here.</p><?php endif; ?>

  <form method="post" action="/associate/registration" enctype="multipart/form-data">
    <?= Csrf::field() ?>
    <div class="portal-box">
      <h2>1 · Your details</h2>
      <div class="field-grid">
        <label>Full name as on your ID<input type="text" value="<?= $__v('name') ?>" readonly placeholder="Your full legal name" aria-describedby="reg-name-help"></label>
        <label>Phone / WhatsApp *<input type="tel" name="phone" required maxlength="40" value="<?= $__v('phone') ?>" placeholder="Country code and number, e.g. +[code] [number]"></label>
        <label style="grid-column:1/-1">Address *<textarea name="address" required minlength="10" maxlength="1000" rows="2" placeholder="House / flat no., street, city, postal code, country"><?= $__v('address') ?></textarea></label>
        <?php if ($__india): ?>
          <label>PAN<?= $panDoc === null ? ' *' : '' ?><input type="text" name="pan" maxlength="10" pattern="[A-Za-z]{5}[0-9]{4}[A-Za-z]" title="As on the card, e.g. ABCDE1234F" value="<?= $__v('pan') ?>" placeholder="e.g. ABCDE1234F"<?= $panDoc === null ? ' required' : '' ?>></label>
          <label>GSTIN (only if registered)<input type="text" name="gstin" maxlength="15" pattern="[0-9]{2}[A-Za-z0-9]{13}" title="15 characters, e.g. 29ABCDE1234F1Z5" value="<?= $__v('gstin') ?>" placeholder="e.g. 29ABCDE1234F1Z5"></label>
        <?php else: ?>
          <label>Tax ID (if you have one)<input type="text" name="tax_id" maxlength="50" value="<?= $__v('tax_id') ?>" placeholder="e.g. NL123456789B01"></label>
        <?php endif; ?>
      </div>
      <p class="portal-help" id="reg-name-help">Your name and e-mail are set by NexaCrest — ask us if they need correcting.</p>
    </div>

    <div class="portal-box">
      <h2>2 · ID proof and address proof</h2>
      <?php if ($idDoc !== null): ?>
        <p data-reg-id-on-file><b>ID proof:</b> on file — <?= $__status($idDoc) ?>.</p>
      <?php else: ?>
        <div class="field-grid">
          <?php if ($__india): ?>
            <label>Which ID proof *<select name="id_kind" required><option value="">Choose…</option><option value="aadhaar">Aadhaar card</option><option value="identity">Passport or other ID document</option></select></label>
          <?php endif; ?>
          <label>Type of ID document<?= $__india ? '' : ' *' ?><select name="id_doc_type"<?= $__india ? ' data-required-if="id_kind=identity" data-required-if-message="Choose the type of ID document: Passport, National ID card, Residence permit or Driving licence."' : ' required' ?>><option value="">Choose…</option>
            <?php foreach (AssociateKyc::ID_DOC_TYPES as $__t => $__tl): ?><option value="<?= htmlspecialchars($__t) ?>"><?= htmlspecialchars($__tl) ?></option><?php endforeach; ?></select></label>
          <label>Number on the document (if it has one)<input type="text" name="id_reference" maxlength="40" placeholder="<?= $__india ? 'e.g. Z1234567 — Aadhaar: last 4 digits only' : 'e.g. Z1234567' ?>" autocomplete="off"></label>
          <label>ID proof file *<input type="file" name="id_file" required accept=".pdf,.jpg,.jpeg,.png"></label>
        </div>
      <?php endif; ?>
      <?php if ($addressDoc !== null): ?>
        <p data-reg-address-on-file><b>Address proof:</b> on file — <?= $__status($addressDoc) ?>.</p>
      <?php else: ?>
        <div class="field-grid">
          <label>Address proof file<?= $idDoc === null ? '' : ' *' ?><small class="muted"> — utility bill, bank statement, rental agreement…</small><input type="file" name="address_file" accept=".pdf,.jpg,.jpeg,.png"<?= $idDoc === null ? ' data-required-unless-ticked="id_shows_address"' : ' required' ?>></label>
          <?php if ($idDoc === null): ?><label class="checkbox"><input type="checkbox" name="id_shows_address" value="1"> My ID proof also shows my address</label><?php endif; ?>
        </div>
      <?php endif; ?>
      <p class="portal-help">Your bank details<?= $__india ? ', a short video KYC, your PAN card and your GST certificate (if registered)' : ' and a short video KYC' ?> come later — before your first payment. You will see them on your Home page.</p>
    </div>

    <p><button type="submit" class="btn-sm">Send for checking</button>
      <button type="submit" name="later" value="1" class="btn-sm btn-secondary" formnovalidate>Save and finish later</button>
      <a class="small" href="/associate/registration?later=1" style="margin-left:.5rem">Look around first</a></p>
  </form>
</div>
