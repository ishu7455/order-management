const { createFakeDb } = require('./fakeDb');

const COORDINATOR_SRC = '../services/coordinator-service/src';

process.env.STEP_TIMEOUT_MS = '200';
process.env.STEP_MAX_ATTEMPTS = '2';
process.env.STEP_RETRY_DELAY_MS = '1';
process.env.UNDO_MAX_ATTEMPTS = '2';
process.env.ORDER_SERVICE_URL = 'http://order';
process.env.INVENTORY_SERVICE_URL = 'http://inventory';
process.env.PAYMENT_SERVICE_URL = 'http://payment';
process.env.SHIPPING_SERVICE_URL = 'http://shipping';

function baseOrder(overrides = {}) {
  return {
    id: 'ORD_TEST_1',
    customer: 'customer-ORD_TEST_1',
    sku: 'WIDGET-A',
    qty: 2,
    amount: 100,
    address: 'address-ORD_TEST_1',
    fail_at: null,
    comp_fail_at: null,
    status: 'PENDING',
    ...overrides
  };
}

function setupMocks({ axiosPostImpl } = {}) {
  jest.resetModules();
  const fakeDb = createFakeDb();

  jest.doMock(`${COORDINATOR_SRC}/db`, () => fakeDb.pool);
  jest.doMock('axios', () => ({
    post: jest.fn(axiosPostImpl || (() => Promise.resolve({ data: { ok: true } })))
  }));

  const saga = require(`${COORDINATOR_SRC}/saga`);
  const axios = require('axios');
  return { fakeDb, saga, axios };
}

describe('saga: all steps succeed', () => {
  test('order ends up Placed', async () => {
    const { fakeDb, saga } = setupMocks();
    const order = baseOrder();
    fakeDb.seedOrder(order);

    await saga.runForward(order);

    expect(fakeDb.orders.get(order.id).status).toBe('PLACED');
    const doSteps = fakeDb.steps.filter((s) => s.action === 'do');
    expect(doSteps).toHaveLength(4);
    expect(doSteps.every((s) => s.status === 'SUCCESS')).toBe(true);
  });
});

describe('saga: a step fails permanently', () => {
  test('everything already done is undone and order ends Cancelled', async () => {
    const { fakeDb, saga } = setupMocks({
      axiosPostImpl: (url, body) => {
        if (body.simulateFailure === 'CHARGE_PAYMENT') {
          const err = new Error('payment down');
          err.response = { data: { error: 'payment down' } };
          return Promise.reject(err);
        }
        return Promise.resolve({ data: { ok: true } });
      }
    });

    const order = baseOrder({ fail_at: 'CHARGE_PAYMENT' });
    fakeDb.seedOrder(order);

    await saga.runForward(order);

    expect(fakeDb.orders.get(order.id).status).toBe('CANCELLED');

    const paymentDo = fakeDb.steps.find((s) => s.step_name === 'payment' && s.action === 'do');
    expect(paymentDo.status).toBe('FAILED');

    // order/stock/shipping "do" succeeded, so each must have a successful "undo"
    for (const step of ['order', 'stock', 'shipping']) {
      const undo = fakeDb.steps.find((s) => s.step_name === step && s.action === 'undo');
      expect(undo.status).toBe('SUCCESS');
    }
  });
});

describe('saga: undo keeps failing', () => {
  test('order is flagged Needs attention, and a manual retry can still finish it', async () => {
    let refundShouldFail = true;
    const { fakeDb, saga } = setupMocks({
      axiosPostImpl: (url, body) => {
        if (body.simulateFailure === 'CREATE_SHIPMENT') {
          const err = new Error('shipping down');
          err.response = { data: { error: 'shipping down' } };
          return Promise.reject(err);
        }
        if (body.simulateFailure === 'REFUND_PAYMENT' && refundShouldFail) {
          const err = new Error('refund down');
          err.response = { data: { error: 'refund down' } };
          return Promise.reject(err);
        }
        return Promise.resolve({ data: { ok: true } });
      }
    });

    // shipping fails outright; payment (which did succeed) fails to refund.
    const order = baseOrder({ id: 'ORD_TEST_2', fail_at: 'CREATE_SHIPMENT', comp_fail_at: 'REFUND_PAYMENT' });
    fakeDb.seedOrder(order);

    await saga.runForward(order);
    expect(fakeDb.orders.get(order.id).status).toBe('NEEDS_ATTENTION');

    const paymentUndo = fakeDb.steps.find((s) => s.step_name === 'payment' && s.action === 'undo');
    expect(paymentUndo.status).toBe('FAILED');

    // This mirrors what the coordinator's retry-undo endpoint does: reset
    // failed undo steps and resume compensation.
    refundShouldFail = false;
    fakeDb.steps
      .filter((s) => s.action === 'undo' && s.status === 'FAILED')
      .forEach((s) => { s.status = 'PENDING'; s.attempt_count = 0; });
    fakeDb.orders.get(order.id).status = 'CANCELLING';

    await saga.resumeOrder(fakeDb.orders.get(order.id));
    expect(fakeDb.orders.get(order.id).status).toBe('CANCELLED');
  });
});

describe('saga: never does a step twice', () => {
  test('a step already marked SUCCESS is not re-executed on resume', async () => {
    const { fakeDb, saga, axios } = setupMocks();
    const order = baseOrder();
    fakeDb.seedOrder(order);

    await saga.runForward(order);
    const callsAfterFirstRun = axios.post.mock.calls.length;
    expect(callsAfterFirstRun).toBe(4); // one call per step's "do"

    // Simulate a crash/restart before the final status write landed: the
    // order is still IN_PROGRESS, but every step already succeeded.
    fakeDb.orders.get(order.id).status = 'IN_PROGRESS';
    await saga.resumeOrder(fakeDb.orders.get(order.id));

    expect(axios.post.mock.calls.length).toBe(callsAfterFirstRun); // no new calls
  });
});
