<?php
use App\Helpers\SopText;

// Redesign (owner "approve all", 5 Dec 2026, mockup a10): one line, a Find box over the chapter titles, the chapters
// in folds (Start here · Order stages 1–9 · Admin, associates, pricing … · CA / Accounting) with one numbering style.
// The Find box is the sitewide [data-settings-filter] (app.js): it shows only matching chapters and opens their folds.
$__groups = [];
foreach ($chapters as $ch) {
    $__groups[$ch['group']][] = $ch;
}
?>
<div class="card page-wide sop-index">
  <h1>Standard operating procedures</h1>
  <p class="muted">How each step of an order is done, chapter by chapter — the chapters for your role. New here? Start with <a href="/getting-started">Getting started</a>.</p>
  <?php if (!empty($canManage)): // D-266 ?><p class="related-pages muted small">Related pages: <a href="/admin/sop-access">SOP access — who sees which chapter →</a></p><?php endif; ?>

  <div data-page-tabs id="sop-chapter-groups">
    <input type="search" class="settings-find" data-settings-filter autocomplete="off" aria-label="Find a chapter" placeholder="Find in the SOPs — e.g. freight, amendment or LUT">
    <div id="sop-chapters" data-page-tab-panel>
      <?php foreach (SopText::GROUPS as $__key => $__title): if (empty($__groups[$__key])) continue; $__n = count($__groups[$__key]); ?>
      <details class="collapsible-section sop-fold" data-sop-group="<?= htmlspecialchars($__key) ?>"<?= in_array($__key, ['start', 'stages'], true) ? ' open' : '' ?>>
        <summary><?= htmlspecialchars($__title) ?> <span class="muted small"><?= $__n ?> <?= $__n === 1 ? 'chapter' : 'chapters' ?></span></summary>
        <ul class="sop-chapter-list">
          <?php foreach ($__groups[$__key] as $ch): ?>
            <li data-filter-item><a href="/sop/<?= htmlspecialchars($ch['slug']) ?>" data-filter-text><?= htmlspecialchars($ch['label']) ?></a><?= !empty($ch['extra']) ? ' <span class="badge badge-success" data-sop-extra>Extra for you</span>' : '' ?></li>
          <?php endforeach; ?>
        </ul>
      </details>
      <?php endforeach; ?>
      <?php if ($chapters === []): ?><p class="muted">No chapter is open to you yet. Ask your Admin for the chapters your work needs.</p><?php endif; ?>
    </div>
  </div>
  <p class="muted small">Missing a chapter you need? Ask your Admin.</p>

  <div class="sop-content">
    <?php if ($contentHtml !== null): ?>
      <?= $contentHtml ?>
    <?php else: ?>
      <p class="muted">The introduction to the SOP is not available.</p>
    <?php endif; ?>
  </div>
</div>
