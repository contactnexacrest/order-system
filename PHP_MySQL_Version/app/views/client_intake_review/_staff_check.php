<?php
/** D-463 (owner 4 Dec 2026): inside the Accept form — an associate's buyer who has not clicked the confirm link is accepted after staff confirm him. Expects $s. */
if (\App\Services\AssociateIntakeService::needsStaffCheck($s)): ?>
  <label class="checkbox-label small" data-staff-check><input type="checkbox" name="staff_checked" value="1" required> I confirmed this buyer by phone / e-mail reply *</label>
  <input type="text" name="staff_check_note" required minlength="10" maxlength="300" placeholder="e.g. Called +44 20 0000 0000, spoke to the buyer" aria-label="How you confirmed the buyer">
<?php endif; ?>
