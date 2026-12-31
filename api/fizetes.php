<?php
// GET: választható-e az online fizetés. POST: a Stripe értesítése (webhook), hogy egy fizetés állapota változott.
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

jsonEndpoint(function () {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        return ['online' => paymentMode() !== null, 'test' => paymentMode() === 'test'];
    }
    // Az értesítésből csak az azonosítót vesszük ki, az állapotot magától a Stripe-tól kérdezzük meg.
    // Így hamis értesítéssel nem lehet fizetettnek jelölni semmit, és aláírást sem kell ellenőrizni.
    $in = json_decode((string) file_get_contents('php://input', length: 500_000), true);
    $id = $in['data']['object']['id'] ?? null;
    if (paymentMode() && is_string($id) && str_starts_with($id, 'cs_')) {
        try {
            payments()->settle(studio()->checkout($id, 'provider_ref'));
        } catch (RuleViolation) {
            // Nem a weboldalon indított fizetés.
        }
    }
    return ['ok' => true]; // más hibánál 500 megy vissza, és a Stripe később újra szól
});
sendQueuedMail();
