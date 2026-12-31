<?php
declare(strict_types=1);

require_once __DIR__ . '/Stripe.php';

/**
 * Online fizetés a Stripe fizetési oldalán (Checkout).
 *
 * Azt, hogy a vendég fizetett-e, mindig a Stripe-tól kérdezzük meg. A visszatérő oldal,
 * a webhook és az időzített ellenőrzés csak annyit mond, hogy érdemes megkérdezni.
 *
 * Másik szolgáltatóhoz ezt az osztályt kell kicserélni; a Studio szolgáltatófüggetlen.
 */
final class Payments
{
    /** @param Closure(string, string, array=, ?string=): array|Stripe $api */
    public function __construct(private Studio $studio, private Closure|Stripe $api, private string $baseUrl = '', private bool $live = false) {}

    /** Megnyitja a fizetést, és visszaadja a Stripe fizetési oldalának címét. */
    public function start(array $checkout): string
    {
        if ($checkout['status'] !== 'open') {
            throw new RuleViolation('pay_closed');
        }
        if ($checkout['url'] !== null) {
            return $checkout['url'];
        }
        try {
            $s = $this->open($checkout);
        } catch (StripeError $e) {
            error_log('Stripe: ' . $e->getMessage());
            // A vendég nem kapta meg a fizetési oldal címét, így fizetni sem tud: a hely felszabadítható.
            $this->studio->checkoutClosed((int) $checkout['id']);
            throw new RuleViolation('pay_failed');
        }
        $this->studio->checkoutOpened((int) $checkout['id'], $s['id'], $s['url']);
        return $s['url'];
    }

    /** A Stripe Checkout Session létrehozása. */
    private function open(array $checkout): array
    {
        $back = "{$this->baseUrl}/fizetes/?k={$checkout['token']}";
        return ($this->api)('POST', 'checkout/sessions', [
            'mode' => 'payment',
            'locale' => 'hu',
            'allowed_payment_method_types' => ['card'], // a payment_method_types 2026-09-30-tól megszűnt
            'adaptive_pricing' => ['enabled' => 'false'], // mindenki forintban fizet
            'customer_email' => $checkout['email'],
            'expires_at' => $checkout['expires_ts'],
            'success_url' => $back,
            'cancel_url' => $back,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => 'huf',
                    'unit_amount' => $checkout['amount_huf'] * 100, // a Stripe a forintot is két tizedessel várja
                    'product_data' => ['name' => $checkout['title']],
                ],
            ]],
        ], $checkout['token']);
    }

    /** Próba módban megnyit, majd le is zár egy fizetést. Az adatbázishoz nem nyúl. Hiba esetén StripeError. */
    public function selfTest(): void
    {
        $s = $this->open(['token' => bin2hex(random_bytes(16)), 'email' => 'proba@example.com',
            'expires_ts' => time() + 35 * 60, 'amount_huf' => 2500, 'title' => 'Kapcsolat ellenőrzése']);
        ($this->api)('GET', "checkout/sessions/{$s['id']}");
        ($this->api)('POST', "checkout/sessions/{$s['id']}/expire");
    }

    private function prefix(): string { return $this->live ? 'cs_live_' : 'cs_test_'; }

    /** A befizetés forrása az adatbázisban. */
    private function source(): string { return $this->live ? 'stripe' : 'stripe-proba'; }

    /** Megkérdezi a Stripe-ot, és rögzíti az eredményt. Többször is hívható. */
    public function settle(array $checkout): void
    {
        $id = (int) $checkout['id'];
        if ($checkout['status'] !== 'open') {
            return;
        }
        if ($checkout['provider_ref'] === null) {
            if ($checkout['expired']) {
                $this->studio->checkoutClosed($id);
            }
            return;
        }
        if (!str_starts_with($checkout['provider_ref'], $this->prefix())) {
            return; // a másik (élő vagy próba) oldal fizetése, azt csak annak a kulcsával lehet lekérdezni
        }
        $path = 'checkout/sessions/' . $checkout['provider_ref'];
        try {
            $s = ($this->api)('GET', $path);
            if ($s['status'] === 'open' && $checkout['expired']) {
                $s = ($this->api)('POST', "$path/expire");
            }
        } catch (StripeError $e) {
            // Egy másik, már lecserélt Stripe-fiók fizetése: itt soha nem lesz meg.
            if ($e->httpStatus === 404 && $checkout['expires_ts'] < time() - 86400) {
                $this->studio->checkoutClosed($id);
                return;
            }
            throw $e;
        }
        if ($s['payment_status'] === 'paid') {
            $this->studio->checkoutPaid($id, $this->source(), $s['payment_intent']);
        } elseif ($s['status'] === 'expired') {
            $this->studio->checkoutClosed($id);
        }
    }

    /** A vendég mégsem fizet. Ha közben mégis fizetett, azt rögzíti. */
    public function abandon(string $token): void
    {
        $this->settle($this->studio->checkout($token));
        $c = $this->studio->checkout($token);
        if ($c['status'] === 'open' && $c['provider_ref'] !== null) {
            $s = ($this->api)('POST', "checkout/sessions/{$c['provider_ref']}/expire");
            if ($s['status'] === 'expired') {
                $this->studio->checkoutClosed((int) $c['id']);
            }
        }
    }

    /** A függő fizetések ellenőrzése, pl. ha a vendég fizetés után becsukta az ablakot. */
    public function sweep(): void
    {
        foreach ($this->studio->dueCheckouts($this->prefix()) as $token) {
            try {
                $this->settle($this->studio->checkout($token));
            } catch (StripeError $e) {
                error_log('Stripe: ' . $e->getMessage());
            }
        }
    }

    /** A visszajáró pénz visszaküldése a kártyára. */
    public function refund(int $bookingId): void
    {
        $p = $this->studio->refundable($bookingId);
        if ($p['source'] !== 'manual') {
            if ($p['source'] !== $this->source()) {
                throw new RuleViolation('other_mode');
            }
            try {
                ($this->api)('POST', 'refunds', ['payment_intent' => $p['provider_ref']], "visszaterites-{$p['provider_ref']}");
            } catch (StripeError $e) {
                if ($e->stripeCode !== 'charge_already_refunded') {
                    throw $e;
                }
            }
        }
        $this->studio->markRefunded($bookingId);
    }
}
