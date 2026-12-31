<?php
// Ide tér vissza a vendég a fizetési oldalról, akár fizetett, akár nem. Az állapotot a fizetési szolgáltatótól kérdezzük meg.
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }

$token = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
$c = null;
$unsure = false;
try {
    $c = studio()->checkout($token);
    try {
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            payments()->abandon($token);
        } else {
            payments()->settle($c);
        }
    } catch (Throwable $e) {
        error_log((string) $e);
        $unsure = true;
    }
    $c = studio()->checkout($token);
} catch (RuleViolation) {
    http_response_code(404);
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    $c = null;
}
$isPass = $c && $c['pass_id'] !== null;
$back = $isPass ? 'berlet' : 'orarend';
$title = match (true) {
    !$c => 'Nem találjuk ezt a fizetést',
    $c['status'] === 'paid' => $c['booking_status'] === 'cancelled' ? 'A foglalásod nem érvényes' : 'Sikeres fizetés',
    $c['status'] === 'closed' => 'A fizetés nem történt meg',
    default => 'Még nem fizettél',
};
$mail = mailConfig() ? ' A visszaigazolást emailben küldjük. Ha pár percen belül nem látod, nézd meg a levélszemét mappát is.' : '';
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title><?= h($title) ?> – Énidőm Beával Pilates</title>
  <link rel="stylesheet" href="../style.css?v=9">
  <link rel="icon" href="../favicon.ico" type="image/x-icon">
  <style>
    main { max-width: 520px; margin: 0 auto; padding: 40px 20px 60px; }
    h1 { font-size: 28px; margin: 24px 0 16px; }
    p { margin: 14px 0; }
    .box { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px; margin: 16px 0; }
    .box strong, .box span { display: block; }
    .warn { background: #f6e6df; border-radius: 12px; padding: 14px; }
    .go, button { display: inline-block; min-height: 48px; padding: 12px 24px; font: inherit; border: 0; border-radius: 24px; background: var(--sage-deep); color: #fff; cursor: pointer; }
    button { background: var(--sand); color: inherit; }
    main a:not(.go) { color: var(--sage-deep); text-decoration: underline; }
  </style>
</head>
<body>
<main>
  <a href="../">ÉNIDŐM Beával Pilates</a>
  <h1><?= h($title) ?></h1>
  <?php if (!$c): ?>
    <p class="warn" role="alert">Kérlek nézd meg, kaptál-e visszaigazoló emailt. Ha fizettél, de nem kaptál, írj vagy hívj minket!</p>
  <?php else: ?>
    <div class="box">
      <?php if ($isPass): ?><strong>Pilates bérlet, <?= h($c['credits']) ?> alkalom</strong>
      <?php else: ?><strong><?= h(Letters::when($c['starts_at'])) ?></strong><span><?= h($c['location']) ?></span><span><?= h($c['address']) ?></span><?php endif ?>
      <span><?= h(number_format((int) $c['amount_huf'], 0, ',', ' ')) ?> Ft</span>
    </div>
    <?php if ($c['status'] === 'paid' && $c['booking_status'] === 'cancelled'): ?>
      <?php if ($c['payment_status'] === 'refunded'): ?><p role="status">A pénzt visszaküldtük arra a bankkártyára, amellyel fizettél.</p>
      <?php elseif ($c['payment_status'] === 'refund_due'): ?><p role="status">Ezt a foglalást lemondták, vagy az óra elmarad. A kifizetett összeget visszaküldjük arra a bankkártyára, amellyel fizettél.</p>
      <?php else: ?><p role="status">Ezt a foglalást lemondták.</p><?php endif ?>
    <?php elseif ($c['status'] === 'paid'): ?>
      <p role="status"><?= ($isPass ? 'Köszönjük, a bérleted ki van fizetve, máris használhatod!' : 'Köszönjük, a helyed le van foglalva és ki van fizetve!') . h($mail) ?></p>
      <?php if ($isPass): ?><p><a class="go" href="../orarend#berlet=<?= h($c['pass_token']) ?>">Foglalás a bérletemmel</a></p><?php endif ?>
    <?php elseif ($c['status'] === 'closed'): ?>
      <p role="status">Nem vontunk le pénzt a kártyádról.<?= $isPass ? '' : ' A helyed felszabadult.' ?></p>
      <p><a class="go" href="../<?= $back ?>"><?= $isPass ? 'Vissza a bérletekhez' : 'Új foglalás' ?></a></p>
    <?php elseif ($unsure): ?>
      <p class="warn" role="alert">Most nem tudjuk ellenőrizni a fizetést. Ha fizettél, nincs teendőd: amint látjuk, visszaigazoló emailt küldünk. Kérlek ne fizess még egyszer!</p>
      <p><a class="go" href="./?k=<?= h($token) ?>">Ellenőrzés újra</a></p>
    <?php else: ?>
      <p role="status"><?= $isPass ? 'A rendelésedet' : 'A helyedet' ?> eddig tartjuk fenn: <strong><?= h(substr($c['expires_at'], 11, 5)) ?></strong>.</p>
      <?php if ($c['url']): ?><p><a class="go" href="<?= h($c['url']) ?>">Tovább a fizetéshez</a></p><?php endif ?>
      <form method="post"><button>Mégsem kérem</button></form>
    <?php endif ?>
  <?php endif ?>
  <p><a href="../orarend">Tovább az órarendhez</a></p>
</main>
</body>
</html>
<?php sendQueuedMail();
