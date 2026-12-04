<?php
use App\Helpers\Csrf;
use App\Repositories\AssociateBankRepository;
use App\Repositories\AssociateDocumentRepository;

$__india = $me['based_in'] === 'india';
$__d = static fn ($v): string => $v ? \App\Helpers\Dates::short(substr((string) $v, 0, 10)) : '—';
$__pct = static fn ($r): string => rtrim(rtrim(number_format((float) $r, 2), '0'), '.') . '%';
$__usable = AssociateBankRepository::usable((int) $me['id']);
?>
<div class="card page-wide">
  <h1>My profile</h1>
  <?php $__todoTop = \App\Services\AssociateKyc::agreementStatus($me, $documents)['status'] === 'accepted' ? [] : \App\Services\AssociateAgreementFill::associateToDo($me); /* owner 4 Dec 2026 */ ?>
  <?php if ($__todoTop !== []): ?>
    <div class="review-banner bad" data-agreement-todo><b>Needed for your agreement — please add:</b><ul><?php foreach ($__todoTop as $__t): ?><li><?= htmlspecialchars($__t) ?></li><?php endforeach; ?></ul>NexaCrest cannot prepare your agreement until these are in.</div>
  <?php endif; ?>
  <table class="kv">
    <tr><th>Name</th><td><?= htmlspecialchars((string) $me['name']) ?></td></tr>
    <tr><th>Associate number</th><td data-associate-no>A<?= sprintf('%04d', (int) $me['id']) ?> <small class="muted">— shown on your payment advices</small></td></tr>
    <tr><th>E-mail (login)</th><td><?= htmlspecialchars((string) $me['email']) ?> <small class="muted">— ask NexaCrest to change it</small></td></tr>
    <tr><th>Agreement</th><td><?php if (empty($me['agreement_signed_on'])): ?>Not signed yet<?php else: ?>Signed <?= $__d($me['agreement_signed_on']) ?>, ends <?= $__d($me['agreement_ends_on']) ?><?php endif; ?><?php if (!empty($me['agreement_file_id'])): ?> · <a href="/associate/agreement">Download my agreement</a><?php endif; ?></td></tr>
    <tr><th>My commission</th><td>
      <?php if ((int) $me['no_commission'] === 1): ?>No commission under your agreement.<?php else: ?>
      <?php require __DIR__ . '/_my_commission.php'; // D-292: the current % only, and How it works ?><?php endif; ?></td></tr>
  </table>

  <div class="section" id="contact">
    <h2>Contact and tax details</h2>
    <form method="post" action="/associate/profile">
      <?= Csrf::field() ?>
      <div class="field-grid">
        <label>Phone *<input type="tel" name="phone" required maxlength="40" value="<?= htmlspecialchars((string) ($me['phone'] ?? '')) ?>" placeholder="Country code and number, e.g. +[code] [number]"></label>
        <?php if ($__india): ?><label>PAN<input type="text" name="pan" maxlength="10" pattern="[A-Za-z]{5}[0-9]{4}[A-Za-z]" title="As on the card, e.g. ABCDE1234F" value="<?= htmlspecialchars((string) ($me['pan'] ?? '')) ?>" placeholder="e.g. ABCDE1234F"></label><?php endif; ?>
        <?php if ($__india): // Indian GST — only for an associate based in India ?><label>GSTIN (if registered)<input type="text" name="gstin" maxlength="15" pattern="[0-9]{2}[A-Za-z0-9]{13}" value="<?= htmlspecialchars((string) ($me['gstin'] ?? '')) ?>" placeholder="e.g. 29ABCDE1234F1Z5"></label><?php endif; ?>
        <label style="grid-column:1/-1">Address *<?= trim((string) ($me['address'] ?? '')) === '' ? ' <small class="text-danger" data-address-needed>— needed for your agreement</small>' : '' ?><textarea name="address" required minlength="10" maxlength="1000" rows="2" placeholder="House / flat no., street, city, postal code, country"><?= htmlspecialchars((string) ($me['address'] ?? '')) ?></textarea></label>
      </div>
      <button type="submit" class="btn-sm">Save</button>
    </form>
  </div>

  <div class="section">
    <h2>Bank details</h2>
    <p class="muted small" data-bank-why><?php // Owner decision D-418 ?><b>Why we ask:</b> so your commission goes into the right account, in your own name; so nobody can redirect your money; and because Indian tax and foreign-payment rules require it. Only our accounts team sees these details. The account number is stored encrypted and shown everywhere else only as its last 4 digits.</p>
    <p>Payments go to: <b><?= $__usable ? htmlspecialchars(AssociateBankRepository::masked($__usable)) : 'no verified account yet' ?></b></p>
    <table class="list"><tr><th>Sent</th><th>Account</th><th>Status</th></tr>
      <?php foreach ($banks as $b): ?><tr><td><?= $__d($b['requested_at']) ?></td><td><?= htmlspecialchars(AssociateBankRepository::masked($b)) ?></td>
        <td><?= htmlspecialchars(\App\Services\AssociateBankConfirmation::associateStatus($b)) ?><?php if ($b['status'] === 'awaiting_confirmation'): ?> <a class="btn-sm" href="/associate/bank/confirm">Review now</a><?php endif; ?></td></tr><?php endforeach; ?>
      <?php if ($banks === []): ?><tr><td colspan="3" class="muted">None yet.</td></tr><?php endif; ?>
    </table>
    <details><summary><?= $banks === [] ? 'Add my bank details' : 'Change my bank details' ?></summary>
      <p class="muted small">You confirm new details with a code we e-mail you (within <?= \App\Services\BankDetailsCheck::CONFIRM_DAYS ?> days). Then NexaCrest checks them. Until then, we keep paying into your current account. We start paying into a changed account <?= \App\Services\BankDetailsCheck::waitDays(false) ?> days after we have checked it<?= \App\Services\BankDetailsCheck::waitDays(true) > 0 ? ', a first account ' . \App\Services\BankDetailsCheck::waitDays(true) . ' days after' : '' ?>.</p>
      <form method="post" action="/associate/bank" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <?php require __DIR__ . '/_bank_fields.php'; ?>
        <button type="submit" class="btn-sm">Send — then confirm with the e-mailed code</button>
      </form>
    </details>
  </div>

  <?php $__ag = \App\Services\AssociateKyc::agreementStatus($me, $documents); /* D-459: after KYC */ ?>
  <div class="section" id="agreement" data-my-agreement>
    <h2>My agreement</h2>
    <p>Status: <span class="badge <?= ['accepted' => 'badge-success', 'rejected' => 'badge-danger', 'pending' => 'badge-warning', 'to_sign' => 'badge-warning'][$__ag['status']] ?? '' ?>"><?= htmlspecialchars(\App\Services\AssociateKyc::AGREEMENT_STATUS_LABELS[$__ag['status']]) ?></span>
      <?php if ($__ag['status'] === 'rejected' && !empty($__ag['doc']['review_reason'])): ?><br><small><?= htmlspecialchars((string) $__ag['doc']['review_reason']) ?></small><?php endif; ?></p>
    <?php if ($__ag['sent'] !== null && $__ag['status'] !== 'accepted'): ?>
      <p><a class="btn btn-sm" href="/associate/agreement/to-sign" data-agreement-to-sign>Download my agreement <?= htmlspecialchars((string) $__ag['sent']['agreement_no']) ?></a></p>
      <ol class="small"><li>Print it and read it.</li><li>Initial every page and sign the signature box, with the date and place.</li><li>Scan or photograph all pages into one PDF.</li><li>Upload it below: choose "Signed agreement" as the document.</li></ol>
    <?php endif; ?>
    <p class="muted small">Your account becomes active — and your personal code and links start working — once we have accepted your documents and your signed agreement. Your bank details can follow later — we need them before your first payment.</p>
  </div>
  <div class="section" id="kyc">
    <h2>My documents (identity and bank checks)</h2>
    <?php // Owner decision D-252 (A3): the KYC checklist — NexaCrest checks each document; commission is paid once all are accepted. ?>
    <table class="list"><tr><th>Needed</th><th>Status</th><th>Document</th></tr>
      <?php foreach ($kyc as $__i): ?>
        <tr><td><?= htmlspecialchars($__i['label']) ?></td>
          <td><span class="badge <?= ['accepted' => 'badge-success', 'rejected' => 'badge-danger', 'pending' => 'badge-warning'][$__i['status']] ?? '' ?>"><?= htmlspecialchars($__i['status_label'] ?? \App\Services\AssociateKyc::STATUS_LABELS[$__i['status']]) ?></span>
            <?php if ($__i['status'] === 'rejected' && !empty($__i['doc']['review_reason'])): ?><br><small><?= htmlspecialchars((string) $__i['doc']['review_reason']) ?> — please upload it again.</small><?php endif; ?></td>
          <td><?= $__i['key'] === 'video' ? ($__i['video'] !== null ? 'Done on ' . $__d($__i['video']['on']) : ($__i['status'] === 'pending' ? 'Your video was received — NexaCrest is checking it.' : 'Record a short video and upload it below: choose "Video KYC (recorded video)" — the steps and your code are shown there.')) : ($__i['doc'] !== null ? htmlspecialchars(AssociateDocumentRepository::KINDS[$__i['doc']['kind']] ?? $__i['doc']['kind']) . (!empty($__i['doc']['id_doc_type']) ? ' — ' . htmlspecialchars(\App\Services\AssociateKyc::ID_DOC_TYPES[$__i['doc']['id_doc_type']] ?? (string) $__i['doc']['id_doc_type']) : '') . (!empty($__i['doc']['reference']) ? ' · ' . htmlspecialchars((string) $__i['doc']['reference']) : '') : ($__i['by_nexacrest'] ? 'On file at NexaCrest' : '—')) ?></td></tr>
      <?php endforeach; ?>
    </table>
    <p class="muted small">Once we have accepted every document above, we send you your agreement to sign (see My agreement). We pay commission once your signed agreement, your bank proof and your bank details are accepted too.</p>
    <?php if (($__grace = \App\Services\AssociateKyc::addressGraceNote($me)) !== null): // D-290 ?><p class="small" data-address-grace><?= htmlspecialchars($__grace) ?></p><?php endif; ?>
    <?php if (($__vgrace = \App\Services\AssociateKyc::videoGraceNote($me)) !== null): // D-417 ?><p class="small" data-video-grace><?= htmlspecialchars($__vgrace) ?></p><?php endif; ?>
    <h3>All documents</h3>
    <table class="list"><tr><th>Added</th><th>Document</th><th>Number / reference</th><th>Status</th><th></th></tr>
      <?php foreach ($documents as $d): ?><tr><td><?= $__d($d['created_at']) ?></td><td><a href="/associate/documents/<?= (int) $d['id'] ?>"><?= htmlspecialchars(AssociateDocumentRepository::KINDS[$d['kind']] ?? $d['kind']) ?></a></td><td><?= htmlspecialchars((string) ($d['reference'] ?? '')) ?></td>
        <td><?= htmlspecialchars(['accepted' => 'Accepted', 'rejected' => 'Rejected', 'received' => 'Being checked'][$d['status']] ?? (string) $d['status']) ?></td>
        <td><?php if (AssociateDocumentRepository::removableByAssociate($d)): // D-458: only while NexaCrest has not checked it ?><form method="post" action="/associate/documents/<?= (int) $d['id'] ?>/remove" class="inline-form" data-remove-document><?= Csrf::field() ?><button type="submit" class="btn-sm btn-secondary" data-confirm="Remove this <?= htmlspecialchars(AssociateDocumentRepository::KINDS[$d['kind']] ?? 'document') ?>? Use this only if you uploaded the wrong file — you can then upload the right one.">Remove</button></form><?php endif; ?></td></tr><?php endforeach; ?>
      <?php if ($documents === []): ?><tr><td colspan="5" class="muted">None yet.</td></tr><?php endif; ?>
    </table>
    <form method="post" action="/associate/documents" enctype="multipart/form-data">
      <?= Csrf::field() ?>
      <div class="field-grid">
        <?php $__docKinds = AssociateDocumentRepository::uploadKinds((string) ($me['based_in'] ?? '')); /* owner 4 Dec 2026: no Indian papers for an associate abroad */ require dirname(__DIR__) . '/associates/_doc_upload_fields.php'; ?>
      </div>
      <?php [$__vcode, $__vuntil] = \App\Services\AssociateKyc::videoCode($me); /* D-456: his one-time code */ ?>
      <div class="review-banner small" data-show-when="kind=video_kyc" data-video-steps>
        <strong>Video KYC — record a short video (about 1 minute)</strong><br>
        Your code: <strong data-video-code><?= htmlspecialchars($__vcode) ?></strong> (valid until <?= $__d($__vuntil) ?>)
        <ol><?php foreach (\App\Services\AssociateKyc::videoSteps($__vcode) as $__step): ?><li><?= htmlspecialchars($__step) ?></li><?php endforeach; ?></ol>
        NexaCrest will check it and mark it Accepted, or tell you what to record again.
      </div>
      <button type="submit" class="btn-sm">Upload</button>
    </form>
    <p class="muted small"><?= $__india ? 'India: PAN card, ID proof (Aadhaar card — we keep only its last 4 digits — or an ID document), address proof, GST certificate if registered; then your signed agreement; bank proof and bank details before your first payment.' : 'Outside India: ID proof (passport, national ID card, residence permit or driving licence), address proof; bank proof and bank details before your first payment; also tax residency certificate, Form 10F, and a declaration that you have no fixed place of business in India ("no-PE declaration").' ?></p>
    <p class="muted small">Uploaded the wrong file? Press <b>Remove</b> next to it while it is still being checked, then upload the right one. Once NexaCrest has accepted or rejected a document it stays on your record.</p>
    <p class="muted small">ID proof and address proof are two separate uploads. If one document shows both (e.g. a passport with your current address), upload it once as "ID document" and once as "Address proof" — we check each on its own.</p>
  </div>
</div>
