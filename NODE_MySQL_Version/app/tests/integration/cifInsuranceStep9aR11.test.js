'use strict';

const fs = require('fs');
const path = require('path');
const db = require('../../src/config/db');
const flash = require('../../src/helpers/flash');
const ordersController = require('../../src/controllers/ordersController');
const orderFreightRepository = require('../../src/repositories/orderFreightRepository');
const logisticsPartnerRepository = require('../../src/repositories/logisticsPartnerRepository');
const stageGateService = require('../../src/services/stageGateService');
const { TEST_ADMIN_EMAIL } = require('../support/globalSetup');
const { createTestClient, createTestOrder } = require('../support/fixtures');

/** Port of CifInsuranceStep9aR11Test.php — QA Round 11, R11-N03 / R11-N17 (D-402, D-405). */
describe('Step 9a insurance on a CIF order (QA R11-N03 / N17)', () => {
  let userId;
  let partnerId;

  beforeAll(async () => {
    userId = (await db.queryOne('SELECT id FROM users WHERE email = :email', { email: TEST_ADMIN_EMAIL })).id;
    partnerId = await logisticsPartnerRepository.create({ partner_name: 'R11 Forwarder', service_type: 'freight_forwarder' }, userId);
  });

  afterAll(async () => {
    await db.pool.end();
  });

  async function cifOrder() {
    const orderId = await createTestOrder(await createTestClient(), 'CIF');
    for (let stage = 1; stage <= 5; stage++) await stageGateService.passAndUnlockNext(orderId, stage, null);
    return orderId;
  }

  async function save(orderId, insurance) {
    const req = { user: { id: userId }, params: { id: String(orderId) }, session: {}, body: { confirmed_freight_rate: '950', insurance_amount: insurance, freight_forwarder_partner_id: String(partnerId) } };
    await ordersController.saveFreightTerms(req, { redirect: () => {} });
    const messages = flash.pull(req);
    return messages[messages.length - 1] || { type: '', message: '' };
  }

  it('refuses an empty insurance on CIF', async () => {
    const orderId = await cifOrder();
    const r = await save(orderId, '  ');
    expect(r.type).toBe('error');
    expect(r.message).toContain('Enter the insurance amount for this CIF order (0 if there is no insurance)');
    expect(await orderFreightRepository.find(orderId)).toBeNull();
  });

  it('keeps a typed 0', async () => {
    const orderId = await cifOrder();
    expect((await save(orderId, '0')).type).toBe('success');
    const f = await orderFreightRepository.find(orderId);
    expect(f.insurance_amount).not.toBeNull();
    expect(Number(f.insurance_amount)).toBe(0);
  });

  it('pre-fills the box with the calculated insurance', () => {
    const src = fs.readFileSync(path.join(__dirname, '../../views/orders/show.njk'), 'utf8');
    expect(src).toContain('name="insurance_amount" required');
    expect(src).toContain('value="{{ order.indicative_insurance_amount if order.indicative_insurance_amount != null else \'\' }}"');
  });
});
