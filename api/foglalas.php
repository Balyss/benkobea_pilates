<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(function () {
    $in = jsonInput();
    // Az űrlapba bárki más címe is beírható: ne lehessen vele tömegesen levelet küldetni.
    if (studio()->recentBookings(inputText($in, 'email', 190) ?? '') >= 20) {
        throw new RuleViolation('too_many');
    }

    $b = studio()->book(
        (int) ($in['sessionId'] ?? 0),
        inputText($in, 'requestKey', 36) ?? '',
        inputText($in, 'name', 120) ?? '',
        inputText($in, 'email', 190) ?? '',
        1, // egy foglalás egy főre szól
        inputText($in, 'phone', 40),
        inputText($in, 'passToken', 32),
        inputText($in, 'note', 500),
        ($in['payment'] ?? '') === 'card' ? 'card' : 'cash',
        true,
    );
    return ['id' => (int) $b['id'], 'method' => $b['method'], 'email' => mailConfig() !== null];
});
sendQueuedMail();
