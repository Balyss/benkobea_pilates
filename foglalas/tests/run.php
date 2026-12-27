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

// Versenyhelyzet: külön PHP folyamatok egyszerre
check('30 egyidejű foglalás 5 helyre', ['full' => 25, 'ok' => 5], race(30, [session('+4 days', 5)]));
$p5 = paidPass(3);
check('24 egyidejű levonás 10 alkalomból, 3 különböző óra', ['ok' => 10, 'pass_empty' => 14],
    race(24, [session('+4 days', 50), session('+4 days', 50), session('+4 days', 50)], $p5['token']));
check('a bérlet egyenlege 0', 0, (int) $s->passInfo($p5['token'])['balance']);

echo $failed ? "\n$failed HIBA\n" : "\nMinden teszt rendben\n";
exit($failed ? 1 : 0);
