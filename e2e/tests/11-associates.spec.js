'use strict';

const { test, expect } = require('@playwright/test');
const { login } = require('./support/auth');
const { verifyAssociateBank, completeAssociateKyc, runSql } = require('./support/db');

/**
 * Owner decision 1 Nov 2026 ("AS all as recommended"): one associate's
 * journey through the real pages, on both stacks —
 *   MD adds the associate (Invited) → bank verified → Active → portal access
 *   → the associate sets a password and logs in with the e-mailed code
 *   → creates a one-off link for a buyer → the buyer registers themselves,
 *   enters the e-mail code and confirms the introduction → staff accept on
 *   Quotation Intake → the client is the associate's, protected 12 months,
 *   seen in My clients (no certificate since D-428) → Sales sees who introduced whom, no
 *   amounts.
 * In development the e-mailed codes and links are also flashed on screen
 * ("Development only — …"), which is what this test reads.
 */

const UNIQUE = Date.now();
const ASSOCIATE_EMAIL = `e2e-associate-${UNIQUE}@nexacrest.test`;
const ASSOCIATE_NAME = `E2E Associate ${UNIQUE}`;
const BUYER = `E2E Associate Buyer ${UNIQUE}`;
const PASSWORD = 'Associate2026pw';

test.describe.serial('Associate: invite → buyer registers → accepted → portal', () => {
  let associatePath;
  let inviteLink;

  test('MD adds the associate, the bank is verified, the associate becomes Active and gets portal access', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/associates/new');
    await page.getByLabel('Name *').fill(ASSOCIATE_NAME);
    await page.getByLabel('E-mail (portal login)').fill(ASSOCIATE_EMAIL);
    await page.locator('select[name="based_in"]').selectOption('india'); // UI-013: "Choose…" first
    // D-461 (4 Dec 2026): country, phone and the full address are required (the agreement needs them).
    await page.locator('input[name="country"]').fill('India');
    await page.locator('input[name="phone"]').fill('+91-0000000000');
    await page.locator('textarea[name="address"]').fill('1 Demo Street, Mumbai 400001, India');
    // D-245 P3: no per-associate rung rates; the associate follows the ladder (levels in Admin → Pricing).
    await page.locator('select[name="commission_mode"]').selectOption('ladder');
    await page.getByRole('button', { name: 'Add associate' }).click();
    await expect(page.locator('.alert-success')).toContainText(`Associate "${ASSOCIATE_NAME}" added.`);
    associatePath = new URL(page.url()).pathname;
    await expect(page.locator('h1')).toContainText('Invited');
    // D-291 / D-292: the commission rule section shows the rule and the level the next order earns.
    await expect(page.locator('[data-commission-rule]')).toContainText('Standard ladder');
    await expect(page.locator('[data-commission-rule]')).toContainText('Next order earns');
    await expect(page.locator('[data-commission-rule]')).toContainText('Level 1');

    verifyAssociateBank(ASSOCIATE_EMAIL);
    completeAssociateKyc(ASSOCIATE_EMAIL); // D-459: Active only once KYC and the signed agreement are accepted
    await page.goto(associatePath);
    await page.locator('#change-status select[name="status"]').selectOption('active');
    await page.locator('#change-status input[name="reason"]').fill('KYC, agreement and bank checked.');
    await page.getByRole('button', { name: 'Save status' }).click();
    await expect(page.locator('.alert-success')).toContainText('Status changed to Active.');

    // D-282: "Send set-password link"; the flash says truthfully whether it was e-mailed, and always shows the link with Copy.
    await page.locator('button.tab-btn[data-tab-target="tab-portal"]').click(); // D-468: the staff page has tabs
    await page.getByRole('button', { name: 'Send set-password link' }).click();
    const flash = await page.locator('.alert-success').innerText();
    expect(flash).toContain(ASSOCIATE_EMAIL);
    const link = await page.locator('.alert-success [data-copy]').getAttribute('data-copy');
    expect(link).toContain('/associate/set-password/');
    await page.goto(new URL(link).pathname);
    await page.getByLabel(/^New password/).fill(PASSWORD);
    await page.getByLabel('Re-enter the new password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Set password' }).click();
    await expect(page.locator('.alert-success')).toContainText('Password set.');
  });

  test('the associate logs in with the e-mailed code and creates a one-off link', async ({ page }) => {
    await page.goto('/associate/login');
    await page.getByLabel('E-mail').fill(ASSOCIATE_EMAIL);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    const code = (await page.locator('.alert-info').innerText()).match(/(\d{6})/)[1];
    await page.getByLabel('Code').fill(code);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page.locator('h1')).toContainText(`Welcome, ${ASSOCIATE_NAME}`);

    await page.getByRole('link', { name: 'My clients' }).click();
    // D-467: My clients has tabs; the buyer registration link form is on "Invite a client".
    await page.locator('button.tab-btn[data-tab-target="invite"]').click();
    // D-480: rows of buyers; one row still gives the single link as before.
    await page.getByLabel('Company name, row 1').fill(BUYER);
    await page.getByLabel('Country, row 1').fill('Netherlands');
    await page.getByRole('button', { name: 'Create links' }).click();
    inviteLink = (await page.locator('.alert-success code').innerText()).trim();
    expect(inviteLink).toMatch(/\/invite\/[0-9a-f]{32}$/);
    await expect(page.locator('body')).toContainText('is ready — copy it below and send it to your buyer.');
  });

  test('the buyer registers through the link and verifies the e-mail; the link is detected automatically', async ({ page }) => {
    await page.goto(new URL(inviteLink).pathname);
    // The link travels as a hidden field: nothing to tick or type.
    await expect(page.locator('input[type="hidden"][name="associate_inv"]')).toHaveCount(1);
    await expect(page.locator('input[name="introduction_confirmed"], input[name="associate_code"]')).toHaveCount(0);
    await page.locator('input[name="company_legal_name"]').fill(BUYER);
    await page.locator('input[name="billing_address_line1"]').fill('1 Harbour Road');
    await page.locator('input[name="billing_city"]').fill('Rotterdam');
    await page.locator('#billing_country_select').selectOption({ label: 'Netherlands' });
    await page.locator('input[name="contact_person"]').fill('Purchase Head');
    await page.locator('input[name="email"]').fill(`jan-${UNIQUE}@buyer-${UNIQUE}.example`);
    await page.locator('input[name="vat_eori_tax_no"]').fill(`NL${UNIQUE}`);
    await page.locator('#country_of_destination_select').selectOption({ label: 'Netherlands' });
    await page.locator('#incoterm_select').selectOption({ label: 'CIF' });
    await page.getByRole('button', { name: 'Submit Request' }).click();
    // D-463 (4 Dec 2026): no code to type — the request is saved at once and the buyer gets a one-click
    // confirmation link by e-mail (that link is tested in AssociateIntakeD463 / the Jest twin); here it counts as clicked.
    await expect(page.locator('h1')).toContainText('Thank you');
    runSql(`UPDATE client_intake_submissions SET email_verified_at = NOW() WHERE company_legal_name = '${BUYER.replace(/'/g, "''")}'`, 'buyer clicked the confirmation link');
  });

  test('staff accept it on Quotation Intake and the client is the associate\'s', async ({ page }) => {
    await login(page, 'admin');
    await page.goto('/client-intake?view=list');
    const row = page.locator('[data-intake-request]', { hasText: BUYER }); // App audit 5 Dec 2026: each request is a card
    await expect(row).toContainText(`Associate: ${ASSOCIATE_NAME} — buyer’s e-mail verified`);
    await row.getByRole('button', { name: /Accept/ }).click();
    await expect(page.locator('.alert-success')).toContainText(`Linked to associate ${ASSOCIATE_NAME} — protected until`);
    await expect(page.locator('.associate-line')).toContainText(`Associate client — introduced by ${ASSOCIATE_NAME}`);
    await page.goto(associatePath);
    await expect(page.locator('#clients')).toContainText(BUYER);
    await expect(page.locator('#buyer-links')).toContainText('Accepted — your client'); // D-483: buyer links at the top of Clients & links
  });

  test('the associate sees the client (no certificate, D-428); Sales sees no amounts', async ({ page, browser }) => {
    await page.goto('/associate/login');
    await page.getByLabel('E-mail').fill(ASSOCIATE_EMAIL);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    const code = (await page.locator('.alert-info').innerText()).match(/(\d{6})/)[1];
    await page.getByLabel('Code').fill(code);
    await page.getByRole('button', { name: 'Log in' }).click();
    await expect(page.locator('body')).toContainText('is now registered as your client');
    await page.getByRole('link', { name: 'My clients' }).click();
    // The buyer is in "Registered clients" and in "My buyer registration links and codes used": check the first (the client list).
    const row = page.locator('tr', { hasText: BUYER }).first();
    await expect(row).toBeVisible();
    // D-428 (owner 25 Nov 2026): no registration certificate to print or download.
    await expect(page.getByRole('link', { name: 'Registration certificate' })).toHaveCount(0);

    const sales = await browser.newPage();
    await login(sales, 'exportExecutive');
    await sales.goto('/associates?view=list');
    await expect(sales.locator('body')).toContainText(ASSOCIATE_NAME);
    await expect(sales.locator('body')).not.toContainText('Commission terms');
    await sales.close();
  });

  test('D-480: several buyers at once — add a row, the row check, a CSV fills the rows, Copy all', async ({ page }) => {
    await page.goto('/associate/login');
    await page.getByLabel('E-mail').fill(ASSOCIATE_EMAIL);
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByRole('button', { name: 'Continue' }).click();
    const code = (await page.locator('.alert-info').innerText()).match(/(\d{6})/)[1];
    await page.getByLabel('Code').fill(code);
    await page.getByRole('button', { name: 'Log in' }).click();
    await page.goto('/associate/clients');
    await page.locator('button.tab-btn[data-tab-target="invite"]').click();
    const rows = page.locator('form[data-invite-rows] tr[data-invite-row]');
    await expect(rows).toHaveCount(3);
    await page.getByRole('button', { name: '+ Add a row' }).click();
    await expect(rows).toHaveCount(4);
    await expect(page.locator('[data-invite-count]')).toHaveText('4 of 10 rows');
    await expect(page.getByLabel('Company name, row 4')).toHaveAttribute('placeholder', 'e.g. Emirates Stone Supply LLC'); // a different example on each row
    await expect(page.getByLabel('Country, row 4')).toHaveAttribute('placeholder', 'e.g. United Arab Emirates');
    // The browser check: a company without its country is refused beside the field.
    await page.getByLabel('Company name, row 1').fill(`Row One ${UNIQUE} BV`);
    await page.getByLabel('Country, row 1').fill('Netherlands');
    await page.getByLabel('Company name, row 2').fill(`Row Two ${UNIQUE} GmbH`);
    await page.getByRole('button', { name: 'Create links' }).click();
    await expect(page.locator('tr[data-invite-row]').nth(1).locator('.form-field-error')).toHaveText('Enter the country too.');
    // A CSV of 11 rows is refused; a CSV of 2 rows fills the rows.
    const csv = page.locator('[data-invite-csv]');
    await page.locator('form[data-invite-rows] details summary').click();
    await csv.setInputFiles({ name: 'too-many.csv', mimeType: 'text/csv', buffer: Buffer.from('company,country\n' + Array.from({ length: 11 }, (_, i) => `Buyer ${i} Ltd,UK`).join('\n')) });
    await expect(page.locator('form[data-invite-rows] details .form-field-error')).toContainText('at most 10 buyers at once');
    await csv.setInputFiles({ name: 'buyers.csv', mimeType: 'text/csv', buffer: Buffer.from(`company,country\r\nCsv Alpha ${UNIQUE} BV,Netherlands\r\n"Csv Beta ${UNIQUE}, GmbH",Germany\r\n`) });
    await expect(page.getByLabel('Company name, row 1')).toHaveValue(`Csv Alpha ${UNIQUE} BV`);
    await expect(page.getByLabel('Company name, row 2')).toHaveValue(`Csv Beta ${UNIQUE}, GmbH`);
    await expect(page.getByLabel('Country, row 2')).toHaveValue('Germany');
    await expect(page.getByLabel('Company name, row 3')).toHaveValue('');
    await page.getByRole('button', { name: 'Create links' }).click();
    await expect(page.locator('.alert-success')).toContainText('2 links made — one for each buyer.');
    await expect(page.locator('[data-new-links] code')).toHaveCount(2);
    const all = await page.getByRole('button', { name: 'Copy all' }).getAttribute('data-copy');
    expect(all).toMatch(new RegExp(`^Csv Alpha ${UNIQUE} BV — https?://\\S+/invite/[0-9a-f]{32}\\nCsv Beta ${UNIQUE}, GmbH — `));
    await page.locator('#invite').screenshot({ path: `test-results/d480-${process.env.E2E_STACK || 'php'}.png` });
  });
});
