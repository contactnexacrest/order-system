<?php use App\Helpers\Csrf; ?>
<div class="card page-wide">
  <h1>Holiday Calendar</h1>
  <p class="muted">Holidays here do not count as working days when a "working days" deadline is worked out — e.g. the ten (10) working day reply window of the Dispute Resolution clause. Enter each year's actual dates: a holiday like Diwali falls on a different date every year. The weekly day off (Sunday unless changed) is set on the <a href="/settings">Company settings</a> page, under "Disputes and working days" › "Weekly days off".</p>

  <div class="section">
    <table class="list">
      <tr><th>Date</th><th>Description</th><th>Action</th></tr>
      <?php if (empty($holidays)): ?>
      <tr><td colspan="3" class="muted">No holidays on the calendar yet.</td></tr>
      <?php endif; ?>
      <?php foreach ($holidays as $h): ?>
      <tr>
        <td colspan="3">
          <form method="post" action="/holidays/<?= (int) $h['id'] ?>/update" class="inline-row-form">
            <?= Csrf::field() ?>
            <input type="date" name="holiday_date" aria-label="Date" value="<?= htmlspecialchars($h['holiday_date']) ?>" required>
            <input type="text" name="description" value="<?= htmlspecialchars($h['description']) ?>" required placeholder="e.g. Diwali" aria-label="Description">
            <button type="submit" class="btn-sm">Save</button>
            <button type="submit" formaction="/holidays/<?= (int) $h['id'] ?>/delete" formnovalidate class="btn-sm btn-danger-outline" onclick="return confirm('Remove this holiday?');">Remove</button>
          </form>
        </td>
      </tr>
      <?php endforeach; ?>
    </table>

    <form method="post" action="/holidays" class="inline-row-form" data-holiday-add>
      <?= Csrf::field() ?>
      <input type="date" name="holiday_date" aria-label="Date" required>
      <input type="text" name="description" placeholder="e.g. Diwali" required aria-label="Description">
      <button type="submit">+ Add holiday</button>
    </form>
  </div>
</div>
