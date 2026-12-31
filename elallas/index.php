<?php
// Elállás a weboldalon rendelt bérlettől (45/2014. Korm. rendelet 22. §). Csak levelet küld, a bérletet nem módosítja.
declare(strict_types=1);
require __DIR__ . '/../foglalas/bootstrap.php';

header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

const MAX_PER_DAY = 30;

function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }

/** Napi korlát az egész oldalra, hogy a levélküldést ne lehessen elárasztani. */
function underLimit(): bool
{
    $file = @fopen(sys_get_temp_dir() . '/elallas-' . md5(__DIR__) . '-' . date('Ymd'), 'c+');
    if (!$file) {
        return true;
    }
    flock($file, LOCK_EX);
    $count = (int) stream_get_contents($file);
    if ($count < MAX_PER_DAY) {
        rewind($file);
        fwrite($file, (string) ($count + 1));
    }
    fclose($file);
    return $count < MAX_PER_DAY;
}

$in = [];
foreach (['name', 'email', 'contract', 'other'] as $key) {
    $in[$key] = is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
}
// A választható szerződések. Ha a lista nem tölthető be, az Egyéb még mindig ott van, mert a nyilatkozatot fogadni kell.
$options = [];
try {
    foreach (studio()->passTypes() as $t) {
        if ($t['active']) {
            $options[] = "{$t['credits']} alkalmas bérlet";
        }
    }
} catch (Throwable $e) {
    error_log((string) $e);
}
$options[] = 'Online tagság';
$contact = 'info@enidombeaval.hu, +36 70 905 6148';
$done = false;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!mailConfig() || !underLimit()) {
            throw new RuntimeException('Elállás: nincs levélküldés, vagy betelt a napi korlát');
        }
        studio()->withdraw($in['name'], $in['email'], in_array($in['contract'], $options, true) ? $in['contract'] : $in['other']);
        $done = true;
    } catch (RuleViolation) {
        $error = 'Kérlek ellenőrizd a neved, az email címed és azt, hogy mitől állsz el!';
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        $error = "Most nem sikerült elküldeni a nyilatkozatot. Kérlek írd meg emailben vagy hívj minket: $contact";
    }
}
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Elállás a szerződéstől – Énidőm Beával Pilates</title>
  <link rel="stylesheet" href="../style.css?v=8">
  <link rel="icon" href="../favicon.ico" type="image/x-icon">
  <style>
    main { max-width: 520px; margin: 0 auto; padding: 40px 20px 60px; }
    h1 { font-size: 28px; margin: 24px 0 16px; }
    main p { margin: 14px 0; }
    .warn { background: #f6e6df; border-radius: 12px; padding: 14px; }
    select { appearance: auto !important; }
    main a { color: var(--sage-deep); text-decoration: underline; }
  </style>
</head>
<body>
<main>
  <a href="../index.html">ÉNIDŐM Beával Pilates</a>
  <h1>Elállás a szerződéstől</h1>
  <?php if ($done): ?>
    <p role="status">Megkaptuk a nyilatkozatodat (<?= h(Letters::when((new DateTimeImmutable('now', new DateTimeZone('Europe/Budapest')))->format('Y-m-d H:i:s'))) ?>).</p>
    <p>Ha ezzel az email címmel rendeltél bérletet, pár percen belül emailben is elküldjük az átvétel elismerését. Ha nem érkezik meg, nézd meg a levélszemét mappát, vagy írj nekünk: <?= h($contact) ?></p>
  <?php else: ?>
    <p>A weboldalon rendelt bérlettől a rendeléstől számított 14 napon belül indoklás nélkül elállhatsz. Ha már használtad, csak a felhasznált alkalmak árát kell kifizetned. Részletek az <a href="../aszf.html">ÁSZF 5. pontjában</a>.</p>
    <p>Egy lefoglalt órát nem itt, hanem a visszaigazoló emailben lévő gombbal mondhatsz le.</p>
    <?php if ($error): ?><p class="warn" role="alert"><?= h($error) ?></p><?php endif ?>
    <form method="post">
      <div class="form-group">
        <label for="name">Teljes neved <span class="req">*</span></label>
        <input type="text" id="name" name="name" maxlength="120" required value="<?= h($in['name']) ?>">
      </div>
      <div class="form-group">
        <label for="email">Email cím, amivel rendeltél <span class="req">*</span></label>
        <input type="email" id="email" name="email" maxlength="190" required value="<?= h($in['email']) ?>">
      </div>
      <div class="form-group">
        <label for="contract">Mitől állsz el? <span class="req">*</span></label>
        <select id="contract" name="contract" required>
          <option value="">Válassz!</option>
          <?php foreach ([...$options, 'Egyéb'] as $o): ?><option<?= $in['contract'] === $o ? ' selected' : '' ?>><?= h($o) ?></option><?php endforeach ?>
        </select>
      </div>
      <div class="form-group" id="otherBox">
        <label for="other">Írd ide, mitől állsz el <span class="req">*</span></label>
        <input type="text" id="other" name="other" maxlength="200" value="<?= h($in['other']) ?>">
      </div>
      <p class="form-legal">Az adataidat az <a href="../adatkezeles.html" target="_blank">adatkezelési tájékoztató</a> szerint kezeljük.</p>
      <button class="form-submit">Elállás megerősítése</button>
    </form>
    <script>
      // A szövegmező csak az Egyéb választásakor kell; JavaScript nélkül mindig látszik.
      const contract = document.getElementById("contract");
      const update = () => {
        const other = contract.value === "Egyéb";
        document.getElementById("otherBox").hidden = !other;
        document.getElementById("other").required = other;
      };
      contract.addEventListener("change", update);
      update();
    </script>
  <?php endif ?>
</main>
</body>
</html>
<?php sendQueuedMail();
