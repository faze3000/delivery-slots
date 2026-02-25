<?php

declare(strict_types=1);

require __DIR__ . '/../src/db.php';

$config = appConfig();
$pdo = pdo();
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/health') {
    jsonResponse(200, ['status' => 'ok']);
    exit;
}

if (!str_starts_with($path, '/api/')) {
    jsonResponse(404, ['error' => 'Not found']);
    exit;
}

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
                (ds.capacity - COALESCE(h.active_holds, 0) - COALESCE(b.booked, 0)) AS available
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
        $lockTaken = acquireSlotLock($pdo, $slotStart, $lockTimeout);

        if (!$lockTaken) {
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

            $capacity = (int) $slot['capacity'];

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

            $activeHolds = (int) $usage['active_holds'];
            $booked = (int) $usage['booked'];

            if (($activeHolds + $booked) >= $capacity) {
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
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            throw $e;
        } finally {
            releaseSlotLock($pdo, $slotStart);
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

        $lockTimeout = (int) $config['app']['lock_timeout_seconds'];

        $slotLookupStmt = $pdo->prepare('SELECT slot_start FROM slot_holds WHERE hold_token = :hold_token');
        $slotLookupStmt->execute(['hold_token' => $holdToken]);
        $slotStart = $slotLookupStmt->fetchColumn();

        if ($slotStart === false) {
            jsonResponse(404, ['error' => 'Hold not found']);
            exit;
        }

        $slotStart = (string) $slotStart;
        $lockTaken = acquireSlotLock($pdo, $slotStart, $lockTimeout);

        if (!$lockTaken) {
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

            if (!$hold) {
                $pdo->rollBack();
                jsonResponse(404, ['error' => 'Hold not found']);
                exit;
            }

            if ($hold['status'] !== 'HELD') {
                $pdo->rollBack();
                jsonResponse(409, ['error' => 'Hold is not in HELD state']);
                exit;
            }

            $isActiveStmt = $pdo->prepare(
                "SELECT 1
                 FROM slot_holds
                 WHERE id = :id
                   AND status = 'HELD'
                   AND expires_at > UTC_TIMESTAMP()"
            );
            $isActiveStmt->execute(['id' => (int) $hold['id']]);

            if ($isActiveStmt->fetchColumn() === false) {
                $expireStmt = $pdo->prepare("UPDATE slot_holds SET status = 'EXPIRED' WHERE id = :id");
                $expireStmt->execute(['id' => (int) $hold['id']]);
                $pdo->commit();

                jsonResponse(409, ['error' => 'Hold has expired']);
                exit;
            }

            $insertBookingStmt = $pdo->prepare(
                'INSERT INTO slot_bookings (hold_id, slot_start, order_reference) VALUES (:hold_id, :slot_start, :order_reference)'
            );
            $insertBookingStmt->execute([
                'hold_id' => (int) $hold['id'],
                'slot_start' => (string) $hold['slot_start'],
                'order_reference' => $orderReference,
            ]);

            $updateHoldStmt = $pdo->prepare("UPDATE slot_holds SET status = 'CHECKED_OUT' WHERE id = :id");
            $updateHoldStmt->execute(['id' => (int) $hold['id']]);

            $pdo->commit();

            jsonResponse(201, [
                'message' => 'Checkout successful. Slot booked.',
                'slot_start' => (string) $hold['slot_start'],
                'order_reference' => $orderReference,
            ]);
            exit;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if ($e instanceof PDOException && (int) $e->getCode() === 23000) {
                jsonResponse(409, ['error' => 'Order reference or hold already booked']);
                exit;
            }

            throw $e;
        } finally {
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
