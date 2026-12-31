<?php
// Egy versenyző foglalás külön folyamatban: worker.php <óra> <start-időbélyeg> [bérletkód]
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/Studio.php';
$s = new Studio(new PDO(getenv('TEST_DSN'), getenv('TEST_USER') ?: null, getenv('TEST_PASSWORD') ?: null));
$key = bin2hex(random_bytes(16));
usleep((int) max(0, ((float) $argv[2] - microtime(true)) * 1e6));
try {
    $s->book((int) $argv[1], $key, 'Teszt', "t$key@example.com", 1, null, $argv[3] ?? null);
    echo 'ok';
} catch (RuleViolation $e) {
    echo $e->getMessage();
}
