<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(fn () => array_map(fn (array $s) => [
    'id'          => (int) $s['id'],
    'location'    => $s['location'],
    'date'        => substr($s['starts_at'], 0, 10),
    'startTime'   => substr($s['starts_at'], 11, 5),
    'durationMin' => (int) $s['duration_min'],
    'priceHuf'    => (int) $s['price_huf'],
    'freeSpots'   => (int) $s['free_seats'],
    'cancelled'   => $s['status'] === 'cancelled',
], studio()->timetable()));
sendQueuedMail(); // a függő online fizetések ellenőrzése is itt fut
purgeOldData(); // az órarendet naponta megnyitja valaki, így külön időzítés nem kell
