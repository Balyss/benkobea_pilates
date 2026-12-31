<?php
// Csak üres TESZT adatbázison! TEST_DSN, TEST_USER, TEST_PASSWORD környezeti változókkal.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require __DIR__ . '/../src/Studio.php';
require __DIR__ . '/../src/Qr.php';
require __DIR__ . '/../src/Letters.php';
require __DIR__ . '/../src/Outbox.php';
require __DIR__ . '/../src/Payments.php';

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
// Este futtatva a mai, már elkezdődött óra nem jön létre.
$budapest = $clockNow->setTimezone(new DateTimeZone('Europe/Budapest'));
$started = $db->prepare('SELECT COUNT(*) FROM schedule_rules WHERE active = 1 AND weekday = ? AND start_time <= ?');
$started->execute([$budapest->format('N'), $budapest->format('H:i:s')]);
check('4 szabály, 2 hét: 8 óra', 8 - (int) $started->fetchColumn(), $s->generateSessions(2));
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
$in = session('+14 days 23:58', 5);
$out = session('+15 days 00:00', 5);
$visible = array_map('intval', array_column($s->timetable(), 'id'));
check('a két hét múlva lévő nap még látszik', true, in_array($in, $visible, true));
check('ami azután van, nem látszik', false, in_array($out, $visible, true));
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
check('a régi idő helye foglalt marad, hogy ne jöjjön újra létre', 'hidden', $scalar("SELECT status FROM class_sessions WHERE location_id = 1 AND starts_at = '" . (new DateTimeImmutable('+6 days 10:00', $tz))->format('Y-m-d H:i:s') . "'"));
check('visszatehető az eredeti időre', 'ok', code(fn () => $s->updateSession($g, $local('+6 days 10:00'), 60, 10, 3000)));
$s->cancelSession($g);
$s->cancelSession($g);
check('elmaradt óra: bérlet egyszer visszajár', $own0, (int) $s->passInfo($own['token'])['balance']);
check('elmaradt óra: fizetett foglalás visszatérítendő', 'refund_due', $scalar("SELECT payment_status FROM bookings WHERE id = {$gc['id']}"));
check('elmaradt óra a vendégekkel látszik', 2, count($find($g)['bookings']));
$public = fn (int $sid) => array_values(array_filter($s->timetable(), fn ($x) => (int) $x['id'] === $sid))[0]['status'] ?? null;
check('elmaradó óra: a vendégek látják, de nem foglalhatnak', ['cancelled', 'closed'], [$public($g), code(fn () => $s->book($g, key16(), 'Z', 'z@example.com', 1))]);
$empty = $s->addSession(1, $local('+6 days 15:00'), 60, 4, 2500)['id'];
$s->cancelSession($empty);
check('foglalás nélküli elmaradó óra is látszik mindkét helyen', ['cancelled', 'cancelled'], [$public($empty), $find($empty)['status']]);
$s->changeCancelled($empty, 'open');
check('mégis megtartva újra foglalható', ['open', 'ok'], [$public($empty), code(fn () => $s->book($empty, key16(), 'Z', 'z@example.com', 1))]);
check('élő óra nem rejthető el', 'changed', code(fn () => $s->changeCancelled($empty, 'hidden')));
$s->cancelSession($empty);
$s->changeCancelled($empty, 'hidden');
check('levéve az órarendről: a vendég nem látja, az oktató a foglalás miatt igen', [null, 'hidden'], [$public($empty), $find($empty)['status']]);
$g2 = $s->addSession(1, $local('+6 days 12:00'), 60, 4, 2500)['id'];
$x = $s->book($g2, key16(), 'P', 'p@example.com', 1, null, $own['token']);
$s->cancelByInstructor((int) $x['id'], false);
check('oktatói törlés visszajárás nélkül', $own0 - 1, (int) $s->passInfo($own['token'])['balance']);
$s->adjustPass((int) $own['id'], 7, '2030-01-31');
check('kézi egyenleg', [7, '2030-01-31'], [(int) $s->passInfo($own['token'])['balance'], $s->passInfo($own['token'])['valid_until']]);
check('hibás dátum', 'bad_value', code(fn () => $s->adjustPass((int) $own['id'], 7, '2030-02-31')));

// QR-kódos levonás a helyszínen; az óra délben van, hogy a próba éjfél körül is ugyanazon a napon maradjon
$realNow = $clockNow;
$clockNow = new DateTimeImmutable('+20 days 12:00', $tz);
$today = session('+20 days 11:50', 1);
$other = session('+21 days 12:00', 5);
$qp = $s->markPassPaid((int) $s->orderPass(3, 'Quentin', 'qr@example.com')['id']);
$qt = $qp['token'];
$bal = fn () => (int) $s->passInfo($qt)['balance'];
check('beolvasás: a mai óra látszik, a holnapi nem', [[$today], []], [array_map('intval', array_column($s->scanPass($qt)['sessions'], 'id')), $s->scanPass($qt)['bookings']]);
check('levonás a már elkezdődött mai órára', ['count' => 1, 'balance' => 9], $s->usePass($qt, 10, 1, $today));
check('ugyanaz az űrlap másodszor nem von le', ['changed', 9], [code(fn () => $s->usePass($qt, 10, 1, $today)), $bal()]);
check('a levonás foglalásként látszik az óránál', ['pass', 'paid'], [$s->scanPass($qt)['bookings'][0]['method'], $s->scanPass($qt)['bookings'][0]['payment_status']]);
check('betelt órára is felvehető, aki ott van', 'ok', code(fn () => $s->usePass($qt, 9, 2, $today)));
check('nem mai óra', 'not_today', code(fn () => $s->usePass($qt, 7, 1, $other)));
check('óra nélküli levonás', 6, $s->usePass($qt, 7, 1, null)['balance']);
$s->cancelByInstructor((int) $s->scanPass($qt)['bookings'][0]['id'], true);
check('tévedés: törléskor visszajár', 7, $bal());
$later = session('+20 days 18:00', 9);
$cash = $s->book($later, key16(), 'Quentin', 'qr@example.com', 2);
$stranger = $s->book($later, key16(), 'Más', 'mas@example.com', 1);
check('más vendég foglalása nem fizethető', 'changed', code(fn () => $s->usePass($qt, 7, 1, null, (int) $stranger['id'])));
check('helyszíni foglalás kifizetése bérletből', [5, 'pass', 3], [$s->usePass($qt, 7, 1, null, (int) $cash['id'])['balance'],
    $scalar("SELECT method FROM bookings WHERE id = {$cash['id']}"), $find($later)['taken']]);
check('kétszer nem fizethető', 'changed', code(fn () => $s->usePass($qt, 5, 1, null, (int) $cash['id'])));
$s->adjustPass((int) $qp['id'], 1, (new DateTimeImmutable('+20 days', $tz))->format('Y-m-d'));
check('az utolsó érvényes napon még jó, de 2 alkalomra nem elég', 'pass_empty', code(fn () => $s->usePass($qt, 1, 2, null)));
$s->adjustPass((int) $qp['id'], 1, (new DateTimeImmutable('+19 days', $tz))->format('Y-m-d'));
check('lejárt bérlet', ['pass_expired', true], [code(fn () => $s->usePass($qt, 1, 1, null)), $s->scanPass($qt)['expired']]);
check('fizetetlen és ismeretlen bérlet', ['pass_invalid', 'pass_invalid'], [code(fn () => $s->usePass($s->orderPass(3, 'X', 'x@example.com')['token'], 0, 1, null)), code(fn () => $s->scanPass('nincs'))]);

// Foglalás beolvasása: egyszer, csak aznap
$cb = $s->book($later, key16(), 'Csaba', 'csaba@example.com', 2);
$cid = (int) $cb['id'];
check('más napi óra foglalása nem olvasható be', 'not_today', code(fn () => $s->checkIn((int) $s->book($other, key16(), 'Csaba', 'csaba@example.com', 1)['id'], true)));
$in = $s->checkIn($cid, true);
check('megjött és fizetett', ['paid', true, 5000], [$in['payment_status'], $in['arrived_at'] !== null, (int) $scalar("SELECT amount_huf FROM payments WHERE booking_id = $cid")]);
check('másodszor nem használható fel, és nincs új befizetés', ['already_in', 1], [code(fn () => $s->checkIn($cid, true)), (int) $scalar("SELECT COUNT(*) FROM payments WHERE booking_id = $cid")]);
$s->undoCheckIn($cid);
check('visszavonás után újra beolvasható, egy befizetéssel', ['ok', 1], [code(fn () => $s->checkIn($cid, true)), (int) $scalar("SELECT COUNT(*) FROM payments WHERE booking_id = $cid")]);
check('megjött, de nem fizetett', 'unpaid', $s->checkIn((int) $stranger['id'], false)['payment_status']);
check('a bérletből kifizetett foglalás is megérkezett', 'already_in', code(fn () => $s->checkIn((int) $cash['id'], false)));
$gone = $s->book($later, key16(), 'Tibor', 'tibor@example.com', 1);
$s->cancel($gone['cancel_token']);
check('lemondott és ismeretlen foglalás', ['booking_cancelled', 'no_booking'], [code(fn () => $s->checkIn((int) $gone['id'], true)), code(fn () => $s->checkIn(99999999, true))]);
$clockNow = $realNow;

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
// Az oktatói lista egy hónapra előre: a későbbi, érintetlen heti óra külön kerül
$list = $s->sessionList();
$edge = (new DateTimeImmutable('now', $tz))->modify('+1 month')->format('Y-m-d') . ' 23:59:59';
$laterIds = array_column(array_filter($list, fn ($x) => $x['later']), 'starts_at', 'id');
check('a heti órákból csak az egy hónapnál későbbiek kerülnek külön', [true, true], [count($laterIds) > 0, min($laterIds) > $edge]);
$ids = array_keys($laterIds);
$s->book($ids[0], key16(), 'R', 'r@example.com', 1);
$s->cancelSession($ids[1]);
$single = $s->addSession(1, $local('+50 days 07:10'), 60, 4, 2500)['id'];
check('későbbi foglalt, elmaradó és egyedi óra a fő listában van', [0, 0, 0], array_map(fn ($i) => (int) $find($i)['later'], [$ids[0], $ids[1], $single]));
// Heti óra törlése: az egyik órán élő, a másikon lemondott foglalás van
$s->saveRule((int) $rule['id'], 0, 4, '19:00', 60, 12, 2500, true);
$at19 = array_values(array_filter($slots(), fn ($r) => $r['status'] === 'open' && str_ends_with($r['starts_at'], '19:00:00')));
$s->book((int) $at19[2]['id'], key16(), 'R', 'r@example.com', 1);
$s->cancel($s->book((int) $at19[3]['id'], key16(), 'R', 'r@example.com', 1)['cancel_token']);
check('heti óra törlése: csak az élő foglalású óra marad', [1, [$at19[2]['id']]], [$s->deleteRule((int) $rule['id'])['kept'],
    array_column(array_filter($slots(), fn ($r) => $r['status'] === 'open' && str_ends_with($r['starts_at'], '19:00:00')), 'id')]);
$s->generateSessions(8);
check('a törölt heti óra nem jön létre újra', 1, count(array_filter($slots(), fn ($r) => $r['status'] === 'open' && str_ends_with($r['starts_at'], '19:00:00'))));
check('kétszer nem törölhető', 'changed', code(fn () => $s->deleteRule((int) $rule['id'])));
check('azonos nevű bérletfajta', 'duplicate', code(fn () => $s->savePassType(0, '1 alkalmas', 1, 2500, null, true)));
check('0 alkalmas bérletfajta', 'bad_value', code(fn () => $s->savePassType(0, 'Üres', 0, 2500, null, true)));

// Levelek: valódi várólistával, küldés helyett gyűjtéssel
$db->exec('DELETE FROM emails');
$outbox = new Outbox($db);
$letters = new Letters('https://pelda.hu/proba');
$m = new Studio($db, 24, 3, function () use (&$clockNow) { return $clockNow; }, fn ($event, $d) => $outbox->add($letters->forEvent($event, $d)));
$mails = [];
$collect = function (array $x) use (&$mails) { $mails[] = $x; };
$take = function () use (&$mails, $outbox, $collect) { $mails = []; $outbox->flush($collect); return $mails; };
$has = fn (array $mail, string ...$parts) => array_values(array_filter($parts, fn ($p) => !str_contains($mail['text'], $p)));

$ms = $m->addSession(2, $local('+7 days 18:00'), 60, 4, 2500)['id'];
$k = key16();
$mb = $m->book($ms, $k, 'Kovács Anna', 'anna@example.com', 2);
$m->book($ms, $k, 'Kovács Anna', 'anna@example.com', 2);
$got = $take();
check('dupla küldésből egy visszaigazolás', 1, count($got));
check('visszaigazolás tartalma', [], $has($got[0], 'Kedves Kovács Anna!', ' 18:00 (60 perc)', 'Pilates Nyírpazony', 'Vasvári Pál u. 32.', '2 fő', '5 000 Ft, a helyszínen készpénzben', "https://pelda.hu/proba/lemondas/?k={$mb['cancel_token']}"));
check('a visszaigazolásban a foglalás QR-kódja van', true, str_contains($got[0]['html'], base64_encode(Qr::png("https://pelda.hu/proba/oktato/?foglalas={$mb['cancel_token']}"))));
check('elküldés után üres a várólista', 0, (int) $scalar('SELECT COUNT(*) FROM emails'));
check('sikertelen foglalásról nincs levél', ['full', 0], [code(fn () => $m->book($ms, key16(), 'B', 'b@example.com', 3)), count($take())]);
$m->book($ms, key16(), 'Nyerj most: evil.com', 'x@example.com', 1);
check('névnek nem látszó szöveg nem kerül a levélbe', [false, true], [str_contains(($got = $take())[0]['html'], 'evil'), str_starts_with($got[0]['text'], 'Szia!')]);
$m->updateSession($ms, $local('+7 days 18:00'), 60, 5, 3000);
check('ha csak az ár változik, nincs levél', 0, count($take()));
$m->updateSession($ms, $local('+7 days 19:30'), 60, 5, 3000);
$got = $take();
check('áthelyezés: minden vendég kap levelet a régi és az új idővel', [2, []], [count($got), $has($got[0], 'Eddigi időpont: ', ' 18:00', 'Új időpont: ', ' 19:30')]);
$info = $m->bookingInfo($mb['cancel_token']);
check('lemondó oldal: időben van', [false, false], [$info['late'], $info['started']]);
$m->cancel($mb['cancel_token'], false);
$m->cancel($mb['cancel_token'], false);
check('vendég lemondása: egy levél', ['Lemondtad'], array_map(fn ($x) => strtok($x['subject'], ' '), $take()));
$m->cancelSession($ms);
check('elmaradt óra: csak az érvényes foglalás kap levelet', ['x@example.com'], array_column($take(), 'to'));

$mp = $m->orderPass(3, 'Dóra', 'dora@example.com');
check('fizetetlen bérletről nincs levél', 0, count($take()));
$m->markPassPaid((int) $mp['id']);
$m->markPassPaid((int) $mp['id']);
$got = $take();
check('bérlet: egy levél a foglalási linkkel', [1, []], [count($got), $has($got[0], '10 alkalom', '25 000 Ft, fizetve a helyszínen', 'Érvényes: ' . $clockNow->setTimezone($tz)->modify('+1 year')->format('Y. '), 'megmaradt alkalmak elvesznek', "https://pelda.hu/proba/orarend#berlet={$mp['token']}")]);
preg_match('#src="data:image/png;base64,([^"]+)"#', $got[0]['html'], $img);
check('a levélben QR-kép van az oktatói oldal címével', base64_encode(Qr::png("https://pelda.hu/proba/oktato/?berlet={$mp['token']}")), $img[1] ?? '');
// Fizetési mód: a választás még nem fizetés
$cs = $m->addSession(2, $local('+8 days 18:00'), 60, 9, 2500)['id'];
$on = $m->book($cs, key16(), 'Online Ottó', 'otto@example.com', 1, null, null, null, 'card', true);
check('online választás: fogja a helyet, de még nem érvényes, és nem megy levél', ['card', 'unpaid', 'pending', 0],
    [$on['method'], $on['payment_status'], $on['status'], count($take())]);
$m->checkoutPaid((int) $m->checkout((int) $on['id'], 'booking_id')['id'], 'stripe', 'pi_1');
check('fizetés után megy a levél', [], $has($take()[0], '2 500 Ft, fizetve online'));
$cash = $m->book($cs, key16(), 'Helyi Hédi', 'hedi@example.com', 1);
$m->markBookingPaid((int) $cash['id']);
check('az oktatói lista mutatja, ki mivel fizetett', ['Helyi Hédi' => 'manual', 'Online Ottó' => 'stripe'],
    array_column($find($cs)['bookings'], 'paid_by', 'name'));
check('a beolvasott foglalásnál is látszik', 'stripe', $m->bookingInfo($on['cancel_token'])['paid_by']);
$take();
$op = $m->orderPass(2, 'Online Ottó', 'otto@example.com', null, 'card', true);
check('online rendelt bérlet: fizetésig nincs levél, és nem használható', [0, 'card', null, 'pending', 0],
    [count($take()), ($i = $m->passInfo($op['token']))['method'], $i['paid_by'], $i['status'], (int) $i['balance']]);
$m->checkoutPaid((int) $m->checkout((int) $op['id'], 'pass_id')['id'], 'stripe', 'pi_2');
check('online fizetett bérlet levele az elállási tájékoztatóval', [], $has($take()[0], 'fizetve online', '/elallas/'));
check('a napi korlátba a bérletigény is beleszámít', 2, $m->recentBookings('otto@example.com'));
$lateId = $m->addSession(2, $local('+10 hours'), 60, 4, 2500)['id'];
$lb = $m->book($lateId, key16(), 'Dóra', 'dora@example.com', 1, null, $mp['token']);
check('24 órán belüli foglalás levele', [], $has($take()[0], 'még 9 alkalom maradt', 'kevesebb mint 24 óra'));
check('későn: előbb rákérdez, és nem mond le', ['late', 'confirmed'], [code(fn () => $m->cancel($lb['cancel_token'], false)), $m->bookingInfo($lb['cancel_token'])['status']]);
$m->cancel($lb['cancel_token'], true);
check('késői lemondás levele', [], $has($take()[0], 'nem jár vissza', 'Még 9 alkalmad van'));
$ib = $m->book($lateId, key16(), 'Dóra', 'dora@example.com', 1, null, $mp['token']);
$m->cancelByInstructor((int) $ib['id'], true);
check('oktatói törlés levele', [], $has($take()[1], 'töröltük', 'visszakerült 1 alkalom, így most 9'));
check('ismeretlen lemondó kód', 'no_booking', code(fn () => $m->bookingInfo('nincs')));

$m->withdraw('Dóra', 'DORA@example.com', '10 alkalmas bérlet');
check('elállás elismervénye a tartalommal és az időponttal', [], $has($take()[0], '10 alkalmas bérlet', 'dora@example.com', Letters::when($clockNow->setTimezone(new DateTimeZone('Europe/Budapest'))->format('Y-m-d H:i:s'))));
check('elállás hibás címmel', 'bad_contact', code(fn () => $m->withdraw('Dóra', 'nem-cim', 'bérlet')));
check('elállás a szerződés megnevezése nélkül', 'bad_value', code(fn () => $m->withdraw('Dóra', 'dora@example.com', ' ')));

$notice = $letters->bookingNotice($m->bookingInfo($on['cancel_token']), 'info@example.com');
check('foglalási értesítő az oldal gazdájának', ['info@example.com', []], [$notice['to'], $has($notice, 'Online Ottó', 'otto@example.com', '2 500 Ft')]);

$fail = fn () => throw new RuntimeException('SMTP hiba');
$fb = $m->book($lateId, key16(), 'Dóra', 'dora@example.com', 1);
$outbox->flush($fail);
check('küldési hiba: a foglalás megvan, a levél várakozik', ['confirmed', 1, 0], [$fb['status'], count($outbox->failed()), count($take())]);
$db->exec("UPDATE emails SET next_try_at = '2000-01-01'");
check('sikertelen levél később magától újra megy', [1, 0], [count($take()), count($outbox->failed())]);

// Megszakadt küldés: a levél talán elment, ezért magától nem mehet ki újra
$mailId = $m->addSession(2, $local('+5 days 18:00'), 60, 20, 2500)['id'];
$lastMail = fn () => (int) ($outbox->failed()[0]['id'] ?? 0);
foreach (['ismeretlen kimenetel' => fn () => throw new UnknownOutcome('nincs válasz'), 'leállt folyamat' => null] as $what => $how) {
    $m->book($mailId, key16(), 'Dóra', 'dora@example.com', 1);
    $how ? $outbox->flush($how) : $db->exec("UPDATE emails SET attempts = 1, next_try_at = NOW() + INTERVAL 1 DAY");
    check("$what: a most küldött levél még nem látszik elakadtnak", 0, count($outbox->failed()));
    $db->exec("UPDATE emails SET next_try_at = '2000-01-01'");
    check("$what: nem megy ki újra, de látszik", [0, 1, 1], [count($take()), count($outbox->failed()), (int) $outbox->failed()[0]['unknown']]);
    $outbox->retry($lastMail());
    check("$what: gombbal újraküldhető", [1, 0], [count($take()), count($outbox->failed())]);
}
$m->book($mailId, key16(), 'Dóra', 'dora@example.com', 1);
$db->exec('UPDATE emails SET created_at = created_at - INTERVAL 2 DAY');
check('egy napnál régebbi levél nem megy ki, de látszik', [0, 1], [count($take()), count($outbox->failed())]);
$outbox->retry($lastMail());
check('régi levél gombbal elküldhető', [1, 0], [count($take()), count($outbox->failed())]);
$m->book($mailId, key16(), 'Dóra', 'dora@example.com', 1);
$outbox->flush($fail);
$outbox->drop($lastMail());
check('elakadt levél törölhető', 0, (int) $scalar('SELECT COUNT(*) FROM emails'));
$db->exec('RENAME TABLE emails TO emails_x');
check('hiányzó emails tábla mellett is lehet foglalni', 'ok', code(fn () => $m->book($lateId, key16(), 'Dóra', 'dora@example.com', 1)));
$db->exec('RENAME TABLE emails_x TO emails');

// Megőrzési idő: egy év után törlődik, ami már nem kell
$clockNow = new DateTimeImmutable('+2 years 12:00', $tz);
$old = $s->addSession(2, $local('+2 years +1 day 18:00'), 60, 9, 2500)['id'];
$live = paidPass(3);
$used = paidPass(1);
$s->book($old, key16(), 'Bérletes', 'berletes@example.com', 1, null, $live['token']);
$s->book($old, key16(), 'Bérletes', 'berletes@example.com', 1, null, $used['token']);
$gone = $s->book($old, key16(), 'Régi Rita', 'rita@example.com', 1);
$s->markBookingPaid((int) $gone['id']);
$net = $s->book($old, key16(), 'Régi Rita', 'rita@example.com', 1, null, null, null, 'card');
$s->markBookingPaid((int) $net['id'], 'stripe', 'pi_regi');
$pend = $s->orderPass(1, 'Régi Rita', 'rita@example.com');
$count = fn (string $sql) => (int) $db->query("SELECT COUNT(*) FROM $sql")->fetchColumn();
$clockNow = new DateTimeImmutable('+3 years 12:00', $tz);
$s->purge();
check('egy éven belüli foglalás megmarad', 4, $count("bookings WHERE session_id = $old"));
$clockNow = new DateTimeImmutable('+3 years +3 days 12:00', $tz);
$s->purge();
check('egy év után a foglalás és a gazdátlan vendég törlődik', [0, 0], [$count("bookings WHERE session_id = $old"), $count("customers WHERE email = 'rita@example.com'")]);
check('a használható bérlet és az egyenlege megmarad', 9, (int) $s->passInfo($live['token'])['balance']);
check('az elfogyott és a ki nem fizetett bérlet törlődik', 0, $count("passes WHERE id IN ({$used['id']}, {$pend['id']})"));
check('az online befizetés név nélkül megmarad, a kézi nem', [1, 0],
    [$count("payments WHERE provider_ref = 'pi_regi' AND booking_id IS NULL"), $count("payments WHERE source = 'manual' AND booking_id IS NULL AND pass_id IS NULL")]);
check('másodszorra nincs mit törölni', ['bookings' => 0, 'passes' => 0, 'customers' => 0], $s->purge());
$clockNow = $realNow;

// Online fizetés: a Stripe helyett egy utánzat, amely ugyanazokat a válaszokat adja
$stripe = []; $calls = []; $down = false;
$fake = function (string $method, string $path, array $p = [], ?string $key = null) use (&$stripe, &$calls, &$down): array {
    $calls[] = "$method $path";
    if ($down) {
        throw new StripeError('nem érhető el');
    }
    if ($path === 'checkout/sessions') {
        $id = 'cs_test_' . substr($key, 0, 12);
        return $stripe[$id] ??= ['id' => $id, 'url' => "https://stripe.pelda/$id", 'status' => 'open', 'payment_status' => 'unpaid',
            'payment_intent' => null, 'params' => $p];
    }
    if ($path === 'refunds') {
        return ['id' => 're_1', 'for' => $p['payment_intent']];
    }
    preg_match('#^checkout/sessions/([^/]+)(/expire)?$#', $path, $x);
    $s = $stripe[$x[1]] ?? throw new StripeError('nincs ilyen', 404);
    if ($x[2] ?? '') {
        $s['status'] === 'open' || throw new StripeError('már nem nyitott', 400);
        $stripe[$x[1]]['status'] = 'expired';
    }
    return $stripe[$x[1]];
};
$pay = new Payments($m, $fake, 'https://pelda.hu/proba');
$guestPays = function (array $c) use (&$stripe) {
    $id = $c['provider_ref'];
    $stripe[$id] = ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => "pi_$id"] + $stripe[$id];
};
$co = fn (array $b) => $m->checkout((int) $b['id'], 'booking_id');
$state = fn (array $b) => array_values($db->query("SELECT status, payment_status FROM bookings WHERE id = {$b['id']}")->fetch());
$card = fn (int $sid, string $who, ?string $key = null) => $m->book($sid, $key ?? key16(), $who, md5($who) . '@example.com', 1, null, null, null, 'card', true);
$take();

$ps = $m->addSession(2, $local('+9 days 18:00'), 60, 2, 2500)['id'];
$k = key16();
$b1 = $card($ps, 'Panna', $k);
$url = $pay->start($co($b1));
$params = $stripe[$co($b1)['provider_ref']]['params'];
check('a Stripe a forint százszorosát kapja', [250000, 'huf'], [$params['line_items'][0]['price_data']['unit_amount'], $params['line_items'][0]['price_data']['currency']]);
check('a fizetési határidő a Stripe 30 perces minimuma felett van', true, $params['expires_at'] - time() > 31 * 60);
check('dupla kattintás: ugyanaz a foglalás és ugyanaz a fizetési oldal', [$b1['id'], $url], [$card($ps, 'Panna', $k)['id'], $pay->start($co($b1))]);
$b2 = $card($ps, 'Réka');
$pay->start($co($b2));
check('a függő fizetés is foglalja a helyet', 'full', code(fn () => $m->book($ps, key16(), 'Z', 'z@example.com', 1)));
check('az oktató látja, de a férőhely nem mehet alá', [2, 'capacity_low'], [$find($ps)['taken'], code(fn () => $m->updateSession($ps, $local('+9 days 18:00'), 60, 1, 2500))]);
$pay->settle($co($b1));
check('fizetés nélkül visszatérve semmi nem változik', ['pending', 'unpaid'], $state($b1));
$guestPays($co($b1));
$pay->settle($co($b1));
$pay->settle($co($b1));
$got = $take();
check('fizetés: érvényes foglalás, egy befizetés, egy levél', [['confirmed', 'paid'], 1, 1],
    [$state($b1), (int) $scalar("SELECT COUNT(*) FROM payments WHERE booking_id = {$b1['id']} AND amount_huf = 2500"), count($got)]);
check('próba módban a levélben is látszik, hogy próba', [], $has($got[0], 'fizetve online (próba)'));
$pay->abandon($co($b2)['token']);
check('mégsem kéri: a hely felszabadul, levél nincs', [['cancelled', 'unpaid'], 'closed', 0, 1],
    [$state($b2), $co($b2)['status'], count($take()), $find($ps)['taken']]);
check('a félbehagyott foglalás nem látszik az oktatónak', ['Panna'], array_column($find($ps)['bookings'], 'name'));

// Fizetett, de becsukta az ablakot; illetve otthagyta a fizetést
$b3 = $card($ps, 'Sára');
$pay->start($co($b3));
$pay->sweep();
check('a friss fizetést még nem kérdezzük', ['pending', 'unpaid'], $state($b3));
$guestPays($co($b3));
$clockNow = $realNow->modify('+3 minutes');
$pay->sweep();
check('visszatérés nélkül is rögzül', ['confirmed', 'paid'], $state($b3));
$clockNow = $realNow;
$m->cancelByInstructor((int) $b3['id'], true);
check('visszajáró pénz', 'refund_due', $state($b3)[1]);
$pay->refund((int) $b3['id']);
check('visszaküldve a kártyára, másodszor nem', ['refunded', 'changed', 1],
    [$state($b3)[1], code(fn () => $pay->refund((int) $b3['id'])), count(array_keys($calls, 'POST refunds'))]);
$b3b = $card($ps, 'Másik oldalon fizető');
$m->checkoutPaid((int) $co($b3b)['id'], 'stripe', 'pi_masik');
$m->cancelByInstructor((int) $b3b['id'], true);
check('más módban indított fizetést nem küld vissza', ['other_mode', 'refund_due'],
    [code(fn () => $pay->refund((int) $b3b['id'])), $state($b3b)[1]]);

$b4 = $card($ps, 'Teri');
$pay->start($co($b4));
$clockNow = $realNow->modify('+40 minutes');
(new Payments($m, $fake, '', true))->sweep();
check('az élő oldal nem nyúl a próbaoldal fizetéséhez', ['pending', 'unpaid'], $state($b4));
$pay->sweep();
check('lejárt fizetési idő: a hely felszabadul', ['cancelled', 'unpaid'], $state($b4));
$clockNow = $realNow;
$take();

// Az óra fizetés közben marad el
$b5 = $card($ps, 'Vali');
$pay->start($co($b5));
$m->cancelSession($ps);
$guestPays($co($b5));
$take();
$pay->settle($co($b5));
check('közben elmaradt óra kifizetve: visszajár, és levél megy róla', [['cancelled', 'refund_due'], []], [$state($b5), $has($take()[0], 'visszajár, visszaküldjük')]);

$ns = $m->addSession(2, $local('+9 days 20:00'), 60, 5, 2500)['id'];
$down = true;
$b6 = $card($ns, 'Zita');
check('a Stripe nem érhető el: hiba, és a hely felszabadul', ['pay_failed', ['cancelled', 'unpaid']], [code(fn () => $pay->start($co($b6))), $state($b6)]);
$down = false;
check('30 percen belül kezdődő órára nincs online fizetés', 'card_late', code(fn () => $card($m->addSession(2, $local('+20 minutes'), 60, 5, 2500)['id'], 'Kati')));
$pp = $m->orderPass(3, 'Dóra', 'dora@example.com', null, 'card', true);
$pay->start($m->checkout((int) $pp['id'], 'pass_id'));
$guestPays($m->checkout((int) $pp['id'], 'pass_id'));
$pay->settle($m->checkout((int) $pp['id'], 'pass_id'));
$pay->settle($m->checkout((int) $pp['id'], 'pass_id'));
check('bérlet online: 10 alkalom egyszer jóváírva', ['active', 10, 'stripe-proba'], [($i = $m->passInfo($pp['token']))['status'], (int) $i['balance'], $i['paid_by']]);
$px = $m->orderPass(3, 'Dóra', 'dora@example.com', null, 'card', true);
$pay->start($m->checkout((int) $px['id'], 'pass_id'));
$pay->abandon($m->checkout((int) $px['id'], 'pass_id')['token']);
check('félbehagyott bérletvásárlás nem látszik a listában', false, in_array($px['id'], array_column($m->passList(), 'id'), true));

// Versenyhelyzet: külön PHP folyamatok egyszerre
check('30 egyidejű foglalás 5 helyre', ['full' => 25, 'ok' => 5], race(30, [session('+4 days', 5)]));
$p5 = paidPass(3);
check('24 egyidejű levonás 10 alkalomból, 3 különböző óra', ['ok' => 10, 'pass_empty' => 14],
    race(24, [session('+4 days', 50), session('+4 days', 50), session('+4 days', 50)], $p5['token']));
check('a bérlet egyenlege 0', 0, (int) $s->passInfo($p5['token'])['balance']);

echo $failed ? "\n$failed HIBA\n" : "\nMinden teszt rendben\n";
exit($failed ? 1 : 0);
