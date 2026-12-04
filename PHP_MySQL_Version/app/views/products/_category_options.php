<?php
/**
 * D-491 (owner 4 Dec 2026): the options of a category drop-down, grouped by brand (sub-categories indented,
 * company-wide last). Each option carries data-brand for the brand line (app.js [data-category-select]).
 * Expects $__catGroups (ProductCategoryRepository::optionGroups) and $__catSelected (id or null).
 * Node twin: products/_category_options.njk.
 */
use App\Helpers\View;

foreach ($__catGroups as $__cg): ?><optgroup label="<?= View::e($__cg['label']) ?>"><?php foreach ($__cg['options'] as $__co): ?><option value="<?= (int) $__co['id'] ?>" data-brand="<?= View::e($__co['brand']) ?>"<?= $__catSelected !== null && (int) $__catSelected === (int) $__co['id'] ? ' selected' : '' ?>><?= View::e($__co['text']) ?></option><?php endforeach; ?></optgroup><?php endforeach;
