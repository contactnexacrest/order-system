<?php /** Shared by the associate's bank request and Accounts' entry. $__india: based in India. */ ?>
<div class="field-grid">
  <label>Account holder's name *<?= $__india ? ' <small class="muted">(as on the PAN)</small>' : '' ?><input type="text" name="holder_name" required minlength="2" maxlength="150" placeholder="e.g. Name exactly as on the bank account"></label>
  <label><?= $__india ? 'Account number' : 'IBAN / account number' ?> *<input type="text" name="account_number" required minlength="6" maxlength="40" autocomplete="off" placeholder="As on your bank statement"></label>
  <label>Re-enter the <?= $__india ? 'account number' : 'IBAN / account number' ?> *<input type="text" name="account_number_confirm" required minlength="6" maxlength="40" autocomplete="off" data-match="account_number" placeholder="Type the account number again"></label>
  <?php if ($__india): ?>
    <label>IFSC *<input type="text" name="ifsc" required pattern="[A-Za-z]{4}0[A-Za-z0-9]{6}" maxlength="11" title="11 characters, e.g. ABCD0123456" placeholder="11 characters, e.g. ABCD0123456"></label>
    <label>SWIFT / BIC<input type="text" name="swift" maxlength="11" pattern="[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?" placeholder="8 or 11 letters / digits, e.g. AAAABBCC123"></label>
  <?php else: ?>
    <label>SWIFT / BIC *<input type="text" name="swift" required maxlength="11" pattern="[A-Za-z]{6}[A-Za-z0-9]{2}([A-Za-z0-9]{3})?" title="8 or 11 characters" placeholder="8 or 11 letters / digits, e.g. AAAABBCC123"></label>
  <?php endif; ?>
  <label>Bank name *<input type="text" name="bank_name" required minlength="2" maxlength="150" placeholder="Name of your bank"></label>
  <label>Bank / branch address<?= $__india ? '' : ' *' ?><input type="text" name="bank_branch_address" maxlength="300"<?= $__india ? '' : ' required minlength="5"' ?> placeholder="Branch street, city, postal code, country"></label>
  <?php if (!$__india): ?><label>Intermediary bank (if any)<input type="text" name="intermediary_bank" maxlength="300" placeholder="Bank name, city and SWIFT, if your bank uses one"></label><?php endif; ?>
  <label>Account currency *<input type="text" name="account_currency" required pattern="[A-Za-z]{3}" maxlength="3" value="<?= $__india ? 'INR' : '' ?>" placeholder="3 letters, e.g. USD"></label>
  <label><?= $__india ? 'Cancelled cheque or bank letter confirming your name and account number' : 'Bank letter confirming your name and account number, or a cancelled cheque' ?> (PDF or image) *<input type="file" name="proof_file" required accept=".pdf,.jpg,.jpeg,.png"></label>
</div>
