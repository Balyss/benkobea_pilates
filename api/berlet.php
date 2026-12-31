<?php
// GET: az árulható bérletek. POST: bérlet megrendelése; fizetés után lesz használható.
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(function () {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        return array_map(fn (array $t) => [
            'id' => (int) $t['id'], 'name' => $t['name'], 'credits' => (int) $t['credits'], 'priceHuf' => (int) $t['price_huf'],
        ], array_values(array_filter(studio()->passTypes(), fn (array $t) => (bool) $t['active'])));
    }
    $in = jsonInput();
    // A 14 napos elállási idő alatti használat kérése (45/2014. Korm. rendelet 13. §); a visszaigazoló levél is erre hivatkozik.
    if (($in['consent'] ?? false) !== true) {
        throw new RuleViolation('no_consent');
    }
    if (studio()->recentBookings(inputText($in, 'email', 190) ?? '') >= 20) {
        throw new RuleViolation('too_many');
    }
    $method = ($in['payment'] ?? '') === 'card' ? 'card' : 'cash';
    $payments = $method === 'card' ? payments() : null;
    $p = studio()->orderPass(
        (int) ($in['typeId'] ?? 0),
        inputText($in, 'name', 120) ?? '',
        inputText($in, 'email', 190) ?? '',
        inputText($in, 'phone', 40),
        $method,
        true,
    );
    if ($payments) {
        return ['payUrl' => $payments->start(studio()->checkout((int) $p['id'], 'pass_id'))];
    }
    return ['ok' => true, 'email' => mailConfig() !== null];
});
sendQueuedMail();
