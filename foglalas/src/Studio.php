<?php
declare(strict_types=1);

require_once __DIR__ . '/RuleViolation.php';

/**
 * Órarend, foglalás, bérlet.
 *
 * Zárolási sorrend mindenhol: óra -> foglalás -> bérlet. Tranzakción belül minden
 * olvasás FOR UPDATE, hogy a friss állapotot lássa, ne egy korábbi pillanatképet.
 */
final class Studio
{
    private DateTimeZone $tz;

    /** @param ?Closure():DateTimeImmutable $clock teszteléshez */
    public function __construct(
        private PDO $db,
        private int $cancelHours = 24,
        private int $maxSeats = 3,
        private ?Closure $clock = null,
    ) {
        $this->tz = new DateTimeZone('Europe/Budapest');
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    /** A heti szabályokból létrehozza a következő hetek óráit. Többször is futtatható. */
    public function generateSessions(int $weeks): int
    {
        $rules = $this->run('SELECT * FROM schedule_rules WHERE active = 1')->fetchAll();
        $now = $this->now();
        $created = 0;
        for ($i = 0; $i < $weeks * 7; $i++) {
            $day = $now->modify("+$i days");
            foreach ($rules as $r) {
                $start = $day->format('Y-m-d') . ' ' . $r['start_time'];
                if ((int) $day->format('N') !== (int) $r['weekday'] || $start <= $this->sql($now)) {
                    continue;
                }
                $created += $this->run(
                    'INSERT INTO class_sessions (location_id, starts_at, duration_min, capacity, price_huf)
                     VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE id = id',
                    [$r['location_id'], $start, $r['duration_min'], $r['capacity'], $r['price_huf']]
                )->rowCount();
            }
        }
        return $created;
    }

    /** Közelgő órák a szabad helyek számával. */
    public function timetable(): array
    {
        return $this->run(
            "SELECT s.id, l.name AS location, l.address, s.starts_at, s.duration_min, s.price_huf, s.capacity,
                    GREATEST(0, CAST(s.capacity AS SIGNED) - COALESCE(SUM(b.seats), 0)) AS free_seats
             FROM class_sessions s
             JOIN locations l ON l.id = s.location_id
             LEFT JOIN bookings b ON b.session_id = s.id AND b.status = 'confirmed'
             WHERE s.status = 'open' AND s.starts_at > ?
             GROUP BY s.id, l.name, l.address, s.starts_at, s.duration_min, s.price_huf, s.capacity
             ORDER BY s.starts_at",
            [$this->sql($this->now())]
        )->fetchAll();
    }

    /**
     * Foglalás. $requestKey: az űrlap megnyitásakor generált egyedi azonosító.
     * $passToken megadásakor bérletből von le, különben helyszíni fizetés.
     */
    public function book(
        int $sessionId, string $requestKey, string $name, string $email, int $seats,
        ?string $phone = null, ?string $passToken = null, ?string $note = null,
    ): array {
        [$name, $email] = $this->contact($name, $email);
        if ($seats < 1 || $seats > $this->maxSeats) {
            throw new RuleViolation('bad_seats');
        }
        if (!preg_match('/^[A-Za-z0-9-]{16,36}$/', $requestKey)) {
            throw new RuleViolation('bad_request_key');
        }
        return $this->tx(function () use ($sessionId, $requestKey, $name, $email, $seats, $phone, $passToken, $note) {
            // Ez a zár állítja sorba az ugyanarra az órára érkező foglalásokat.
            $session = $this->one('SELECT * FROM class_sessions WHERE id = ? FOR UPDATE', [$sessionId]);
            if (!$session) {
                throw new RuleViolation('no_session');
            }
            $existing = $this->one('SELECT * FROM bookings WHERE request_key = ? FOR UPDATE', [$requestKey]);
            if ($existing) {
                if ((int) $existing['session_id'] !== $sessionId) {
                    throw new RuleViolation('bad_request_key');
                }
                return $existing;
            }
            $now = $this->sql($this->now());
            if ($session['status'] !== 'open' || $session['starts_at'] <= $now) {
                throw new RuleViolation('closed');
            }
            $taken = (int) $this->run(
                "SELECT COALESCE(SUM(seats), 0) FROM bookings
                 WHERE session_id = ? AND status = 'confirmed' FOR UPDATE",
                [$sessionId]
            )->fetchColumn();
            if ($taken + $seats > (int) $session['capacity']) {
                throw new RuleViolation('full');
            }

            $passId = null;
            if ($passToken !== null) {
                $pass = $this->one('SELECT * FROM passes WHERE token = ? FOR UPDATE', [$passToken]);
                if (!$pass || $pass['status'] !== 'active') {
                    throw new RuleViolation('pass_invalid');
                }
                if ($pass['valid_until'] !== null && $pass['valid_until'] < substr($session['starts_at'], 0, 10)) {
                    throw new RuleViolation('pass_expired');
                }
                if ($this->balance((int) $pass['id']) < $seats) {
                    throw new RuleViolation('pass_empty');
                }
                $passId = (int) $pass['id'];
            }

            $this->run(
                'INSERT INTO bookings (session_id, customer_id, name, phone, seats, method, pass_id, price_huf,
                                       payment_status, request_key, cancel_token, note, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $sessionId, $this->customer($name, $email, $phone), $name, $phone, $seats,
                    $passId ? 'pass' : 'cash', $passId, $passId ? 0 : $seats * (int) $session['price_huf'],
                    $passId ? 'paid' : 'unpaid', $requestKey, bin2hex(random_bytes(16)), $note, $now,
                ]
            );
            $id = (int) $this->db->lastInsertId();
            if ($passId) {
                $this->ledger($passId, $id, -$seats, 'booking');
            }
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$id]);
        });
    }

    /**
     * Lemondás. Határidőn belül visszajár az alkalom (vagy a pénz: refund_due);
     * később a hely felszabadul, de az alkalom felhasználtnak számít.
     */
    public function cancel(string $cancelToken): array
    {
        return $this->tx(function () use ($cancelToken) {
            $session = $this->one(
                'SELECT * FROM class_sessions WHERE id = (SELECT session_id FROM bookings WHERE cancel_token = ?) FOR UPDATE',
                [$cancelToken]
            );
            if (!$session) {
                throw new RuleViolation('no_booking');
            }
            $b = $this->one('SELECT * FROM bookings WHERE cancel_token = ? FOR UPDATE', [$cancelToken]);
            if ($b['status'] === 'cancelled') {
                return $b;
            }
            $now = $this->now();
            if ($session['starts_at'] <= $this->sql($now)) {
                throw new RuleViolation('closed');
            }
            $deadline = (new DateTimeImmutable($session['starts_at'], $this->tz))->modify("-{$this->cancelHours} hours");
            $payment = $b['payment_status'];
            if ($now <= $deadline) {
                if ($b['pass_id'] !== null) {
                    $this->one('SELECT id FROM passes WHERE id = ? FOR UPDATE', [$b['pass_id']]);
                    $this->ledger((int) $b['pass_id'], (int) $b['id'], (int) $b['seats'], 'cancel_refund');
                } elseif ($payment === 'paid') {
                    $payment = 'refund_due';
                }
            }
            $this->run(
                "UPDATE bookings SET status = 'cancelled', cancelled_at = ?, payment_status = ? WHERE id = ?",
                [$this->sql($now), $payment, $b['id']]
            );
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$b['id']]);
        });
    }

    /** Bérletigény. Csak markPassPaid után lesz használható. */
    public function orderPass(int $passTypeId, string $name, string $email, ?string $phone = null): array
    {
        [$name, $email] = $this->contact($name, $email);
        return $this->tx(function () use ($passTypeId, $name, $email, $phone) {
            $type = $this->one('SELECT * FROM pass_types WHERE id = ? AND active = 1 FOR UPDATE', [$passTypeId]);
            if (!$type) {
                throw new RuleViolation('no_pass_type');
            }
            $this->run(
                'INSERT INTO passes (customer_id, pass_type_id, token, credits, price_huf, validity_days, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->customer($name, $email, $phone), $passTypeId, bin2hex(random_bytes(16)),
                    $type['credits'], $type['price_huf'], $type['validity_days'], $this->sql($this->now()),
                ]
            );
            return $this->one('SELECT * FROM passes WHERE id = ? FOR UPDATE', [(int) $this->db->lastInsertId()]);
        });
    }

    /**
     * "Fizetettnek jelölés" bérletre. Most az oktató hívja (manual), később a sikeres
     * online fizetés. Ismételt hívás nem ír jóvá még egyszer.
     */
    public function markPassPaid(int $passId, string $source = 'manual', ?string $providerRef = null): array
    {
        return $this->tx(function () use ($passId, $source, $providerRef) {
            $p = $this->one('SELECT * FROM passes WHERE id = ? FOR UPDATE', [$passId]);
            if (!$p) {
                throw new RuleViolation('no_pass');
            }
            if ($p['status'] === 'pending') {
                $now = $this->now();
                $until = $p['validity_days'] === null ? null : $now->modify("+{$p['validity_days']} days")->format('Y-m-d');
                $this->run("UPDATE passes SET status = 'active', valid_until = ? WHERE id = ?", [$until, $passId]);
                $this->ledger($passId, null, (int) $p['credits'], 'purchase');
                $this->payment(null, $passId, (int) $p['price_huf'], $source, $providerRef);
            }
            return $this->passInfo($p['token']);
        });
    }

    /** "Fizetettnek jelölés" egy órára. Lemondott foglalásnál visszatérítendőként rögzíti. */
    public function markBookingPaid(int $bookingId, string $source = 'manual', ?string $providerRef = null): array
    {
        return $this->tx(function () use ($bookingId, $source, $providerRef) {
            $b = $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            if (!$b) {
                throw new RuleViolation('no_booking');
            }
            if ($b['payment_status'] === 'unpaid') {
                $this->run(
                    'UPDATE bookings SET payment_status = ? WHERE id = ?',
                    [$b['status'] === 'cancelled' ? 'refund_due' : 'paid', $bookingId]
                );
                $this->payment($bookingId, null, (int) $b['price_huf'], $source, $providerRef);
            }
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
        });
    }

    /** Név, egyenleg, érvényesség a titkos kód alapján (később a QR-olvasó is ezt hívja). */
    public function passInfo(string $token): array
    {
        $p = $this->one(
            'SELECT p.id, p.token, p.status, p.valid_until, p.credits, c.name, c.email,
                    (SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = p.id) AS balance
             FROM passes p JOIN customers c ON c.id = p.customer_id WHERE p.token = ?',
            [$token]
        );
        if (!$p) {
            throw new RuleViolation('pass_invalid');
        }
        return $p;
    }

    /** Az oktatói lista: az elmúlt két hét és a jövő foglalásai. */
    public function bookingList(): array
    {
        return $this->run(
            "SELECT b.id, b.name, b.phone, c.email, b.seats, b.method, b.price_huf, b.payment_status, b.status, b.note,
                    s.starts_at, l.name AS location
             FROM bookings b
             JOIN class_sessions s ON s.id = b.session_id
             JOIN locations l ON l.id = s.location_id
             JOIN customers c ON c.id = b.customer_id
             WHERE s.starts_at > ? AND (b.status = 'confirmed' OR b.payment_status = 'refund_due')
             ORDER BY s.starts_at, l.name, b.name",
            [$this->sql($this->now()->modify('-14 days'))]
        )->fetchAll();
    }

    public function passList(): array
    {
        return $this->run(
            'SELECT p.id, p.token, p.status, p.valid_until, p.credits, p.price_huf, t.name AS type, c.name, c.email,
                    (SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = p.id) AS balance
             FROM passes p
             JOIN customers c ON c.id = p.customer_id
             JOIN pass_types t ON t.id = p.pass_type_id
             ORDER BY p.id DESC'
        )->fetchAll();
    }

    public function passTypes(): array
    {
        return $this->run('SELECT * FROM pass_types WHERE active = 1 ORDER BY credits')->fetchAll();
    }

    private function balance(int $passId): int
    {
        return (int) $this->run(
            'SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = ? FOR UPDATE', [$passId]
        )->fetchColumn();
    }

    private function ledger(int $passId, ?int $bookingId, int $delta, string $reason): void
    {
        $this->run(
            'INSERT INTO pass_ledger (pass_id, booking_id, delta, reason, created_at) VALUES (?, ?, ?, ?, ?)',
            [$passId, $bookingId, $delta, $reason, $this->sql($this->now())]
        );
    }

    private function payment(?int $bookingId, ?int $passId, int $amount, string $source, ?string $ref): void
    {
        $this->run(
            'INSERT INTO payments (booking_id, pass_id, amount_huf, source, provider_ref, paid_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$bookingId, $passId, $amount, $source, $ref, $this->sql($this->now())]
        );
    }

    /** Meglévő vendég adatait nem írja felül: az email címet bárki beírhatja az űrlapba. */
    private function customer(string $name, string $email, ?string $phone): int
    {
        $this->run(
            'INSERT INTO customers (email, name, phone, created_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)',
            [$email, $name, $phone, $this->sql($this->now())]
        );
        return (int) $this->db->lastInsertId();
    }

    private function contact(string $name, string $email): array
    {
        $name = trim($name);
        $email = strtolower(trim($email));
        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuleViolation('bad_contact');
        }
        return [$name, $email];
    }

    /** Tranzakció; holtpont, zárvárakozás vagy elavult olvasás esetén újrapróbálja. */
    private function tx(Closure $work): array
    {
        for ($try = 1; ; $try++) {
            $this->db->beginTransaction();
            try {
                $result = $work();
                $this->db->commit();
                return $result;
            } catch (Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                $code = $e instanceof PDOException ? ($e->errorInfo[1] ?? 0) : 0;
                if ($try >= 5 || !in_array($code, [1213, 1205, 1020], true)) {
                    throw $e;
                }
                usleep(random_int(10_000, 50_000) * $try);
            }
        }
    }

    private function run(string $sql, array $params = []): PDOStatement
    {
        $st = $this->db->prepare($sql);
        $st->execute($params);
        return $st;
    }

    private function one(string $sql, array $params): ?array
    {
        return $this->run($sql, $params)->fetch() ?: null;
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock ? ($this->clock)()->setTimezone($this->tz) : new DateTimeImmutable('now', $this->tz);
    }

    private function sql(DateTimeImmutable $t): string
    {
        return $t->format('Y-m-d H:i:s');
    }
}
