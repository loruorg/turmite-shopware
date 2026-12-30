// End-to-end test of a shop that dev/shop.sh started, against a Turmite server in demo mode.
//
//   node dev/e2e.mjs [NAME]     TURMITE_URL, TURMITE_API_KEY, TURMITE_IPN_SECRET and SHOP_URL must be set, and
//                               TESTBED must be a command that takes "pay ORDER [COIN] [FRACTION]", "action ORDER refunded",
//                               and "urls ORDER" (success_url and cancel_url of the newest invoice). It answers with JSON.
//
// Each order goes through the Store API of Shopware, and the result is read back from the Admin API.
import { execFile } from 'node:child_process';
import { createHmac, randomUUID } from 'node:crypto';
import { promisify } from 'node:util';
import assert from 'node:assert/strict';

const run = promisify(execFile);
const { TURMITE_URL, TURMITE_API_KEY, TURMITE_IPN_SECRET, TESTBED, SHOP_URL = 'http://localhost:18320' } = process.env;
// One call at a time, because the command keeps one dashboard session in a file.
let last = Promise.resolve();
const testbed = (...args) => (last = last.catch(() => {}).then(async () => JSON.parse((await run(TESTBED, args)).stdout)));
const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const uuid = () => randomUUID().replaceAll('-', '');

async function http(url, { method = 'POST', body, headers = {} } = {}) {
  const res = await fetch(url, { method, redirect: 'manual', headers: { 'content-type': 'application/json', accept: 'application/json', ...headers }, body: body === undefined ? undefined : JSON.stringify(body) });
  const text = await res.text();
  let data = text;
  try { data = JSON.parse(text); } catch {}
  return { status: res.status, data, headers: res.headers };
}
const { data: auth } = await http(`${SHOP_URL}/api/oauth/token`, { body: { grant_type: 'password', client_id: 'administration', scopes: 'write', username: 'admin', password: 'shopware' } });
async function admin(path, body, method = 'POST') {
  const { status, data } = await http(`${SHOP_URL}/api/${path}`, { method, body, headers: { authorization: `Bearer ${auth.access_token}` } });
  assert.ok(status < 300, `${path}: ${status} ${JSON.stringify(data).slice(0, 600)}`);
  return data;
}
const search = async (entity, criteria) => (await admin(`search/${entity}`, criteria)).data;
const equals = (field, value) => [{ type: 'equals', field, value }];

const [channel] = await search('sales-channel', { filter: equals('typeId', '8a243080f92e4c719546314b577cf82b') });
const [method] = await search('payment-method', { filter: equals('technicalName', 'payment_turmite') });
assert.ok(method, 'The payment method is not installed');
await admin(`sales-channel/${channel.id}`, { paymentMethods: [{ id: method.id }] }, 'PATCH');
const NUMBER = 'notebook';
let [product] = await search('product', { filter: equals('productNumber', NUMBER) });
if (!product) {
  const [tax] = await search('tax', { filter: equals('taxRate', 19) });
  const id = uuid();
  await admin('product', {
    id, productNumber: NUMBER, name: 'Notebook', stock: 1000, taxId: tax.id, price: [{ currencyId: 'b7d2554b0ce847cd82f3ac9bd1c0dfca', gross: 24.95, net: 20.97, linked: true }],
    visibilities: [{ salesChannelId: channel.id, visibility: 30 }],
  });
  product = { id };
}

/** A guest with a cart and the payment method Turmite. */
async function customer() {
  let token = uuid();
  const store = async (path, body, method = 'POST') => {
    const res = await http(`${SHOP_URL}/store-api/${path}`, { method, body, headers: { 'sw-access-key': channel.accessKey, 'sw-context-token': token } });
    assert.ok(res.status < 300, `${path}: ${res.status} ${JSON.stringify(res.data).slice(0, 600)}`);
    token = res.headers.get('sw-context-token')?.split(',').pop().trim() || token;
    return res.data;
  };
  const { elements: [salutation] } = await store('salutation', {});
  const { elements: [country] } = await store('country', { limit: 1 });
  await store('account/register', {
    guest: true, salutationId: salutation.id, firstName: 'Ada', lastName: 'Byron', email: `ada-${uuid().slice(0, 8)}@example.com`, storefrontUrl: SHOP_URL,
    acceptedDataProtection: true, billingAddress: { salutationId: salutation.id, firstName: 'Ada', lastName: 'Byron', street: 'Main St 1', zipcode: '10115', city: 'Berlin', countryId: country.id },
  });
  await store('checkout/cart/line-item', { items: [{ type: 'product', referencedId: product.id, quantity: 2 }] });
  return store;
}
async function start(store, orderId) {
  const { redirectUrl } = await store('handle-payment', { orderId, finishUrl: `${SHOP_URL}/finish`, errorUrl: `${SHOP_URL}/error` });
  return redirectUrl;
}
async function place() {
  const store = await customer();
  await store('context', { paymentMethodId: method.id }, 'PATCH');
  const placed = await store('checkout/order', {});
  const url = await start(store, placed.id);
  assert.match(url, /\/i\/[\w-]+$/);
  return { id: placed.id, number: placed.orderNumber, store, url, transaction: (await read(placed.id)).transactions[0].id };
}
async function read(id) {
  const [order] = await search('order', { ids: [id], associations: { transactions: { associations: { stateMachineState: {} } } } });
  order.transactions.sort((a, b) => a.createdAt.localeCompare(b.createdAt));
  order.state = order.transactions.at(-1).stateMachineState.technicalName;
  return order;
}
async function until(id, state) {
  let order;
  for (let i = 0; i < 40; i++) {
    order = await read(id);
    if (order.state === state) return order;
    await sleep(500);
  }
  assert.fail(`The state is ${order.state}, not ${state}. ${JSON.stringify(order.customFields)}`);
}

async function payment(number) {
  const res = await fetch(`${TURMITE_URL}/v1/payment?order_id=${number}&limit=1&sortBy=payment_id&orderBy=desc`, { headers: { 'x-api-key': TURMITE_API_KEY } });
  const [data] = (await res.json()).data;
  return { ...data, purchase_id: String(data.purchase_id) };
}
/** Makes a payment for the newest invoice of an order, as the customer does when they select the coin. */
async function choose(placed, coin = 'btc') {
  const invoice = (await read(placed.id)).transactions.at(-1).customFields.turmite_invoice_ids.at(-1);
  const res = await fetch(`${TURMITE_URL}/v1/invoice-payment`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-api-key': TURMITE_API_KEY }, body: JSON.stringify({ iid: invoice, pay_currency: coin }) });
  assert.equal(res.status, 201, await res.text());
}
function ipn(placed, body, { secret = TURMITE_IPN_SECRET, transaction = placed.transaction } = {}) {
  const raw = typeof body === 'string' ? body : JSON.stringify(body);
  const time = Math.floor(Date.now() / 1000);
  return fetch(`${SHOP_URL}/store-api/turmite/ipn/${transaction}`, {
    method: 'POST',
    body: raw,
    redirect: 'manual',
    headers: { 'content-type': 'application/json', 'x-turmite-timestamp': String(time), 'x-turmite-signature': `v1=${createHmac('sha256', secret).update(`${time}.${raw}`).digest('hex')}` },
  }).then((r) => r.status);
}
/** The success_url and the cancel_url that the shop gave to the invoice. */
const invoiceUrls = (placed) => testbed('urls', placed.number);
const fields = (order) => order.customFields ?? {};
const history = async (transaction) => (await search('state-machine-history', { filter: equals('referencedId', transaction), associations: { toStateMachineState: {} }, sort: [{ field: 'createdAt' }] })).map((h) => h.toStateMachineState.technicalName);

const tests = {
  async 'paid order'() {
    const p = await place();
    assert.equal((await read(p.id)).state, 'open');
    const paid = await testbed('pay', p.number);
    const order = await until(p.id, 'paid');
    assert.equal(fields(order).turmite_payment_payment_id, String(paid.payment_id));
    assert.equal(order.transactions[0].customFields.turmite_payment_id, String(paid.payment_id));
    const again = await payment(p.number);
    assert.equal(await ipn(p, again), 200);
    // A progress update that arrives after the last one does not change the details.
    assert.equal(await ipn(p, { ...again, payment_status: 'confirming', updated_at: '2026-01-01T00:00:00.000Z' }), 200);
    const late = await read(p.id);
    assert.equal(late.state, 'paid');
    assert.equal(fields(late).turmite_payment_status, 'finished');
    assert.equal((await history(p.transaction)).filter((s) => s === 'paid').length, 1);
  },
  async 'half, then the rest'() {
    const p = await place();
    await testbed('pay', p.number, 'btc', '0.5');
    await until(p.id, 'paid_partially');
    await testbed('pay', p.number, 'btc', '0.5');
    await until(p.id, 'paid');
  },
  async 'refunded order'() {
    const p = await place();
    await testbed('pay', p.number);
    await until(p.id, 'paid');
    await testbed('action', p.number, 'refunded');
    await until(p.id, 'refunded');
    assert.equal(await ipn(p, { ...(await payment(p.number)), payment_status: 'finished' }), 200);
    assert.equal((await read(p.id)).state, 'refunded');
  },
  async 'wrong signature, body and order'() {
    const p = await place();
    await choose(p);
    const body = { ...(await payment(p.number)), payment_status: 'finished' };
    assert.equal(await ipn(p, body, { secret: 'wrong' }), 401);
    assert.equal(await ipn(p, 'payment_id=1'), 400);
    assert.equal(await ipn(p, { ...body, order_id: '999999999' }), 404);
    assert.equal(await ipn(p, body, { transaction: uuid() }), 404);
    assert.equal(await ipn(p, body, { transaction: 'x' }), 404);
    assert.equal((await fetch(`${SHOP_URL}/store-api/turmite/ipn/${p.transaction}`, { method: 'POST', body: JSON.stringify(body) })).status, 401);
    assert.equal(await ipn(p, { event: 'test', delivery_id: 'a', created_at: 1, data: { message: 'Test' } }), 200);
    assert.equal((await read(p.id)).state, 'open');
  },
  async 'wrong amount, currency and invoice'() {
    await Promise.all([{ price_amount: 1 }, { price_currency: 'usd' }, { invoice_id: 1 }].map(async (change) => {
      const p = await place();
      await choose(p);
      assert.equal(await ipn(p, { ...(await payment(p.number)), payment_status: 'finished', ...change }), 200);
      const order = await read(p.id);
      assert.equal(order.state, 'unconfirmed');
      assert.match(fields(order).turmite_payment_note, new RegExp(`does not agree with the order: ${Object.keys(change)[0]}`));
    }));
  },
  async 'the same IPN eight times at the same moment'() {
    const p = await place();
    await choose(p);
    const body = { ...(await payment(p.number)), payment_status: 'finished', actually_paid: 0.001 };
    const statuses = await Promise.all(Array.from({ length: 8 }, () => ipn(p, body)));
    assert.deepEqual(statuses, Array(8).fill(200));
    assert.equal((await read(p.id)).state, 'paid');
    assert.equal((await history(p.transaction)).filter((s) => s === 'paid').length, 1);
  },
  async 'late payment of an expired order'() {
    const p = await place();
    await choose(p);
    assert.equal(await ipn(p, { ...(await payment(p.number)), payment_status: 'expired' }), 200);
    assert.equal((await read(p.id)).state, 'cancelled');
    await testbed('pay', p.number);
    await until(p.id, 'paid');
  },
  async 'an older payment does not undo a paid order'() {
    const p = await place();
    await choose(p, 'eth');
    const older = await payment(p.number);
    await testbed('pay', p.number, 'btc');
    await until(p.id, 'paid');
    for (const status of ['expired', 'refunded', 'partially_paid']) assert.equal(await ipn(p, { ...older, payment_status: status }), 200);
    assert.equal((await read(p.id)).state, 'paid');
  },
  async 'the first of two invoices is paid'() {
    const p = await place();
    await choose(p);
    const first = await payment(p.number);
    assert.notEqual(await start(p.store, p.id), p.url);
    const order = await read(p.id);
    assert.equal(order.transactions.length, 1);
    assert.equal(order.transactions[0].customFields.turmite_invoice_ids.length, 2);
    assert.equal(await ipn(p, { ...first, payment_status: 'finished' }), 200);
    assert.equal((await read(p.id)).state, 'paid');
  },
  async 'the customer comes back without a payment'() {
    const p = await place();
    const back = await fetch((await invoiceUrls(p)).success_url, { redirect: 'manual' });
    assert.equal(back.headers.get('location'), `${SHOP_URL}/finish`);
    assert.equal((await read(p.id)).state, 'open');
    const q = await place();
    const cancelled = await fetch((await invoiceUrls(q)).cancel_url, { redirect: 'manual' });
    assert.match(cancelled.headers.get('location'), /\/error\?error-code=/);
    assert.equal((await read(q.id)).state, 'cancelled');
  },
  async 'the customer comes back after the payment expired'() {
    const p = await place();
    await choose(p);
    assert.equal(await ipn(p, { ...(await payment(p.number)), payment_status: 'expired' }), 200);
    const back = await fetch((await invoiceUrls(p)).cancel_url, { redirect: 'manual' });
    assert.match(back.headers.get('location') ?? '', /\/error\?error-code=/, `${back.status}`);
    assert.equal((await read(p.id)).state, 'cancelled');
    // The customer pays the same order again.
    await p.store('order/payment', { orderId: p.id, paymentMethodId: method.id });
    assert.match(await start(p.store, p.id), /\/i\/[\w-]+$/);
    await testbed('pay', p.number);
    await until(p.id, 'paid');
  },
  async 'settings: a failed invoice request sends the customer to the error URL'() {
    const store = await customer();
    await store('context', { paymentMethodId: method.id }, 'PATCH');
    const placed = await store('checkout/order', {});
    await admin('_action/system-config/batch', { [channel.id]: { 'TurmitePayment.config.apiKey': 'tm_wrong' } });
    const url = await start(store, placed.id);
    await admin('_action/system-config/batch', { [channel.id]: { 'TurmitePayment.config.apiKey': null } });
    assert.match(url, /\/error\?error-code=/);
    assert.equal((await read(placed.id)).state, 'failed');
    // The customer tries again after the merchant fixed the key.
    await store('order/payment', { orderId: placed.id, paymentMethodId: method.id });
    assert.match(await start(store, placed.id), /\/i\/[\w-]+$/);
    await testbed('pay', placed.orderNumber);
    await until(placed.id, 'paid');
  },
  async 'settings: the method is hidden without them'() {
    const store = await customer();
    const list = async () => (await store('payment-method', { onlyAvailable: true })).elements.map((m) => m.technicalName);
    assert.ok((await list()).includes('payment_turmite'));
    await admin('_action/system-config/batch', { null: { 'TurmitePayment.config.ipnSecret': null } });
    const without = await list();
    await admin('_action/system-config/batch', { null: { 'TurmitePayment.config.ipnSecret': TURMITE_IPN_SECRET } });
    assert.ok(!without.includes('payment_turmite'));
    assert.ok((await list()).includes('payment_turmite'));
  },
  async 'the API test button'() {
    const good = await admin('_action/turmite/test', { serverUrl: TURMITE_URL, apiKey: TURMITE_API_KEY });
    assert.equal(good.ok, true);
    assert.equal((await admin('_action/turmite/test', { serverUrl: TURMITE_URL, apiKey: 'tm_wrong' })).reason, 'key');
    assert.equal((await admin('_action/turmite/test', { serverUrl: 'http://127.0.0.1:1', apiKey: 'tm_wrong' })).reason, 'server');
    assert.equal((await admin('_action/turmite/test', { serverUrl: '', apiKey: '' })).reason, 'settings');
    assert.equal((await http(`${SHOP_URL}/api/_action/turmite/test`, { body: {} })).status, 401);
  },
};
const only = process.argv[2];
let failed = 0;
async function check(name) {
  const begin = Date.now();
  try {
    await tests[name]();
    console.log(`ok    ${name} (${((Date.now() - begin) / 1000).toFixed(1)} s)`);
  } catch (error) {
    failed++;
    console.log(`FAIL  ${name}\n      ${String(error.message).slice(0, 500)}`);
  }
}
const names = Object.keys(tests).filter((name) => !only || name.includes(only));
// These tests change the settings for a moment, so no other test may run at the same time.
const alone = names.filter((name) => name.startsWith('settings:'));
const queue = names.filter((name) => !alone.includes(name));
await Promise.all(Array.from({ length: 4 }, async () => {
  while (queue.length) await check(queue.shift());
}));
for (const name of alone) await check(name);
process.exit(failed ? 1 : 0);
