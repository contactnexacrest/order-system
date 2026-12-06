'use strict';

const { test, expect } = require('@playwright/test');
const { login } = require('./support/auth');
const { completeAssociateKyc, runSql } = require('./support/db');

/**
 * D-477 (owner 4 Dec 2026: "working button is always showing as loading" / "admin/staff can able to download that
 * agreement for review before making it available"): Generate brings the page back (the button does not stay on
 * "Working…"), the kept copy downloads by itself, and it is listed with Download and "Make available to the associate".
 * D-517 (owner 6 Dec 2026): the form has no step 4 "Then" any more — Generate always keeps the copy and downloads it.
 */
const UNIQUE = Date.now();
const EMAIL = `e2e-agr-${UNIQUE}@nexacrest.test`;
const NAME = `E2E Agreement ${UNIQUE}`;

test('Generate agreement: page comes back, copy downloads, Make available to the associate is shown', async ({ page }) => {
  await login(page, 'admin');
  await page.goto('/associates/new');
  await page.getByLabel('Name *').fill(NAME);
  await page.getByLabel('E-mail (portal login)').fill(EMAIL);
  await page.locator('select[name="based_in"]').selectOption('india');
  await page.locator('input[name="country"]').fill('India');
  await page.locator('input[name="phone"]').fill('+91-0000000000');
  await page.locator('textarea[name="address"]').fill('1 Demo Street, Mumbai 400001, India');
  await page.locator('select[name="commission_mode"]').selectOption('ladder');
  await page.getByRole('button', { name: 'Add associate' }).click();
  await expect(page.locator('.alert-success')).toContainText('added.');
  const path = new URL(page.url()).pathname;
  completeAssociateKyc(EMAIL);
  runSql(`DELETE d FROM associate_documents d JOIN associates a ON a.id = d.associate_id WHERE a.email = '${EMAIL}' AND d.kind = 'agreement'`);
  runSql(`UPDATE associate_documents d JOIN associates a ON a.id = d.associate_id SET d.reference = 'Z1234567', d.id_doc_type = 'passport' WHERE a.email = '${EMAIL}' AND d.kind = 'identity'`);
  // The agreement is filled from the app: brand, personal code and the company CIN must be there (test values).
  runSql(`INSERT INTO associate_brands (code, name, tagline, products, status) VALUES ('e2e${String(UNIQUE).slice(-6)}', 'E2E Division ${UNIQUE}', 'Natural stone from India', 'Natural Stone', 'active')`);
  runSql(`UPDATE associates SET pan = 'ABCDE1234F', personal_code = 'E${String(UNIQUE).slice(-7)}', brand_id = (SELECT id FROM associate_brands WHERE code = 'e2e${String(UNIQUE).slice(-6)}') WHERE email = '${EMAIL}'`);
  runSql("UPDATE company_settings SET setting_value = 'U12345KA2020PTC123456' WHERE setting_key = 'cin' AND (setting_value IS NULL OR setting_value = '' OR setting_value LIKE 'U00000%')");

  await page.goto(path + '#tab-commission');
  await expect(page.locator('[data-agreement-none-to-send]')).toContainText('No copy to make available yet');
  const download = page.waitForEvent('download');
  await page.locator('[data-generate-agreement] button[type="submit"]').click();
  const file = await download;
  expect(file.suggestedFilename()).toMatch(/^Associate Agreement .+\.pdf$/);
  await expect(page.locator('[data-generate-agreement] input[name="deliver"]')).toHaveCount(0); // D-517: no step 4
  await expect(page.locator('.alert-success')).toContainText("kept on the associate's page and downloaded (not shown to the associate yet).");
  await expect(page.locator('[data-generate-agreement] button[type="submit"]')).toHaveText('Generate'); // not "Working…"
  const copies = page.locator('[data-agreement-copies]');
  await expect(copies.getByRole('link', { name: 'Download' }).first()).toBeVisible();
  await expect(copies.getByRole('button', { name: 'Make available to the associate' })).toBeVisible();
  await expect(page.locator('[data-agreement-none-to-send]')).toHaveCount(0);
  await copies.screenshot({ path: `test-results/d477-${process.env.E2E_STACK || 'php'}.png` });
});
