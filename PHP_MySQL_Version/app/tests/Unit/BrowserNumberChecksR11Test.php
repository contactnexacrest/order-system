<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * QA Round 11, R11-N15 and R10-N07 (CLAUDE.md: browser-side validation on every form, once, in app.js):
 * app.js fieldError() knows data-min-value (no negative / above 0 on text number fields) and gives its own plain
 * message for a number box outside min / max / step; the pricing and product money fields carry data-min-value.
 * Node twin: browserNumberChecksR11.test.js.
 */
final class BrowserNumberChecksR11Test extends TestCase
{
    public function testAppJsAndTheFields(): void
    {
        $base = dirname(__DIR__, 3);
        $js = (string) file_get_contents($base . '/public_html/assets/js/app.js');
        self::assertStringContainsString('el.dataset.minValue !== undefined', $js);
        self::assertStringContainsString("el.validity.rangeUnderflow) return parseFloat(el.min) === 0 ? 'Enter 0 or more.'", $js);
        self::assertStringContainsString("'Use at most ' + stepDecimals + ' decimal'", $js);
        $views = $base . '/app/views/products/';
        $expect = [
            'configure.php' => ['name="base_price" class="base-price-input" required data-max-decimals="2" data-min-value="0.01"'],
            'edit_price.php' => ['data-max-decimals="2" data-min-value="0.01"', 'name="cha_transport_per_container" data-max-decimals="2" data-min-value="0" data-max-value="9999999999.99"'],
            '_cha_transport.php' => ['name="cha_transport_per_container" data-max-decimals="2" data-min-value="0"'],
            '_form.php' => ['name="packing_loading_cost" data-max-decimals="2" data-min-value="0"', 'name="cha_transport_per_container" data-max-decimals="2" data-min-value="0"'],
            '_price_rules.php' => ['name="margin_pct" data-max-decimals="2" data-min-value="0"', 'name="other_cost_pct" data-max-decimals="2" data-min-value="0"'],
        ];
        foreach ($expect as $file => $needles) {
            $src = (string) file_get_contents($views . $file);
            foreach ($needles as $n) {
                self::assertStringContainsString($n, $src, $file);
            }
        }
    }
}
