# Order Processing System

A saga-based order processing system. A **coordinator** drives four independent
step services (**order**, **inventory**, **payment**, **shipping**) through each
order, undoing whatever already succeeded if any step fails, surviving restarts,
and never repeating a step. A separate **notification** service emails (records)
exactly one shipping notification per shipped order. An **Angular** page lets you
watch it happen.

## Architecture

```
                     ┌──────────────┐
                     │   Angular    │
                     │  (frontend)  │
                     └──────┬───────┘
                            │ HTTP
                            ▼
                     ┌──────────────┐        polls (every 15 min)
                     │ Coordinator  │◄───────────────────────────┐
                     │  (the saga)  │                            │
                     └──┬───┬───┬───┬─┘                    ┌─────┴─────┐
       do / undo, in    │   │   │   │                      │Notification│
       parallel, with   ▼   ▼   ▼   ▼                      │  service   │
       retries & a      Order Stock Payment Shipping        └───────────┘
       time limit       svc   svc   svc     svc
                        │     │     │       │
                     MySQL MySQL  MySQL   MySQL     (each service owns its own DB)
```

* **Coordinator** (`services/coordinator-service`) owns no business data of its
  own beyond the saga's bookkeeping: `orders` (status per order), `order_steps`
  (one row per step per direction, do/undo), and `order_events` (the audit
  log). A background worker claims unclaimed/expired orders with
  `SELECT ... FOR UPDATE SKIP LOCKED`, so running several coordinator replicas
  is safe — no two instances can claim the same order.
* **Order / Inventory / Payment / Shipping services** each expose a "do" and
  an "undo" endpoint, each own their own MySQL database, and each keep an
  `idempotency_keys` table (backed by an in-process cache for fast repeat
  lookups). Every call from the coordinator carries an idempotency key
  (`orderId:step:action`), so a retried, duplicated, or replayed call is only
  ever applied once — this is what makes "never do a step twice" hold even
  under retries, timeouts, or multiple coordinator replicas.
* **Notification service** polls the coordinator for shipped orders and
  inserts into its own `notifications` table with `INSERT IGNORE` on a
  `UNIQUE` `order_id` column. That unique constraint — not the polling logic —
  is what guarantees exactly-one notification even if the cron job overlaps
  itself or runs on multiple replicas.

### How a step fails and gets undone

`data/orders_bulk.csv` has `fail_at` / `comp_fail_at` columns. The coordinator
passes these straight through to the relevant service as `simulateFailure`; the
service returns an error for that call, on every attempt, until retries are
exhausted (see `services-laravel/*/app/Http/Controllers`). This is what lets
you demo a failure/compensation without touching any code.

### Requirement → where it's implemented

| Requirement | Where |
|---|---|
| All 4 steps in parallel | `SagaEngine::runForward` (concurrent HTTP calls) |
| Compensate only what succeeded | `SagaEngine::getPendingUndoSteps` |
| Retries + per-step timeout | `StepRunner` (`STEP_MAX_ATTEMPTS`, `STEP_TIMEOUT_MS`) |
| Never do a step twice | idempotency keys in every leaf service (`Idempotency` service/middleware) |
| Restart recovery | `saga:work` command claims `PENDING/IN_PROGRESS/CANCELLING` orders on every poll; `StepRunner` skips steps already `SUCCESS` |
| Needs attention + manual retry | `SagaEngine::runCompensation` sets `NEEDS_ATTENTION`; `POST /orders/{id}/retry-undo` |
| Audit log | `order_events` table, written by `EventLog` on every attempt/success/failure |
| Large file, streamed | `BulkLoader` streams the CSV row by row and batches inserts |
| Reload without duplicates | `BulkLoader` uses `INSERT IGNORE` keyed on the CSV's `order_id` |
| Many orders concurrently, multiple coordinator replicas | `saga:work` command: `SKIP LOCKED` claiming + a bounded concurrency pool |
| Fast "already done?" lookup under load | `idempotency_keys` table (indexed unique key) + in-process cache in each service |
| Exactly-one shipping notification | notification service's scheduled job, unique key + `INSERT IGNORE` |

## Repository layout

```
data/                             orders_bulk.csv, sample_inventory.csv (as provided)
db/init.sql                       schema for all 6 databases
services-laravel/
  order-service/                  create/cancel an order record
  inventory-service/              reserve/release stock
  payment-service/                charge/refund
  shipping-service/                arrange/cancel a shipment
  coordinator-service/            the saga: worker, retries, bulk loader, REST API
  notification-service/           scheduled job, exactly-once notifications
frontend/                         Angular app
tests/                            Jest tests for the saga engine
docker-compose.yml
```

## Running it

### Option A — Docker Compose (recommended)

Requires Docker and Docker Compose, and internet access for the one-time
`npm install` each container does on first start.

```bash
docker compose up --build
```

This starts MySQL (auto-initialized from `db/init.sql`) and all five backend
services. Once everything is up:

```bash
# Seed the inventory service with the provided stock levels
node scripts/seed-inventory.js http://localhost:4002

# Load the 2,500 sample orders (streamed, not held in memory)
curl -X POST http://localhost:4000/admin/bulk-load
```

Watch orders move through the pipeline at `http://localhost:4000/orders` (raw
API) or via the Angular app once it's running (see below) — the coordinator's
worker starts processing on its own; no extra step is needed.

### Option B — run everything by hand

Requires Node.js 18+ and a local MySQL 8 server.

```bash
# 1. Create the schema
mysql -u root -p < db/init.sql

# 2. Configure and start each backend service (repeat per service)
cd services/order-service && cp .env.example .env && npm install && npm start
cd services/inventory-service && cp .env.example .env && npm install && npm start
cd services/payment-service && cp .env.example .env && npm install && npm start
cd services/shipping-service && cp .env.example .env && npm install && npm start
cd services/coordinator-service && cp .env.example .env && npm install && npm start
cd services/notification-service && cp .env.example .env && npm install && npm start

# 3. Seed stock and load orders
node scripts/seed-inventory.js http://localhost:4002
curl -X POST http://localhost:4000/admin/bulk-load
```

Edit each service's `.env` if your MySQL isn't on `localhost:3306` with
`root`/`root`.

### Frontend

```bash
cd frontend
npm install
npm start        # ng serve, http://localhost:4200
```

The app talks to the coordinator at `http://localhost:4000` by default
(`frontend/src/environments/environment.ts`) — change `apiBaseUrl` there if
your coordinator runs elsewhere.

### Tests

```bash
npm install         # installs jest at the repo root
npm test
```

`tests/saga.test.js` exercises the saga engine directly (mocking the DB and
HTTP calls) and covers: all four steps succeeding, a step failing and
everything already done being undone, an undo that keeps failing (Needs
attention) followed by a successful manual retry, and — twice — that a step
already marked `SUCCESS` is never re-executed on resume.

## Demoing the key scenarios

* **Happy path**: load the bulk file, wait a few seconds, most rows end up
  `PLACED`.
* **A step fails**: any row with a `fail_at` value (about 7% of the file)
  ends up `CANCELLED`, with its successful steps visibly undone on the order's
  detail page.
* **Needs attention**: rows with a `comp_fail_at` value get stuck mid-undo;
  their status is `NEEDS_ATTENTION` and the list/detail pages show a **Retry**
  button.
* **Restart recovery**: stop the coordinator mid-bulk-load and start it again
  — `IN_PROGRESS`/`CANCELLING` orders resume from whatever they'd already
  completed, with no duplicate charges or shipments (idempotency keys make
  this safe even if a step had actually succeeded downstream before the crash).
* **Reload same file**: run `POST /admin/bulk-load` again — `totalInserted`
  will be `0`, since every `order_id` already exists.
* **Shipping + notifications**: mark a `PLACED` order as `Shipped` from the
  UI, then either wait up to 15 minutes or call
  `POST http://localhost:4005/run-now` to trigger the notification job
  immediately; each shipped order is only ever notified once no matter how
  many times the job runs.

## Recording a screencast

Not included here — record your own short screen capture showing: loading the
bulk file, an order reaching `Placed`, and a different order reaching
`Cancelled` with its undo steps visible on the detail page.

## Scaling notes

* The bulk loader never holds the file in memory — it streams and batches
  (`services/coordinator-service/src/bulkload.js`).
* The worker claims bounded batches with `SKIP LOCKED` and runs a bounded
  concurrency pool (`WORKER_CONCURRENCY` in `.env`), so more orders means more
  poll cycles, not more memory.
* Multiple coordinator replicas are safe to run side by side (`WORKER_ID`
  differentiates them; claims expire and get picked up by another replica if
  one dies mid-order).
* The "has this step already run?" check is a single indexed lookup
  (`idempotency_keys.idem_key`) plus an in-process cache in front of it in
  each leaf service, so it stays fast under load and self-invalidates
  naturally (nothing is ever updated after being written once).
