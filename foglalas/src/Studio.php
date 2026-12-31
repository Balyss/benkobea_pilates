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
    /** Eddig fogjuk a helyet, amíg a vendég online fizet. A Stripe legalább 30 percet kér. */
    private const HOLD_MINUTES = 35;
    /** Ennél kisebb összeget a Stripe nem fogad el. */
    private const MIN_CARD_HUF = 175;

    /** A vendégek ennyi nappal előre látják az órákat, a mai naptól a két hét múlva ugyanezen napig. */
    private const VISIBLE_DAYS = 14;

    /** Az adatkezelési tájékoztatóban vállalt megőrzési idő. A kettőt együtt kell módosítani. */
    private const KEEP = '-1 year';

    private DateTimeZone $tz;

    /**
     * @param ?Closure():DateTimeImmutable $clock teszteléshez
     * @param ?Closure(string, array): void $notify értesítés egy eseményről (esemény neve, adatok).
     *        A tranzakción belül fut, így visszagörgetett műveletről nem marad levél.
     */
    public function __construct(
        private PDO $db,
        private int $cancelHours = 24,
        private int $maxSeats = 3,
        private ?Closure $clock = null,
        private ?Closure $notify = null,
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

    /** A vendégeknek látszó közelgő órák a szabad helyek számával; az elmaradó is látszik. Az oktatói lista nem ebből készül. */
    public function timetable(): array
    {
        return $this->run(
            "SELECT s.id, l.name AS location, l.address, s.starts_at, s.duration_min, s.price_huf, s.capacity, s.status,
                    GREATEST(0, CAST(s.capacity AS SIGNED) - COALESCE(SUM(b.seats), 0)) AS free_seats
             FROM class_sessions s
             JOIN locations l ON l.id = s.location_id
             LEFT JOIN bookings b ON b.session_id = s.id AND b.status IN ('confirmed', 'pending')
             WHERE s.status <> 'hidden' AND s.starts_at > ? AND s.starts_at < ?
             GROUP BY s.id, l.name, l.address, s.starts_at, s.duration_min, s.price_huf, s.capacity, s.status
             ORDER BY s.starts_at",
            [$this->sql($this->now()), $this->sql($this->now()->modify('midnight +' . (self::VISIBLE_DAYS + 1) . ' days'))]
        )->fetchAll();
    }

    /**
     * Foglalás. $requestKey: az űrlap megnyitásakor generált egyedi azonosító.
     * $passToken megadásakor bérletből von le. Különben $method: hogyan szeretne fizetni a vendég,
     * $byGuest: a vendég foglalt a weboldalon, ezért az oldal gazdája is értesítőt kap.
     * cash = a helyszínen, card = online. Online fizetésnél a foglalás 'pending': fogja a helyet, de csak a
     * checkoutPaid után érvényes, és levél is csak akkor megy.
     */
    public function book(
        int $sessionId, string $requestKey, string $name, string $email, int $seats,
        ?string $phone = null, ?string $passToken = null, ?string $note = null, string $method = 'cash',
        bool $byGuest = false,
    ): array {
        [$name, $email] = $this->contact($name, $email);
        if ($seats < 1 || $seats > $this->maxSeats) {
            throw new RuleViolation('bad_seats');
        }
        if (!preg_match('/^[A-Za-z0-9-]{16,36}$/', $requestKey)) {
            throw new RuleViolation('bad_request_key');
        }
        return $this->tx(function () use ($sessionId, $requestKey, $name, $email, $seats, $phone, $passToken, $note, $method, $byGuest) {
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
            $card = $passToken === null && $method === 'card';
            if ($card && $session['starts_at'] <= $this->sql($this->holdUntil())) {
                throw new RuleViolation('card_late');
            }
            $taken = (int) $this->run(
                "SELECT COALESCE(SUM(seats), 0) FROM bookings
                 WHERE session_id = ? AND status IN ('confirmed', 'pending') FOR UPDATE",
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
                                       payment_status, request_key, cancel_token, note, created_at, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $sessionId, $this->customer($name, $email, $phone), $name, $phone, $seats,
                    $passId ? 'pass' : $method, $passId, $passId ? 0 : $seats * (int) $session['price_huf'],
                    $passId ? 'paid' : 'unpaid', $requestKey, bin2hex(random_bytes(16)), $note, $now,
                    $card ? 'pending' : 'confirmed',
                ]
            );
            $id = (int) $this->db->lastInsertId();
            if ($passId) {
                $this->ledger($passId, $id, -$seats, 'booking');
            }
            if ($card) {
                $this->addCheckout($id, null, $seats * (int) $session['price_huf']);
            } else {
                $this->tellBooking('booked', $id, ['by_guest' => $byGuest]);
            }
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$id]);
        });
    }

    /**
     * Lemondás. Határidőn belül visszajár az alkalom (vagy a pénz: refund_due);
     * később a hely felszabadul, de az alkalom felhasználtnak számít. $acceptLate = false:
     * határidő után nem mond le, hanem 'late' hibát ad, hogy a vendég előbb megerősíthesse.
     */
    public function cancel(string $cancelToken, bool $acceptLate = true): array
    {
        return $this->tx(function () use ($cancelToken, $acceptLate) {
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
            $inTime = $now <= $this->deadline($session['starts_at']);
            if (!$inTime && !$acceptLate) {
                throw new RuleViolation('late');
            }
            $b = $this->release($b, $inTime);
            $this->tellBooking('cancelled_by_guest', (int) $b['id'], ['refunded' => $inTime]);
            return $b;
        });
    }

    /** Lemondás az oktató részéről: ő dönti el, visszajár-e az alkalom vagy a pénz. */
    public function cancelByInstructor(int $bookingId, bool $refund): array
    {
        return $this->tx(function () use ($bookingId, $refund) {
            $this->one(
                'SELECT id FROM class_sessions WHERE id = (SELECT session_id FROM bookings WHERE id = ?) FOR UPDATE',
                [$bookingId]
            );
            $b = $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            if (!$b) {
                throw new RuleViolation('no_booking');
            }
            if ($b['status'] === 'cancelled') {
                return $b;
            }
            $b = $this->release($b, $refund);
            $this->tellBooking('cancelled_by_instructor', $bookingId, ['refunded' => $refund]);
            return $b;
        });
    }

    /** Egy óra elmarad: minden foglalása lemondva, minden visszajár. Az órarendben „elmarad” jelzéssel látszik tovább. */
    public function cancelSession(int $sessionId): array
    {
        return $this->tx(function () use ($sessionId) {
            $this->lockSession($sessionId);
            $this->run("UPDATE class_sessions SET status = 'cancelled' WHERE id = ?", [$sessionId]);
            $bookings = $this->run(
                "SELECT * FROM bookings WHERE session_id = ? AND status IN ('confirmed', 'pending') ORDER BY pass_id, id FOR UPDATE",
                [$sessionId]
            )->fetchAll();
            // Aki épp fizet, még nem kapott visszaigazolást. Ha mégis kifizeti, a checkoutPaid szól neki.
            foreach (array_filter($bookings, fn (array $b) => $b['status'] === 'pending') as $b) {
                $this->release($b, true);
            }
            $bookings = array_values(array_filter($bookings, fn (array $b) => $b['status'] === 'confirmed'));
            $released = array_map(fn (array $b) => $this->release($b, true), $bookings);
            foreach ($released as $b) {
                $this->tellBooking('session_cancelled', (int) $b['id'], ['refunded' => true]);
            }
            return $released;
        });
    }

    /** Elmaradó óra jövőbeli sora: 'open' = mégis megtartjuk (a törölt foglalások nem élednek újra), 'hidden' = az órarendről is lekerül. */
    public function changeCancelled(int $sessionId, string $status): array
    {
        return $this->tx(function () use ($sessionId, $status) {
            $s = $this->lockSession($sessionId);
            if (!in_array($status, ['open', 'hidden'], true)) {
                throw new RuleViolation('bad_value');
            }
            if ($s['status'] !== 'cancelled' || $s['starts_at'] <= $this->sql($this->now())) {
                throw new RuleViolation('changed');
            }
            $this->run('UPDATE class_sessions SET status = ? WHERE id = ?', [$status, $sessionId]);
            return [];
        });
    }

    /** Egyedi óra a heti renden kívül, vagy egy elmaradt, foglalás nélküli óra visszaállítása. */
    public function addSession(int $locationId, string $startsAt, int $duration, int $capacity, int $price): array
    {
        return $this->tx(function () use ($locationId, $startsAt, $duration, $capacity, $price) {
            $start = $this->futureTime($startsAt);
            $this->clearPlaceholder($locationId, $start);
            $this->run(
                'INSERT INTO class_sessions (location_id, starts_at, duration_min, capacity, price_huf) VALUES (?, ?, ?, ?, ?)',
                [$locationId, $start, ...$this->terms($duration, $capacity, $price)]
            );
            return ['id' => (int) $this->db->lastInsertId()];
        });
    }

    /** Egyetlen óra módosítása. A meglévő foglalások ára nem változik. */
    public function updateSession(int $sessionId, string $startsAt, int $duration, int $capacity, int $price): array
    {
        return $this->tx(function () use ($sessionId, $startsAt, $duration, $capacity, $price) {
            $s = $this->lockSession($sessionId);
            if ($s['status'] !== 'open') {
                throw new RuleViolation('closed');
            }
            $start = $this->futureTime($startsAt);
            $terms = $this->terms($duration, $capacity, $price);
            $taken = (int) $this->run(
                "SELECT COALESCE(SUM(seats), 0) FROM bookings WHERE session_id = ? AND status IN ('confirmed', 'pending') FOR UPDATE",
                [$sessionId]
            )->fetchColumn();
            if ($capacity < $taken) {
                throw new RuleViolation('capacity_low');
            }
            $moved = $start !== $s['starts_at'];
            if ($moved) {
                $this->clearPlaceholder((int) $s['location_id'], $start);
            }
            $this->run(
                'UPDATE class_sessions SET starts_at = ?, duration_min = ?, capacity = ?, price_huf = ? WHERE id = ?',
                [$start, ...$terms, $sessionId]
            );
            if ($moved) {
                $this->placeholder($s, $s['starts_at']);
                foreach ($this->run(
                    "SELECT id FROM bookings WHERE session_id = ? AND status = 'confirmed' ORDER BY id FOR UPDATE", [$sessionId]
                )->fetchAll() as $b) {
                    $this->tellBooking('session_moved', (int) $b['id'], ['old_starts_at' => $s['starts_at']]);
                }
            }
            return ['id' => $sessionId, 'moved' => $moved, 'taken' => $taken];
        });
    }

    /**
     * Heti óra felvétele ($id = 0) vagy módosítása. A már legenerált, foglalás nélküli órák
     * követik a változást; amelyikre van foglalás, a régi beállítással marad (ezek száma: kept).
     */
    public function saveRule(
        int $id, int $locationId, int $weekday, string $startTime, int $duration, int $capacity, int $price, bool $active,
    ): array {
        return $this->tx(function () use ($id, $locationId, $weekday, $startTime, $duration, $capacity, $price, $active) {
            if ($weekday < 1 || $weekday > 7 || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $startTime)) {
                throw new RuleViolation('bad_value');
            }
            $terms = $this->terms($duration, $capacity, $price);
            $kept = [];
            if ($id === 0) {
                $this->run(
                    'INSERT INTO schedule_rules (location_id, weekday, start_time, duration_min, capacity, price_huf, active)
                     VALUES (?, ?, ?, ?, ?, ?, ?)',
                    [$locationId, $weekday, $startTime, ...$terms, (int) $active]
                );
            } else {
                $old = $this->one('SELECT * FROM schedule_rules WHERE id = ? FOR UPDATE', [$id]);
                if (!$old) {
                    throw new RuleViolation('bad_value');
                }
                $this->run(
                    'UPDATE schedule_rules SET weekday = ?, start_time = ?, duration_min = ?, capacity = ?, price_huf = ?, active = ?
                     WHERE id = ?',
                    [$weekday, $startTime, ...$terms, (int) $active, $id]
                );
                $slot = [$this->sql($this->now()), $old['location_id'], $old['weekday'], $old['start_time']];
                $where = "s.starts_at > ? AND s.location_id = ? AND WEEKDAY(s.starts_at) + 1 = ? AND TIME(s.starts_at) = ? AND s.status = 'open'";
                $this->run(
                    "DELETE s FROM class_sessions s LEFT JOIN bookings b ON b.session_id = s.id
                     WHERE $where AND b.id IS NULL AND s.duration_min = ? AND s.capacity = ? AND s.price_huf = ?",
                    [...$slot, $old['duration_min'], $old['capacity'], $old['price_huf']]
                );
                $kept = $this->run("SELECT s.* FROM class_sessions s WHERE $where FOR UPDATE", $slot)->fetchAll();
                foreach ($active ? $kept : [] as $s) {
                    // Azon a héten, ahol a régi óra megmaradt, ne jöjjön létre mellé az új is.
                    $new = (new DateTimeImmutable($s['starts_at'], $this->tz))->modify('monday this week')
                        ->modify('+' . ($weekday - 1) . ' days')->format('Y-m-d') . " $startTime:00";
                    $this->placeholder($s, $new);
                }
            }
            $this->generateSessions(8);
            return ['kept' => count($kept)];
        });
    }

    /**
     * Heti óra végleges törlése. A jövőbeli órái lekerülnek az órarendről, kivéve, amelyikre van
     * érvényes foglalás: az megmarad (ezek száma: kept), és egyenként mondható le, hogy a vendég levelet kapjon.
     */
    public function deleteRule(int $id): array
    {
        return $this->tx(function () use ($id) {
            $rule = $this->one('SELECT * FROM schedule_rules WHERE id = ? FOR UPDATE', [$id]) ?? throw new RuleViolation('changed');
            $this->run('DELETE FROM schedule_rules WHERE id = ?', [$id]);
            $kept = 0;
            foreach ($this->run(
                "SELECT id FROM class_sessions WHERE starts_at > ? AND location_id = ? AND WEEKDAY(starts_at) + 1 = ?
                 AND TIME(starts_at) = ? AND status = 'open' ORDER BY id FOR UPDATE",
                [$this->sql($this->now()), $rule['location_id'], $rule['weekday'], $rule['start_time']]
            )->fetchAll() as $s) {
                $bookings = $this->run('SELECT status FROM bookings WHERE session_id = ? FOR UPDATE', [$s['id']])->fetchAll(PDO::FETCH_COLUMN);
                if (array_intersect(['confirmed', 'pending'], $bookings)) {
                    $kept++;
                } elseif ($bookings) {
                    // A lemondott foglalások miatt a sor nem törölhető, csak elrejthető.
                    $this->run("UPDATE class_sessions SET status = 'hidden' WHERE id = ?", [$s['id']]);
                } else {
                    $this->run('DELETE FROM class_sessions WHERE id = ?', [$s['id']]);
                }
            }
            return ['kept' => $kept];
        });
    }

    public function saveLocation(int $id, string $name, string $address): array
    {
        return $this->saveRow('locations', $id, ['name' => $this->label($name, 100), 'address' => $this->label($address, 200)]);
    }

    /** A már eladott bérleteket nem érinti. */
    public function savePassType(int $id, string $name, int $credits, int $price, ?int $validityDays, bool $active): array
    {
        return $this->saveRow('pass_types', $id, [
            'name' => $this->label($name, 100),
            'credits' => $this->between($credits, 1, 500),
            'price_huf' => $this->between($price, 0, 1_000_000),
            'validity_days' => $validityDays === null ? null : $this->between($validityDays, 1, 3650),
            'active' => (int) $active,
        ]);
    }

    /** Egy eladott bérlet kézi javítása: új egyenleg és érvényesség. */
    public function adjustPass(int $passId, int $balance, ?string $validUntil): array
    {
        return $this->tx(function () use ($passId, $balance, $validUntil) {
            $p = $this->one('SELECT * FROM passes WHERE id = ? FOR UPDATE', [$passId]);
            if (!$p || $p['status'] !== 'active') {
                throw new RuleViolation('pass_invalid');
            }
            if ($validUntil !== null && DateTimeImmutable::createFromFormat('!Y-m-d', $validUntil)?->format('Y-m-d') !== $validUntil) {
                throw new RuleViolation('bad_value');
            }
            $delta = $this->between($balance, 0, 500) - $this->balance($passId);
            if ($delta !== 0) {
                $this->ledger($passId, null, $delta, 'manual');
            }
            $this->run('UPDATE passes SET valid_until = ? WHERE id = ?', [$validUntil, $passId]);
            return ['delta' => $delta];
        });
    }

    /** Hány foglalás és bérletigény készült ezzel az email címmel az elmúlt napban. */
    public function recentBookings(string $email): int
    {
        return (int) $this->run(
            'SELECT (SELECT COUNT(*) FROM bookings WHERE customer_id = c.id AND created_at > ?)
                  + (SELECT COUNT(*) FROM passes WHERE customer_id = c.id AND created_at > ?)
             FROM customers c WHERE c.email = ?',
            [...array_fill(0, 2, $this->sql($this->now()->modify('-1 day'))), strtolower(trim($email))]
        )->fetchColumn();
    }

    /** Egy foglalás minden adata a lemondó oldalhoz és a levelekhez. */
    public function bookingInfo(string $cancelToken): array
    {
        $b = $this->one('SELECT id FROM bookings WHERE cancel_token = ?', [$cancelToken]);
        return $b ? $this->bookingDetails((int) $b['id']) : throw new RuleViolation('no_booking');
    }

    private function bookingDetails(int $id): array
    {
        $b = $this->one(
            'SELECT b.*, (SELECT source FROM payments WHERE booking_id = b.id) AS paid_by, c.email, s.starts_at, s.duration_min, l.name AS location, l.address,
                    (SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = b.pass_id) AS pass_balance
             FROM bookings b
             JOIN customers c ON c.id = b.customer_id
             JOIN class_sessions s ON s.id = b.session_id
             JOIN locations l ON l.id = s.location_id
             WHERE b.id = ?',
            [$id]
        );
        $deadline = $this->deadline($b['starts_at']);
        return $b + [
            'started' => $b['starts_at'] <= $this->sql($this->now()),
            'today' => substr($b['starts_at'], 0, 10) === $this->now()->format('Y-m-d'),
            'late' => $this->now() > $deadline,
            'deadline' => $this->sql($deadline),
            'cancel_hours' => $this->cancelHours,
        ];
    }

    private function deadline(string $startsAt): DateTimeImmutable
    {
        return (new DateTimeImmutable($startsAt, $this->tz))->modify("-{$this->cancelHours} hours");
    }

    /** A tranzakció végén hívandó, mert sima olvasást végez. Már elkezdődött óráról nem szól. */
    private function tellBooking(string $event, int $id, array $extra = []): void
    {
        if ($this->notify) {
            $b = $this->bookingDetails($id);
            if (!$b['started']) {
                $this->tell($event, $b + $extra);
            }
        }
    }

    /** Az értesítés hibája nem érintheti a foglalást, csak a naplóba kerül. */
    private function tell(string $event, array $data): void
    {
        try {
            $this->notify && ($this->notify)($event, $data);
        } catch (Throwable $e) {
            if ($this->retryable($e)) {
                throw $e;
            }
            error_log((string) $e);
        }
    }

    /** Hely felszabadítása; $refund esetén az alkalom vagy a pénz visszajár. */
    private function release(array $b, bool $refund): array
    {
        $payment = $b['payment_status'];
        if ($refund) {
            if ($b['pass_id'] !== null) {
                $this->one('SELECT id FROM passes WHERE id = ? FOR UPDATE', [$b['pass_id']]);
                $this->ledger((int) $b['pass_id'], (int) $b['id'], (int) $b['seats'], 'cancel_refund');
            } elseif ($payment === 'paid') {
                $payment = 'refund_due';
            }
        }
        $this->run(
            "UPDATE bookings SET status = 'cancelled', cancelled_at = ?, payment_status = ? WHERE id = ?",
            [$this->sql($this->now()), $payment, $b['id']]
        );
        return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$b['id']]);
    }

    private function lockSession(int $id): array
    {
        return $this->one('SELECT * FROM class_sessions WHERE id = ? FOR UPDATE', [$id]) ?? throw new RuleViolation('no_session');
    }

    /** Rejtett üres óra: megakadályozza, hogy a heti szabály újra létrehozza. A vendégek nem látják. */
    private function placeholder(array $session, string $startsAt): void
    {
        $this->run(
            "INSERT INTO class_sessions (location_id, starts_at, duration_min, capacity, price_huf, status)
             VALUES (?, ?, ?, ?, ?, 'hidden') ON DUPLICATE KEY UPDATE id = id",
            [$session['location_id'], $startsAt, $session['duration_min'], $session['capacity'], $session['price_huf']]
        );
    }

    private function clearPlaceholder(int $locationId, string $startsAt): void
    {
        $this->run(
            "DELETE s FROM class_sessions s LEFT JOIN bookings b ON b.session_id = s.id
             WHERE s.location_id = ? AND s.starts_at = ? AND s.status <> 'open' AND b.id IS NULL",
            [$locationId, $startsAt]
        );
    }

    /** @param string $table csak a kódban rögzített táblanév lehet */
    private function saveRow(string $table, int $id, array $values): array
    {
        return $this->tx(function () use ($table, $id, $values) {
            $set = implode(', ', array_map(fn ($c) => "$c = ?", array_keys($values)));
            $params = array_values($values);
            if ($id === 0) {
                $this->run("INSERT INTO $table SET $set", $params);
            } else {
                $this->run("UPDATE $table SET $set WHERE id = ?", [...$params, $id]);
            }
            return [];
        });
    }

    private function futureTime(string $value): string
    {
        $t = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, $this->tz);
        if (!$t || $t->format('Y-m-d\TH:i') !== $value || $t <= $this->now()) {
            throw new RuleViolation('bad_time');
        }
        return $this->sql($t);
    }

    private function terms(int $duration, int $capacity, int $price): array
    {
        return [$this->between($duration, 5, 600), $this->between($capacity, 1, 500), $this->between($price, 0, 1_000_000)];
    }

    private function between(int $v, int $min, int $max): int
    {
        return $v >= $min && $v <= $max ? $v : throw new RuleViolation('bad_value');
    }

    private function label(string $v, int $max): string
    {
        $v = trim($v);
        return $v !== '' && mb_strlen($v) <= $max ? $v : throw new RuleViolation('bad_value');
    }

    /**
     * Bérletigény. Csak markPassPaid után lesz használható. $method: cash = a helyszínen, card = online
     * fizet. $byGuest: a vendég rendelte a weboldalon, ezért levelet kap róla; online fizetésnél csak fizetés után.
     */
    public function orderPass(
        int $passTypeId, string $name, string $email, ?string $phone = null, string $method = 'cash', bool $byGuest = false,
    ): array
    {
        [$name, $email] = $this->contact($name, $email);
        return $this->tx(function () use ($passTypeId, $name, $email, $phone, $method, $byGuest) {
            $type = $this->one('SELECT * FROM pass_types WHERE id = ? AND active = 1 FOR UPDATE', [$passTypeId]);
            if (!$type) {
                throw new RuleViolation('no_pass_type');
            }
            $this->run(
                'INSERT INTO passes (customer_id, pass_type_id, token, credits, price_huf, validity_days, created_at, method)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                [
                    $this->customer($name, $email, $phone), $passTypeId, bin2hex(random_bytes(16)),
                    $type['credits'], $type['price_huf'], $type['validity_days'], $this->sql($this->now()), $method,
                ]
            );
            $pass = $this->one('SELECT * FROM passes WHERE id = ? FOR UPDATE', [(int) $this->db->lastInsertId()]);
            if ($method === 'card') {
                $this->addCheckout(null, (int) $pass['id'], (int) $pass['price_huf']);
            } elseif ($byGuest) {
                $this->tell('pass_ordered', $this->passInfo($pass['token']));
            }
            return $pass;
        });
    }

    /**
     * "Fizetettnek jelölés" bérletre: az oktató (manual) vagy a sikeres online fizetés.
     * Ismételt hívás nem ír jóvá még egyszer.
     */
    public function markPassPaid(int $passId, string $source = 'manual', ?string $providerRef = null): array
    {
        return $this->tx(fn () => $this->payPass($passId, $source, $providerRef));
    }

    private function payPass(int $passId, string $source, ?string $providerRef): array
    {
        $p = $this->one('SELECT * FROM passes WHERE id = ? FOR UPDATE', [$passId]) ?? throw new RuleViolation('no_pass');
        if ($p['status'] === 'pending') {
            $now = $this->now();
            $days = (int) $p['validity_days'];
            // 365 nap = 1 naptári év, így szökőévben sem lesz egy nappal rövidebb.
            $until = $p['validity_days'] === null ? null
                : $now->modify($days % 365 === 0 ? '+' . $days / 365 . ' years' : "+$days days")->format('Y-m-d');
            $this->run("UPDATE passes SET status = 'active', valid_until = ? WHERE id = ?", [$until, $passId]);
            $this->ledger($passId, null, (int) $p['credits'], 'purchase');
            $this->payment(null, $passId, (int) $p['price_huf'], $source, $providerRef);
            $this->tell('pass_paid', $this->passInfo($p['token']) + ['online_now' => $source !== 'manual']);
        }
        return $this->passInfo($p['token']);
    }

    /**
     * Megjött a vendég (QR-kód vagy gomb). Egy foglalás csak egyszer és csak az óra napján
     * használható fel. $paid: a helyszínen most ki is fizette.
     */
    public function checkIn(int $bookingId, bool $paid): array
    {
        return $this->tx(function () use ($bookingId, $paid) {
            $s = $this->one(
                'SELECT * FROM class_sessions WHERE id = (SELECT session_id FROM bookings WHERE id = ?) FOR UPDATE',
                [$bookingId]
            ) ?? throw new RuleViolation('no_booking');
            $b = $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            if ($b['status'] !== 'confirmed') {
                throw new RuleViolation('booking_cancelled');
            }
            if (substr($s['starts_at'], 0, 10) !== $this->now()->format('Y-m-d')) {
                throw new RuleViolation('not_today');
            }
            if ($b['arrived_at'] !== null) {
                throw new RuleViolation('already_in');
            }
            $this->run('UPDATE bookings SET arrived_at = ? WHERE id = ?', [$this->sql($this->now()), $bookingId]);
            if ($paid) {
                $this->payBooking($b, 'manual', null);
            }
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
        });
    }

    /** Véletlen beolvasás visszavonása. A fizetést nem érinti. */
    public function undoCheckIn(int $bookingId): void
    {
        $this->run('UPDATE bookings SET arrived_at = NULL WHERE id = ?', [$bookingId]);
    }

    private function payBooking(array $b, string $source, ?string $providerRef): void
    {
        if ($b['payment_status'] === 'unpaid') {
            $this->run(
                'UPDATE bookings SET payment_status = ? WHERE id = ?',
                [$b['status'] === 'cancelled' ? 'refund_due' : 'paid', $b['id']]
            );
            $this->payment((int) $b['id'], null, (int) $b['price_huf'], $source, $providerRef);
        }
    }

    /** "Fizetettnek jelölés" egy órára. Lemondott foglalásnál visszatérítendőként rögzíti. */
    public function markBookingPaid(int $bookingId, string $source = 'manual', ?string $providerRef = null): array
    {
        return $this->tx(function () use ($bookingId, $source, $providerRef) {
            $b = $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            if (!$b) {
                throw new RuleViolation('no_booking');
            }
            $this->payBooking($b, $source, $providerRef);
            return $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
        });
    }

    /**
     * Véglegesen törli a lejárt megőrzési idejű vendégadatokat: a foglalást egy évvel az óra után, a bérletet egy évvel
     * az utolsó mozgása után, ha már nem használható (elfogyott, lejárt vagy sosem fizették ki), és a foglalás és bérlet
     * nélkül maradt vendéget. Használható bérlet sosem törlődik. Többször is futtatható.
     */
    public function purge(): array
    {
        $limit = $this->sql($this->now()->modify(self::KEEP));
        $ids = fn (string $sql, array $params) => $this->run($sql, $params)->fetchAll(PDO::FETCH_COLUMN);
        $count = ['bookings' => 0, 'passes' => 0, 'customers' => 0];

        foreach ($ids('SELECT b.id FROM bookings b JOIN class_sessions s ON s.id = b.session_id WHERE s.starts_at < ? LIMIT 200', [$limit]) as $id) {
            $this->tx(function () use ($id) {
                $this->one('SELECT id FROM class_sessions WHERE id = (SELECT session_id FROM bookings WHERE id = ?) FOR UPDATE', [$id]);
                // A bérlet egyenlege a mozgások összege, ezért a mozgás megmarad, csak a foglalástól válik el.
                $this->run('UPDATE pass_ledger SET booking_id = NULL WHERE booking_id = ?', [$id]);
                $this->forgetPayment('booking_id', (int) $id);
                $this->run('DELETE FROM bookings WHERE id = ?', [$id]);
                return [];
            });
            $count['bookings']++;
        }

        $dead = "p.created_at < ? AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.pass_id = p.id)
                 AND NOT EXISTS (SELECT 1 FROM pass_ledger l WHERE l.pass_id = p.id AND l.created_at >= ?)
                 AND (p.status = 'pending' OR p.valid_until < ?
                      OR (SELECT COALESCE(SUM(l.delta), 0) FROM pass_ledger l WHERE l.pass_id = p.id) <= 0)";
        $params = [$limit, $limit, substr($limit, 0, 10)];
        foreach ($ids("SELECT p.id FROM passes p WHERE $dead LIMIT 200", $params) as $id) {
            $count['passes'] += $this->tx(function () use ($id, $dead, $params) {
                $this->one('SELECT id FROM passes WHERE id = ? FOR UPDATE', [$id]);
                // A zár alatt újra megnézzük, mert közben módosíthatták vagy kifizethették.
                if (!$this->one("SELECT p.id FROM passes p WHERE p.id = ? AND $dead FOR UPDATE", [$id, ...$params])) {
                    return [0];
                }
                $this->run('DELETE FROM pass_ledger WHERE pass_id = ?', [$id]);
                $this->forgetPayment('pass_id', (int) $id);
                $this->run('DELETE FROM passes WHERE id = ?', [$id]);
                return [1];
            })[0];
        }

        $orphan = 'NOT EXISTS (SELECT 1 FROM bookings b WHERE b.customer_id = c.id) AND NOT EXISTS (SELECT 1 FROM passes p WHERE p.customer_id = c.id)';
        foreach ($ids("SELECT c.id FROM customers c WHERE $orphan LIMIT 200", []) as $id) {
            $count['customers'] += $this->tx(
                fn () => [$this->run("DELETE c FROM customers c WHERE c.id = ? AND $orphan", [$id])->rowCount()]
            )[0];
        }
        return $count;
    }

    /** A kézi befizetés sora törlődik. Az online fizetésé név nélkül megmarad, mert a könyveléshez tovább kell. */
    private function forgetPayment(string $column, int $id): void
    {
        $this->run("DELETE FROM checkouts WHERE $column = ?", [$id]);
        $this->run("DELETE FROM payments WHERE $column = ? AND source = 'manual'", [$id]);
        $this->run("UPDATE payments SET $column = NULL WHERE $column = ?", [$id]);
    }

    /**
     * Elállási nyilatkozat a weboldalról. Semmit nem módosít, csak továbbítja: az elszámolás az oktató dolga.
     * known: van-e ezzel a címmel bérlet; csak ilyenkor megy elismervény, hogy idegen címre ne lehessen levelet küldetni.
     */
    public function withdraw(string $name, string $email, string $contract): void
    {
        [$name, $email] = $this->contact($name, $email);
        $contract = $this->label($contract, 200);
        $this->tx(function () use ($name, $email, $contract) {
            $known = (bool) $this->one(
                'SELECT p.id FROM passes p JOIN customers c ON c.id = p.customer_id WHERE c.email = ? LIMIT 1', [$email]
            );
            $this->tell('withdrawal', ['name' => $name, 'email' => $email, 'contract' => $contract,
                'at' => $this->sql($this->now()), 'known' => $known]);
            return [];
        });
    }

    private function holdUntil(): DateTimeImmutable
    {
        return $this->now()->modify('+' . self::HOLD_MINUTES . ' minutes');
    }

    private function addCheckout(?int $bookingId, ?int $passId, int $amount): void
    {
        if ($amount < self::MIN_CARD_HUF) {
            throw new RuleViolation('card_off');
        }
        $this->run(
            'INSERT INTO checkouts (token, booking_id, pass_id, amount_huf, created_at, expires_at, next_check_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [bin2hex(random_bytes(16)), $bookingId, $passId, $amount, $this->sql($this->now()),
                $this->sql($this->holdUntil()), $this->sql($this->now()->modify('+2 minutes'))]
        );
    }

    /** Egy megkezdett online fizetés. $by: melyik oszlop alapján keressük. */
    public function checkout(string|int $value, string $by = 'token'): array
    {
        if (!in_array($by, ['token', 'provider_ref', 'booking_id', 'pass_id'], true)) {
            throw new InvalidArgumentException($by);
        }
        $c = $this->one(
            "SELECT x.*, c.email, b.status AS booking_status, b.payment_status, b.seats, b.cancel_token,
                    s.starts_at, l.name AS location, l.address, p.token AS pass_token, p.credits
             FROM checkouts x
             LEFT JOIN bookings b ON b.id = x.booking_id
             LEFT JOIN class_sessions s ON s.id = b.session_id
             LEFT JOIN locations l ON l.id = s.location_id
             LEFT JOIN passes p ON p.id = x.pass_id
             JOIN customers c ON c.id = COALESCE(b.customer_id, p.customer_id)
             WHERE x.$by = ?",
            [$value]
        ) ?? throw new RuleViolation('no_checkout');
        return $c + [
            'expired' => $c['expires_at'] <= $this->sql($this->now()),
            'expires_ts' => (new DateTimeImmutable($c['expires_at'], $this->tz))->getTimestamp(),
            'title' => $c['booking_id'] !== null
                ? $c['location'] . ', ' . (new DateTimeImmutable($c['starts_at']))->format('Y. m. d. H:i') . ", {$c['seats']} fő"
                : "Pilates bérlet, {$c['credits']} alkalom",
        ];
    }

    public function checkoutOpened(int $id, string $providerRef, string $url): void
    {
        $this->run('UPDATE checkouts SET provider_ref = ?, url = ? WHERE id = ?', [$providerRef, $url, $id]);
    }

    /**
     * Az ellenőrizendő fizetések kódja. Lefoglalja őket, így két egyszerre futó kérés nem kérdez kétszer.
     * $prefix: csak az ilyen kezdetű szolgáltatói azonosítók, mert az élő és a próbaoldal közös adatbázist használ,
     * és egyik sem tud a másik fizetéseiről kérdezni.
     */
    public function dueCheckouts(string $prefix): array
    {
        $now = $this->sql($this->now());
        $due = $this->run(
            "SELECT id, token FROM checkouts WHERE status = 'open' AND next_check_at <= ?
             AND (provider_ref IS NULL OR LEFT(provider_ref, ?) = ?) ORDER BY next_check_at LIMIT 10",
            [$now, strlen($prefix), $prefix]
        )->fetchAll();
        return array_column(array_filter($due, fn (array $c) => $this->run(
            'UPDATE checkouts SET next_check_at = ? WHERE id = ? AND next_check_at <= ?',
            [$this->sql($this->now()->modify('+2 minutes')), $c['id'], $now]
        )->rowCount() === 1), 'token');
    }

    /** Megérkezett az online fizetés. Többször is hívható, egyszer rögzít és egy levelet küld. */
    public function checkoutPaid(int $id, string $source, string $paymentRef): void
    {
        $this->finishCheckout($id, 'paid', function (array $c, ?array $b) use ($source, $paymentRef) {
            if ($b === null) {
                $this->payPass((int) $c['pass_id'], $source, $paymentRef);
                return;
            }
            $bookingId = (int) $b['id'];
            $this->payBooking($b, $source, $paymentRef);
            if ($b['status'] === 'pending') {
                $this->run("UPDATE bookings SET status = 'confirmed' WHERE id = ?", [$bookingId]);
                $this->tellBooking('booked', $bookingId, ['by_guest' => true]);
            } else {
                // Fizetés közben maradt el az óra: a pénz visszajár.
                $this->tellBooking('cancelled_by_instructor', $bookingId, ['refunded' => true]);
            }
        });
    }

    /** Nem lett fizetés: a hely felszabadul. */
    public function checkoutClosed(int $id): void
    {
        $this->finishCheckout($id, 'closed', function (array $c, ?array $b) {
            if ($b && $b['status'] === 'pending') {
                $this->release($b, false);
            }
        });
    }

    private function finishCheckout(int $id, string $status, Closure $work): void
    {
        $bookingId = $this->one('SELECT booking_id FROM checkouts WHERE id = ?', [$id])['booking_id'] ?? null;
        $this->tx(function () use ($id, $status, $work, $bookingId) {
            $b = null;
            if ($bookingId !== null) {
                $this->one(
                    'SELECT id FROM class_sessions WHERE id = (SELECT session_id FROM bookings WHERE id = ?) FOR UPDATE', [$bookingId]
                );
                $b = $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            }
            $c = $this->one('SELECT * FROM checkouts WHERE id = ? FOR UPDATE', [$id]);
            if ($c && $c['status'] === 'open') {
                $this->run('UPDATE checkouts SET status = ? WHERE id = ?', [$status, $id]);
                $work($c, $b);
            }
            return [];
        });
    }

    /** A visszajáró befizetés adatai. */
    public function refundable(int $bookingId): array
    {
        return $this->one(
            "SELECT p.source, p.provider_ref, p.amount_huf FROM payments p JOIN bookings b ON b.id = p.booking_id
             WHERE b.id = ? AND b.payment_status = 'refund_due'",
            [$bookingId]
        ) ?? throw new RuleViolation('changed');
    }

    public function markRefunded(int $bookingId): void
    {
        $this->run("UPDATE bookings SET payment_status = 'refunded' WHERE id = ? AND payment_status = 'refund_due'", [$bookingId]);
    }

    /** Név, egyenleg, érvényesség a titkos kód alapján. */
    public function passInfo(string $token): array
    {
        $p = $this->one(
            'SELECT p.id, p.customer_id, p.token, p.status, p.valid_until, p.validity_days, p.credits, p.price_huf, c.name, c.email,
                    (SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = p.id) AS balance,
                    p.method, (SELECT source FROM payments WHERE pass_id = p.id) AS paid_by,
                    (SELECT status FROM checkouts WHERE pass_id = p.id) AS checkout
             FROM passes p JOIN customers c ON c.id = p.customer_id WHERE p.token = ?',
            [$token]
        );
        if (!$p) {
            throw new RuleViolation('pass_invalid');
        }
        return $p;
    }

    /** A beolvasott bérlet: adatai, a vendég mai foglalásai és a mai órák. */
    public function scanPass(string $token): array
    {
        $pass = $this->passInfo($token);
        $today = $this->now()->format('Y-m-d');
        $day = [$today . ' 00:00:00', $today . ' 23:59:59'];
        return $pass + [
            'expired' => $pass['valid_until'] !== null && $pass['valid_until'] < $today,
            'bookings' => $this->run(
                "SELECT b.*, (SELECT source FROM payments WHERE booking_id = b.id) AS paid_by, 1 AS today, s.starts_at, l.name AS location
                 FROM bookings b
                 JOIN class_sessions s ON s.id = b.session_id
                 JOIN locations l ON l.id = s.location_id
                 WHERE b.status = 'confirmed' AND s.starts_at BETWEEN ? AND ? AND (b.pass_id = ? OR b.customer_id = ?)
                 ORDER BY s.starts_at, b.id",
                [...$day, $pass['id'], $pass['customer_id']]
            )->fetchAll(),
            'sessions' => $this->run(
                "SELECT s.id, s.starts_at, s.capacity, l.name AS location, COALESCE(SUM(b.seats), 0) AS taken
                 FROM class_sessions s
                 JOIN locations l ON l.id = s.location_id
                 LEFT JOIN bookings b ON b.session_id = s.id AND b.status IN ('confirmed', 'pending')
                 WHERE s.status = 'open' AND s.starts_at BETWEEN ? AND ?
                 GROUP BY s.id, s.starts_at, s.capacity, l.name
                 ORDER BY ABS(TIMESTAMPDIFF(MINUTE, s.starts_at, ?)), s.id",
                [...$day, $this->sql($this->now())]
            )->fetchAll(),
        ];
    }

    /**
     * Levonás a helyszínen, a QR-kód beolvasása után. $expected: a képernyőn látott egyenleg;
     * ha már nem annyi (dupla kattintás, másik telefon), nem von le.
     * $bookingId: a vendég mai, még nem fizetett foglalása, ezt fizeti a bérletből.
     * Különben a mai $sessionId órára veszi fel (betelt órára is, mert a vendég már ott van),
     * $sessionId = null esetén óra nélkül von le.
     */
    public function usePass(string $token, int $expected, int $count, ?int $sessionId, ?int $bookingId = null): array
    {
        return $this->tx(function () use ($token, $expected, $count, $sessionId, $bookingId) {
            $now = $this->now();
            $today = $now->format('Y-m-d');
            if ($bookingId !== null) {
                $sessionId = (int) ($this->one('SELECT session_id FROM bookings WHERE id = ?', [$bookingId])['session_id']
                    ?? throw new RuleViolation('no_booking'));
            }
            if ($sessionId !== null) {
                $s = $this->lockSession($sessionId);
                if ($s['status'] !== 'open' || substr($s['starts_at'], 0, 10) !== $today) {
                    throw new RuleViolation('not_today');
                }
            }
            $b = $bookingId === null ? null : $this->one('SELECT * FROM bookings WHERE id = ? FOR UPDATE', [$bookingId]);
            $p = $this->one('SELECT * FROM passes WHERE token = ? FOR UPDATE', [$token]);
            if (!$p || $p['status'] !== 'active') {
                throw new RuleViolation('pass_invalid');
            }
            $id = (int) $p['id'];
            $balance = $this->balance($id);
            if ($balance !== $expected) {
                throw new RuleViolation('changed');
            }
            if ($p['valid_until'] !== null && $p['valid_until'] < $today) {
                throw new RuleViolation('pass_expired');
            }
            if ($b) {
                if ($b['status'] !== 'confirmed' || $b['payment_status'] !== 'unpaid' || $b['customer_id'] !== $p['customer_id']) {
                    throw new RuleViolation('changed');
                }
                $count = (int) $b['seats'];
            } elseif ($count < 1 || $count > $this->maxSeats) {
                throw new RuleViolation('bad_seats');
            }
            if ($balance < $count) {
                throw new RuleViolation('pass_empty');
            }
            if ($b) {
                $this->run(
                    "UPDATE bookings SET method = 'pass', pass_id = ?, price_huf = 0, payment_status = 'paid',
                            arrived_at = COALESCE(arrived_at, ?) WHERE id = ?",
                    [$id, $this->sql($now), $bookingId]
                );
            } elseif ($sessionId !== null) {
                $c = $this->one('SELECT name, phone FROM customers WHERE id = ?', [$p['customer_id']]);
                $this->run(
                    "INSERT INTO bookings (session_id, customer_id, name, phone, seats, method, pass_id, price_huf,
                                           payment_status, request_key, cancel_token, created_at, arrived_at)
                     VALUES (?, ?, ?, ?, ?, 'pass', ?, 0, 'paid', ?, ?, ?, ?)",
                    [$sessionId, $p['customer_id'], $c['name'], $c['phone'], $count, $id,
                        bin2hex(random_bytes(16)), bin2hex(random_bytes(16)), $this->sql($now), $this->sql($now)]
                );
                $bookingId = (int) $this->db->lastInsertId();
            }
            $this->ledger($id, $bookingId, -$count, $bookingId === null ? 'manual' : 'booking');
            return ['count' => $count, 'balance' => $balance - $count];
        });
    }

    /**
     * Az oktatói lista: az elmúlt két hét és a jövő órái a vendégekkel. Az órarendről levett (hidden)
     * óra csak akkor látszik, ha volt rajta foglalás. later: egy hónapnál távolabbi, érintetlen heti óra;
     * az egyedi, módosított, elmaradó vagy foglalt óra sosem ilyen, hogy ne tűnjön el az oktató szeme elől.
     */
    public function sessionList(): array
    {
        $since = $this->sql($this->now()->modify('-14 days'));
        $sessions = [];
        foreach ($this->run(
            "SELECT s.*, l.name AS location, s.starts_at <= ? AS past,
                    s.starts_at >= ? AND s.status = 'open' AND NOT EXISTS (SELECT 1 FROM bookings b WHERE b.session_id = s.id)
                    AND EXISTS (SELECT 1 FROM schedule_rules r WHERE r.active = 1 AND r.location_id = s.location_id
                        AND r.weekday = WEEKDAY(s.starts_at) + 1 AND r.start_time = TIME(s.starts_at)
                        AND r.duration_min = s.duration_min AND r.capacity = s.capacity AND r.price_huf = s.price_huf) AS later
             FROM class_sessions s JOIN locations l ON l.id = s.location_id
             WHERE s.starts_at > ? AND (s.status <> 'hidden' OR EXISTS (SELECT 1 FROM bookings b WHERE b.session_id = s.id))
             ORDER BY s.starts_at, l.name",
            [$this->sql($this->now()), $this->sql($this->now()->modify('+1 month')->modify('midnight +1 day')), $since]
        ) as $s) {
            $sessions[$s['id']] = $s + ['taken' => 0, 'bookings' => []];
        }
        foreach ($this->run(
            "SELECT b.*, (SELECT source FROM payments WHERE booking_id = b.id) AS paid_by, c.email FROM bookings b
             JOIN customers c ON c.id = b.customer_id
             JOIN class_sessions s ON s.id = b.session_id
             WHERE s.starts_at > ? AND (b.status IN ('confirmed', 'pending') OR b.payment_status IN ('refund_due', 'refunded')
                 OR (s.status <> 'open' AND NOT EXISTS (SELECT 1 FROM checkouts x WHERE x.booking_id = b.id AND x.status = 'closed')))
             ORDER BY b.status, b.name",
            [$since]
        ) as $b) {
            $sessions[$b['session_id']]['bookings'][] = $b;
            $sessions[$b['session_id']]['taken'] += $b['status'] !== 'cancelled' ? (int) $b['seats'] : 0;
        }
        return array_values($sessions);
    }

    public function locations(): array
    {
        return $this->run('SELECT * FROM locations ORDER BY name')->fetchAll();
    }

    public function rules(): array
    {
        return $this->run(
            'SELECT r.*, l.name AS location FROM schedule_rules r JOIN locations l ON l.id = r.location_id
             ORDER BY r.active DESC, r.weekday, r.start_time'
        )->fetchAll();
    }

    /** Az eladott és a fizetésre váró bérletek. A félbehagyott online vásárlás nem látszik. */
    public function passList(): array
    {
        return $this->run(
            'SELECT p.id, p.token, p.status, p.valid_until, p.valid_until < ? AS expired, p.credits, p.price_huf, t.name AS type, c.name, c.email,
                    (SELECT COALESCE(SUM(delta), 0) FROM pass_ledger WHERE pass_id = p.id) AS balance,
                    p.method, (SELECT source FROM payments WHERE pass_id = p.id) AS paid_by,
                    (SELECT status FROM checkouts WHERE pass_id = p.id) AS checkout
             FROM passes p
             JOIN customers c ON c.id = p.customer_id
             JOIN pass_types t ON t.id = p.pass_type_id
             WHERE p.status = \'active\' OR NOT EXISTS (SELECT 1 FROM checkouts x WHERE x.pass_id = p.id AND x.status = \'closed\')
             ORDER BY p.id DESC',
            [$this->now()->format('Y-m-d')]
        )->fetchAll();
    }

    /** Minden bérletfajta; az active = 0 már nem árulható. */
    public function passTypes(): array
    {
        return $this->run('SELECT * FROM pass_types ORDER BY active DESC, credits')->fetchAll();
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
                if ($e instanceof PDOException && ($e->errorInfo[1] ?? 0) === 1062) {
                    throw new RuleViolation('duplicate');
                }
                if ($try >= 5 || !$this->retryable($e)) {
                    throw $e;
                }
                usleep(random_int(10_000, 50_000) * $try);
            }
        }
    }

    private function retryable(Throwable $e): bool
    {
        return $e instanceof PDOException && in_array($e->errorInfo[1] ?? 0, [1213, 1205, 1020], true);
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
