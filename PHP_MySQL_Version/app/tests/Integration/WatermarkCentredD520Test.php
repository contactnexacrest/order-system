<?php

declare(strict_types=1);

namespace App\Tests\Integration;

use App\Services\DocumentGenerationService;
use App\Tests\Support\DbTestCase;

/**
 * D-520 (owner 6 Dec 2026, confirm 1 and confirm 2: centred only, no setting): the watermark text on every PDF is centred
 * on the watermark logo — every line centred, the block's middle on the logo's middle (the page's middle without a
 * centred logo). Node twin: tests/integration/watermarkCentredD520.test.js.
 */
final class WatermarkCentredD520Test extends DbTestCase
{
    private const APP = __DIR__ . '/../..';

    /** @return array<string,mixed> */
    private static function wm(bool $withLogo): array
    {
        $logo = 'data:image/jpeg;base64,' . base64_encode((string) file_get_contents(self::APP . '/../storage/assets/watermarks/watermark_logo.jpg'));
        return ['enabled' => true, 'show_text' => true, 'show_image' => $withLogo, 'image_data_uri' => $withLogo ? $logo : null,
            'image_position' => 'center', 'text' => 'NEXACREST INTERNATIONAL — ORIGINAL', 'font_size' => 50, 'color' => '#7a7a7a', 'opacity' => 0.15, 'angle' => 45];
    }

    public function testTheTextBoxIsCentredOnTheLogoAndEveryLineIsCentred(): void
    {
        // A4 at 96 px per inch; the square logo is half the page wide at x 25 %, y 35 % — its middle 396.85 / 591.3 px.
        $css = DocumentGenerationService::watermarkTextCss(self::wm(true), 48.0, 56.64);
        self::assertStringContainsString('left: -19.8px; top: 333.3px; width: 720px; height: 420px;', $css);
        self::assertStringContainsString('vertical-align: middle; text-align: center;', $css);
        self::assertStringContainsString('transform: rotate(-45deg)', $css);
        // No centred logo: the page's middle.
        self::assertStringContainsString('left: -19.8px; top: 303.3px;', DocumentGenerationService::watermarkTextCss(self::wm(false), 48.0, 56.64));
    }

    public function testEveryPdfUsesIt(): void
    {
        $layout = (string) file_get_contents(self::APP . '/templates/_layout.html.twig');
        self::assertStringContainsString('{{ watermark.text_css', $layout);
        self::assertStringContainsString('<div class="watermark-text"><table><tr><td>{{ watermark.text }}</td></tr></table></div>', $layout);
        self::assertStringNotContainsString('top: 300px; left: 40px', $layout, 'the old left-aligned position is gone');
        self::assertStringNotContainsString('top: 300px; left: 40px', (string) file_get_contents(self::APP . '/src/Services/DocumentGenerationService.php'));
        $final = DocumentGenerationService::finalWatermark();
        if (!empty($final['show_text'])) {
            self::assertStringContainsString('text-align: center', (string) $final['text_css']);
        }
        $standalone = DocumentGenerationService::watermarkTextHtml(self::wm(true));
        self::assertStringContainsString('<div class="watermark-text"><table><tr><td>', $standalone['div']);
        self::assertStringContainsString('left: -19.8px; top: 333.3px;', $standalone['style'], 'the agreement PDF (margins 12.7 mm x 15 mm)');
    }
}
