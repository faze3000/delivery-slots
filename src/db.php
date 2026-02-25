<?php

declare(strict_types=1);

function pdo(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $config = require __DIR__ . '/config.php';
    $db = $config['db'];

    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $db['host'],
        $db['port'],
        $db['name'],
        $db['charset']
    );

    $pdo = new PDO($dsn, $db['user'], $db['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    return $pdo;
}

function appConfig(): array
{
    static $config = null;

    if (is_array($config)) {
        return $config;
    }

    $config = require __DIR__ . '/config.php';
    date_default_timezone_set($config['app']['timezone']);

    return $config;
}

function jsonResponse(int $status, array $payload): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($payload, JSON_PRETTY_PRINT);
}

function requestJson(): array
{
    $raw = file_get_contents('php://input');

    if ($raw === false || trim($raw) === '') {
        return [];
    }

    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function slotLockName(string $slotStart): string
{
    $ts = date('YmdH', strtotime($slotStart));
    return 'slot_' . $ts;
}

function acquireSlotLock(PDO $pdo, string $slotStart, int $timeoutSeconds): bool
{
    $stmt = $pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds) AS got_lock');
    $stmt->execute([
        'lock_name' => slotLockName($slotStart),
        'timeout_seconds' => $timeoutSeconds,
    ]);

    $row = $stmt->fetch();
    return isset($row['got_lock']) && (int) $row['got_lock'] === 1;
}

function releaseSlotLock(PDO $pdo, string $slotStart): void
{
    $stmt = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
    $stmt->execute(['lock_name' => slotLockName($slotStart)]);
}
