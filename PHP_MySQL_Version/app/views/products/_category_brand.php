<?php
/**
 * D-491 (owner 4 Dec 2026): the read-only brand line under a category drop-down. The brand follows the category
 * (D-433 / D-435 (6)); app.js updates the line when another category is chosen.
 * Expects $__catGroups, $__catSelected and $__catHint (bool: show "To change the brand …").
 * Node twin: products/_category_brand.njk.
 */
use App\Helpers\View;

?><span class="category-brand" data-category-brand><?= View::e(\App\Repositories\ProductCategoryRepository::brandLine($__catGroups, $__catSelected)) ?></span><?php if (!empty($__catHint)): ?><small class="muted category-brand-hint">To change the brand, choose a category of the other brand.</small><?php endif; ?><p class="notice notice-warning" data-brand-warning hidden></p><?php // D-495: filled by app.js when the brand changes
