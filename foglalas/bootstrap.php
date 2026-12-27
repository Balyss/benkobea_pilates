<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Studio.php';

function config(): array
{
    static $config;
    return $config ??= require __DIR__ . '/config.php';
}

function studio(): Studio
{
    $c = config();
    return new Studio(new PDO($c['dsn'], $c['user'], $c['password']), $c['cancel_hours'], $c['max_seats']);
}

/** JSON végpont: a várható hibákból kód lesz, a váratlanokból csak naplóbejegyzés. */
function jsonEndpoint(callable $handler): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = $handler();
    } catch (RuleViolation $e) {
        http_response_code(422);
        $out = ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        $out = ['error' => 'server'];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
}
