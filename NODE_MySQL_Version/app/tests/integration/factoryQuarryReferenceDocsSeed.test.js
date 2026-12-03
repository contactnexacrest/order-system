'use strict';

const fs = require('fs');
const path = require('path');
const referenceLibraryRepository = require('../../src/repositories/referenceLibraryRepository');
const db = require('../../src/config/db');

/**
 * These 7 client-verification/legal-template documents (Quarry SOP,
 * Factory SOP, Factory Processing Agreement template, Quarry Block
 * Supply Agreement template, plus — added alongside Section BB/BC —
 * the International Sales & Supply Agreement template and the two NDA
 * templates) used to exist only as rows hand-inserted into the two live
 * dev databases, pointing at dev-machine-specific absolute paths, with
 * the actual files sitting only in storage/internal/reference_library/ —
 * which is gitignored. A fresh clone or a production deploy from git
 * alone would have neither the rows nor the files. Pins both: seed.sql
 * must create exactly these 7 rows, and the file each one's file_path
 * resolves to (once __STORAGE_BASE_PATH__ is substituted, same as
 * production's post-import step) must actually exist in the repo.
 */
describe('Factory/Quarry reference documents seed', () => {
  afterAll(async () => {
    await db.pool.end();
  });

  const expectedTitles = [
    'Quarry SOP – Block Selection & Reservation',
    'Factory SOP – Processing, QC & Packing',
    'Factory Processing Agreement (Template)',
    'Quarry Block Supply Agreement (Template)',
    'International Sales & Supply Agreement (Template)',
    'Mutual NDA — Commercial Counterparty (Template)',
    'Associate Agreement — Commission Structure (Template)', // D-438
    'Staff Confidentiality & NDA (Template)',
    // Owner points 11/12 (2 Nov 2026): the payment guide sits with the other guidelines.
    'Supplier & Logistics Payments Guide (PDF)',
    'Supplier & Logistics Payments Guide (Word)',
  ];

  it('seed creates all seven documents with files attached', async () => {
    const all = await referenceLibraryRepository.all();
    const byTitle = Object.fromEntries(all.map((row) => [row.title, row]));

    for (const title of expectedTitles) {
      expect(byTitle[title]).toBeTruthy();
      expect(byTitle[title].file_path).toBeTruthy();
      expect(byTitle[title].file_path).toContain('__STORAGE_BASE_PATH__/assets/reference_library/');
    }
  });

  it('each seeded file path resolves to a real committed file', async () => {
    const storageBase = (process.env.STORAGE_BASE_PATH || '').replace(/\/$/, '');
    const all = await referenceLibraryRepository.all();

    let checked = 0;
    for (const row of all) {
      if (!row.file_path || !row.file_path.includes('__STORAGE_BASE_PATH__/assets/reference_library/')) {
        continue;
      }
      const resolved = row.file_path.replace('__STORAGE_BASE_PATH__', storageBase);
      expect(fs.existsSync(resolved)).toBe(true);
      checked += 1;
    }

    expect(checked).toBe(15); // D-445: + the Associate Agreement Addendum; D-451: + the Option 2 and wet-ink templates
  });
});
