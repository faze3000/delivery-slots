# Supermarket Delivery Slot Management (PHP + MySQL)

A production-style starter service for delivery slot availability, hold, and checkout.

## What this solves

- Customers can **view available slots**.
- Customers can **hold a slot for 1 hour** while they complete checkout.
- If checkout does not complete in time, the hold expires and the slot returns to the pool.
- Handles high concurrency to avoid double-booking race conditions.

## Assumptions (standard operating pattern)

- Capacity: **5 deliveries per hour**.
- Slot window: **7:00 AM to 9:00 PM** (hourly slots from 07:00 inclusive to 21:00 exclusive).
- Slot horizon: **7 days** rolling.
- Hold duration: **1 hour**.
- Timezone: UTC by default (configurable).

## API Endpoints

Base path: `/api`

### 1) List slot availability

`GET /api/slots?start=2026-02-25&end=2026-03-03`

Response includes each slot with:
- `capacity`
- `active_holds`
- `booked`
- `available`

### 2) Hold a slot (1 hour)

`POST /api/slots/hold`

```json
{
  "customer_id": "cust_123",
  "slot_start": "2026-02-25 09:00:00"
}
```

Returns a `hold_token` and `expires_at` when successful.

### 3) Checkout held slot

`POST /api/slots/checkout`

```json
{
  "hold_token": "<token>",
  "order_reference": "ORDER-1001"
}
```

Converts hold to booking if hold is still valid.

### 4) Expire stale holds (for scheduler/cron)

`POST /api/slots/expire`

Marks overdue holds as `EXPIRED`.

## Concurrency and race condition approach

To avoid two users taking the same final capacity unit at the same time:

1. A DB transaction is started.
2. A **MySQL advisory lock** is taken per slot (`GET_LOCK('slot_YYYYMMDDHH', timeout)`).
3. Active holds + confirmed bookings are counted inside transaction.
4. If below capacity, hold is inserted.
5. Transaction commits and lock is released.

This guarantees only one writer can allocate a given slot at a time, preventing double allocation under heavy concurrent requests.

## Setup

1. Create database and load schema:

```bash
mysql -u root -p < sql/schema.sql
```

2. Configure DB env vars:

```bash
export DB_HOST=127.0.0.1
export DB_PORT=3306
export DB_NAME=delivery_slots
export DB_USER=root
export DB_PASS=secret
export APP_TZ=UTC
```

3. Run slot bootstrap for next 7 days:

```bash
php src/bootstrap_slots.php
```

4. Start local server:

```bash
php -S 0.0.0.0:8080 -t public
```

## Optional scheduler

Run every 5 minutes:

```bash
curl -X POST http://localhost:8080/api/slots/expire
```


## Deadlock and overbooking notes

- Overbooking protection is enforced in the write path by per-slot advisory lock + transaction, so competing writers for the same slot are serialized.
- Lock ordering is consistent (`acquire advisory lock -> begin transaction -> row locks`) in both hold and checkout flows to reduce deadlock risk.
- `hold` and `checkout` return HTTP `409` with retry guidance when the slot lock cannot be acquired quickly (instead of waiting indefinitely).
- Hold expiry is checked against `UTC_TIMESTAMP()` inside SQL to avoid app/server timezone drift.

## Next-step clarifications you may want to provide

- Whether multiple holds are allowed per customer.
- Whether customers can cancel/modify a held or booked slot.
- Timezone per store vs per customer.
- Slot horizon (7 days vs 14/28 days).
- API auth and idempotency requirements for checkout.
