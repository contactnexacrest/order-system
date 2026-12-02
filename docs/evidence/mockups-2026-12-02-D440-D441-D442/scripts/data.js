const demo = require('/home/user/order-system/tutorials/lib/demo.js');
const a = demo.associate({ email: 'mock.associate@email.com', name: 'TEST Mock Associate', level: 'full' });
const pid = demo.pricedProduct(a.id);
const b = demo.buyerWithOrders({ associateId: a.id, company: 'TEST Mock Buyer GmbH', country: 'Germany', email: 'mock.buyer@email.com',
  orders: [{ reference: 'TEST-MOCK-01', lines: [{ description: 'Black Galaxy Granite (demo), polished slabs 20 mm', qty: 316, unit: 'm2', price: 48.5 }] }] });
console.log(JSON.stringify({ a: a.id, pid, b }));
