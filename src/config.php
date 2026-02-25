<?php

declare(strict_types=1);

return [
    'db' => [
        'host' => getenv('DB_HOST') ?: '127.0.0.1',
        'port' => (int) (getenv('DB_PORT') ?: 3306),
        'name' => getenv('DB_NAME') ?: 'delivery_slots',
        'user' => getenv('DB_USER') ?: 'root',
        'pass' => getenv('DB_PASS') ?: '',
        'charset' => 'utf8mb4',
    ],
    'app' => [
        'timezone' => getenv('APP_TZ') ?: 'UTC',
        'slot_capacity' => 5,
        'hold_minutes' => 60,
        'start_hour' => 7,
        'end_hour' => 21,
        'horizon_days' => 28,
        'lock_timeout_seconds' => 5,
    ],
];
