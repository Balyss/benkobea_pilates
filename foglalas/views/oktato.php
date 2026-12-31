<?php
declare(strict_types=1);
/** @var bool $loggedIn @var string $tab @var string $message @var int $open @var array $failedMail @var string $passToken @var string $bookingToken */

const DAYS = [1 => 'hétfő', 'kedd', 'szerda', 'csütörtök', 'péntek', 'szombat', 'vasárnap'];
const MONTHS = [1 => 'jan.', 'febr.', 'márc.', 'ápr.', 'máj.', 'jún.', 'júl.', 'aug.', 'szept.', 'okt.', 'nov.', 'dec.'];

function h(mixed $v): string { return htmlspecialchars((string) $v, ENT_QUOTES); }
function ft(mixed $v): string { return number_format((int) $v, 0, ',', ' ') . ' Ft'; }
function when(string $sql): string
{
    $t = new DateTimeImmutable($sql);
    return MONTHS[(int) $t->format('n')] . $t->format(' j. ') . DAYS[(int) $t->format('N')] . $t->format(' H:i');
}
function day(string $sql): string
{
    $t = new DateTimeImmutable($sql);
    return $t->format('Y. ') . MONTHS[(int) $t->format('n')] . $t->format(' j.');
}
/** Hogyan fizetett, vagy hogyan szeretne fizetni a vendég. A paid_by a befizetés forrása, a manual a helyszíni. */
function payment(array $x, bool $paid): string
{
    return match (true) {
        $x['method'] === 'pass' => 'Bérletből, az alkalom már le van vonva',
        $paid && str_ends_with((string) $x['paid_by'], '-proba') => '💳 Online fizetve (csak próba, nem jött pénz)',
        $paid => ($x['paid_by'] === 'manual' ? '💵 Helyben fizetve ✓' : '💳 Online fizetve ✓'),
        ($x['checkout'] ?? '') === 'open' || ($x['status'] ?? '') === 'pending' && isset($x['session_id']) => '💳 Online fizetés folyamatban',
        $x['method'] === 'card' => '💳 Online fizetést választott, még nincs kifizetve',
        default => '💵 Helyben fizet, még nem fizetett',
    };
}
/** Űrlap eleje; $confirm esetén a böngésző rákérdez. */
function form(string $action, int $id = 0, int $open = 0, string $confirm = ''): string
{
    return '<form method="post"' . ($confirm ? ' data-confirm="' . h($confirm) . '"' : '') . '>'
        . '<input type="hidden" name="csrf" value="' . h($_SESSION['csrf']) . '">'
        . '<input type="hidden" name="action" value="' . h($action) . '">'
        . '<input type="hidden" name="id" value="' . $id . '">'
        . ($open ? '<input type="hidden" name="open" value="' . $open . '">' : '');
}
function field(string $label, string $name, mixed $value = '', string $type = 'text', string $attrs = 'required'): string
{
    if ($type === 'number') {
        $attrs .= ' min="0" inputmode="numeric"';
    }
    return '<label>' . h($label) . '<input type="' . $type . '" name="' . $name . '" value="' . h($value) . "\" $attrs></label>";
}
function check(string $label, string $name, bool $on): string
{
    return '<label class="check"><input type="checkbox" name="' . $name . '"' . ($on ? ' checked' : '') . '> ' . h($label) . '</label>';
}
/** Megjött-e a vendég, és a hozzá tartozó gombok. $open: melyik óra kártyája maradjon nyitva. */
function arrival(array $b, int $open = 0): string
{
    $id = (int) $b['id'];
    if ($b['arrived_at']) {
        return '<p class="msg">Megjött ✓ ' . h(when($b['arrived_at'])) . '</p>'
            . ($b['payment_status'] === 'unpaid' ? form('booking_paid', $id, $open) . '<button>Fizetett ' . ft($b['price_huf']) . ' helyben</button></form>' : '')
            . '<details><summary>Tévedés volt</summary>' . form('booking_in_undo', $id, $open) . '<button class="danger">Mégsem jött meg</button></form></details>';
    }
    if ($b['payment_status'] !== 'unpaid') {
        return form('booking_in', $id, $open) . '<button>Megjött</button></form>';
    }
    return form('booking_in', $id, $open) . '<input type="hidden" name="paid" value="1"><button>Megjött és helyben fizetett: ' . ft($b['price_huf']) . '</button></form>'
        . form('booking_in', $id, $open) . '<button class="plain">Megjött, de még nem fizetett</button></form>';
}
/** A beolvasott foglalás lapja. */
function bookingPanel(array $b): void
{
    // Ez a lényeg: első pillantásra látszódjon, érvényes-e a foglalás.
    [$class, $verdict] = match (true) {
        $b['status'] === 'cancelled' => ['bad', '✗ Nem érvényes: lemondták'],
        $b['status'] === 'pending' => ['bad', '✗ Nem érvényes: nincs kifizetve'],
        $b['arrived_at'] !== null => ['used', '✓ Már beolvasva, megjött'],
        !$b['today'] => ['bad', '✗ Nem mai órára szól'],
        default => ['good', '✓ Érvényes foglalás'],
    };
    ?>
    <section class="card pass">
      <p class="verdict <?= $class ?>"><?= $verdict ?></p>
      <h2><?= h($b['name']) ?></h2>
      <?php if ($b['seats'] > 1): ?><p class="balance"><?= h($b['seats']) ?> fő</p><?php endif ?>
      <p><strong><?= h(when($b['starts_at'])) ?></strong><small><?= h($b['location']) ?></small></p>
      <?php if ($b['status'] === 'confirmed'): ?>
        <p class="paid<?= $b['payment_status'] === 'paid' ? '' : ' full' ?>"><?= h(payment($b, $b['payment_status'] === 'paid')) ?><?= $b['method'] === 'pass' ? '' : ': ' . ft($b['price_huf']) ?></p>
        <?php if ($b['today'] || $b['arrived_at']): ?><?= arrival($b) ?><?php endif ?>
      <?php endif ?>
    </section>
    <?php
}
/** A beolvasott bérlet lapja. */
function passPanel(array $p): void
{
    $balance = (int) $p['balance'];
    $usable = $p['status'] === 'active' && !$p['expired'] && $balance > 0;
    $use = fn (string $target) => form('pass_use', (int) $p['id']) . '<input type="hidden" name="token" value="' . h($p['token']) . '">'
        . '<input type="hidden" name="expected" value="' . $balance . '">'
        . ($target ? '<input type="hidden" name="target" value="' . h($target) . '">' : '');
    $covered = false;
    // Az előre foglalt alkalmat a foglaláskor vontuk le, ezért üres bérlettel is lehet érvényes mai foglalása.
    $paid = array_filter($p['bookings'], fn ($b) => $b['payment_status'] === 'paid');
    $waiting = array_filter($paid, fn ($b) => $b['arrived_at'] === null);
    $why = match (true) {
        $p['status'] !== 'active' => 'nincs kifizetve',
        $p['expired'] => 'lejárt',
        default => 'elfogyott',
    };
    [$class, $verdict] = match (true) {
        $waiting !== [] => ['good', '✓ Érvényes foglalása van mára'],
        $paid !== [] => ['used', '✓ Már beolvasva, megjött'],
        $usable => ['good', '✓ Érvényes bérlet'],
        default => ['bad', "✗ Nem érvényes: $why"],
    };
    ?>
    <section class="card pass">
      <p class="verdict <?= $class ?>"><?= $verdict ?></p>
      <h2><?= h($p['name']) ?></h2>
      <p class="balance<?= $usable ? '' : ' full' ?>"><?= $p['status'] === 'active' ? $balance . ' alkalom' : 'Nincs fizetve' ?></p>
      <p<?= $p['expired'] ? ' class="full"' : '' ?>><?= $p['valid_until'] ? ($p['expired'] ? 'Lejárt: ' : 'Érvényes eddig: ') . h(day($p['valid_until'])) : 'Nem jár le' ?></p>
      <p class="paid<?= $p['status'] === 'active' ? '' : ' full' ?>"><?= h(payment($p, $p['status'] === 'active')) ?>: <?= ft($p['price_huf']) ?></p>
    <?php foreach ($p['bookings'] as $b):
        $covered = $covered || $b['payment_status'] === 'paid'; ?>
      <div class="guest"><strong>Mai foglalása: <?= h(substr($b['starts_at'], 11, 5)) ?></strong><?= $b['seats'] > 1 ? ', ' . h($b['seats']) . ' fő' : '' ?><small><?= h($b['location']) ?></small>
        <?php if ($b['payment_status'] === 'paid'): ?>
          <p><?= h(payment($b, true)) ?></p><?= arrival($b) ?>
        <?php elseif ($usable && $balance >= $b['seats']): ?>
          <p><?= h(payment($b, false)) ?></p><?= $use('f' . $b['id']) ?><button><?= h($b['seats']) ?> alkalom levonása erre az órára</button></form>
        <?php else: ?><p><?= h(payment($b, false)) ?></p><?= arrival($b) ?><?php endif ?></div>
    <?php endforeach ?>
    <?php if ($usable):
        $targets = [];
        foreach ($p['sessions'] as $x) {
            $targets['o' . $x['id']] = substr($x['starts_at'], 11, 5) . ', ' . $x['location'] . " ({$x['taken']} / {$x['capacity']} fő)";
        }
        $counts = [];
        for ($i = 1; $i <= min($balance, config()['max_seats']); $i++) {
            $counts[$i] = "$i alkalom";
        }
        if ($p['bookings']): ?><details><summary><?= $covered ? 'Mégis levonok még egy alkalmat' : 'Levonás másik órára' ?></summary><?php endif ?>
      <?= $use('') ?><?= choice('Melyik mai órára?', 'target', $targets + ['' => 'Óra nélkül'], array_key_first($targets)) ?><?= choice('Mennyit?', 'count', $counts) ?>
      <button>Levonás</button></form>
      <?php if ($p['bookings']): ?></details><?php endif ?>
    <?php elseif ($p['status'] !== 'active' && $p['checkout'] !== 'open'): ?>
      <?= form('pass_paid', (int) $p['id']) ?><button>Helyben kifizette: <?= ft($p['price_huf']) ?></button></form>
    <?php elseif ($p['status'] === 'active'): ?><p class="full"><?= $paid ? 'A mai foglalásán kívül erről a bérletről' : 'Erről a bérletről' ?> már nem lehet levonni, mert <?= $why ?>.</p><?php endif ?>
    </section>
    <?php
}
/** @param array<int|string,string> $options */
function choice(string $label, string $name, array $options, mixed $selected = null): string
{
    $html = '<label>' . h($label) . "<select name=\"$name\">";
    foreach ($options as $value => $text) {
        $html .= '<option value="' . h($value) . '"' . ((string) $value === (string) $selected ? ' selected' : '') . '>' . h($text) . '</option>';
    }
    return $html . '</select></label>';
}
function termFields(array $v): string
{
    return field('Férőhely', 'capacity', $v['capacity'] ?? 15, 'number')
        . field('Ár (Ft)', 'price', $v['price_huf'] ?? 2500, 'number')
        . field('Hossz (perc)', 'duration', $v['duration_min'] ?? 60, 'number');
}

function sessionCard(array $s, array $passes, bool $open): void
{
    $id = (int) $s['id'];
    $off = $s['status'] !== 'open';
    $editable = !$off && !$s['past'];
    $today = substr($s['starts_at'], 0, 10) === (new DateTimeImmutable('now', new DateTimeZone('Europe/Budapest')))->format('Y-m-d');
    ?>
    <details class="card<?= $off ? ' off elmarad' : '' ?>" id="ora-<?= $id ?>"<?= $open ? ' open' : '' ?>>
      <summary><span><strong><?= h(when($s['starts_at'])) ?></strong><small><?= h($s['location']) ?></small></span>
        <span class="count<?= $off || $s['taken'] >= $s['capacity'] ? ' full' : '' ?>"><?= $off ? 'Elmarad' : h($s['taken'] . ' / ' . $s['capacity']) . ' fő' ?></span></summary>
      <?php foreach ($s['bookings'] as $b): $bid = (int) $b['id']; ?>
        <div class="guest">
          <strong><?= h($b['name']) ?></strong><?= $b['seats'] > 1 ? ', ' . h($b['seats']) . ' fő' : '' ?>
          <span class="pay"><?= h(match (true) {
              $b['payment_status'] === 'refund_due' => 'lemondva, visszajár ' . ft($b['price_huf']),
              $b['payment_status'] === 'refunded' => 'lemondva, visszaadva ' . ft($b['price_huf']) . ' ✓',
              $b['status'] === 'cancelled' => 'lemondva',
              $b['method'] === 'pass' => 'Bérletből',
              default => payment($b, $b['payment_status'] === 'paid') . ': ' . ft($b['price_huf']),
          }) ?></span>
          <small><a href="mailto:<?= h($b['email']) ?>"><?= h($b['email']) ?></a><?php if ($b['phone']): ?> · <a href="tel:<?= h(preg_replace('/[^\d+]/', '', $b['phone'])) ?>"><?= h($b['phone']) ?></a><?php endif ?></small>
          <?php if ($b['note']): ?><small>„<?= h($b['note']) ?>”</small><?php endif ?>
          <?php if ($b['payment_status'] === 'refund_due'): $cash = $b['paid_by'] === 'manual'; ?>
            <?= form('booking_refund', $bid, $id, $cash ? 'Visszaadtad a vendégnek a pénzt?' : 'Visszaküldöd a kártyájára: ' . ft($b['price_huf']) . '?') ?><button><?= $cash ? 'Visszaadtam a pénzt' : 'Pénz visszaküldése a kártyára' ?></button></form>
          <?php endif ?>
          <?php if ($b['status'] === 'confirmed'): ?>
          <?php if ($today || $b['arrived_at']): ?><?= arrival($b, $id) ?><?php endif ?>
          <div class="row">
            <?php if (!$today && !$b['arrived_at'] && $b['payment_status'] === 'unpaid'): ?><?= form('booking_paid', $bid, $id) ?><button>Helyben fizetett</button></form><?php endif ?>
            <details><summary>Foglalás törlése</summary><?= form('booking_cancel', $bid, $id, 'Biztosan törlöd ezt a foglalást?') ?>
              <?= check('Visszajár az alkalom vagy a pénz', 'refund', true) ?><button class="danger">Törlés</button></form></details>
          </div>
          <?php endif ?>
        </div>
      <?php endforeach ?>
      <?php if (!$s['bookings']): ?><p>Még nincs foglalás.</p>
      <?php else: ?><p><a href="mailto:?bcc=<?= h(implode(',', array_unique(array_map('rawurlencode', array_column($s['bookings'], 'email'))))) ?>">Email minden vendégnek</a></p><?php endif ?>
      <?php if ($editable): ?>
        <details><summary>Vendég felvétele</summary><?= form('booking_add', $id, $id) ?>
          <input type="hidden" name="request_key" value="<?= bin2hex(random_bytes(16)) ?>">
          <?= choice('Fizetés', 'pass', ['' => 'Helyszínen'] + $passes) ?>
          <?= field('Név (bérletnél üresen hagyható)', 'name', '', 'text', 'maxlength="120"') ?>
          <?= field('Email (bérletnél üresen hagyható)', 'email', '', 'email', 'maxlength="190"') ?>
          <?= field('Telefon', 'phone', '', 'tel', 'maxlength="40"') ?>
          <button>Felvétel</button></form></details>
        <details><summary>Óra módosítása</summary><?= form('session_save', $id, $id) ?>
          <?= field('Időpont', 'starts_at', str_replace(' ', 'T', substr($s['starts_at'], 0, 16)), 'datetime-local') ?>
          <?= termFields($s) ?><button>Mentés</button></form>
          <?= form('session_cancel', $id, $id, 'Biztosan elmarad ez az óra? Minden foglalása törlődik, a vendégek értesítést kapnak, és az órarendben pirossal látszik, hogy elmarad.') ?><button class="danger">Ez az óra elmarad</button></form></details>
      <?php elseif ($s['status'] === 'cancelled' && !$s['past']): ?>
        <p>A vendégek az órarendben pirossal látják, hogy elmarad. Foglalni nem lehet rá.</p>
        <div class="row"><?= form('session_restore', $id, $id) ?><button>Mégis megtartom</button></form>
          <?= form('session_hide', $id, 0, 'Biztosan leveszed az órarendről? A vendégek ezután nem látják, hogy ez az óra elmarad.') ?><button class="plain">Levétel az órarendről</button></form></div>
      <?php endif ?>
    </details>
    <?php
}
/** Egy eladott bérlet a Bérletek lapon. Nem aktívnál csak a módosítás látszik. */
function passCard(array $p, bool $active): void
{
    $pid = (int) $p['id'];
    ?>
      <details class="card"><summary><span><strong><?= h($p['name']) ?></strong><small><?= h($p['type']) ?></small><small><?= h(payment($p, $p['status'] === 'active')) ?></small></span>
        <span class="count<?= $p['expired'] ? ' full' : '' ?>"><?= $p['status'] !== 'active' ? 'Nincs fizetve' : ($p['expired'] ? 'Lejárt, ' : '') . h($p['balance']) . ' alkalom' ?></span></summary>
        <small><?= h($p['email']) ?></small>
        <?php if ($p['status'] === 'pending'): ?>
          <p><?= ft($p['price_huf']) ?></p><?php if ($p['checkout'] !== 'open'): ?><?= form('pass_paid', $pid) ?><button>Helyben kifizette</button></form><?php endif ?>
        <?php else: ?>
          <p>Vásárolt: <?= h($p['credits']) ?> alkalom, <?= $p['valid_until'] ? ($p['expired'] ? 'lejárt: ' : 'érvényes eddig: ') . h(day($p['valid_until'])) : 'nem jár le.' ?></p>
          <?php if ($active): ?>
          <p><a href="./?berlet=<?= h($p['token']) ?>">Levonás a bérletből</a><small>Ugyanaz, mint a QR-kód beolvasása.</small></p>
          <?= form('pass_mail', $pid) ?><button>QR-kód küldése emailben</button></form>
          <p><a href="../orarend#berlet=<?= h($p['token']) ?>">Bérletes foglalási link</a><small>Ezt a linket csak a bérlet tulajdonosának küldd el.</small></p>
          <?php endif ?>
          <details><summary>Bérlet módosítása</summary><?= form('pass_adjust', $pid) ?>
            <?= field('Hátralévő alkalom', 'balance', $p['balance'], 'number') ?>
            <?= field('Érvényes eddig (üresen: nem jár le)', 'valid_until', $p['valid_until'], 'date', '') ?><button>Mentés</button></form></details>
        <?php endif ?>
      </details>
    <?php
}
?>
<!DOCTYPE html>
<html lang="hu">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Oktatói oldal</title>
  <link rel="stylesheet" href="../style.css?v=9">
  <style>
    main { max-width: 640px; margin: 0 auto; padding: 20px 16px 60px; }
    h1 { font-size: 26px; margin-bottom: 12px; }
    h2 { font-size: 20px; margin: 32px 0 10px; }
    p { margin: 10px 0; }
    small { display: block; color: var(--muted-fg); overflow-wrap: anywhere; font-size: 14px; }
    .tabs { display: flex; gap: 6px; position: sticky; top: 0; background: var(--bg); padding: 8px 0; z-index: 1; }
    .tabs a { flex: 1; text-align: center; padding: 12px 4px; border-radius: 12px; background: var(--sand); }
    .tabs a[aria-current] { background: var(--sage-deep); color: #fff; }
    .msg { background: var(--sage-light); padding: 12px; border-radius: 12px; }
    .card { background: var(--card); border: 1px solid var(--border); border-radius: 12px; padding: 0 14px; margin: 8px 0; scroll-margin-top: 70px; }
    .card[open] { padding-bottom: 12px; }
    .off { opacity: .7; }
    .inactive { margin-top: 24px; }
    .off.elmarad { opacity: 1; background: #fbe9e5; border-color: #e3a599; }
    summary { cursor: pointer; padding: 12px 0; color: var(--sage-deep); }
    .card > summary { display: flex; justify-content: space-between; align-items: center; gap: 12px; color: inherit; }
    .count { white-space: nowrap; font-weight: 600; }
    .full { color: #a4472f; }
    .guest { border-top: 1px solid var(--border); padding: 12px 0; }
    .pay { color: var(--muted-fg); }
    .row { display: flex; flex-wrap: wrap; gap: 4px 16px; align-items: flex-start; margin-top: 6px; }
    form label { display: block; margin: 10px 0; font-size: 14px; }
    form input:not([type=checkbox]), form select { display: block; width: 100%; padding: 12px; margin-top: 4px; font-size: 16px; border: 1px solid var(--border); border-radius: 10px; background: #fff; }
    .check input { width: 20px; height: 20px; vertical-align: middle; }
    .pass { padding-bottom: 14px; }
    button.plain { background: var(--sand); color: inherit; margin-top: 8px; }
    .row button.plain { margin-top: 0; }
    .pass h2 { margin: 16px 0 0; }
    .verdict { margin: 14px 0 0; padding: 16px 12px; border-radius: 12px; font-size: 22px; font-weight: 700; text-align: center; color: #fff; }
    .good { background: #2f7d4f; }
    .bad { background: #a4472f; }
    .used { background: #8a6414; }
    .paid { font-size: 18px; font-weight: 600; }
    .balance { font-size: 34px; font-weight: 700; margin: 4px 0; }
    button { min-height: 44px; padding: 10px 18px; font-size: 16px; border: 0; border-radius: 22px; background: var(--sage-deep); color: #fff; cursor: pointer; }
    button.danger { background: #a4472f; margin-top: 12px; }
  </style>
</head>
<body>
<main>
<h1>Oktatói oldal</h1>
<?php if ($message): ?><p class="msg" role="status"><?= h($message) ?></p><?php endif ?>
<?php if (!$loggedIn): ?>
  <?php if ($passToken || $bookingToken): ?><p class="msg">Ezt a QR-kódot az oktató olvassa be az órán. Ha ez a te kódod, elég megmutatnod neki a kódot.</p><?php endif ?>
  <?= form('login') ?><?= field('Jelszó', 'password', '', 'password', 'required autocomplete="current-password"') ?><?= check('Maradjak belépve ezen az eszközön 30 napig', 'remember', true) ?><button>Belépés</button></form>
<?php else: $s = studio(); ?>
  <nav class="tabs"><?php foreach (TABS as $key => $label): ?><a href="./?lap=<?= $key ?>"<?= $key === $tab && !$passToken && !$bookingToken ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach ?></nav>

  <?php if ($failedMail): ?>
    <details class="card"><summary><strong><?= count($failedMail) ?> levél elakadt</strong></summary>
      <p>A foglalások rendben vannak, csak az értesítő levelek akadtak el.</p>
      <?php foreach ($failedMail as $m): ?><div class="guest"><strong><?= h($m['recipient']) ?></strong><small><?= h($m['subject']) ?></small><small>Készült: <?= h(when($m['created_at'])) ?></small>
        <small><?= $m['unknown'] ? 'Lehet, hogy már megérkezett, mert a küldés közben megszakadt. Ha újraküldöd, a vendég kétszer is megkaphatja.' : ($m['last_error'] ? 'Hiba: ' . h($m['last_error']) : 'Egy napnál régebbi, ezért magától már nem megy ki.') ?></small>
        <div class="row"><?= form('mail_retry', (int) $m['id']) ?><button style="margin-top:12px">Küldés újra</button></form>
        <?= form('mail_drop', (int) $m['id'], 0, 'Biztosan törlöd ezt a levelet? A vendég nem kapja meg.') ?><button class="danger">Levél törlése</button></form></div></div><?php endforeach ?></details>
  <?php endif ?>

  <?php if ($passToken):
    try {
        passPanel($s->scanPass($passToken));
    } catch (RuleViolation) { ?>
      <p class="full">Ezt a bérletet nem találom. Keresd meg a vendéget név szerint a Bérletek lapon!</p>
    <?php } ?>

  <?php elseif ($bookingToken):
    try {
        bookingPanel($s->bookingInfo($bookingToken));
    } catch (RuleViolation) { ?>
      <p class="full">Ezt a foglalást nem találom. Keresd meg a vendéget név szerint az Órák lapon!</p>
    <?php } ?>

  <?php elseif ($tab === 'orak'):
    $passes = [];
    foreach ($s->passList() as $p) {
        if ($p['status'] === 'active' && $p['balance'] > 0 && !$p['expired']) {
            $passes[$p['id']] = "Bérlet: {$p['name']} ({$p['balance']} alkalom)";
        }
    }
    $list = $s->sessionList();
    $past = array_reverse(array_filter($list, fn ($x) => $x['past']));
    $later = array_filter($list, fn ($x) => $x['later']); ?>
    <h2>Következő órák</h2>
    <?php foreach ($list as $x) if (!$x['past'] && !$x['later']) sessionCard($x, $passes, (int) $x['id'] === $open) ?>
    <?php if ($later): ?><details class="inactive"><summary>Egy hónapnál későbbi heti órák (<?= count($later) ?>)</summary>
      <?php foreach ($later as $x) sessionCard($x, $passes, false) ?></details><?php endif ?>
    <details class="card"><summary>Új egyedi óra</summary><?= form('session_add') ?>
      <?= choice('Helyszín', 'location', array_column($s->locations(), 'name', 'id')) ?>
      <?= field('Időpont', 'starts_at', '', 'datetime-local') ?><?= termFields([]) ?><button>Felvétel</button></form></details>
    <h2>Elmúlt két hét</h2>
    <?php foreach ($past as $x) sessionCard($x, $passes, (int) $x['id'] === $open) ?>
    <?php if (!$past): ?><p>Nem volt óra.</p><?php endif ?>

  <?php elseif ($tab === 'berletek'): ?>
    <h2>Új bérlet</h2>
    <details class="card"><summary>Bérlet felvétele</summary><?= form('pass_new') ?>
      <?= choice('Fajta', 'type', array_map(fn ($t) => $t['name'] . ', ' . ft($t['price_huf']), array_column(array_filter($s->passTypes(), fn ($t) => $t['active']), null, 'id'))) ?>
      <?= field('Név', 'name', '', 'text', 'required maxlength="120"') ?><?= field('Email', 'email', '', 'email', 'required maxlength="190"') ?>
      <?= field('Telefon', 'phone', '', 'tel', 'maxlength="40"') ?><button>Felvétel</button></form></details>
    <?php
    // Nem aktív: elfogyott vagy lejárt. A még ki nem fizetett aktív, hogy ne kerülje el az oktató figyelmét.
    [$live, $done] = [[], []];
    foreach ($s->passList() as $p) {
        if ($p['status'] === 'active' && ($p['expired'] || $p['balance'] <= 0)) {
            $done[] = $p;
        } else {
            $live[] = $p;
        }
    } ?>
    <h2>Aktív bérletek</h2>
    <?php foreach ($live as $p) passCard($p, true) ?>
    <?php if (!$live): ?><p>Most nincs aktív bérlet.</p><?php endif ?>
    <?php if ($done): ?><details class="inactive"><summary>Nem aktív bérletek (<?= count($done) ?>)</summary>
      <small>Elfogytak az alkalmak, vagy lejárt a bérlet.</small>
      <?php foreach ($done as $p) passCard($p, false) ?></details><?php endif ?>

  <?php else: ?>
    <h2>Heti órarend</h2>
    <?php foreach ([...$s->rules(), []] as $r): ?>
      <details class="card<?= ($r['active'] ?? 1) ? '' : ' off' ?>"><summary><?= $r
          ? '<span><strong>' . h(DAYS[$r['weekday']] . ' ' . substr($r['start_time'], 0, 5)) . '</strong><small>' . h($r['location']) . '</small></span><span class="count">' . ($r['active'] ? h($r['capacity']) . ' fő' : 'Szünetel') . '</span>'
          : 'Új heti óra' ?></summary><?= form('rule_save', (int) ($r['id'] ?? 0)) ?>
        <?= $r ? '' : choice('Helyszín', 'location', array_column($s->locations(), 'name', 'id')) ?>
        <?= choice('Nap', 'weekday', DAYS, $r['weekday'] ?? 1) ?>
        <?= field('Kezdés', 'start_time', substr($r['start_time'] ?? '', 0, 5), 'time') ?>
        <?= termFields($r) ?><?= check('Aktív', 'active', (bool) ($r['active'] ?? true)) ?><button>Mentés</button></form>
        <?php if ($r): ?><?= form('rule_delete', (int) $r['id'], 0, 'Biztosan törlöd ezt a heti órát? A jövőbeli órái lekerülnek az órarendről. Amelyikre már foglaltak, az megmarad.') ?><button class="danger">Heti óra törlése</button></form><?php endif ?></details>
    <?php endforeach ?>
    <h2>Bérletfajták</h2>
    <small>A Bérletek oldalon olvasható szöveg és ár nem innen jön, azt külön kell átírni.</small>
    <?php foreach ([...$s->passTypes(), []] as $t): ?>
      <details class="card<?= ($t['active'] ?? 1) ? '' : ' off' ?>"><summary><?= $t ? '<strong>' . h($t['name']) . '</strong><span class="count">' . ft($t['price_huf']) . '</span>' : 'Új bérletfajta' ?></summary>
        <?= form('type_save', (int) ($t['id'] ?? 0)) ?>
        <?= field('Név', 'name', $t['name'] ?? '', 'text', 'required maxlength="100"') ?><?= field('Alkalmak száma', 'credits', $t['credits'] ?? '', 'number') ?>
        <?= field('Ár (Ft)', 'price', $t['price_huf'] ?? '', 'number') ?><?= field('Érvényesség napokban (365 = 1 év, üresen: nem jár le)', 'validity_days', $t ? $t['validity_days'] : 365, 'number', '') ?>
        <?= check('Árulható', 'active', (bool) ($t['active'] ?? true)) ?><button>Mentés</button></form></details>
    <?php endforeach ?>
    <h2>Helyszínek</h2>
    <small>Ha átnevezel egy helyszínt, a főoldal és a Helyszínek oldal „Időpontok” linkjét is át kell írni.</small>
    <?php foreach ([...$s->locations(), []] as $l): ?>
      <details class="card"><summary><?= $l ? '<strong>' . h($l['name']) . '</strong>' : 'Új helyszín' ?></summary><?= form('location_save', (int) ($l['id'] ?? 0)) ?>
        <?= field('Név', 'name', $l['name'] ?? '', 'text', 'required maxlength="100"') ?><?= field('Cím', 'address', $l['address'] ?? '', 'text', 'required maxlength="200"') ?><button>Mentés</button></form></details>
    <?php endforeach ?>
    <h2>Online fizetés</h2>
    <p><?= match (paymentMode()) {
        'live' => 'Be van kapcsolva.',
        'test' => 'Próba mód: valódi pénz nem mozog, csak a Stripe próbakártyáival lehet fizetni.',
        default => 'Nincs bekapcsolva, a vendégek csak a helyben fizetést látják.',
    } ?></p>
    <h2>Levélküldés</h2><?= form('mail_test') ?><button>Próbalevél küldése</button></form>
    <h2>Kilépés</h2><?= form('logout') ?><button>Kilépés</button></form>
  <?php endif ?>
<?php endif ?>
</main>
<script>
  document.addEventListener("submit", e => {
    const q = e.target.dataset.confirm;
    if (q && !confirm(q)) return e.preventDefault();
    // Dupla koppintás ellen; visszalépéskor a pageshow engedi fel.
    e.target.querySelectorAll("button").forEach(b => b.disabled = true);
  });
  addEventListener("pageshow", () => document.querySelectorAll("button").forEach(b => b.disabled = false));
</script>
</body>
</html>
