<?php
declare(strict_types=1);

require_once __DIR__ . '/src/Studio.php';
require_once __DIR__ . '/src/Qr.php';
require_once __DIR__ . '/src/Letters.php';
require_once __DIR__ . '/src/Outbox.php';
require_once __DIR__ . '/src/Payments.php';

function config(): array
{
    static $config;
    return $config ??= require __DIR__ . '/config.php';
}

function db(): PDO
{
    static $db;
    $c = config();
    return $db ??= new PDO($c['dsn'], $c['user'], $c['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function studio(): Studio
{
    $c = config();
    return new Studio(db(), $c['cancel_hours'], $c['max_seats'], null, mailConfig() ? queueLetter(...) : null);
}

/** A levélküldés beállításai, vagy null, amíg nincs kitöltve. */
function mailConfig(): ?array
{
    $m = config()['mail'] ?? [];
    if (($m['user'] ?? '') === '' || ($m['password'] ?? '') === '') {
        return null;
    }
    // A Google négyes csoportokban, szóközökkel mutatja az alkalmazásjelszót.
    if (preg_match('/^([a-z]{4}\s){3}[a-z]{4}$/', $m['password'])) {
        $m['password'] = preg_replace('/\s/', '', $m['password']);
    }
    return array_filter($m, fn ($v) => $v !== '')
        + ['host' => 'smtp.rackhost.hu', 'port' => 465, 'reply_to' => $m['user'], 'notify' => $m['user'], 'site' => 'https://enidombeaval.hu'];
}

/** Az almappa (pl. /proba) a futó fájl helyéből adódik; az élő oldalon üres. */
function siteFolder(): string
{
    return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/x/x', 2)), '/.');
}

/** A weboldal címe. Nem a kérés Host fejlécéből vesszük, mert azt a látogató is átírhatná. */
function siteUrl(): string
{
    return rtrim((config()['mail']['site'] ?? '') ?: 'https://enidombeaval.hu', '/') . siteFolder();
}

/** 'live', 'test' vagy null, ha nincs online fizetés. Próbakulccsal az élő oldalon nem lehet fizetni. */
function paymentMode(): ?string
{
    $mode = preg_match('/^(?:sk|rk)_(live|test)_/', trim(config()['stripe']['secret_key'] ?? ''), $m) ? $m[1] : null;
    return $mode === 'test' && siteFolder() === '' ? null : $mode;
}

function payments(): Payments
{
    $mode = paymentMode() ?? throw new RuleViolation('card_off');
    return new Payments(studio(), new Stripe(trim(config()['stripe']['secret_key'])), siteUrl(), $mode === 'live');
}

/** Várólistára teszi az eseményhez tartozó levelet; a küldés a sendQueuedMail dolga. */
function queueLetter(string $event, array $data): void
{
    $mail = mailConfig();
    $letters = new Letters(siteUrl());
    $outbox = new Outbox(db());
    if ($event === 'withdrawal') {
        $outbox->add($letters->withdrawalNotice($data, $mail['notify']));
        if (!$data['known']) {
            return;
        }
    }
    $outbox->add($letters->forEvent($event, $data));
    if ($event === 'cancelled_by_guest') {
        $outbox->add($letters->cancelNotice($data, $mail['notify']));
    } elseif ($event === 'booked' && $data['by_guest']) {
        $outbox->add($letters->bookingNotice($data, $mail['notify']));
    } elseif ($event === 'pass_ordered' || ($event === 'pass_paid' && ($data['online_now'] ?? false))) {
        $outbox->add($letters->orderNotice($data, $mail['notify']));
    }
}

/** @return Closure(array): void több levélnél is egy kapcsolatot használ */
function smtpSender(): Closure
{
    foreach (['Exception', 'SMTP', 'PHPMailer'] as $file) {
        require_once __DIR__ . "/lib/PHPMailer/$file.php";
    }
    $c = mailConfig();
    $m = new PHPMailer\PHPMailer\PHPMailer(true);
    $m->isSMTP();
    $m->Host = $c['host'];
    $m->Port = (int) $c['port'];
    $m->SMTPSecure = $m->Port === 465 ? $m::ENCRYPTION_SMTPS : $m::ENCRYPTION_STARTTLS;
    $m->SMTPAuth = true;
    $m->Username = $c['user'];
    $m->Password = $c['password'];
    $m->Timeout = 10;
    $m->SMTPKeepAlive = true;
    $m->CharSet = 'UTF-8';
    $m->setLanguage('en');
    $m->setFrom($c['user'], 'Énidőm Beával Pilates');
    $m->addReplyTo($c['reply_to']);
    return function (array $mail) use ($m): void {
        $m->clearAddresses();
        $m->clearAttachments();
        $m->addAddress($mail['to']);
        $m->Subject = $mail['subject'];
        $m->msgHTML($mail['html']); // a levélbe írt QR-képet csatolt képpé alakítja, mert a Gmail csak azt mutatja meg
        $m->AltBody = $mail['text'];
        try {
            $m->send();
        } catch (PHPMailer\PHPMailer\Exception $e) {
            // A levél tartalma már elment, de a kiszolgáló válasza nem jött meg: lehet, hogy kézbesítette.
            if (str_contains($m->ErrorInfo, 'data not accepted') && !str_contains($m->ErrorInfo, 'SMTP code')) {
                throw new UnknownOutcome($m->ErrorInfo);
            }
            throw $e;
        }
    };
}

/** Lezárja a választ a látogató felé, hogy a háttérmunkára ne kelljen várnia. */
function finishResponse(): void
{
    ignore_user_abort(true);
    set_time_limit(180);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
    }
}

/** A válasz után: függő online fizetések ellenőrzése, majd a várakozó levelek kiküldése. */
function sendQueuedMail(): void
{
    finishResponse();
    if (paymentMode()) {
        try {
            payments()->sweep();
        } catch (Throwable $e) {
            error_log((string) $e);
        }
    }
    if (!mailConfig()) {
        return;
    }
    try {
        (new Outbox(db()))->flush(smtpSender());
    } catch (Throwable $e) {
        error_log((string) $e);
    }
}

/** A lejárt megőrzési idejű vendégadatok törlése. A hibája nem érintheti az oldalt, csak a naplóba kerül. */
function purgeOldData(): void
{
    try {
        studio()->purge();
        if (mailConfig()) {
            (new Outbox(db()))->purge();
        }
    } catch (Throwable $e) {
        error_log((string) $e);
    }
}

/** A böngészőből érkező JSON kérés tartalma. */
function jsonInput(): array
{
    // A JSON típus kötelező: így idegen oldal egyszerű űrlapja nem tud ide küldeni.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !str_starts_with($_SERVER['CONTENT_TYPE'] ?? '', 'application/json')) {
        throw new RuleViolation('bad_request');
    }
    $in = json_decode((string) file_get_contents('php://input', length: 10_000), true);
    return is_array($in) ? $in : throw new RuleViolation('bad_request');
}

function inputText(array $in, string $key, int $max): ?string
{
    return is_string($in[$key] ?? null) && trim($in[$key]) !== '' ? mb_substr(trim($in[$key]), 0, $max) : null;
}

/** JSON végpont: a várható hibákból kód lesz, a váratlanokból csak naplóbejegyzés. */
function jsonEndpoint(callable $handler): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $out = $handler();
    } catch (RuleViolation $e) {
        http_response_code(422);
        $out = ['error' => $e->getMessage()];
    } catch (Throwable $e) {
        error_log((string) $e);
        http_response_code(500);
        $out = ['error' => 'server'];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE);
}
