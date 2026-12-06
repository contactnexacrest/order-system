<?php
/**
 * D-451 (owner 3 Dec 2026, mockup 5, confirmed twice): "Generate agreement" — the app asks first: the document, NexaCrest's
 * signature (wet ink, or the seal and signature images — MD / ED only) and the file (PDF / Word). Everything is filled from
 * the app; if anything is missing it is listed here with where to add it, and no file is made. Expects $a, $id.
 * Node twin: views/associates/_generate_agreement.njk.
 */
use App\Helpers\Csrf;
use App\Services\AssociateAgreementFill;

$__pv = AssociateAgreementFill::preview($a);
$__missing = $_SESSION['agreement_missing'][(int) $a['id']] ?? [];
unset($_SESSION['agreement_missing'][(int) $a['id']]);
$__mdEd = \App\Controllers\AssociateAdminController::isMdOrEd();
?>
<div class="section" id="generate-agreement" data-generate-agreement>
  <h2>Generate agreement</h2>
  <p class="muted small">Everything is filled in from the app: company details from Company Settings, the brand, the associate's profile and KYC, and their commission terms (Option <?= (int) $__pv['option'] ?>). Nothing is left to type except the signatures, date and place at signing.</p>
  <?php if ($__missing !== []): ?>
    <div class="review-banner bad" data-agreement-missing><b>Not made — add these first:</b><ul><?php foreach ($__missing as $__m): ?><li><?= htmlspecialchars((string) $__m) ?></li><?php endforeach; ?></ul></div>
  <?php endif; ?>
  <form method="post" action="/associates/<?= $id ?>/agreement-generate">
    <?= Csrf::field() ?>
    <?php // D-518 (owner 6 Dec 2026, mockups approved): the document is a plain line; Option 1 gets a link to the Addendum. ?>
    <input type="hidden" name="kind" value="agreement">
    <div class="doc-line" data-doc-line="agreement" data-show-when="kind=agreement"><b>Document:</b> Associate Agreement<?php if ((int) $__pv['option'] === 1): ?>
      <button type="button" class="btn-link" data-set-field="kind" data-set-value="addendum" data-addendum-link>Signed the earlier agreement (before 2 Dec 2026)? Make an Addendum instead</button><?php endif; ?></div>
    <?php if ((int) $__pv['option'] === 1): ?>
    <div class="doc-line" data-doc-line="addendum" data-show-when="kind=addendum" hidden><b>Document:</b> Addendum to the Associate Agreement <small class="muted">(for an associate who signed the earlier agreement)</small>
      <button type="button" class="btn-link" data-set-field="kind" data-set-value="agreement">Back to the Associate Agreement</button></div>
    <?php endif; ?>
    <fieldset><legend>1. NexaCrest's signature *</legend>
      <label class="checkbox-label"><input type="radio" name="signature" value="wet" required checked> <b>Wet ink</b> <small class="muted">— blank signature line and seal boxes. No seal or signature image is put in the file at all.</small></label>
      <label class="checkbox-label"><input type="radio" name="signature" value="images"<?= $__mdEd ? '' : ' disabled' ?>> <b>Seal and signature images printed</b> <small class="muted">— the company seal, the authorised signature and the Director seal as images. MD / ED only.</small></label>
    </fieldset>
    <fieldset><legend>2. File *</legend>
      <label class="checkbox-label"><input type="radio" name="format" value="pdf" required checked> PDF <small class="muted">(to print or e-mail)</small></label>
      <label class="checkbox-label"><input type="radio" name="format" value="docx"> Word (.docx) <small class="muted">(if a clause must be edited)</small></label>
    </fieldset>
    <?php // D-517 (owner 6 Dec 2026): step 4 removed — Generate always keeps the copy and downloads it; Download is also on every copy in the Agreement list. ?>
    <div class="field-grid">
      <label>Agreement number<input type="text" value="<?= htmlspecialchars((string) $__pv['number']) ?>" readonly aria-readonly="true" placeholder="e.g. SC/ASA/2026/001" data-agreement-number><span class="help-line"><?= $__pv['kept'] ? 'The associate\'s number, kept from their earlier copy.' : 'Given by the app, next in the series.' ?></span></label>
      <label>Agreement starts on *<input type="date" name="effective_on" required value="<?= htmlspecialchars((string) $__pv['effective_on']) ?>"><span class="help-line"><?= (int) $__pv['option'] === 2 ? 'From their current agreement period.' : 'Their signed date, or today.' ?></span></label>
      <label>Place of signing *<input type="text" name="place" required maxlength="100" value="<?= htmlspecialchars((string) $__pv['place']) ?>" placeholder="e.g. Bengaluru, Karnataka, India"><span class="help-line">Company city by default.</span></label>
      <?php if ((int) $__pv['option'] === 1): ?>
        <label data-show-when="kind=addendum">Number of the agreement the associate signed<input type="text" name="agreement_no" maxlength="40" value="<?= htmlspecialchars($__pv['kept'] ? (string) $__pv['number'] : '') ?>" placeholder="e.g. SC/ASA/2025/014"><span class="help-line">Addendum only, when it is not in the app.</span></label>
        <label data-show-when="kind=addendum">Date of the agreement the associate signed<input type="date" name="agreement_dated" value="<?= htmlspecialchars((string) $__pv['agreement_dated']) ?>"></label>
      <?php endif; ?>
    </div>
    <p class="note">Before making the file the app checks nothing is missing; a file is never made with blanks. Every generated copy is kept on the associate's page (Agreement, above) and downloads straight away; it is also in the Audit Log (who, when, which choices). The associate sees none until you make it available.</p>
    <button type="submit">Generate</button>
  </form>
</div>
