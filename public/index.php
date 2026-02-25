<?php

declare(strict_types=1);

require __DIR__ . '/../src/db.php';

$config = appConfig();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($method === 'GET' && $path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    $today = (new DateTimeImmutable('today'))->format('Y-m-d');
    $horizon = (new DateTimeImmutable('today +' . $config['app']['horizon_days'] . ' day'))->format('Y-m-d');
    $html = file_get_contents(__DIR__ . '/ui.html');

    if ($html === false) {
        http_response_code(500);
        echo 'UI template missing';
        exit;
    }

    echo str_replace(['__TODAY__', '__HORIZON__'], [$today, $horizon], $html);
    exit;
}


if ($path === '/health') {
    jsonResponse(200, ['status' => 'ok']);
    exit;
}

if (!str_starts_with($path, '/api/')) {
    jsonResponse(404, ['error' => 'Not found']);
    exit;
}

$pdo = pdo();

try {
    if ($method === 'GET' && $path === '/api/slots') {
        $start = $_GET['start'] ?? (new DateTimeImmutable('today'))->format('Y-m-d');
        $end = $_GET['end'] ?? (new DateTimeImmutable('today +' . $config['app']['horizon_days'] . ' day'))->format('Y-m-d');

        $stmt = $pdo->prepare(
            "SELECT
                ds.slot_start,
                ds.slot_end,
                ds.capacity,
                COALESCE(h.active_holds, 0) AS active_holds,
                COALESCE(b.booked, 0) AS booked,
                GREATEST(ds.capacity - COALESCE(h.active_holds, 0) - COALESCE(b.booked, 0), 0) AS available
            FROM delivery_slots ds
            LEFT JOIN (
                SELECT slot_start, COUNT(*) AS active_holds
                FROM slot_holds
                WHERE status = 'HELD' AND expires_at > UTC_TIMESTAMP()
                GROUP BY slot_start
            ) h ON h.slot_start = ds.slot_start
            LEFT JOIN (
                SELECT slot_start, COUNT(*) AS booked
                FROM slot_bookings
                GROUP BY slot_start
            ) b ON b.slot_start = ds.slot_start
            WHERE ds.slot_start >= :start_dt
              AND ds.slot_start < DATE_ADD(:end_dt, INTERVAL 1 DAY)
            ORDER BY ds.slot_start ASC"
        );
        $stmt->execute([
            'start_dt' => $start . ' 00:00:00',
            'end_dt' => $end . ' 00:00:00',
        ]);

        jsonResponse(200, ['slots' => $stmt->fetchAll()]);
        exit;
    }

    if ($method === 'POST' && $path === '/api/slots/expire') {
        $stmt = $pdo->prepare(
            "UPDATE slot_holds
             SET status = 'EXPIRED'
             WHERE status = 'HELD' AND expires_at <= UTC_TIMESTAMP()"
        );
        $stmt->execute();

        jsonResponse(200, ['expired' => $stmt->rowCount()]);
        exit;
    }

    if ($method === 'POST' && $path === '/api/slots/hold') {
        $payload = requestJson();
        $customerId = (string) ($payload['customer_id'] ?? '');
        $slotStart = (string) ($payload['slot_start'] ?? '');

        if ($customerId === '' || $slotStart === '') {
            jsonResponse(422, ['error' => 'customer_id and slot_start are required']);
            exit;
        }

        $slotTime = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $slotStart);
        if (!$slotTime) {
            jsonResponse(422, ['error' => 'slot_start must be in format Y-m-d H:i:s']);
            exit;
        }

        $holdToken = bin2hex(random_bytes(32));
        $lockTimeout = (int) $config['app']['lock_timeout_seconds'];
        $holdMinutes = (int) $config['app']['hold_minutes'];

        if (!acquireSlotLock($pdo, $slotStart, $lockTimeout)) {
            jsonResponse(409, ['error' => 'Slot is busy, please retry']);
            exit;
        }

        try {
            $pdo->beginTransaction();

            $slotStmt = $pdo->prepare('SELECT capacity FROM delivery_slots WHERE slot_start = :slot_start FOR UPDATE');
            $slotStmt->execute(['slot_start' => $slotStart]);
            $slot = $slotStmt->fetch();
            if (!$slot) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Slot does not exist']);
                exit;
            }

            $usageStmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM slot_holds WHERE slot_start = :slot_start_h
                      AND status = 'HELD' AND expires_at > UTC_TIMESTAMP()) AS active_holds,
                    (SELECT COUNT(*) FROM slot_bookings WHERE slot_start = :slot_start_b) AS booked"
            );
            $usageStmt->execute([
                'slot_start_h' => $slotStart,
                'slot_start_b' => $slotStart,
            ]);
            $usage = $usageStmt->fetch();

            if (((int) $usage['active_holds'] + (int) $usage['booked']) >= (int) $slot['capacity']) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Slot is no longer available']);
                exit;
            }

            $insertStmt = $pdo->prepare(
                "INSERT INTO slot_holds
                    (hold_token, customer_id, slot_start, status, expires_at)
                 VALUES
                    (:hold_token, :customer_id, :slot_start, 'HELD', DATE_ADD(UTC_TIMESTAMP(), INTERVAL :hold_minutes MINUTE))"
            );
            $insertStmt->bindValue(':hold_token', $holdToken, PDO::PARAM_STR);
            $insertStmt->bindValue(':customer_id', $customerId, PDO::PARAM_STR);
            $insertStmt->bindValue(':slot_start', $slotStart, PDO::PARAM_STR);
            $insertStmt->bindValue(':hold_minutes', $holdMinutes, PDO::PARAM_INT);
            $insertStmt->execute();

            $expiresStmt = $pdo->prepare('SELECT expires_at FROM slot_holds WHERE hold_token = :hold_token');
            $expiresStmt->execute(['hold_token' => $holdToken]);
            $expiresAt = $expiresStmt->fetchColumn();

            $pdo->commit();
            jsonResponse(201, [
                'hold_token' => $holdToken,
                'slot_start' => $slotStart,
                'expires_at' => $expiresAt,
            ]);
            exit;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            releaseSlotLock($pdo, $slotStart);
        }
    }

    if ($method === 'POST' && $path === '/api/slots/cancel') {
        $payload = requestJson();
        $holdToken = (string) ($payload['hold_token'] ?? '');

        if ($holdToken === '') {
            jsonResponse(422, ['error' => 'hold_token is required']);
            exit;
        }

        $lookup = $pdo->prepare('SELECT id, slot_start, status, expires_at FROM slot_holds WHERE hold_token = :hold_token');
        $lookup->execute(['hold_token' => $holdToken]);
        $hold = $lookup->fetch();
        if (!$hold) {
            jsonResponse(404, ['error' => 'Hold not found']);
            exit;
        }

        $slotStart = (string) $hold['slot_start'];
        $lockTimeout = (int) $config['app']['lock_timeout_seconds'];

        if (!acquireSlotLock($pdo, $slotStart, $lockTimeout)) {
            jsonResponse(409, ['error' => 'Slot is busy, please retry']);
            exit;
        }

        try {
            $pdo->beginTransaction();

            $lockHold = $pdo->prepare('SELECT id, status, expires_at FROM slot_holds WHERE hold_token = :hold_token FOR UPDATE');
            $lockHold->execute(['hold_token' => $holdToken]);
            $row = $lockHold->fetch();

            if (!$row) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Hold not found']);
                exit;
            }

            if ($row['status'] !== 'HELD' || strtotime((string) $row['expires_at']) <= time()) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Only active HELD slots can be cancelled']);
                exit;
            }

            $cancel = $pdo->prepare("UPDATE slot_holds SET status = 'CANCELLED', cancelled_at = UTC_TIMESTAMP() WHERE id = :id");
            $cancel->execute(['id' => (int) $row['id']]);

            $pdo->commit();
            jsonResponse(200, ['message' => 'Hold cancelled']);
            exit;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            releaseSlotLock($pdo, $slotStart);
        }
    }

    if ($method === 'POST' && $path === '/api/slots/modify') {
        $payload = requestJson();
        $holdToken = (string) ($payload['hold_token'] ?? '');
        $newSlotStart = (string) ($payload['new_slot_start'] ?? '');

        if ($holdToken === '' || $newSlotStart === '') {
            jsonResponse(422, ['error' => 'hold_token and new_slot_start are required']);
            exit;
        }

        $lookup = $pdo->prepare('SELECT id, slot_start, status, expires_at FROM slot_holds WHERE hold_token = :hold_token');
        $lookup->execute(['hold_token' => $holdToken]);
        $hold = $lookup->fetch();
        if (!$hold) {
            jsonResponse(404, ['error' => 'Hold not found']);
            exit;
        }

        $oldSlotStart = (string) $hold['slot_start'];
        if ($oldSlotStart === $newSlotStart) {
            jsonResponse(200, ['message' => 'Hold already on this slot']);
            exit;
        }

        $lockTimeout = (int) $config['app']['lock_timeout_seconds'];
        $lockOrder = [$oldSlotStart, $newSlotStart];
        sort($lockOrder);

        foreach ($lockOrder as $slotLock) {
            if (!acquireSlotLock($pdo, $slotLock, $lockTimeout)) {
                foreach ($lockOrder as $toRelease) {
                    releaseSlotLock($pdo, $toRelease);
                }
                jsonResponse(409, ['error' => 'Slots busy, please retry']);
                exit;
            }
        }

        try {
            $pdo->beginTransaction();

            $holdStmt = $pdo->prepare('SELECT id, status, expires_at FROM slot_holds WHERE hold_token = :hold_token FOR UPDATE');
            $holdStmt->execute(['hold_token' => $holdToken]);
            $activeHold = $holdStmt->fetch();

            if (!$activeHold || $activeHold['status'] !== 'HELD' || strtotime((string) $activeHold['expires_at']) <= time()) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Only active HELD slots can be modified']);
                exit;
            }

            $slotStmt = $pdo->prepare('SELECT capacity FROM delivery_slots WHERE slot_start = :slot_start FOR UPDATE');
            $slotStmt->execute(['slot_start' => $newSlotStart]);
            $target = $slotStmt->fetch();
            if (!$target) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Target slot does not exist']);
                exit;
            }

            $usageStmt = $pdo->prepare(
                "SELECT
                    (SELECT COUNT(*) FROM slot_holds WHERE slot_start = :slot_start_h
                      AND status = 'HELD' AND expires_at > UTC_TIMESTAMP()) AS active_holds,
                    (SELECT COUNT(*) FROM slot_bookings WHERE slot_start = :slot_start_b) AS booked"
            );
            $usageStmt->execute([
                'slot_start_h' => $newSlotStart,
                'slot_start_b' => $newSlotStart,
            ]);
            $usage = $usageStmt->fetch();

            if (((int) $usage['active_holds'] + (int) $usage['booked']) >= (int) $target['capacity']) {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Target slot is no longer available']);
                exit;
            }

            $update = $pdo->prepare('UPDATE slot_holds SET slot_start = :new_slot_start WHERE hold_token = :hold_token');
            $update->execute([
                'new_slot_start' => $newSlotStart,
                'hold_token' => $holdToken,
            ]);

            $pdo->commit();
            jsonResponse(200, ['message' => 'Hold moved to new slot', 'new_slot_start' => $newSlotStart]);
            exit;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            foreach ($lockOrder as $toRelease) {
                releaseSlotLock($pdo, $toRelease);
            }
        }
    }

    if ($method === 'POST' && $path === '/api/slots/checkout') {
        $payload = requestJson();
        $holdToken = (string) ($payload['hold_token'] ?? '');
        $orderReference = (string) ($payload['order_reference'] ?? '');

        if ($holdToken === '' || $orderReference === '') {
            jsonResponse(422, ['error' => 'hold_token and order_reference are required']);
            exit;
        }

        $lookup = $pdo->prepare('SELECT slot_start FROM slot_holds WHERE hold_token = :hold_token');
        $lookup->execute(['hold_token' => $holdToken]);
        $slotStart = $lookup->fetchColumn();

        if ($slotStart === false) {
            jsonResponse(404, ['error' => 'Hold not found']);
            exit;
        }

        $slotStart = (string) $slotStart;
        $lockTimeout = (int) $config['app']['lock_timeout_seconds'];

        if (!acquireSlotLock($pdo, $slotStart, $lockTimeout)) {
            jsonResponse(409, ['error' => 'Slot is busy, please retry']);
            exit;
        }

        try {
            $pdo->beginTransaction();

            $holdStmt = $pdo->prepare(
                "SELECT id, slot_start, status, expires_at
                 FROM slot_holds
                 WHERE hold_token = :hold_token
                 FOR UPDATE"
            );
            $holdStmt->execute(['hold_token' => $holdToken]);
            $hold = $holdStmt->fetch();

            if (!$hold || $hold['status'] !== 'HELD') {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Hold not in HELD state']);
                exit;
            }

            if (strtotime((string) $hold['expires_at']) <= time()) {
                $expireStmt = $pdo->prepare("UPDATE slot_holds SET status = 'EXPIRED' WHERE id = :id");
                $expireStmt->execute(['id' => (int) $hold['id']]);
                $pdo->commit();
                jsonResponse(409, ['error' => 'Hold has expired']);
                exit;
            }

            // Placeholder for downstream checkout/payment logic integration.
            $checkoutPayload = json_encode([
                'payment_token' => $payload['payment_token'] ?? null,
                'billing_postcode' => $payload['billing_postcode'] ?? null,
                'note' => 'Placeholder payload awaiting payment/order orchestration integration',
            ], JSON_THROW_ON_ERROR);

            $insertBookingStmt = $pdo->prepare(
                'INSERT INTO slot_bookings (hold_id, slot_start, order_reference, payment_status, checkout_payload)
                 VALUES (:hold_id, :slot_start, :order_reference, :payment_status, :checkout_payload)'
            );
            $insertBookingStmt->execute([
                'hold_id' => (int) $hold['id'],
                'slot_start' => (string) $hold['slot_start'],
                'order_reference' => $orderReference,
                'payment_status' => 'PENDING',
                'checkout_payload' => $checkoutPayload,
            ]);

            $updateHoldStmt = $pdo->prepare("UPDATE slot_holds SET status = 'CHECKED_OUT', checked_out_at = UTC_TIMESTAMP() WHERE id = :id");
            $updateHoldStmt->execute(['id' => (int) $hold['id']]);

            $pdo->commit();
            jsonResponse(201, [
                'message' => 'Checkout accepted (placeholder). Slot reserved for order processing.',
                'slot_start' => (string) $hold['slot_start'],
                'order_reference' => $orderReference,
                'payment_status' => 'PENDING',
            ]);
            exit;
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ((int) $e->getCode() === 23000) {
                jsonResponse(409, ['error' => 'Order reference or hold already booked']);
                exit;
            }

            throw $e;
        } finally {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            releaseSlotLock($pdo, $slotStart);
        }
    }

    jsonResponse(404, ['error' => 'Route not found']);
} catch (Throwable $e) {
    jsonResponse(500, [
        'error' => 'Internal Server Error',
        'details' => $e->getMessage(),
    ]);
}
