// Minimal in-memory stand-in for the mysql2 pool, covering exactly the
// query shapes used by saga.js, stepRunner.js and eventLog.js. Lets the
// saga engine be tested without a real MySQL instance.

function createFakeDb() {
  const orders = new Map(); // id -> order row
  const steps = []; // { order_id, step_name, action, status, attempt_count, started_at, finished_at, last_error }
  const events = [];

  function findStep(orderId, stepName, action) {
    return steps.find((s) => s.order_id === orderId && s.step_name === stepName && s.action === action);
  }

  const pool = {
    async query(sql, params = []) {
      const s = sql.replace(/\s+/g, ' ').trim();

      if (s.startsWith('INSERT INTO order_steps')) {
        const [orderId, stepName, action] = params;
        if (!findStep(orderId, stepName, action)) {
          steps.push({
            order_id: orderId,
            step_name: stepName,
            action,
            status: 'PENDING',
            attempt_count: 0,
            started_at: null,
            finished_at: null,
            last_error: null
          });
        }
        return [{ affectedRows: 1 }];
      }

      if (s.startsWith('SELECT * FROM order_steps WHERE order_id = ? AND step_name = ? AND action = ?')) {
        const [orderId, stepName, action] = params;
        const row = findStep(orderId, stepName, action);
        return [row ? [row] : []];
      }

      if (s.startsWith('UPDATE order_steps SET') && s.includes('WHERE order_id = ? AND step_name = ? AND action = ?')) {
        if (s.includes('COALESCE(started_at, NOW())')) {
          const [orderId, stepName, action] = params;
          const row = findStep(orderId, stepName, action);
          if (row && !row.started_at) row.started_at = new Date();
          return [{ affectedRows: 1 }];
        }
        // Dynamic SET list built by markStep(); last N params before the
        // trailing WHERE triple are the field values, in field order.
        const whereParams = params.slice(-3);
        const [orderId, stepName, action] = whereParams;
        const row = findStep(orderId, stepName, action);
        const setClause = s.split('SET ')[1].split(' WHERE')[0];
        const fields = setClause.split(',').map((f) => f.split('=')[0].trim());
        fields.forEach((field, i) => {
          row[field] = params[i];
        });
        return [{ affectedRows: 1 }];
      }

      if (s.startsWith('SELECT step_name FROM order_steps')) {
        const [orderId] = params;
        const isDo = s.includes("action = 'do'");
        const rows = steps
          .filter((st) => st.order_id === orderId && st.action === (isDo ? 'do' : 'undo') && st.status === 'SUCCESS')
          .map((st) => ({ step_name: st.step_name }));
        return [rows];
      }

      if (s.startsWith('UPDATE orders SET status = ?, updated_at = NOW() WHERE id = ?')) {
        const [status, id] = params;
        const order = orders.get(id);
        if (order) order.status = status;
        return [{ affectedRows: 1 }];
      }

      if (s.startsWith('INSERT INTO order_events')) {
        events.push({ order_id: params[0], event_type: params[1], message: params[2] });
        return [{ affectedRows: 1 }];
      }

      if (s.startsWith('SELECT * FROM orders WHERE id = ?')) {
        const order = orders.get(params[0]);
        return [order ? [order] : []];
      }

      throw new Error(`fakeDb: unhandled query: ${s}`);
    }
  };

  return {
    pool,
    orders,
    steps,
    events,
    seedOrder(order) {
      orders.set(order.id, { ...order });
    }
  };
}

module.exports = { createFakeDb };
