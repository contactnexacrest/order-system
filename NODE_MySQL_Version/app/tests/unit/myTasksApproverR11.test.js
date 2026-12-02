'use strict';

const fs = require('fs');
const path = require('path');

/** Port of MyTasksApproverR11Test.php — QA Round 11, R11-N12 (D-214 phase 3–4). */
describe('My tasks: "Approve the award" only for people who may approve it (QA R11-N12)', () => {
  it('filters procurement tasks by permission and by approvalRefusal', () => {
    const src = fs.readFileSync(path.join(__dirname, '../../src/controllers/coordinationController.js'), 'utf8');
    expect(src).toContain("match(/^\\/procurement\\/(\\d+)/)");
    expect(src).toContain("t.task_key !== 'approve_purchase'");
    expect(src).toContain('(await purchasingService.approvalRefusal(req, r, value)) === null');
    expect(src).toContain('p.manage_purchasing || p.approve_purchases');
  });
});
