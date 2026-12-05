<?php
use App\Helpers\SopText;

// Redesign (owner "approve all", 5 Dec 2026, mockup a10): "On this page" lists the chapter's ## headings, right under
// its title; the side list uses the same chapter names and folds as the SOP index.
$__toc = $toc ?? [];
$__at = strpos($contentHtml, '</h1>');
$__head = $__at !== false ? substr($contentHtml, 0, $__at + 5) : '';
$__body = $__at !== false ? substr($contentHtml, $__at + 5) : $contentHtml;
$__groups = [];
foreach ($chapters as $ch) {
    $__groups[$ch['group']][] = $ch;
}
?>
<div class="card page-wide">
  <div class="sop-layout">
    <nav class="sop-nav" aria-label="SOP chapters">
      <?php foreach (SopText::GROUPS as $__key => $__title): if (empty($__groups[$__key])) continue; ?>
        <p class="muted small sop-nav-group"><?= htmlspecialchars($__title) ?></p>
        <ul class="sop-chapter-list">
          <?php foreach ($__groups[$__key] as $ch): ?>
            <li><a href="/sop/<?= htmlspecialchars($ch['slug']) ?>" class="<?= $ch['slug'] === $currentSlug ? 'active' : '' ?>"><?= htmlspecialchars($ch['label']) ?></a></li>
          <?php endforeach; ?>
        </ul>
      <?php endforeach; ?>
    </nav>
    <div class="sop-content">
      <?= $__head ?>
      <?php if (count($__toc) > 1): ?>
      <nav class="sop-toc" aria-label="On this page" data-sop-toc>
        <p class="small"><strong>On this page</strong></p>
        <ul class="small">
          <?php foreach ($__toc as $__t): ?><li><a href="#<?= htmlspecialchars($__t['id']) ?>"><?= htmlspecialchars($__t['text']) ?></a></li><?php endforeach; ?>
        </ul>
      </nav>
      <?php endif; ?>
      <?= $__body ?>
    </div>
  </div>
</div>
