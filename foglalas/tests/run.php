<?php
// Csak üres TESZT adatbázison! TEST_DSN, TEST_USER, TEST_PASSWORD környezeti változókkal.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/Studio.php';

$db = new PDO(getenv('TEST_DSN') ?: exit("TEST_DSN hiányzik\n"), getenv('TEST_USER') ?: null, getenv('TEST_PASSWORD') ?: null);
$clockNow = new DateTimeImmutable('now');
$s = new Studio($db, 24, 3, function () use (&$clockNow) { return $clockNow; });
$failed = 0;

function check(string $what, mixed $expected, mixed $actual): void
{
    global $failed;
    $ok = $expected === $actual;
    $failed += $ok ? 0 : 1;
    echo $ok ? 'OK    ' : 'HIBA  ', $what, $ok ? '' : ' | várt: ' . json_encode($expected) . ', kapott: ' . json_encode($actual), "\n";
}
function code(callable $f): string
{
    try { $f(); return 'ok'; } catch (RuleViolation $e) { return $e->getMessage(); }
}
function key16(): string { return bin2hex(random_bytes(16)); }
function session(string $when, int $capacity): int
{
    global $db;
    static $n = 0;
    $t = (new DateTimeImmutable($when, new DateTimeZone('Europe/Budapest')))->modify('+' . $n++ . ' seconds');
    $db->prepare('INSERT INTO class_sessions (location_id, starts_at, duration_min, capacity, price_huf) VALUES (1, ?, 60, ?, 2500)')
       ->execute([$t->format('Y-m-d H:i:s'), $capacity]);
    return (int) $db->lastInsertId();
}
/** @return array<string,int> válaszkódok darabszáma */
function race(int $workers, array $sessionIds, ?string $token = null): array
{
    $start = microtime(true) + 1.5;
    $procs = [];
    for ($i = 0; $i < $workers; $i++) {
        $cmd = [PHP_BINARY, __DIR__ . '/worker.php', (string) $sessionIds[$i % count($sessionIds)], (string) $start];
        $procs[] = [proc_open($token ? [...$cmd, $token] : $cmd, [1 => ['pipe', 'w']], $pipes), $pipes[1]];
    }
    $out = array_map(fn ($p) => stream_get_contents($p[1]), $procs);
    $counts = array_count_values($out);
    ksort($counts);
    return $counts;
}
function paidPass(int $type): array
{
    global $s;
    return $s->markPassPaid((int) $s->orderPass($type, 'Bérletes', 'berletes@example.com')['id']);
}

// Órarend
check('4 szabály, 2 hét: 8 óra', 8, $s->generateSessions(2));
check('újrafuttatás nem duplikál', 0, $s->generateSessions(2));

// Foglalás
$id = session('+3 days', 3);
$k = key16();
$b = $s->book($id, $k, 'Anna', 'ANNA@example.com', 2);
check('ár = fő x óradíj', 5000, (int) $b['price_huf']);
check('dupla küldés ugyanazt adja vissza', $b['id'], $s->book($id, $k, 'Anna', 'anna@example.com', 2)['id']);
check('2 fő nem fér be 1 helyre', 'full', code(fn () => $s->book($id, key16(), 'B', 'b@example.com', 2)));
check('1 fő még befér', 'ok', code(fn () => $s->book($id, key16(), 'B', 'b@example.com', 1)));
$row = array_values(array_filter($s->timetable(), fn ($r) => (int) $r['id'] === $id))[0];
check('órarend 0 szabad helyet mutat', 0, (int) $row['free_seats']);
check('4 fő túl sok', 'bad_seats', code(fn () => $s->book($id, key16(), 'B', 'b@example.com', 4)));
check('hibás email', 'bad_contact', code(fn () => $s->book($id, key16(), 'B', 'nem-email', 1)));
$past = session('-1 hour', 5);
check('elkezdődött óra zárt', 'closed', code(fn () => $s->book($past, key16(), 'B', 'b@example.com', 1)));

// Fizetettnek jelölés
$s->markBookingPaid((int) $b['id']);
check('fizetve', 'paid', $s->markBookingPaid((int) $b['id'])['payment_status']);
check('két jelölésből egy befizetés', 1, (int) $db->query("SELECT COUNT(*) FROM payments WHERE booking_id = {$b['id']}")->fetchColumn());
check('időben lemondva, fizetve: visszatérítendő', 'refund_due', $s->cancel($b['cancel_token'])['payment_status']);
check('a hely felszabadult', 'ok', code(fn () => $s->book($id, key16(), 'C', 'c@example.com', 2)));

// Bérlet
$order = $s->orderPass(2, 'Dóra', 'dora@example.com');
$far = session('+5 days', 10);
check('fizetetlen bérlet nem használható', 'pass_invalid', code(fn () => $s->book($far, key16(), 'D', 'd@example.com', 1, null, $order['token'])));
$s->markPassPaid((int) $order['id']);
check('két jelölés egyszer ír jóvá', 5, (int) $s->markPassPaid((int) $order['id'])['balance']);
$pb = $s->book($far, key16(), 'Dóra', 'dora@example.com', 2, null, $order['token']);
check('foglalás levon', 3, (int) $s->passInfo($order['token'])['balance']);
$s->cancel($pb['cancel_token']);
$s->cancel($pb['cancel_token']);
check('időben lemondva egyszer jár vissza', 5, (int) $s->passInfo($order['token'])['balance']);
$soon = session('+10 hours', 10);
$late = $s->book($soon, key16(), 'Dóra', 'dora@example.com', 1, null, $order['token']);
$s->cancel($late['cancel_token']);
check('24 órán belül lemondva elvész', 4, (int) $s->passInfo($order['token'])['balance']);
$one = paidPass(1);
$s->book($far, key16(), 'E', 'e@example.com', 1, null, $one['token']);
check('elfogyott bérlet', 'pass_empty', code(fn () => $s->book($far, key16(), 'E', 'e@example.com', 1, null, $one['token'])));

$db->exec("INSERT INTO pass_types (name, credits, price_huf, validity_days) VALUES ('TESZT 3 napos', 5, 1, 3)");
$short = paidPass((int) $db->lastInsertId());
check('lejárat: óra a lejárat után', 'pass_expired', code(fn () => $s->book($far, key16(), 'E', 'e@example.com', 1, null, $short['token'])));
check('lejárat: óra a lejárat előtt', 'ok', code(fn () => $s->book(session('+2 days', 5), key16(), 'E', 'e@example.com', 1, null, $short['token'])));
$db->exec("UPDATE pass_types SET credits = 99, validity_days = 1 WHERE id = 2");
check('típus módosítása nem érinti az eladottat', 4, (int) $s->passInfo($order['token'])['balance']);

// Oktatói módosítások
$tz = new DateTimeZone('Europe/Budapest');
$local = fn (string $w) => (new DateTimeImmutable($w, $tz))->format('Y-m-d\TH:i');
$scalar = fn (string $q) => $db->query($q)->fetchColumn();
$find = fn (int $sid) => array_values(array_filter($s->sessionList(), fn ($x) => (int) $x['id'] === $sid))[0] ?? null;
$g = $s->addSession(1, $local('+6 days 10:00'), 60, 4, 2500)['id'];
check('egyedi óra ugyanarra az időre nem megy', 'duplicate', code(fn () => $s->addSession(1, $local('+6 days 10:00'), 60, 4, 2500)));
check('múltbeli óra nem megy', 'bad_time', code(fn () => $s->addSession(1, $local('-1 day'), 60, 4, 2500)));
$own = paidPass(3);
$own0 = (int) $own['balance'];
$gp = $s->book($g, key16(), 'P', 'p@example.com', 2, null, $own['token']);
$gc = $s->book($g, key16(), 'Q', 'q@example.com', 1);
$s->markBookingPaid((int) $gc['id']);
check('létszám a listában', 3, $find($g)['taken']);
check('férőhely nem mehet a foglaltak alá', 'capacity_low', code(fn () => $s->updateSession($g, $local('+6 days 10:00'), 60, 2, 2500)));
$s->updateSession($g, $local('+6 days 11:00'), 60, 10, 3000);
check('a régi idő helye foglalt marad, hogy ne jöjjön újra létre', 'cancelled', $scalar("SELECT status FROM class_sessions WHERE location_id = 1 AND starts_at = '" . (new DateTimeImmutable('+6 days 10:00', $tz))->format('Y-m-d H:i:s') . "'"));
check('visszatehető az eredeti időre', 'ok', code(fn () => $s->updateSession($g, $local('+6 days 10:00'), 60, 10, 3000)));
$s->cancelSession($g);
$s->cancelSession($g);
check('elmaradt óra: bérlet egyszer visszajár', $own0, (int) $s->passInfo($own['token'])['balance']);
check('elmaradt óra: fizetett foglalás visszatérítendő', 'refund_due', $scalar("SELECT payment_status FROM bookings WHERE id = {$gc['id']}"));
check('elmaradt óra a vendégekkel látszik', 2, count($find($g)['bookings']));
$g2 = $s->addSession(1, $local('+6 days 12:00'), 60, 4, 2500)['id'];
$x = $s->book($g2, key16(), 'P', 'p@example.com', 1, null, $own['token']);
$s->cancelByInstructor((int) $x['id'], false);
check('oktatói törlés visszajárás nélkül', $own0 - 1, (int) $s->passInfo($own['token'])['balance']);
$s->adjustPass((int) $own['id'], 7, '2030-01-31');
check('kézi egyenleg', [7, '2030-01-31'], [(int) $s->passInfo($own['token'])['balance'], $s->passInfo($own['token'])['valid_until']]);
check('hibás dátum', 'bad_value', code(fn () => $s->adjustPass((int) $own['id'], 7, '2030-02-31')));

// Heti szabály módosítása: 4-es helyszín, szerda 17:30, az egyik órán van foglalás
$s->generateSessions(8);
$slots = fn () => $db->query("SELECT id, starts_at, status FROM class_sessions WHERE location_id = 4 AND starts_at > '" . (new DateTimeImmutable('now', $tz))->format('Y-m-d H:i:s') . "' ORDER BY starts_at")->fetchAll();
$before = $slots();
$booked = $before[1];
$s->book((int) $booked['id'], key16(), 'R', 'r@example.com', 1);
$rule = array_values(array_filter($s->rules(), fn ($r) => (int) $r['location_id'] === 4))[0];
check('egy foglalt óra marad', 1, $s->saveRule((int) $rule['id'], 0, 4, '18:15', 60, 12, 2500, true)['kept']);
$openNow = array_filter($slots(), fn ($r) => $r['status'] === 'open');
check('hetente továbbra is egy óra van', count($openNow), count(array_unique(array_map(fn ($r) => (new DateTimeImmutable($r['starts_at']))->format('o-W'), $openNow))));
check('a foglalt óra a régi időn maradt', 1, count(array_filter($openNow, fn ($r) => str_ends_with($r['starts_at'], '17:30:00'))));
check('a többi átkerült', true, count(array_filter($openNow, fn ($r) => str_ends_with($r['starts_at'], '18:15:00'))) >= 6);
$s->saveRule((int) $rule['id'], 0, 4, '18:15', 60, 12, 2500, false);
check('szüneteltetve csak a foglalt óra marad', 1, count(array_filter($slots(), fn ($r) => $r['status'] === 'open')));
check('azonos nevű bérletfajta', 'duplicate', code(fn () => $s->savePassType(0, '1 alkalmas', 1, 2500, null, true)));
check('0 alkalmas bérletfajta', 'bad_value', code(fn () => $s->savePassType(0, 'Üres', 0, 2500, null, true)));

// Versenyhelyzet: külön PHP folyamatok egyszerre
check('30 egyidejű foglalás 5 helyre', ['full' => 25, 'ok' => 5], race(30, [session('+4 days', 5)]));
$p5 = paidPass(3);
check('24 egyidejű levonás 10 alkalomból, 3 különböző óra', ['ok' => 10, 'pass_empty' => 14],
    race(24, [session('+4 days', 50), session('+4 days', 50), session('+4 days', 50)], $p5['token']));
check('a bérlet egyenlege 0', 0, (int) $s->passInfo($p5['token'])['balance']);

echo $failed ? "\n$failed HIBA\n" : "\nMinden teszt rendben\n";
exit($failed ? 1 : 0);
