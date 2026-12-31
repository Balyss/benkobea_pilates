<?php
// Cronból: php foglalas/bin/generate-sessions.php [hetek száma, alapból 8]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../bootstrap.php';
echo studio()->generateSessions((int) ($argv[1] ?? 8)), " új óra\n";
