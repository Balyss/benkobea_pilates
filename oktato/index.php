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

function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }
function ft(mixed $v): string { return number_format((int) $v, 0, ',', ' ') . ' Ft'; }
function csrf(): string { return '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'; }
function button(string $action, int $id, string $label): string
{
    return '<form method="post">' . csrf() . '<input type="hidden" name="id" value="' . $id . '">'
        . '<button name="action" value="' . h($action) . '">' . h($label) . '</button></form>';
}

$loggedIn = $_SESSION['ok'] ?? false;
$message = $_SESSION['message'] ?? '';
unset($_SESSION['message']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(403);
        exit('Lejárt űrlap, töltsd újra az oldalt.');
    }
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    try {
        if (!$loggedIn) {
            $password = (string) config()['admin_password'];
            if (strlen($password) >= 12 && hash_equals($password, (string) ($_POST['password'] ?? ''))) {
                session_regenerate_id(true);
                $_SESSION['ok'] = true;
            } else {
                sleep(1);
                $_SESSION['message'] = 'Hibás jelszó.';
            }
        } elseif ($action === 'logout') {
            $_SESSION = [];
        } elseif ($action === 'booking_paid') {
            studio()->markBookingPaid($id);
            $_SESSION['message'] = 'Az óra fizetettnek jelölve.';
        } elseif ($action === 'pass_paid') {
            studio()->markPassPaid($id);
            $_SESSION['message'] = 'A bérlet fizetve, használható.';
        } elseif ($action === 'generate') {
            $_SESSION['message'] = studio()->generateSessions(8) . ' új óra került az órarendbe.';
        } elseif ($action === 'pass_new') {
            studio()->orderPass($id, (string) $_POST['name'], (string) $_POST['email']);
            $_SESSION['message'] = 'Bérlet felvéve. Fizetés után jelöld fizetettnek.';
        }
    } catch (RuleViolation $e) {
        $_SESSION['message'] = $e->getMessage() === 'bad_contact' ? 'Hiányzó név vagy hibás email.' : 'Nem sikerült: ' . $e->getMessage();
    }
    header('Location: ./', true, 303);
    exit;
}
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Oktatói oldal</title>
  <link rel="stylesheet" href="../style.css">
  <style>
    main { max-width: 900px; margin: 0 auto; padding: 32px 16px; }
    h2 { margin: 36px 0 12px; }
    .item { display: flex; flex-wrap: wrap; gap: 8px 16px; align-items: center; justify-content: space-between; padding: 12px 0; border-bottom: 1px solid #ddd; }
    .item small { display: block; opacity: .75; overflow-wrap: anywhere; }
    button { padding: 10px 16px; cursor: pointer; }
    input, select { padding: 10px; font-size: 16px; max-width: 100%; }
    .new { display: flex; flex-wrap: wrap; gap: 8px; }
  </style>
</head>
<body>
<main>
<h1>Oktatói oldal</h1>
<?php if ($message): ?><p role="status"><strong><?= h($message) ?></strong></p><?php endif ?>
<?php if (!$loggedIn): ?>
  <form method="post"><?= csrf() ?>
    <label>Jelszó <input type="password" name="password" autocomplete="current-password" required autofocus></label>
    <button>Belépés</button>
  </form>
<?php else: $s = studio(); ?>
  <h2>Foglalások</h2>
  <?php $group = null; foreach ($s->bookingList() as $b):
      $g = substr($b['starts_at'], 0, 16) . ' · ' . $b['location'];
      if ($g !== $group): $group = $g; ?><h3><?= h($g) ?></h3><?php endif ?>
    <div class="item">
      <div><?= h($b['name']) ?>, <?= h($b['seats']) ?> fő
        <small><?= h(implode(' · ', array_filter([$b['email'], $b['phone'], $b['note']]))) ?></small></div>
      <div><?php
        if ($b['payment_status'] === 'refund_due') echo 'Lemondva, visszajár ' . ft($b['price_huf']);
        elseif ($b['method'] === 'pass') echo 'Bérletből';
        elseif ($b['payment_status'] === 'paid') echo 'Fizetve ✓';
        else echo ft($b['price_huf']), button('booking_paid', (int) $b['id'], 'Fizetettnek jelölés');
      ?></div>
    </div>
  <?php endforeach; if ($group === null) echo '<p>Még nincs foglalás.</p>' ?>

  <h2>Órarend</h2>
  <?= button('generate', 0, 'Órák létrehozása a következő 8 hétre') ?>

  <h2>Új bérlet</h2>
  <form method="post" class="new"><?= csrf() ?>
    <input name="name" placeholder="Név" maxlength="120" required>
    <input name="email" type="email" placeholder="Email" maxlength="190" required>
    <select name="id"><?php foreach ($s->passTypes() as $t): ?>
      <option value="<?= h($t['id']) ?>"><?= h($t['name']) ?>, <?= ft($t['price_huf']) ?></option>
    <?php endforeach ?></select>
    <button name="action" value="pass_new">Felvétel</button>
  </form>

  <h2>Bérletek</h2>
  <?php foreach ($s->passList() as $p): ?>
    <div class="item">
      <div><?= h($p['name']) ?>, <?= h($p['type']) ?><small><?= h($p['email']) ?></small>
        <?php if ($p['status'] === 'active'): ?><small>Foglalási link: <a href="../orarend.html#berlet=<?= h($p['token']) ?>">bérletes foglalás</a></small><?php endif ?></div>
      <div><?php
        if ($p['status'] === 'pending') echo ft($p['price_huf']), button('pass_paid', (int) $p['id'], 'Fizetettnek jelölés');
        else echo h($p['balance']), ' / ', h($p['credits']), ' alkalom', $p['valid_until'] ? ', érvényes: ' . h($p['valid_until']) : ', nem jár le';
      ?></div>
    </div>
  <?php endforeach ?>
  <h2></h2>
  <?= button('logout', 0, 'Kilépés') ?>
<?php endif ?>
</main>
</body>
</html>
