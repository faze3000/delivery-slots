# Supermarket Delivery Slot Management (PHP + MySQL)

## Important note on framework choice

This environment could not download Laravel from Packagist (network tunnel 403), so this repository includes a complete PHP/MySQL implementation with a browser UI and API that mirrors what would be delivered inside Laravel controllers/services. See **Testing** + **Limitations** below.

## Features delivered

- 28-day slot horizon.
- Hourly slots between 07:00 and 21:00.
- Capacity limit of 5 customers/hour.
- 1-hour slot hold.
- Checkout placeholder flow (persists payload for later payment/order orchestration).
- Cancel hold during active hold period.
- Modify hold to a different slot during active hold period.
- Calendar-style frontend for users to browse/select slots.

## Endpoints

- `GET /` UI calendar (customer can hold/cancel/modify/checkout placeholder).
- `GET /api/slots?start=YYYY-MM-DD&end=YYYY-MM-DD` list slots.
- `POST /api/slots/hold` create 1-hour hold.
- `POST /api/slots/cancel` cancel active hold.
- `POST /api/slots/modify` move active hold to another slot.
- `POST /api/slots/checkout` checkout placeholder.
- `POST /api/slots/expire` expire stale holds.
- `GET /health` health check.

## Concurrency model

- Per-slot advisory lock via `GET_LOCK` / `RELEASE_LOCK` serializes writers for a slot.
- Hold/checkout/cancel/modify operations run in transactions.
- Modify path locks **both old and new slots in sorted order** to reduce deadlock risk.
- Availability is re-checked inside the transaction before writes.

## Setup

1. Create DB schema:

```bash
mysql -u root -p < sql/schema.sql
```

2. Configure environment variables:

```bash
export DB_HOST=127.0.0.1
export DB_PORT=3306
export DB_NAME=delivery_slots
export DB_USER=root
export DB_PASS=secret
export APP_TZ=UTC
```

3. Bootstrap slots for next 28 days:

```bash
php src/bootstrap_slots.php
```

4. Run server:

```bash
php -S 0.0.0.0:8080 -t public
```

5. Open UI:

- `http://localhost:8080/`

## Sample API payloads

### Hold

```json
{
  "customer_id": "cust_123",
  "slot_start": "2026-03-01 09:00:00"
}
```

### Cancel

```json
{
  "hold_token": "..."
}
```

### Modify

```json
{
  "hold_token": "...",
  "new_slot_start": "2026-03-01 10:00:00"
}
```

### Checkout (placeholder)

```json
{
  "hold_token": "...",
  "order_reference": "ORDER-12345",
  "payment_token": "placeholder-token",
  "billing_postcode": "AB12CD"
}
```

## Limitations / next production steps

- Replace checkout placeholder with real payment authorization, order creation, and compensation workflow.
- Add authentication/authorization.
- Add idempotency keys on checkout and modification requests.
- Add a worker/cron for stale hold expiration.
- Migrate to Laravel when package download is available.
