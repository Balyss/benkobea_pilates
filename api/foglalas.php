<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(function () {
    $in = jsonInput();
    // Az űrlapba bárki más címe is beírható: ne lehessen vele tömegesen levelet küldetni.
    if (studio()->recentBookings(inputText($in, 'email', 190) ?? '') >= 20) {
        throw new RuleViolation('too_many');
    }

    $method = ($in['payment'] ?? '') === 'card' ? 'card' : 'cash';
    $payments = $method === 'card' ? payments() : null;
    $b = studio()->book(
        (int) ($in['sessionId'] ?? 0),
        inputText($in, 'requestKey', 36) ?? '',
        inputText($in, 'name', 120) ?? '',
        inputText($in, 'email', 190) ?? '',
        1, // egy foglalás egy főre szól
        inputText($in, 'phone', 40),
        inputText($in, 'passToken', 32),
        inputText($in, 'note', 500),
        $method,
        true,
    );
    if ($payments && $b['method'] === 'card') {
        return ['payUrl' => $payments->start(studio()->checkout((int) $b['id'], 'booking_id'))];
    }
    return ['id' => (int) $b['id'], 'method' => $b['method'], 'email' => mailConfig() !== null];
});
sendQueuedMail();
