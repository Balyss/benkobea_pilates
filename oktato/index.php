<?php
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
session_set_cookie_params([
    'httponly' => true,
    'samesite' => 'Strict',
    'secure'   => !in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true),
]);
session_name('oktato');
session_start();
$_SESSION['csrf'] ??= bin2hex(random_bytes(16));

const TABS = ['orak' => 'Órák', 'berletek' => 'Bérletek', 'beallitasok' => 'Beállítások'];
const ERRORS = [
    'bad_contact'  => 'Hiányzó név vagy hibás email cím.',
    'bad_value'    => 'Valamelyik mező hibás vagy üres.',
    'bad_time'     => 'Az időpontnak a jövőben kell lennie.',
    'bad_seats'    => 'Egyszerre ennyi fő nem vehető fel.',
    'capacity_low' => 'Ennél már többen foglaltak erre az órára.',
    'closed'       => 'Ez az óra már elkezdődött vagy elmarad.',
    'duplicate'    => 'Ilyen már van (azonos név vagy azonos időpont).',
    'full'         => 'Nincs ennyi szabad hely.',
    'pass_empty'   => 'Nincs elég alkalom a bérleten.',
    'pass_expired' => 'A bérlet az óra napján már nem érvényes.',
    'pass_invalid' => 'Ez a bérlet nem használható.',
];

/** Végrehajt egy műveletet, és visszaadja az oktatónak szóló üzenetet. */
function perform(string $action, int $id): string
{
    $s = studio();
    $text = fn (string $k) => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
    $num = fn (string $k) => preg_match('/^\d{1,9}$/', $text($k)) ? (int) $text($k) : throw new RuleViolation('bad_value');
    $terms = fn () => [$num('duration'), $num('capacity'), $num('price')];

    switch ($action) {
        case 'booking_paid':
            $s->markBookingPaid($id);
            return 'Fizetettnek jelölve.';
        case 'booking_cancel':
            $s->cancelByInstructor($id, isset($_POST['refund']));
            return 'Foglalás törölve, a hely felszabadult.';
        case 'booking_add':
            [$name, $email, $token] = [$text('name'), $text('email'), null];
            if ($text('pass') !== '') {
                $pass = array_column($s->passList(), null, 'id')[$num('pass')] ?? throw new RuleViolation('pass_invalid');
                $token = $pass['token'];
                $name = $name ?: $pass['name'];
                $email = $email ?: $pass['email'];
            }
            $s->book($id, $text('request_key'), $name, $email, $num('seats'), $text('phone') ?: null, $token);
            return 'Vendég felvéve.';
        case 'session_cancel':
            $n = count($s->cancelSession($id));
            return 'Az óra elmarad.' . ($n ? " $n foglalás törölve, minden visszajár. Értesítsd a vendégeket!" : '');
        case 'session_save':
            $r = $s->updateSession($id, $text('starts_at'), ...$terms());
            return 'Óra módosítva.' . ($r['moved'] && $r['taken'] ? ' Az időpont változott, értesítsd a vendégeket!' : '');
        case 'session_add':
            $s->addSession($num('location'), $text('starts_at'), ...$terms());
            return 'Új óra felvéve.';
        case 'rule_save':
            $r = $s->saveRule($id, $id ? 0 : $num('location'), $num('weekday'), substr($text('start_time'), 0, 5),
                ...[...$terms(), isset($_POST['active'])]);
            return 'Heti óra mentve.' . ($r['kept'] ? " {$r['kept']} órát nem módosítottam, mert van rá foglalás vagy egyedi beállítása. Ezeket az Órák lapon egyenként tudod." : '');
        case 'location_save':
            $s->saveLocation($id, $text('name'), $text('address'));
            return 'Helyszín mentve.';
        case 'type_save':
            $s->savePassType($id, $text('name'), $num('credits'), $num('price'),
                $text('validity_days') === '' ? null : $num('validity_days'), isset($_POST['active']));
            return 'Bérletfajta mentve.';
        case 'pass_new':
            $s->orderPass($num('type'), $text('name'), $text('email'), $text('phone') ?: null);
            return 'Bérlet felvéve. Fizetés után jelöld fizetettnek.';
        case 'pass_paid':
            $s->markPassPaid($id);
            return 'A bérlet fizetve, használható.';
        case 'pass_adjust':
            $s->adjustPass($id, $num('balance'), $text('valid_until') ?: null);
            return 'Bérlet módosítva.';
    }
    throw new RuleViolation('bad_value');
}

$loggedIn = $_SESSION['ok'] ?? false;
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
                session_regenerate_id(true);
                $_SESSION['ok'] = true;
                studio()->generateSessions(8); // mindig legyen nyolc hétre előre órarend
            } else {
                sleep(1);
                $_SESSION['message'] = 'Hibás jelszó.';
            }
        } elseif ($action === 'logout') {
            $_SESSION = [];
        } else {
            $_SESSION['message'] = perform($action, $id);
        }
    } catch (RuleViolation $e) {
        $_SESSION['message'] = 'Nem sikerült. ' . (ERRORS[$e->getMessage()] ?? $e->getMessage());
    }
    $open = (int) ($_POST['open'] ?? 0);
    header("Location: ./?lap=$tab" . ($open ? "&nyitva=$open#ora-$open" : ''), true, 303);
    exit;
}

$message = $_SESSION['message'] ?? '';
unset($_SESSION['message']);
$open = (int) ($_GET['nyitva'] ?? 0);
require __DIR__ . '/../foglalas/views/oktato.php';
