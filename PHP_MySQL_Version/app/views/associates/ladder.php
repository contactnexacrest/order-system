<?php
/**
 * Owner decision D-245 P3: associate commission settings. When commission is paid,
 * the counting-order threshold, buyer registration and GST: "Manage associate rules" (D-411: MD, ED, others given it);
 * TDS and the bank waiting days as before. Levels and the ladder: Admin → Pricing.
 * Whole-app redesign (owner "approve all", 5 Dec 2026, mockup a05): D-472 tabs, one job per tab. The page keeps its two
 * forms: Option 2 (its own form, /associates/rate-card-settings) and the other four tabs (one form, /associates/ladder);
 * fields in hidden tabs still submit. Each tab's Save button sends return_tab so the save comes back to that tab.
 * Node twin: views/associates/ladder.njk.
 */
use App\Helpers\Csrf;
$__dis = $canPricing ? '' : ' disabled';
$__who = $canPricing ? '' : ' <small class="muted">(the MD, the ED and people with "Manage associate rules" change these)</small>';
?>
<div class="card">
  <h1>Commission settings</h1>
  <p class="muted">Commission is worked out on the FOB value of the goods, at the level fixed on each order when its Proforma Invoice is issued, and paid once the buyer has paid the order in full.</p>
  <p class="related-pages">Related pages: <a href="/pricing/commission-levels">Commission levels and ladder →</a> <a href="/settings/associate-tds">Associate TDS →</a> <a href="/incentives/payouts#payouts-associates">Payouts →</a></p>
  <div data-page-tabs>
  <nav class="tabs-nav" role="tablist">
    <button type="button" class="tab-btn" data-tab-target="ladder-top-rate" aria-selected="true">Ladder &amp; top rate</button>
    <button type="button" class="tab-btn" data-tab-target="option-2" aria-selected="false">Option 2</button>
    <button type="button" class="tab-btn" data-tab-target="payout-run" aria-selected="false">Payout run</button>
    <button type="button" class="tab-btn" data-tab-target="tax-zoho" aria-selected="false">Tax &amp; Zoho</button>
    <button type="button" class="tab-btn" data-tab-target="portal-bank" aria-selected="false">Portal &amp; bank checks</button>
  </nav>
  <div id="option-2" data-page-tab-panel>
  <?php // D-450 (3 Dec 2026, mockup 1): the option new associates get, and Option 2's default rate card. Internal (D-452).
    $__rc = \App\Repositories\IncentiveRepository::settings() + \App\Services\AssociateRateCard::DEFAULTS; $__rcDis = $canPricing ? '' : ' disabled'; ?>
  <p class="related-pages" data-option2-related>Related pages: <a href="/pricing/commission-levels#commission-option2">Option 2 rate cards of every brand and associate →</a></p>
  <form method="post" action="/associates/rate-card-settings" id="rate-card" data-rate-card-settings>
    <?= Csrf::field() ?>
    <fieldset><legend>Commission option for new associates<?= $__who ?></legend>
      <?php foreach (\App\Services\AssociateRateCard::MODES as $__k => $__l): ?>
        <label class="checkbox-label"><input type="radio" name="associate_default_mode" value="<?= $__k ?>" required<?= (string) $__rc['associate_default_mode'] === $__k ? ' checked' : '' ?><?= $__rcDis ?>> <b><?= htmlspecialchars($__l) ?></b><?= $__k === 'rate_card' ? ' (default)' : '' ?>
          <span class="help-line"><?= $__k === 'rate_card'
            ? "The associate earns one % on a client's first order and another % on that client's repeat orders, for a set number of months from the first order. Each agreement can have its own rates; a client always keeps the rates of the agreement under which the associate brought them in."
            : '2% → 5% → 7% → 10% by counting orders. Commission only while the agreement is active.' ?></span></label>
      <?php endforeach; ?>
    </fieldset>
    <fieldset><legend>Option 2 — default rate card</legend>
      <div class="field-grid">
        <label>Commission on a client's first order (%) *<input type="number" name="rc_first_pct" required min="0" max="<?= htmlspecialchars((string) (float) $__rc['rc_max_pct']) ?>" step="0.01" value="<?= htmlspecialchars((string) $__rc['rc_first_pct']) ?>" placeholder="e.g. 3"<?= $__rcDis ?>><span class="help-line">e.g. 3. You can enter 0 to <?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__rc['rc_max_pct'])) ?> (the highest % allowed).</span></label>
        <label>Commission on a client's repeat orders (%) *<input type="number" name="rc_repeat_pct" required min="0" max="<?= htmlspecialchars((string) (float) $__rc['rc_max_pct']) ?>" step="0.01" value="<?= htmlspecialchars((string) $__rc['rc_repeat_pct']) ?>" placeholder="e.g. 2"<?= $__rcDis ?>><span class="help-line">e.g. 2. You can enter 0 to <?= htmlspecialchars(\App\Services\AssociateRateCard::pct((float) $__rc['rc_max_pct'])) ?> (the highest % allowed).</span></label>
        <label>How long a client earns commission (months) *<input type="number" name="rc_earning_months" required min="1" max="120" step="1" value="<?= (int) $__rc['rc_earning_months'] ?>" placeholder="e.g. 36"<?= $__rcDis ?>><span class="help-line">Counted from the client's first order. e.g. 36 = 3 years. You can enter 1 to 120 months (10 years).</span></label>
        <label>Length of one agreement (months) *<input type="number" name="rc_agreement_months" required min="1" max="60" step="1" value="<?= (int) $__rc['rc_agreement_months'] ?>" placeholder="e.g. 12"<?= $__rcDis ?>><span class="help-line">e.g. 12 = 1 year. A renewed agreement may keep these rates or have new ones. You can enter 1 to 60 months (5 years).</span></label>
        <label>Highest commission % allowed <small class="muted">(MD only)</small> *<input type="number" name="rc_max_pct" required min="0.01" max="50" step="0.01" value="<?= htmlspecialchars((string) $__rc['rc_max_pct']) ?>" placeholder="e.g. 5"<?= ($canMd && $canPricing) ? '' : ' disabled' ?>><span class="help-line">No rate above this can be saved. 5 matches the 5 % already in the client's price, so commission never comes out of our margin. Never shown to associates.</span></label>
        <label>Minimum order value for Option 2 (₹, 0 = none) *<input type="number" name="rc_min_order_inr" required min="0" step="1" value="<?= (int) $__rc['rc_min_order_inr'] ?>" placeholder="e.g. 0"<?= $__rcDis ?>><span class="help-line">0 = every order of the client earns within their months. Never shown to associates.</span></label>
        <label class="full">Reason for the change <small class="muted">(10–300 characters, needed when something changes)</small><input type="text" name="reason" minlength="10" maxlength="300" placeholder="e.g. New default agreed by the MD for 2027"<?= $__rcDis ?>></label>
      </div>
      <p class="note" data-rate-card-end-note>If the agreement simply ends (not renewed), the associate's clients still earn commission until their months run out. If we end the agreement for fraud or a breach, all commission stops at once.</p>
      <?php if ($canPricing): ?><div class="btn-row"><button type="submit">Save Option 2 defaults</button></div><?php endif; ?>
    </fieldset>
  </form>
  </div>
  <form method="post" action="/associates/ladder" id="ladder-settings">
    <?= Csrf::field() ?>
    <div id="ladder-top-rate" data-page-tab-panel>
    <fieldset><legend>Ladder (Option 1) and registration<?= $__who ?></legend>
      <div class="field-grid">
        <?php // D-410 (owner 24 Nov 2026): the minimum order value now decides both commission and ladder steps; orders of one client within N days are one step. ?>
        <label>Minimum order value for commission and ladder steps (₹, FOB of the goods) *<input type="number" name="associate_counting_threshold_inr" required min="0" step="1" value="<?= htmlspecialchars(number_format((float) $commission['threshold_inr'], 0, '.', '')) ?>" placeholder="e.g. 1300000"<?= $__dis ?>><span class="help-line">Example: ₹13,00,000 → an order of ₹15 lakh earns commission and counts as a ladder step; one of ₹8 lakh earns nothing and does not count — except the client's first order, which always earns.</span></label>
        <label>Same client within (days) = one ladder step *<input type="number" name="associate_group_days" required min="<?= \App\Services\AssociateRules::GROUP_DAYS_MIN ?>" max="<?= \App\Services\AssociateRules::GROUP_DAYS_MAX ?>" step="1" value="<?= \App\Services\AssociateRules::groupDays() ?>" placeholder="e.g. 15"<?= $__dis ?>><span class="help-line">Example: 15 → a client's orders on 1 Mar and 12 Mar are one step (both still earn); an order on 20 Mar is a new step. 7 to 45 days.</span></label>
        <p class="small muted full" data-step-rule>When a step counts: once the order's advance has cleared; LC orders once the LC is confirmed; no advance and no LC once the buyer has paid in full. Commission itself is paid only after full payment. A cancelled order loses its step; earlier orders keep their %.</p>
        <?php // D-442 (owner 2 Dec 2026): keeping the top rate, and the highest commission % allowed. ?>
        <div class="full" data-top-rate-settings style="grid-column:1/-1">
          <h3>Keeping the top rate</h3>
          <div class="field-grid">
            <label>New clients a year to keep the top rate *<input type="number" name="associate_new_client_target" required min="1" max="50" step="1" value="<?= \App\Services\AssociateTopRate::companyTarget() ?>" placeholder="e.g. 4"<?= $__dis ?>><span class="help-line">Counts from the day the associate reaches the top rate of their ladder (order 21 on the company ladder). New clients, not orders: a client counts when its first order has had its advance cleared. A brand or an associate may have its own number.</span></label>
            <label>Remind the associate before their year ends (months) *<input type="number" name="associate_new_client_reminder_months" required min="0" max="11" step="1" value="<?= \App\Services\AssociateTopRate::reminderMonths() ?>" placeholder="e.g. 3"<?= $__dis ?>><span class="help-line">Example: 3 → three months before their year ends, an associate short of the number gets a notice. 0 = no reminder.</span></label>
            <label>Highest commission % allowed <small class="muted">(MD only)</small> *<input type="number" name="associate_max_commission_pct" required min="0.01" max="50" step="0.01" value="<?= htmlspecialchars(number_format(\App\Services\AssociateTopRate::maxPct(), 2, '.', '')) ?>" placeholder="e.g. 10"<?= !empty($canMd) ? $__dis : ' disabled' ?>><span class="help-line">No level, ladder or associate's own ladder may pay more; a level above it cannot be saved.</span></label>
          </div>
          <table class="list" data-top-rate-table>
            <tr><th>In a year at the top rate</th><th>Result</th></tr>
            <tr><td>The number of new clients or more</td><td>keeps their rate</td></tr>
            <tr><td>Fewer, but at least 1</td><td>down one step of their ladder (10 → 7 → 5 → 2); at the lowest step they stay</td></tr>
            <tr><td>No new client</td><td>to the lowest step; already at the lowest step: the agreement ends (no commission on orders whose PI is issued after it)</td></tr>
            <tr><td>Reaches the number again during the year</td><td>up one step straight away</td></tr>
          </table>
        </div>
        <label class="full">Reason for changing the minimum, the days, the new clients a year or the highest % <small class="muted">(needed when one changes; kept in the Audit Log)</small><input type="text" name="ladder_reason" minlength="10" maxlength="300" placeholder="e.g. Fewer small trial orders from the new markets"<?= $__dis ?>></label>
        <label>Buyer registration valid (months) *<input type="number" name="associate_protection_months" required min="1" max="60" step="1" value="<?= (int) $commission['registration_months'] ?>" placeholder="e.g. 6"<?= $__dis ?>><span class="help-line">Example: 6 → a buyer registered on 1 Jan who has not ordered by 1 Jul is no longer linked to the associate.</span></label>
      </div>
    </fieldset>
    <div class="btn-row"><button type="submit" name="return_tab" value="ladder-top-rate">Save</button></div>
    </div>
    <div id="payout-run" data-page-tab-panel>
    <fieldset><legend>When commission is paid<?= $__who ?></legend>
      <div class="field-grid">
        <label>Waiting days after the client's last payment is cleared *<input type="number" name="associate_commission_due_days" required min="0" max="365" step="1" value="<?= (int) $commission['due_days'] ?>" placeholder="e.g. 0" data-pay-wait<?= $__dis ?>><span class="help-line">0 = no waiting period. Counted from the day the last payment (advance, balance, freight, milestone, LC) is marked <b>Cleared</b> — the day the money is in our bank, not the day the client sends it.</span></label>
        <label>Payment run *<select name="associate_payout_run" required<?= $__dis ?>><option value="">Choose…</option><option value="monthly"<?= $commission['run'] === 'monthly' ? ' selected' : '' ?>>Monthly</option><option value="weekly"<?= $commission['run'] === 'weekly' ? ' selected' : '' ?>>Weekly</option></select><span class="help-line">The cut-off day below applies to the monthly run only; a weekly run pays in the first run on or after the day the commission is ready.</span></label>
        <?php // D-292 (owner 11 Nov 2026): monthly 1st–28th or the last day of the month; weekly Monday–Sunday. ?>
        <label>Pay on (monthly run)<select name="associate_payout_day" data-required-when="associate_payout_run=monthly" data-required-when-message="Choose the day of the month."<?= $__dis ?>><option value="">Choose…</option>
          <?php for ($__i = 1; $__i <= 28; $__i++): ?><option value="<?= $__i ?>"<?= $commission['run'] === 'monthly' && !$commission['last_day'] && (int) $commission['day'] === $__i ? ' selected' : '' ?>><?= \App\Services\AssociateCommission::ordinal($__i) ?> of the month</option><?php endfor; ?>
          <option value="last"<?= $commission['run'] === 'monthly' && $commission['last_day'] ? ' selected' : '' ?>>Last day of the month</option></select>
          <span class="help-line">Choices: 1st … 28th of the month, or "Last day of the month" (28/29/30/31 as the month has).</span></label>
        <?php // Owner decision D-421 (25 Nov 2026): the monthly run's cut-off day. ?>
        <label>Cut-off day (monthly run)<select name="associate_payout_cutoff_day" data-pay-cutoff data-required-when="associate_payout_run=monthly" data-required-when-message="Choose the cut-off day."<?= $__dis ?>><option value="">Choose…</option>
          <?php for ($__i = 1; $__i <= 28; $__i++): ?><option value="<?= $__i ?>"<?= (int) $commission['cutoff_day'] === $__i ? ' selected' : '' ?>><?= \App\Services\AssociateCommission::ordinal($__i) ?> of the month</option><?php endfor; ?></select>
          <span class="help-line">Ready on or before this day → paid in this month's run. After it → next month's run. Gives Accounts the days between the cut-off and the payment day. Must be before the payment day.</span></label>
        <label>Pay on (weekly run)<select name="associate_payout_weekday" data-required-when="associate_payout_run=weekly" data-required-when-message="Choose the day of the week."<?= $__dis ?>><option value="">Choose…</option>
          <?php foreach (\App\Services\AssociateCommission::WEEKDAYS as $__n => $__w): ?><option value="<?= $__n ?>"<?= $commission['run'] === 'weekly' && (int) $commission['day'] === $__n ? ' selected' : '' ?>><?= $__w ?></option><?php endforeach; ?></select></label>
        <label>If the payment day is a Sunday or holiday *<select name="associate_payout_holiday_rule" required<?= $__dis ?>><option value="">Choose…</option>
          <option value="before"<?= $commission['holiday_rule'] === 'before' ? ' selected' : '' ?>>Pay on the working day before</option>
          <option value="after"<?= $commission['holiday_rule'] === 'after' ? ' selected' : '' ?>>Pay on the working day after</option></select>
          <span class="help-line">Uses the <a href="/holidays">Holiday Calendar</a>. The associate portal and e-mails always show the actual date (e.g. "31 Dec 2026").</span></label>
        <label>Reason for changing the payment run <small class="muted">(needed when the waiting days, the run, the day, the cut-off day or the Sunday/holiday rule changes; kept in the Audit Log)</small><input type="text" name="payout_reason" minlength="10" maxlength="300" placeholder="e.g. Finance pays all vendors on the last working day"<?= $__dis ?>></label>
        <label><input type="checkbox" name="associate_claim_hold" value="1"<?= $commission['claim_hold'] ? ' checked' : '' ?><?= $__dis ?>> Hold while a buyer claim (raised on or before the due date) is open</label>
        <label>Commission period shown to associates *<select name="associate_portal_commission_months" required<?= $__dis ?>><option value="">Choose…</option><?php foreach (\App\Services\AssociateCommission::PORTAL_MONTH_CHOICES as $__m): ?><option value="<?= $__m ?>"<?= (int) $commission['portal_months'] === $__m ? ' selected' : '' ?>><?= $__m ?> months</option><?php endforeach; ?></select><span class="help-line">Example: 12 → in the portal an associate sees only the commission of the last 12 months (totals and list); commission still waiting to be paid is always shown. Staff screens show everything.</span></label>
      </div>
      <?php // D-421: how the settings work — rows worked out by the app's own rule; the page script updates them while the settings are changed (before saving). ?>
      <div class="pay-preview" data-pay-preview data-holidays="<?= htmlspecialchars(json_encode($payHolidays ?? []), ENT_QUOTES) ?>" data-holiday-rule="<?= htmlspecialchars($commission['holiday_rule']) ?>">
        <b>How it works with these settings</b>
        <table class="list"><tr><th>Client's last payment cleared</th><th>Ready to pay (cleared + waiting days)</th><th>Paid to the associate on</th></tr>
          <tbody data-pay-rows>
          <?php foreach ($payExamples ?? [] as $__x): ?>
            <tr><td><?= \App\Helpers\Dates::short($__x['cleared']) ?></td><td><?= \App\Helpers\Dates::short($__x['ready']) ?><?= $__x['by_cutoff'] === null ? '' : ($__x['by_cutoff'] ? ' — by the cut-off' : ' — after the cut-off') ?></td><td><b><?= \App\Helpers\Dates::short($__x['paid']) ?></b></td></tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <p class="help-line">The associate portal and e-mails show the same date ("Earned — to be paid on …"). A Sunday or a Holiday Calendar day moves the payment day as set above.</p>
      </div>
      <div class="field-grid">
        <p class="small" data-abroad-charges><b>Bank charges of a transfer abroad:</b> NexaCrest pays all charges until the money reaches the associate's bank (OUR); the associate's own bank's charges for receiving and converting it are theirs.</p>
        <label>Minimum payout abroad (USD) *<input type="number" name="associate_abroad_min_payout_usd" required min="0" max="100000" step="0.01" value="<?= htmlspecialchars(number_format((float) $commission['abroad_min_usd'], 2, '.', '')) ?>" placeholder="e.g. 100.00"<?= $__dis ?>><span class="help-line">Example: 100 → an associate abroad with only USD 60 due in a run is paid in the next run, so one transfer's charges are not spent on a small amount.</span></label>
      </div>
      <p class="small muted">After payment a commission is never taken back, except for the associate's fraud or breach of the agreement — with a written reason.</p>
    </fieldset>
    <div class="btn-row"><button type="submit" name="return_tab" value="payout-run">Save</button></div>
    </div>
    <div id="tax-zoho" data-page-tab-panel>
    <fieldset><legend>Tax and Zoho Books<?= $__who ?></legend>
      <div class="field-grid">
        <label>GST on commission (%) * <small class="muted">(GST-registered associates, once their tax invoice is on file)</small><input type="number" name="associate_gst_pct" required min="0" max="28" step="0.01" value="<?= htmlspecialchars(number_format((float) $commission['gst_pct'], 2, '.', '')) ?>" placeholder="e.g. 18.00"<?= $__dis ?>><span class="help-line">Example: 18 → commission ₹10,000 + GST ₹1,800 when the associate is GST-registered and their tax invoice is on file.</span></label>
        <label>Zoho GST tax for commission <small class="cell-sub">Zoho tax ID</small><input type="text" name="zoho_gst_commission_tax_id" maxlength="40" pattern="[0-9A-Za-z_\-]*" value="<?= htmlspecialchars((string) $commission['zoho_gst_tax_id']) ?>" placeholder="e.g. 460000000012345"<?= $__dis ?>><span class="help-line">The GST tax booked on the associate's bill when GST is paid on top; empty = such a bill is not sent. Example: a tax invoice of ₹10,000 + GST ₹1,800 → the Zoho bill shows ₹11,800 with this tax, so the ₹1,800 input credit is booked.</span></label>
        <label>Zoho account for associate payout costs <small class="cell-sub">Zoho account ID</small><input type="text" name="zoho_payout_costs_account_id" maxlength="40" pattern="[0-9A-Za-z_\-]*" value="<?= htmlspecialchars((string) $commission['zoho_payout_costs_account_id']) ?>" placeholder="e.g. 460000000067890"<?= $__dis ?>><span class="help-line">The exchange difference and transfer charges of each payout are booked to it, against the bank; empty = they stay in the app only. Example: USD 1,250.00 sent abroad cost ₹1,05,125.00 + ₹1,850.00 charges against the fixed ₹1,04,312.50 → one Zoho journal of ₹2,662.50.</span></label>
        <label>TDS on commission, India (section 194H) % *<input type="number" name="associate_tds_pct" required min="0" max="30" step="0.01" value="<?= htmlspecialchars(number_format($tds, 2, '.', '')) ?>" placeholder="e.g. 2.00"><span class="help-line">Threshold, rate without PAN and the rules for associates abroad: <a href="/settings/associate-tds">Associate TDS settings</a>.</span></label>
      </div>
    </fieldset>
    <div class="btn-row"><button type="submit" name="return_tab" value="tax-zoho">Save</button></div>
    </div>
    <div id="portal-bank" data-page-tab-panel>
    <fieldset><legend>Portal access<?= $__who ?></legend>
      <div class="field-grid">
        <label>Suggest "Quoting" access after this many paid orders *<input type="number" name="associate_upgrade_after_orders" required min="1" max="50" step="1" value="<?= (int) $upgradeAfter ?>" placeholder="e.g. 3"<?= $__dis ?>><span class="help-line">Example: 3 → after a Starter associate's 3rd completed, paid order the MD is asked "Ready for Quoting?".</span></label>
      </div>
    </fieldset>
    <fieldset><legend>Bank details (associates and suppliers)</legend>
      <?php // D-293 (owner 11 Nov 2026): who checks new bank details and how long before a verified account is used. ?>
      <div class="field-grid">
        <label>Bank details check *<select name="bank_details_check_people" required><option value="">Choose…</option>
          <option value="one"<?= $bankPeople === 'one' ? ' selected' : '' ?>>One person (not the one who entered them)</option>
          <option value="two"<?= $bankPeople === 'two' ? ' selected' : '' ?>>Two people</option></select>
          <span class="help-line">"Two people" — for later, when the finance team is bigger. Either way the holder confirms first, and MD/ED may verify their own entry with a reason (Admin › Self-approval rules › Bank details).</span></label>
        <label>Wait before a FIRST bank account is used (days) *<input type="number" name="associate_bank_wait_first_days" required min="0" max="90" step="1" value="<?= (int) $waitFirst ?>" placeholder="e.g. 0"></label>
        <label>Wait before a CHANGED bank account is used (days) *<input type="number" name="associate_bank_wait_change_days" required min="0" max="90" step="1" value="<?= (int) $waitChange ?>" placeholder="e.g. 15"><span class="help-line">Example: 15 → details verified on 1 Dec are used from 16 Dec; until then payments go to the old account.</span></label>
      </div>
    </fieldset>
    <div class="btn-row"><button type="submit" name="return_tab" value="portal-bank">Save</button></div>
    </div>
  </form>
  </div>
</div>