<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

define('SECURE', !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true));

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
session_set_cookie_params([
    'httponly' => true,
    // Lax, mert a QR-kódot a telefon kamerája nyitja meg, és a bejelentkezésnek ilyenkor is élnie kell.
    // Az űrlapokat a csrf mező védi, a megnyitás (GET) semmit nem módosít.
    'samesite' => 'Lax',
    'secure'   => SECURE,
]);
session_name('oktato');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

const TABS = ['orak' => 'Órák', 'berletek' => 'Bérletek', 'beallitasok' => 'Beállítások'];
const ERRORS = [
    'already_in'   => 'Ezt a foglalást már beolvasták, másodszor nem használható fel.',
    'booking_cancelled' => 'Ezt a foglalást lemondták.',
    'bad_contact'  => 'Hiányzó név vagy hibás email cím.',
    'bad_value'    => 'Valamelyik mező hibás vagy üres.',
    'bad_time'     => 'Az időpontnak a jövőben kell lennie.',
    'bad_seats'    => 'Egyszerre ennyi fő nem vehető fel.',
    'changed'      => 'Az egyenleg vagy a foglalás közben megváltozott, ezért most nem módosítottam semmit. Nézd meg az új adatokat!',
    'card_off'     => 'Az online fizetés nincs beállítva.',
    'other_mode'   => 'Ezt a befizetést a másik oldalon (élő vagy próba) lehet visszaküldeni.',
    'capacity_low' => 'Ennél már többen foglaltak erre az órára.',
    'mail_off'     => 'A levélküldés még nincs beállítva a config.php fájlban.',
    'closed'       => 'Ez az óra már elkezdődött vagy elmarad.',
    'duplicate'    => 'Ilyen már van (azonos név vagy azonos időpont).',
    'full'         => 'Nincs ennyi szabad hely.',
    'not_today'    => 'Ez az óra nem ma van, vagy elmarad.',
    'pass_empty'   => 'Nincs elég alkalom a bérleten.',
    'pass_expired' => 'A bérlet az óra napján már nem érvényes.',
    'pass_invalid' => 'Ez a bérlet nem használható.',
];

const REMEMBER_DAYS = 30;

/** A "maradjak belépve" süti értéke. A jelszó megváltoztatása minden eszközt kiléptet. */
function rememberValue(int $until): string
{
    $c = config();
    return $until . '.' . hash_hmac('sha256', "oktato|$until", $c['admin_password'] . '|' . $c['password']);
}

function remembered(): bool
{
    $value = $_COOKIE['oktato_marad'] ?? '';
    return is_string($value) && strlen((string) config()['admin_password']) >= 12
        && (int) $value > time() && hash_equals(rememberValue((int) $value), $value);
}

function setRemember(bool $on): void
{
    $until = $on ? time() + REMEMBER_DAYS * 86400 : 1;
    setcookie('oktato_marad', $on ? rememberValue($until) : '', [
        'expires' => $until, 'path' => rtrim(dirname($_SERVER['SCRIPT_NAME']), '/') . '/',
        'httponly' => true, 'samesite' => 'Lax', 'secure' => SECURE,
    ]);
}

function logIn(): void
{
    session_regenerate_id(true);
    $_SESSION['ok'] = true;
    studio()->generateSessions(8); // mindig legyen nyolc hétre előre órarend
}

/** Végrehajt egy műveletet, és visszaadja az oktatónak szóló üzenetet. */
function perform(string $action, int $id): string
{
    $s = studio();
    $text = fn (string $k) => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $num = fn (string $k) => preg_match('/^\d{1,9}$/', $text($k)) ? (int) $text($k) : throw new RuleViolation('bad_value');
    $terms = fn () => [$num('duration'), $num('capacity'), $num('price')];

    $mail = mailConfig() !== null;

    switch ($action) {
        case 'booking_paid':
            $s->markBookingPaid($id);
            return 'Rögzítve: helyben fizetett.';
        case 'booking_refund':
            $s->refundable($id)['source'] === 'manual' ? $s->markRefunded($id) : payments()->refund($id);
            return 'Rögzítve, a pénz visszajárt a vendégnek.';
        case 'booking_in':
            $b = $s->checkIn($id, isset($_POST['paid']));
            return "Rendben, {$b['name']} megjött." . ($b['payment_status'] === 'paid' ? ' A foglalás ki van fizetve.' : ' Még nem fizetett!');
        case 'booking_in_undo':
            $s->undoCheckIn($id);
            return 'Visszavonva, a vendég nincs megérkezettnek jelölve.';
        case 'booking_cancel':
            $s->cancelByInstructor($id, isset($_POST['refund']));
            return 'Foglalás törölve, a hely felszabadult.' . ($mail ? ' A vendég emailt kap róla.' : '');
        case 'booking_add':
            [$name, $email, $token] = [$text('name'), $text('email'), null];
            if ($text('pass') !== '') {
                $pass = array_column($s->passList(), null, 'id')[$num('pass')] ?? throw new RuleViolation('pass_invalid');
                $token = $pass['token'];
                $name = $name ?: $pass['name'];
                $email = $email ?: $pass['email'];
            }
            $s->book($id, $text('request_key'), $name, $email, 1, $text('phone') ?: null, $token);
            return 'Vendég felvéve.' . ($mail ? ' Emailben kap visszaigazolást.' : '');
        case 'session_cancel':
            $n = count($s->cancelSession($id));
            return 'Az óra elmarad, az órarendben pirossal látszik.' . ($n ? " $n foglalás törölve, minden visszajár. " . ($mail ? 'A vendégek emailt kapnak róla.' : 'Értesítsd a vendégeket!') : '');
        case 'session_restore':
            $s->changeCancelled($id, 'open');
            return 'Az óra mégis meglesz, újra lehet rá foglalni. A korábban törölt foglalások nem kerültek vissza, ezeknek a vendégeknek szólj!';
        case 'session_hide':
            $s->changeCancelled($id, 'hidden');
            return 'Az óra lekerült az órarendről.';
        case 'session_save':
            $r = $s->updateSession($id, $text('starts_at'), ...$terms());
            return 'Óra módosítva.' . ($r['moved'] && $r['taken'] ? ' Az időpont változott, ' . ($mail ? 'a vendégek emailt kapnak róla.' : 'értesítsd a vendégeket!') : '');
        case 'session_add':
            $s->addSession($num('location'), $text('starts_at'), ...$terms());
            return 'Új óra felvéve.';
        case 'rule_save':
            $r = $s->saveRule($id, $id ? 0 : $num('location'), $num('weekday'), substr($text('start_time'), 0, 5),
                ...[...$terms(), isset($_POST['active'])]);
            return 'Heti óra mentve.' . ($r['kept'] ? " {$r['kept']} órát nem módosítottam, mert van rá foglalás vagy egyedi beállítása. Ezeket az Órák lapon egyenként tudod." : '');
        case 'rule_delete':
            $r = $s->deleteRule($id);
            return 'Heti óra törölve.' . ($r['kept'] ? " {$r['kept']} órát meghagytam, mert van rá foglalás. Ha ezek is elmaradnak, az Órák lapon egyenként jelöld őket elmaradónak, és a vendégek értesítést kapnak." : '');
        case 'location_save':
            $s->saveLocation($id, $text('name'), $text('address'));
            return 'Helyszín mentve.';
        case 'type_save':
            $s->savePassType($id, $text('name'), $num('credits'), $num('price'),
                $text('validity_days') === '' ? null : $num('validity_days'), isset($_POST['active']));
            return 'Bérletfajta mentve.';
        case 'pass_new':
            $s->orderPass($num('type'), $text('name'), $text('email'), $text('phone') ?: null);
            return 'Bérlet felvéve. Fizetés után koppints a Helyben kifizette gombra.';
        case 'pass_paid':
            $s->markPassPaid($id);
            return 'A bérlet fizetve, használható.' . ($mail ? ' A vendég emailben megkapja a foglalási linkjét.' : '');
        case 'pass_use':
            // Az érték: "f12" = a 12-es foglalás fizetése, "o7" = felvétel a 7-es órára, "" = óra nélkül.
            $target = $text('target');
            if (!preg_match('/^(?:([fo])(\d{1,9}))?$/', $target, $t)) {
                throw new RuleViolation('bad_value');
            }
            $kind = $t[1] ?? '';
            $r = $s->usePass($text('token'), $num('expected'), $kind === 'f' ? 1 : $num('count'),
                $kind === 'o' ? (int) $t[2] : null, $kind === 'f' ? (int) $t[2] : null);
            return "Levonva: {$r['count']} alkalom. Maradt: {$r['balance']} alkalom.";
        case 'pass_mail':
            $mail || throw new RuleViolation('mail_off');
            $pass = array_column($s->passList(), null, 'id')[$id] ?? throw new RuleViolation('pass_invalid');
            $pass['status'] === 'active' || throw new RuleViolation('pass_invalid');
            queueLetter('pass_paid', $pass);
            return 'A QR-kódot elküldöm emailben ide: ' . $pass['email'];
        case 'pass_adjust':
            $s->adjustPass($id, $num('balance'), $text('valid_until') ?: null);
            return 'Bérlet módosítva.';
        case 'mail_test':
            $c = mailConfig() ?? throw new RuleViolation('mail_off');
            try {
                smtpSender()(['to' => $c['user'], 'subject' => 'Próbalevél a foglalási rendszerből',
                    'text' => 'Ha ezt olvasod, a levélküldés működik.', 'html' => '<p>Ha ezt olvasod, a levélküldés működik.</p>']);
            } catch (Throwable $e) {
                return 'A próbalevél nem ment el. A hiba: ' . $e->getMessage();
            }
            return 'A próbalevél elment ide: ' . $c['user'];
        case 'mail_retry':
            (new Outbox(db()))->retry($id);
            return 'Újra megpróbálom elküldeni a levelet. Frissítsd az oldalt fél perc múlva!';
        case 'mail_drop':
            (new Outbox(db()))->drop($id);
            return 'A levél törölve, nem küldöm el.';
    }
    throw new RuleViolation('bad_value');
}

if (empty($_SESSION['ok']) && remembered()) {
    logIn();
}
$loggedIn = $_SESSION['ok'] ?? false;
// A QR-kódok ide mutatnak: ./?berlet=KÓD vagy ./?foglalas=KÓD
$scanned = fn (string $k) => is_string($_GET[$k] ?? null) && preg_match('/^[a-f0-9]{32}$/', $_GET[$k]) ? $_GET[$k] : '';
$passToken = $scanned('berlet');
$bookingToken = $passToken ? '' : $scanned('foglalas');
$tab = isset($_GET['lap'], TABS[$_GET['lap']]) ? $_GET['lap'] : 'orak';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
            $_SESSION['message'] = 'Az oldal lejárt, ezért nem mentettem. Próbáld újra!';
        } elseif (!$loggedIn) {
            $password = (string) config()['admin_password'];
            if (strlen($password) >= 12 && hash_equals($password, (string) ($_POST['password'] ?? ''))) {
                logIn();
                setRemember(isset($_POST['remember']));
            } else {
                sleep(1);
                $_SESSION['message'] = 'Hibás jelszó.';
            }
        } elseif ($action === 'logout') {
            $_SESSION = [];
            setRemember(false);
        } else {
            $_SESSION['message'] = perform($action, $id);
        }
    } catch (StripeError $e) {
        error_log((string) $e);
        $_SESSION['message'] = 'A pénzt nem sikerült visszaküldeni. A Stripe válasza: ' . $e->getMessage();
    } catch (RuleViolation $e) {
        $_SESSION['message'] = 'Nem sikerült. ' . (ERRORS[$e->getMessage()] ?? $e->getMessage());
    }
    $open = (int) ($_POST['open'] ?? 0);
    header('Location: ./?' . match (true) {
        $passToken !== '' => "berlet=$passToken",
        $bookingToken !== '' => "foglalas=$bookingToken",
        default => "lap=$tab" . ($open ? "&nyitva=$open#ora-$open" : ''),
    }, true, 303);
    sendQueuedMail();
    exit;
}

$message = $_SESSION['message'] ?? '';
unset($_SESSION['message']);
$open = (int) ($_GET['nyitva'] ?? 0);
$failedMail = [];
if ($loggedIn && mailConfig()) {
    try {
        $failedMail = (new Outbox(db()))->failed();
    } catch (PDOException) {
        $message .= ' Hiányzik az emails tábla, ezért nem megy ki levél. Importáld a foglalas/sql/2-emailek.sql fájlt!';
    }
}
require __DIR__ . '/../foglalas/views/oktato.php';
if ($loggedIn) {
    purgeOldData();
    sendQueuedMail();
}
