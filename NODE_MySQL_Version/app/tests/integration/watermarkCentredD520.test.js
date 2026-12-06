'use strict';

// D-520 (owner 6 Dec 2026, confirm 1 and confirm 2: centred only, no setting): the watermark text on every PDF is centred
// on the watermark logo — the centred logo and the text share one fixed box; the text sits on its middle, every line
// centred (the page's middle without a centred logo). PHP twin: tests/Integration/WatermarkCentredD520Test.php.

const fs = require('fs');
const path = require('path');
const gen = require('../../src/services/documentGenerationService');

const APP = path.join(__dirname, '../..');
const wm = (withLogo, position = 'center') => ({ enabled: true, show_text: true, show_image: withLogo, image_data_uri: withLogo ? 'data:image/png;base64,AAAA' : null,
  image_position: position, image_opacity: 0.05, text: 'NEXACREST INTERNATIONAL — ORIGINAL', font_size: 50, color: '#7a7a7a', opacity: 0.15, angle: 45 });

test('the layout centres the text on the logo, every line centred', () => {
  const layout = fs.readFileSync(path.join(APP, 'templates/_layout.njk'), 'utf8');
  expect(layout).toContain('.watermark-box { position: fixed;');
  expect(layout).toContain('{% if wmCentreLogo %}top: 35%; left: 25%; width: 50%;{% else %}top: 50%; left: 50%; width: 0; height: 0;{% endif %}');
  expect(layout).toContain('transform: translate(-50%, -50%) rotate(-{{ watermark.angle }}deg)');
  expect(layout).toMatch(/\.watermark-text \{ position: absolute; top: 50%; left: 50%; width: 720px; text-align: center;/);
  expect(layout).toContain('<div class="watermark-box">{% if wmCentreLogo %}<img class="watermark-image" src="{{ watermark.image_data_uri }}">{% endif %}{% if watermark.show_text %}<div class="watermark-text">{{ watermark.text }}</div>{% endif %}</div>');
  expect(layout).not.toContain('top: 300px; left: 40px');
});

test('the agreement PDF does the same', () => {
  const centre = gen.watermarkHtml(wm(true));
  expect(centre.html).toBe('<div class="watermark-box"><img class="watermark-image" src="data:image/png;base64,AAAA"><div class="watermark-text">NEXACREST INTERNATIONAL — ORIGINAL</div></div>');
  expect(centre.style).toContain('.watermark-box { position: fixed; z-index: 0; top: 35%; left: 25%; width: 50%; }');
  expect(centre.style).toContain('text-align: center;');
  expect(centre.style).toContain('transform: translate(-50%, -50%) rotate(-45deg)');
  const noLogo = gen.watermarkHtml(wm(false));
  expect(noLogo.style).toContain('top: 50%; left: 50%; width: 0; height: 0;');
  const corner = gen.watermarkHtml(wm(true, 'top-left'));
  expect(corner.html).toContain('<img class="watermark-image" src="data:image/png;base64,AAAA"><div class="watermark-box"><div class="watermark-text">');
  expect(fs.readFileSync(path.join(APP, 'src/services/documentGenerationService.js'), 'utf8')).not.toContain('top: 300px; left: 40px');
});
