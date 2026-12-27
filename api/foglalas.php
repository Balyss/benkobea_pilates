<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(function () {
    // A JSON típus kötelező: így idegen oldal egyszerű űrlapja nem tud ide küldeni.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        throw new RuleViolation('bad_request');
    }
    $in = json_decode((string) file_get_contents('php://input', length: 10_000), true);
    if (!is_array($in)) {
        throw new RuleViolation('bad_request');
    }
    $text = fn (string $k, int $max) => is_string($in[$k] ?? null) && trim($in[$k]) !== ''
        ? mb_substr(trim($in[$k]), 0, $max) : null;

    // Az űrlapba bárki más címe is beírható: ne lehessen vele tömegesen levelet küldetni.
    if (studio()->recentBookings($text('email', 190) ?? '') >= 20) {
        throw new RuleViolation('too_many');
    }

    $b = studio()->book(
        (int) ($in['sessionId'] ?? 0),
        $text('requestKey', 36) ?? '',
        $text('name', 120) ?? '',
        $text('email', 190) ?? '',
        (int) ($in['participants'] ?? 0),
        $text('phone', 40),
        $text('passToken', 32),
        $text('note', 500),
    );
    return ['id' => (int) $b['id'], 'method' => $b['method'], 'email' => mailConfig() !== null];
});
sendQueuedMail();
