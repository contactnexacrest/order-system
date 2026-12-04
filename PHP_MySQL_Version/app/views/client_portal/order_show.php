<?php use App\Helpers\Csrf; use App\Helpers\Dates; ?>
<?php
// D-471 (owner 4 Dec 2026, mockup buyer-2 approved): progress track and one "Next:" line at the top, then tabs
// (Overview · Documents · Purchase order · Payments · Messages · Help & feedback); a red count where something waits.
// The rules of what is shown are unchanged: D-106, D-125, D-127, D-132, D-133, D-206.
$__track = \App\Services\ClientPortalView::track($order);
$__stage = \App\Repositories\AssociatePortalRepository::stageLabel($order);
$__wkeys = array_column($waiting, 'key');
$__piIssued = $paymentReportRefusal === null;
$__port = (string) (($order['port_of_discharge_name'] ?? '') ?: (($order['port_of_discharge_city'] ?? '') ?: (($order['port_of_discharge_text'] ?? '') ?: '')));
$__cnt = static fn (bool $on): string => $on ? ' <span class="portal-count">1</span>' : '';
?>
<div class="page-wide">
  <p class="portal-help"><a href="/client">&larr; My orders</a></p>
  <div class="portal-hello">
    <div><h1>Order <?= htmlspecialchars($order['order_reference'] ?? ('#' . $order['id'])) ?> <span class="chip <?= $__track === [] ? 'chip-grey' : ($__stage === 'Shipped' ? 'chip-ok' : 'chip-info') ?>" data-buyer-stage><?= htmlspecialchars($__stage) ?></span></h1>
      <div class="portal-help">Ordered <?= htmlspecialchars(Dates::short(substr((string) $order['created_at'], 0, 10))) ?><?php $__pl = \App\Services\ClientPortalView::productLine($products); ?><?= $__pl !== '' ? ' · ' . htmlspecialchars($__pl) : '' ?><?= !empty($order['incoterm_code']) ? ' · ' . htmlspecialchars((string) $order['incoterm_code']) . ($__port !== '' ? ' ' . htmlspecialchars($__port) : '') : '' ?></div></div>
    <div class="btn-row"><a class="btn-sm btn-secondary" href="/client/orders/<?= (int) $order['id'] ?>/reorder">Order the same again</a></div>
  </div>
  <div class="portal-box" data-buyer-next>
    <?php if ($__track !== []): ?><div class="buyer-track"><?php foreach (\App\Services\ClientPortalView::STEPS as $__k => $__s): ?><div class="<?= $__track[$__k] ?>"><?= htmlspecialchars($__s) ?></div><?php endforeach; ?></div><?php endif; ?>
    <p style="margin:.6rem 0 0"><b>Next:</b> <?= htmlspecialchars(\App\Services\ClientPortalView::nextLine($order, $waiting)) ?></p>
  </div>

  <?php if (!empty($ocAcknowledgment) && $ocAcknowledgment['acknowledged_at'] === null): ?>
  <div class="portal-box" id="confirm-order">
    <h2>Please confirm your order</h2>
    <p>Please check your order details below. If they are correct, press the button to confirm.</p>
    <table class="list">
      <tr><th>Order Reference</th><td><?= htmlspecialchars($order['order_reference']) ?></td></tr>
      <tr><th>Product(s)</th><td><?php
        $lines = [];
        foreach ($products as $p) {
            $lines[] = htmlspecialchars($p['description']) . ' (Qty: ' . htmlspecialchars((string) $p['quantity']) . ' ' . htmlspecialchars($p['unit'] ?? '') . ')';
        }
        echo implode('<br>', $lines) ?: '—';
      ?></td></tr>
      <tr><th>Total Order Value</th><td><?= htmlspecialchars($order['currency_code'] ?? '') ?> <?= number_format((float) $totalFobValue, 2) ?></td></tr>
      <tr><th>Delivery terms (Incoterm)</th><td><?= htmlspecialchars($order['incoterm_code'] ?? '—') ?></td></tr>
      <tr><th>Port where the goods arrive</th><td><?= htmlspecialchars((string) (($order['port_of_discharge_name'] ?? '') ?: (($order['port_of_discharge_city'] ?? '') ?: (($order['port_of_discharge_text'] ?? '') ?: '—')))) ?></td></tr>
    </table>
    <?php if (!$downloadsHidden): ?><p class="muted small">The full Order Confirmation document is available to download above under Documents.</p><?php endif; ?>
    <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/acknowledge-oc">
      <?= Csrf::field() ?>
      <button type="submit" class="btn-success">Yes, this is correct — please go ahead</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="portal-tabs" data-page-tabs>
    <div class="tabs-nav" role="tablist">
      <button type="button" class="tab-btn" data-tab-target="overview" aria-selected="true">Overview</button>
      <?php if (!$downloadsHidden): ?><button type="button" class="tab-btn" data-tab-target="documents" aria-selected="false">Documents (<?= count($documents) ?>)</button><?php endif; ?>
      <button type="button" class="tab-btn" data-tab-target="purchase-order" aria-selected="false">Purchase order<?= $__cnt(in_array('po', $__wkeys, true)) ?></button>
      <button type="button" class="tab-btn" data-tab-target="payments" aria-selected="false">Payments<?= $__cnt(in_array('payment', $__wkeys, true)) ?></button>
      <button type="button" class="tab-btn" data-tab-target="messages" aria-selected="false">Messages (<?= count($comments) ?>)</button>
      <button type="button" class="tab-btn" data-tab-target="feedback" aria-selected="false">Help &amp; feedback<?= $__cnt(in_array('review', $__wkeys, true)) ?></button>
    </div>
    <div class="portal-tabs-body">

  <div class="tab-panel" id="overview" data-page-tab-panel>
    <div class="portal-grid2">
      <div class="portal-box"><h2>Your order</h2>
        <table class="kv">
          <tr><th>Product<?= count($products) > 1 ? 's' : '' ?></th><td><?php foreach ($products as $__p): ?><div><?= htmlspecialchars((string) $__p['description']) ?> (<?= htmlspecialchars(\App\Services\ClientPortalView::qty($__p['quantity'] ?? 0)) ?> <?= htmlspecialchars((string) ($__p['unit'] ?? '')) ?>)</div><?php endforeach; ?><?= $products === [] ? '—' : '' ?></td></tr>
          <?php if ($__piIssued): ?><tr><th>Order value</th><td><?= htmlspecialchars((string) ($order['currency_code'] ?? '')) ?> <?= number_format((float) $totalFobValue, 2) ?> <span class="portal-help">(Proforma Invoice)</span></td></tr><?php endif; ?>
          <tr><th>Delivery terms</th><td><?= htmlspecialchars((string) ($order['incoterm_code'] ?? '') ?: '—') ?></td></tr>
          <tr><th>Port where the goods arrive</th><td><?= htmlspecialchars($__port !== '' ? $__port : '—') ?></td></tr>
          <tr><th>Your PO number</th><td><?= ($__po = \App\Services\ClientPortalView::poNumber($order)) !== null ? htmlspecialchars($__po) : '<span class="portal-help">Not given yet</span>' ?></td></tr>
        </table></div>
      <div class="portal-box" data-buyer-order-todo><h2>Waiting for you</h2>
        <ul class="todo-list">
          <?php foreach ($waiting as $__n => $__t): ?><li><span class="n"><?= $__n + 1 ?></span><span class="t"><b><?= htmlspecialchars($__t['title']) ?></b><span><?= htmlspecialchars($__t['detail']) ?></span></span><a class="btn btn-sm" href="#<?= htmlspecialchars($__t['tab']) ?>"><?= htmlspecialchars($__t['button']) ?></a></li><?php endforeach; ?>
          <?php if ($waiting === []): ?><li><span class="t"><span>Nothing to do for you on this order right now.</span></span></li><?php endif; ?>
        </ul></div>
    </div>
  </div>

  <?php /* External QA report M-02: global + per-client document-download visibility. */ ?>
  <?php if (!$downloadsHidden): ?>
  <div class="tab-panel" id="documents" data-page-tab-panel>
  <div class="section">
    <h2>Documents</h2>
    <p class="muted small">Every document we've finalized for your order so far — download any time.</p>
    <table class="list">
      <tr><th>Document</th><th>Reference</th><th>Date</th><th></th></tr>
      <?php foreach ($documents as $d): ?>
      <tr>
        <td><?= htmlspecialchars($d['document_type_name']) ?></td>
        <td><?= htmlspecialchars($d['document_reference'] ?? '—') ?></td>
        <td><?= htmlspecialchars(Dates::human($d['generated_at'])) ?></td>
        <td><a href="/client/documents/<?= (int) $d['id'] ?>/download">Download PDF</a></td>
      </tr>
      <?php endforeach; ?>
      <?php if (empty($documents)): ?>
        <tr><td colspan="4" class="muted">No documents available yet — check back once your order progresses.</td></tr>
      <?php endif; ?>
    </table>
  </div>
  </div>
  <?php endif; ?>

  <div class="tab-panel" id="purchase-order" data-page-tab-panel>
  <div class="section">
    <h2>Your purchase order</h2>
    <?php if (!in_array($order['status'] ?? '', ['cancelled', 'lost'], true) && !$advanceCleared): /* D-269, D-330: no upload invitation once upload is closed (cancelled, did not go ahead, or advance received) */ ?>
      <p class="muted small">After you sign your purchase order, upload a scan of it here. You can upload a corrected copy later. We keep every copy you upload.</p>
    <?php endif; ?>
    <?php if (!empty($buyerPoDocuments)): ?>
      <table class="list">
        <tr><th>File</th><th>Uploaded</th></tr>
        <?php foreach ($buyerPoDocuments as $doc): ?>
        <tr>
          <td><?= htmlspecialchars($doc['original_filename']) ?></td>
          <td><?= htmlspecialchars(Dates::human($doc['uploaded_at'])) ?></td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php else: ?>
      <p class="muted">You have not uploaded your purchase order yet.</p>
    <?php endif; ?>
    <?php if (in_array($order['status'] ?? '', ['cancelled', 'lost'], true)): ?>
      <p class="muted small"><?= ($order['status'] ?? '') === 'lost' ? 'This order did not go ahead' : 'This order was cancelled' ?>, so you can no longer upload a purchase order.</p>
    <?php elseif ($advanceCleared): ?>
      <p class="muted small">We have received your advance payment, so you can no longer upload here. If you need to send us a new copy, please contact your NexaCrest contact person.</p>
    <?php else: ?>
      <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/buyer-po" enctype="multipart/form-data">
        <?= Csrf::field() ?>
        <label>Your PO number <small class="muted">(needed the first time you upload)</small><input type="text" name="buyers_po_ref" placeholder="e.g., PO-2026-0142" maxlength="100"></label>
        <label>Your signed purchase order (file) <input type="file" name="document" accept=".pdf,.jpg,.jpeg,.png,.eml,.msg" required></label>
        <button type="submit" class="btn-sm">Upload</button>
      </form>
    <?php endif; ?>
  </div>
  </div>

  <div class="tab-panel" id="messages" data-page-tab-panel>
  <div class="section" id="order-updates">
    <h2>Order Updates</h2>
    <p class="muted">A running conversation with our team about this order. Post a message any time — you can attach photos or videos too.</p>
    <div class="chat-thread">
      <?php if (empty($comments)): ?>
        <p class="chat-empty">No updates yet.</p>
      <?php endif; ?>
      <?php foreach ($comments as $c): ?>
        <?php $isStaff = $c['author_type'] === 'staff'; ?>
        <div class="chat-bubble-row <?= $isStaff ? 'client' : 'staff' ?>">
          <div class="chat-bubble <?= $isStaff ? 'client' : 'staff' ?>">
            <div class="chat-bubble-meta">
              <span class="who"><?= $isStaff ? 'Our Team' : 'You' ?></span>
              <span><?= htmlspecialchars(Dates::human($c['created_at'])) ?></span>
            </div>
            <?php if ($c['body']): ?><div class="chat-bubble-body"><?= htmlspecialchars($c['body']) ?></div><?php endif; ?>
            <?php if (!empty($c['attachments'])): ?>
              <div class="chat-attachments">
                <?php foreach ($c['attachments'] as $att): ?>
                  <?php
                    $mime = (string) ($att['mime_type'] ?? '');
                    $url = "/client/orders/{$order['id']}/comment-attachments/{$att['file_id']}/download";
                  ?>
                  <?php if (str_starts_with($mime, 'image/')): ?>
                    <a href="<?= $url ?>" target="_blank"><img class="chat-attachment-image" src="<?= $url ?>" alt="<?= htmlspecialchars($att['original_filename']) ?>"></a>
                  <?php elseif (str_starts_with($mime, 'video/')): ?>
                    <video class="chat-attachment-video" controls src="<?= $url ?>"></video>
                  <?php else: ?>
                    <a class="chat-attachment-file" href="<?= $url ?>"><?= htmlspecialchars($att['original_filename']) ?></a>
                  <?php endif; ?>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <form class="chat-post-form" method="post" action="/client/orders/<?= (int) $order['id'] ?>/comments#order-updates" enctype="multipart/form-data">
      <?= Csrf::field() ?>
      <textarea name="body" placeholder="Write a message…" aria-label="Write a message"><?= htmlspecialchars($oldCommentBody ?? '') ?></textarea>
      <div class="chat-post-form-row">
        <input type="file" name="attachments[]" multiple accept="image/*,video/*,.pdf" aria-label="Attachments">
        <button type="submit" class="btn-sm" data-loading-text="Sending…">Send</button>
      </div>
    </form>
  </div>
  </div>

  <div class="tab-panel" id="payments" data-page-tab-panel>
  <div class="section">
    <h2>Report a Payment</h2>
    <?php if (!empty($paymentReportRefusal)): ?>
    <p class="muted"><strong><?= htmlspecialchars($paymentReportRefusal) ?></strong></p>
    <?php else: ?>
    <p class="muted">Have you paid for this order? Tell us the payment details below. We will check our bank statement and then update your order.</p>
    <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/report-payment" enctype="multipart/form-data">
      <?= Csrf::field() ?>
      <div class="field-grid">
        <label>Which Payment? *
          <select name="payment_type" required>
            <option value="">Choose…</option>
            <option value="advance">Advance Payment</option>
            <option value="balance">Balance Payment</option>
            <option value="freight">Freight Payment</option>
          </select>
        </label>
        <label>Bank reference number (transaction ID, UTR or SWIFT reference) *<input type="text" name="transaction_ref" required maxlength="150" placeholder="Your bank's transfer reference, e.g. the SWIFT / MT103 reference"></label>
        <label>Amount Paid<input type="number" name="amount" min="0.01" max="999999999999.99" step="0.01" placeholder="e.g. 12500.00"></label>
        <label>Date Paid<input type="date" name="payment_date" min="2000-01-01" max="<?= date('Y-m-d') ?>"></label>
        <label>Paid from (bank and account)<input type="text" name="payer_bank_details" placeholder="e.g. Sent from HSBC UK, account ending 4321" maxlength="255"></label>
        <label>Payment Screenshot / Proof of Payment (optional)<input type="file" name="screenshot" accept=".pdf,.jpg,.jpeg,.png"></label>
      </div>
      <button type="submit">Submit Payment Details</button>
    </form>
    <?php endif; ?>

    <?php if (!empty($paymentReports)): ?>
      <h3 style="margin-top:20px">Payments you have told us about</h3>
      <table class="list">
        <tr><th>Payment</th><th>Bank reference number (transaction ID, UTR or SWIFT reference)</th><th>Amount</th><th>Date</th><th>Status</th><th>Attachment</th></tr>
        <?php foreach ($paymentReports as $r): ?>
        <tr>
          <td><?= htmlspecialchars(ucfirst($r['payment_type'])) ?></td>
          <td><?= htmlspecialchars($r['transaction_ref']) ?></td>
          <td><?= $r['amount'] !== null ? number_format((float) $r['amount'], 2) . ' ' . htmlspecialchars($order['currency_code'] ?? '') : '—' ?></td>
          <td><?= htmlspecialchars($r['payment_date'] ?? '—') ?></td>
          <td><?= $r['status'] === 'reviewed' ? 'Reviewed by our team' : 'Received — we are checking it' ?></td>
          <td>
            <?php if (!empty($r['screenshot_file_id'])): ?>
              <?php $screenshotUrl = '/client/orders/' . (int) $order['id'] . '/payment-reports/' . (int) $r['id'] . '/screenshot'; ?>
              <?php if (str_starts_with((string) $r['screenshot_mime_type'], 'image/')): ?>
                <a href="<?= $screenshotUrl ?>" target="_blank"><img src="<?= $screenshotUrl ?>" alt="Payment screenshot" class="asset-preview" style="max-height:60px;"></a>
              <?php else: ?>
                <a href="<?= $screenshotUrl ?>" target="_blank">View attachment</a>
              <?php endif; ?>
            <?php else: ?>
              <span class="muted small">—</span>
            <?php endif; ?>
          </td>
        </tr>
        <?php endforeach; ?>
      </table>
    <?php endif; ?>
  </div>
  </div>

  <div class="tab-panel" id="feedback" data-page-tab-panel>
  <?php if ((int) $order['dispute_button_visible_to_client'] === 1): ?>
  <div class="section">
    <h2>Ask to cancel this order</h2>
    <p class="muted">Do you want to cancel this order? Tell us here. We will reply within the time given in your order terms.</p>
    <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/disputes">
      <?= Csrf::field() ?>
      <label>Describe the issue *<textarea name="description" rows="4" required placeholder="Describe the issue"></textarea></label>
      <button type="submit">Ask to cancel this order</button>
    </form>
  </div>
  <?php endif; ?>

  <div class="section" id="order-complaints">
    <h2>Tell us what we could do better</h2>
    <p class="muted">Something about this order we could do better next time? Tell us here and a NexaCrest team member will reply.</p>
    <?php foreach ($orderComplaints as $c): ?>
      <div class="card-nested" style="margin-bottom:0.75rem">
        <p class="muted small" style="margin:0 0 0.4rem;">Raised <?= htmlspecialchars(Dates::human($c['created_at'])) ?> — <?= htmlspecialchars(ucfirst($c['status'])) ?></p>
        <p style="margin:0 0 0.5rem;"><?= nl2br(htmlspecialchars($c['description'])) ?></p>
        <?php foreach ($c['replies'] as $r): ?>
          <div style="border-top:1px solid var(--line, #EFE6D2);padding:0.4rem 0;">
            <p class="muted small" style="margin:0;"><?= $r['author_type'] === 'staff' ? 'Our Team' : 'You' ?> — <?= htmlspecialchars(Dates::human($r['created_at'])) ?></p>
            <p style="margin:0;"><?= nl2br(htmlspecialchars($r['body'])) ?></p>
          </div>
        <?php endforeach; ?>
        <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/complaints/<?= (int) $c['id'] ?>/replies" style="margin-top:0.5rem">
          <?= Csrf::field() ?>
          <textarea name="body" rows="2" placeholder="Reply…" required aria-label="Reply"></textarea>
          <button type="submit" class="btn-sm">Send</button>
        </form>
      </div>
    <?php endforeach; ?>
    <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/complaints">
      <?= Csrf::field() ?>
      <label>Describe the issue *<textarea name="description" rows="3" required placeholder="e.g. packaging could be sturdier, or a delay in replies"></textarea></label>
      <button type="submit">Report This Issue</button>
    </form>
  </div>

  <div class="section" id="order-review">
    <h2>Your review of this order</h2>
    <?php // External QA report N-12: step 14 is a post-shipment step — rating work that isn't finished yet doesn't make sense. ?>
    <?php if (in_array($order['status'], ['shipped_docs_sent', 'complete'], true)): ?>
      <p class="muted">Let us know how we did on this order — your rating and comments are visible to our team.</p>
      <form method="post" action="/client/orders/<?= (int) $order['id'] ?>/feedback">
        <?= Csrf::field() ?>
        <label>Rating *
          <select name="rating" required>
            <option value="">Choose a rating…</option>
            <?php for ($i = 5; $i >= 1; $i--): ?>
              <option value="<?= $i ?>" <?= (!empty($orderFeedback) && (int) $orderFeedback['rating'] === $i) ? 'selected' : '' ?>><?= str_repeat('★', $i) ?><?= str_repeat('☆', 5 - $i) ?> (<?= $i ?>/5)</option>
            <?php endfor; ?>
          </select>
        </label>
        <label>Your review<textarea name="comments" rows="5" placeholder="Type your comments"><?= htmlspecialchars(!empty($orderFeedback) ? (string) ($orderFeedback['comments'] ?? '') : ($testimonialSuggestion ?? '')) ?></textarea></label>
        <p class="muted small"><?= !empty($orderFeedback) ? 'This is the review you left. You can change it above.' : 'To help you start, we wrote a suggested review based on your order. You can change it above.' ?></p>
        <button type="submit"><?= !empty($orderFeedback) ? 'Update Feedback' : 'Submit Feedback' ?></button>
      </form>
      <?php if (!empty($orderFeedback)): ?>
        <p class="muted small">Last submitted: <?= htmlspecialchars(Dates::human($orderFeedback['submitted_at'])) ?></p>
      <?php endif; ?>
    <?php else: ?>
      <p class="muted">You can leave a review after we send you the shipping documents for this order.</p>
    <?php endif; ?>
  </div>
  </div>
    </div>
  </div>
</div>
