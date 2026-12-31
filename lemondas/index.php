<?php
// A visszaigazoló levél lemondó linkje ide mutat. A megnyitás még nem mond le semmit,
// mert a levelezők előre megnyithatják a linkeket: csak a gomb (POST) mond le.
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');

function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }

$token = is_string($_GET['k'] ?? null) ? $_GET['k'] : '';
$b = null;
$error = '';
$done = false;
try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        try {
            studio()->cancel($token, isset($_POST['late']));
            $done = true;
        } catch (RuleViolation $e) {
            // 'late': az oldal megnyitása óta járt le a határidő, újra megkérdezzük. 'closed': lent látszik.
            if (!in_array($e->getMessage(), ['late', 'closed'], true)) {
                throw $e;
            }
        }
    }
    $b = studio()->bookingInfo($token);
} catch (RuleViolation) {
    http_response_code(404);
    $error = 'Ezt a foglalást nem találjuk. Kérlek nyisd meg újra a linket a visszaigazoló levélből!';
} catch (Throwable $e) {
    error_log((string) $e);
    http_response_code(500);
    $error = 'Most nem sikerült megnyitni a foglalást. Kérlek próbáld újra később, vagy hívj minket!';
}
$cancelled = $b && $b['status'] === 'cancelled';
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Foglalás lemondása – Énidőm Beával Pilates</title>
  <link rel="stylesheet" href="../style.css?v=9">
  <link rel="icon" href="../favicon.ico" type="image/x-icon">
  <style>
    main { max-width: 520px; margin: 0 auto; padding: 40px 20px 60px; }
    h1 { font-size: 28px; margin: 24px 0 16px; }
    p { margin: 14px 0; }
    .box { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 16px; margin: 16px 0; }
    .box strong, .box span { display: block; }
    .warn { background: #f6e6df; border-radius: 12px; padding: 14px; }
    button { min-height: 48px; padding: 12px 24px; font: inherit; border: 0; border-radius: 24px; background: #a4472f; color: #fff; cursor: pointer; }
    main a { color: var(--sage-deep); text-decoration: underline; }
  </style>
</head>
<body>
<main>
  <a href="../">ÉNIDŐM Beával Pilates</a>
  <h1><?= $cancelled ? 'Lemondott foglalás' : 'Foglalás lemondása' ?></h1>
  <?php if ($error): ?>
    <p class="warn" role="alert"><?= h($error) ?></p>
  <?php else: ?>
    <div class="box">
      <strong><?= h(Letters::when($b['starts_at'])) ?></strong>
      <span><?= h($b['location']) ?></span><span><?= h($b['address']) ?></span><?php if ($b['seats'] > 1): ?><span><?= h($b['seats']) ?> fő</span><?php endif ?>
    </div>
    <?php if ($cancelled): ?>
      <p role="status"><?= $done ? 'Lemondtad a foglalásodat, a helyed felszabadult.' . (mailConfig() ? ' Emailt is küldünk róla.' : '') : 'Ez a foglalás már le van mondva, nincs vele teendőd.' ?></p>
    <?php elseif ($b['started']): ?>
      <p>Ez az óra már elkezdődött, ezért nem mondható le.</p>
    <?php else: ?>
      <?php if ($b['late']): ?>
        <p class="warn">Az óráig már kevesebb mint <?= h($b['cancel_hours']) ?> óra van.
          <?= $b['method'] === 'pass' ? 'A bérletedről levont alkalom ezért nem jár vissza.' : ($b['payment_status'] === 'paid' ? 'A kifizetett óradíj ezért nem jár vissza.' : '') ?>
          A lemondással a helyed felszabadul más számára.</p>
      <?php else: ?>
        <p>Díjmentesen lemondhatod eddig: <strong><?= h(Letters::when($b['deadline'])) ?></strong>.<?= $b['method'] === 'pass' ? ' Az alkalom visszakerül a bérletedre.' : ($b['payment_status'] === 'paid' ? ' A kifizetett óradíj visszajár.' : '') ?></p>
      <?php endif ?>
      <form method="post"><?php if ($b['late']): ?><input type="hidden" name="late" value="1"><?php endif ?><button>Lemondom a foglalást</button></form>
    <?php endif ?>
  <?php endif ?>
  <p><a href="../orarend">Tovább az órarendhez</a></p>
</main>
</body>
</html>
<?php sendQueuedMail();
