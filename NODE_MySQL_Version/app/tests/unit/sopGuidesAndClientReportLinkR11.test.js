'use strict';

const fs = require('fs');
const path = require('path');

/** Port of SopGuidesAndClientReportLinkR11Test.php — QA Round 11, R11-N11 and R10-N09. */
describe('SOP guide files and the client Full report link (QA R11-N11, R10-N09)', () => {
  const root = path.join(__dirname, '../..');
  const read = (p) => fs.readFileSync(path.join(root, p), 'utf8');

  it('serves the guides behind the SOP sign-in and rewrites the links', () => {
    expect(read('src/server.js')).toContain("app.get('/sop-guides/:file', requireAuth, asyncHandler(sopController.guide));");
    const sop = read('src/controllers/sopController.js');
    expect(sop).toContain("out.split('](./guides/').join('](/sop-guides/')");
    expect(sop).toContain("['.pdf', '.docx'].includes(ext)");
    expect(fs.existsSync(path.join(root, '../docs/guides/Supplier_and_Logistics_Payments_Guide.pdf'))).toBe(true);
    expect(fs.existsSync(path.join(root, '../docs/guides/Supplier_and_Logistics_Payments_Guide.docx'))).toBe(true);
  });

  it('shows Full report only for a client in the person\'s per-client scope', () => {
    expect(read('src/controllers/clientsController.js')).toContain("clientIdsInScope('per_client'); return ids === null || ids.map(Number).includes(Number(client.id));");
  });
});
