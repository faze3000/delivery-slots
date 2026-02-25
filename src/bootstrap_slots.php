<?php

declare(strict_types=1);

require __DIR__ . '/db.php';

$config = appConfig();
$pdo = pdo();

$capacity = (int) $config['app']['slot_capacity'];
$startHour = (int) $config['app']['start_hour'];
$endHour = (int) $config['app']['end_hour'];
$horizonDays = (int) $config['app']['horizon_days'];

$today = new DateTimeImmutable('today');
$inserted = 0;

$insertStmt = $pdo->prepare(
    'INSERT IGNORE INTO delivery_slots (slot_start, slot_end, capacity)
     VALUES (:slot_start, :slot_end, :capacity)'
);

for ($dayOffset = 0; $dayOffset < $horizonDays; $dayOffset++) {
    $date = $today->modify(sprintf('+%d day', $dayOffset));

    for ($hour = $startHour; $hour < $endHour; $hour++) {
        $slotStart = $date->setTime($hour, 0, 0);
        $slotEnd = $slotStart->modify('+1 hour');

        $insertStmt->execute([
            'slot_start' => $slotStart->format('Y-m-d H:i:s'),
            'slot_end' => $slotEnd->format('Y-m-d H:i:s'),
            'capacity' => $capacity,
        ]);

        $inserted += $insertStmt->rowCount();
    }
}

echo sprintf("Bootstrap complete. New slots inserted: %d\n", $inserted);
