<?php
declare(strict_types=1);

/**
 * A vendégeknek szóló levelek szövege. TERVEZET: a szövegeket még jóvá kell hagyni.
 * Minden levél egyszerre készül sima szövegként és HTML-ként.
 */
final class Letters
{
    private const DAYS = [1 => 'hétfő', 'kedd', 'szerda', 'csütörtök', 'péntek', 'szombat', 'vasárnap'];
    private const MONTHS = [1 => 'január', 'február', 'március', 'április', 'május', 'június', 'július',
        'augusztus', 'szeptember', 'október', 'november', 'december'];
    private const CONTACT = 'info@enidombeaval.hu, +36 70 905 6148';

    /** @param string $baseUrl a weboldal címe perjel nélkül a végén, pl. https://enidombeaval.hu/proba */
    public function __construct(private string $baseUrl) {}

    /** @return array{to: string, subject: string, text: string, html: string} */
    public function forEvent(string $event, array $d): array
    {
        return match ($event) {
            'booked' => $this->booked($d),
            'cancelled_by_guest' => $this->cancelledByGuest($d),
            'cancelled_by_instructor' => $this->cancelledByInstructor($d),
            'session_cancelled' => $this->sessionCancelled($d),
            'session_moved' => $this->sessionMoved($d),
            'pass_ordered' => $this->passOrdered($d),
            'pass_paid' => $this->passPaid($d),
            'withdrawal' => $this->withdrawal($d),
        };
    }

    private function booked(array $b): array
    {
        $rows = $this->classRows($b) + self::seats($b);
        $rows['Fizetés'] = match (true) {
            $b['method'] === 'pass' => "bérletből, {$b['seats']} alkalom (még {$b['pass_balance']} alkalom maradt)",
            default => self::payment($b, $b['payment_status'] === 'paid'),
        };
        $rules = $b['late']
            ? "Az óráig már kevesebb mint {$b['cancel_hours']} óra van, ezért ezt a foglalást már nem lehet díjmentesen lemondani. Ha mégsem tudsz jönni, kérlek akkor is jelezd a gombbal, hogy más jöhessen a helyedre."
            : 'Ha mégsem tudsz jönni, a gombbal lemondhatod. Díjmentesen eddig: ' . self::when($b['deadline']) . '.';
        return $this->letter($b, 'Foglalásod visszaigazolása: ' . self::when($b['starts_at']),
            ['Köszönjük, a helyed le van foglalva! Várunk szeretettel.'], $rows,
            ['Az órán mutasd meg a QR-kódot a telefonodon. Ha a kód nem jelenik meg, a neved alapján is megtaláljuk a foglalásodat.', $rules],
            ['Foglalás lemondása', $this->cancelUrl($b)], "{$this->baseUrl}/oktato/?foglalas={$b['cancel_token']}");
    }

    private function cancelledByGuest(array $b): array
    {
        return $this->letter($b, 'Lemondtad a foglalásodat: ' . self::when($b['starts_at']),
            ['A lemondásodat rögzítettük, a helyed felszabadult.', ...$this->refund($b)], $this->classRows($b),
            ['Reméljük, hamarosan újra találkozunk!'], $this->timetable());
    }

    private function cancelledByInstructor(array $b): array
    {
        return $this->letter($b, 'Törölt foglalás: ' . self::when($b['starts_at']),
            ['Az alábbi foglalásodat töröltük.', ...$this->refund($b)], $this->classRows($b),
            ['Ha nem tudsz róla, miért történt, kérlek írj vagy hívj minket.'], $this->timetable());
    }

    private function sessionCancelled(array $b): array
    {
        return $this->letter($b, 'Elmarad az óra: ' . self::when($b['starts_at']),
            ['Sajnos az alábbi óra elmarad, ezért a foglalásodat töröltük. Elnézést kérünk!', ...$this->refund($b)],
            $this->classRows($b), ['Nézd meg a többi időpontot, szeretettel várunk egy másik órán!'], $this->timetable());
    }

    private function sessionMoved(array $b): array
    {
        $rows = ['Eddigi időpont' => self::when($b['old_starts_at'])] + $this->classRows($b, 'Új időpont') + self::seats($b);
        $rules = $b['late']
            ? 'Ha az új időpont nem jó neked, kérlek írj vagy hívj minket, és megoldjuk.'
            : 'Ha az új időpont nem jó neked, a gombbal lemondhatod. Díjmentesen eddig: ' . self::when($b['deadline']) . '.';
        return $this->letter($b, 'Megváltozott az óra időpontja: ' . self::when($b['starts_at']),
            ['Az óra, amire foglaltál, új időpontra került. A foglalásod megmaradt, nincs vele teendőd.'], $rows,
            ['Az órán mutasd meg a QR-kódot a telefonodon. Ha a kód nem jelenik meg, a neved alapján is megtaláljuk a foglalásodat.', $rules],
            ['Foglalás lemondása', $this->cancelUrl($b)], "{$this->baseUrl}/oktato/?foglalas={$b['cancel_token']}");
    }

    private function passOrdered(array $p): array
    {
        return $this->letter($p, "Bérletrendelés: {$p['credits']} alkalom",
            ['Köszönjük, megkaptuk a bérletrendelésedet! A bérletet fizetés után használhatod, erről külön emailt küldünk.'],
            ['Bérlet' => $p['credits'] . ' alkalom', 'Fizetés' => self::payment($p, false), 'Érvényes' => self::validity($p['validity_days'])],
            [...($p['method'] === 'card' ? [] : ['A bérletet az órán tudod kifizetni. Mutasd meg ezt a QR-kódot, vagy mondd meg a nevedet.']),
                ...$this->withdrawalRights()],
            $this->timetable(), "{$this->baseUrl}/oktato/?berlet={$p['token']}");
    }

    /** @return string[] a weboldalon rendelt bérlet levelének kötelező része */
    private function withdrawalRights(): array
    {
        return [
            'A rendeléskor kérted, hogy a bérletet fizetés után rögtön használhasd, és elfogadtad az ÁSZF-et: ' . $this->baseUrl . '/aszf',
            'A rendeléstől 14 napon belül indoklás nélkül elállhatsz. Ilyenkor csak a már felhasznált alkalmak árát kell kifizetned, a többi visszajár. Ha minden alkalmat felhasználtál, már nem állhatsz el. Elállás a szerződéstől: ' . $this->baseUrl . '/elallas/',
        ];
    }

    private function passPaid(array $p): array
    {
        return $this->letter($p, "Megvan a bérleted: {$p['credits']} alkalom",
            ['Köszönjük, a bérleted fizetve van, máris használhatod!'],
            [
                'Bérlet' => $p['credits'] . ' alkalom',
                'Még felhasználható' => $p['balance'] . ' alkalom',
                'Fizetés' => self::payment($p, true),
                'Érvényes' => $p['valid_until'] ? self::day($p['valid_until']) . '-ig' : 'nem jár le',
            ],
            [...($p['valid_until'] ? ['Eddig a napig vehetsz részt órán a bérletből. A lejáratkor megmaradt alkalmak elvesznek.'] : []),
                'Az órán mutasd meg a QR-kódot a telefonodon, és az oktató látja a bérletedet. Ha a kód nem jelenik meg, a neved alapján is megtaláljuk.',
                'A gombbal megnyíló órarenden előre is foglalhatsz a bérletedből. Ilyenkor az alkalmat a foglaláskor vonjuk le, az órán már nem.',
                'A QR-kód és a link csak a tiéd: őrizd meg ezt a levelet, és ne küldd tovább.',
                ...($p['paid_by'] === 'manual' ? [] : $this->withdrawalRights())],
            ['Foglalás a bérletemmel', "{$this->baseUrl}/orarend#berlet={$p['token']}"],
            "{$this->baseUrl}/oktato/?berlet={$p['token']}");
    }

    /** Átvételi elismervény: a nyilatkozat tartalma és időpontja (45/2014. Korm. rendelet 22. §). */
    private function withdrawal(array $w): array
    {
        return $this->letter($w, 'Megkaptuk az elállásodat',
            ['Megkaptuk a nyilatkozatodat, amelyben elállsz az alábbi szerződéstől. Ez a levél az átvétel elismerése.'], $this->withdrawalRows($w),
            ['Hamarosan keresünk. Ami visszajár, azt legkésőbb a nyilatkozatodtól számított 14 napon belül visszafizetjük.'], null);
    }

    public function withdrawalNotice(array $w, string $to): array
    {
        return $this->render($to, "Elállás: {$w['name']}", 'Szia!', ['Egy vendég elállási nyilatkozatot küldött a weboldalon.'],
            $this->withdrawalRows($w) + ['Teendő' => $w['known']
                ? 'a visszajáró összeget 14 napon belül vissza kell fizetni. Ha bérletről szól, utána a bérlet egyenlegét 0-ra kell állítani az oktatói oldalon'
                : 'ezzel az email címmel nincs bérlet, ezért nem kapott elismervényt. Írj neki, lehet, hogy elgépelte'],
            [], null);
    }

    private function withdrawalRows(array $w): array
    {
        return ['Név' => $w['name'], 'Email' => $w['email'], 'Szerződés' => $w['contract'], 'Elküldve' => self::when($w['at'])];
    }

    /** Jelzés az oldal gazdájának egy weboldalon leadott foglalásról. */
    public function bookingNotice(array $b, string $to): array
    {
        return $this->render($to, "Új foglalás: {$b['name']}, " . self::when($b['starts_at']), 'Szia!',
            ['Egy vendég foglalt a weboldalon.'],
            ['Vendég' => $b['name'], 'Email' => $b['email']] + ($b['phone'] ? ['Telefon' => $b['phone']] : []) + $this->classRows($b) + self::seats($b)
                + ['Fizetés' => $b['method'] === 'pass' ? 'bérletből' : self::payment($b, $b['payment_status'] === 'paid')]
                + ($b['note'] ? ['Megjegyzés' => $b['note']] : []),
            [], null);
    }

    /** Rövid jelzés az oldal gazdájának, mert online lemondáskor más nem szól neki. */
    public function cancelNotice(array $b, string $to): array
    {
        return $this->render($to, "Lemondás: {$b['name']}, " . self::when($b['starts_at']), 'Szia!',
            ['Egy vendég online lemondta a foglalását, a helye felszabadult.'],
            ['Vendég' => $b['name']] + $this->classRows($b) + self::seats($b) + [
                'Határidő' => $b['refunded'] ? 'időben mondta le' : "{$b['cancel_hours']} órán belül mondta le",
            ] + ($b['payment_status'] === 'refund_due' ? ['Teendő' => 'visszajár ' . self::huf($b['price_huf']) . ', az oktatói oldalon az óránál intézheted'] : []),
            [], null);
    }

    /** Jelzés az oldal gazdájának, mert a bérletrendelésről más nem szól neki. */
    public function orderNotice(array $p, string $to): array
    {
        return $this->render($to, "Bérletrendelés: {$p['name']}, {$p['credits']} alkalom", 'Szia!',
            [$p['status'] === 'active' ? 'Egy vendég bérletet vett a weboldalon, és online kifizette.' : 'Egy vendég bérletet rendelt a weboldalon.'],
            ['Vendég' => $p['name'], 'Email' => $p['email'], 'Bérlet' => $p['credits'] . ' alkalom', 'Fizetés' => self::payment($p, $p['status'] === 'active')],
            [], null);
    }

    /** Összeg és fizetési mód. A paid_by a befizetés forrása: manual = az oktató jelölte, más = online. */
    private static function payment(array $d, bool $paid): string
    {
        return self::huf($d['price_huf']) . match (true) {
            $paid && str_ends_with((string) $d['paid_by'], '-proba') => ', fizetve online (próba)',
            $paid && $d['paid_by'] !== 'manual' => ', fizetve online',
            $paid => ', fizetve a helyszínen',
            $d['method'] === 'card' => ', online fizetés, még nincs kifizetve',
            default => ', a helyszínen készpénzben',
        };
    }

    /** Egy még ki nem fizetett bérlet érvényessége. */
    private static function validity(mixed $days): string
    {
        return match (true) {
            $days === null => 'nem jár le',
            $days % 365 === 0 => 'a kifizetéstől számított ' . $days / 365 . ' évig',
            default => "a kifizetéstől számított $days napig",
        };
    }

    /** @return string[] mi lett az alkalommal vagy a pénzzel */
    private function refund(array $b): array
    {
        if ($b['method'] === 'pass') {
            return [$b['refunded']
                ? "A bérletedre visszakerült {$b['seats']} alkalom, így most {$b['pass_balance']} alkalmad van."
                : "A bérletedről levont alkalom nem jár vissza. Még {$b['pass_balance']} alkalmad van."];
        }
        return match ($b['payment_status']) {
            'refund_due' => ['A kifizetett ' . self::huf($b['price_huf']) . ' visszajár, ' . ($b['paid_by'] === 'manual'
                ? 'ezzel kapcsolatban keresni fogunk.' : 'visszaküldjük arra a bankkártyára, amellyel fizettél.')],
            'paid' => ['A kifizetett óradíj nem jár vissza.'],
            default => [],
        };
    }

    private function classRows(array $b, string $label = 'Időpont'): array
    {
        return [$label => self::when($b['starts_at']) . " ({$b['duration_min']} perc)", 'Óra' => $b['location'], 'Cím' => $b['address']];
    }

    /** Egy foglalás egy főre szól; a létszám csak a régi, többfős foglalásoknál érdekes. */
    private static function seats(array $b): array { return $b['seats'] > 1 ? ['Létszám' => $b['seats'] . ' fő'] : []; }

    private function cancelUrl(array $b): string { return "{$this->baseUrl}/lemondas/?k={$b['cancel_token']}"; }

    private function timetable(): array { return ['Órarend megnyitása', "{$this->baseUrl}/orarend"]; }

    private function letter(array $d, string $subject, array $intro, array $rows, array $outro, ?array $button, ?string $qr = null): array
    {
        // A nevet bárki beírhatja más email címéhez, ezért csak névnek látszó szöveg kerülhet a levélbe.
        $isName = mb_strlen($d['name']) <= 60 && preg_match('/^[\p{L}\'-]+\.?( [\p{L}\'-]+\.?)*$/u', $d['name']);
        return $this->render($d['email'], $subject, $isName ? "Kedves {$d['name']}!" : 'Szia!', $intro, $rows, $outro, $button, $qr);
    }

    /**
     * @param ?array{string, string} $button felirat és cím
     * @param ?string $qr a QR-kódba kerülő cím
     */
    private function render(string $to, string $subject, string $greeting, array $intro, array $rows, array $outro, ?array $button, ?string $qr = null): array
    {
        $e = fn (mixed $v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $text = "$greeting\n\n" . implode("\n\n", $intro) . "\n\n";
        $html = '<p>' . $e($greeting) . '</p>' . implode('', array_map(fn ($p) => '<p>' . $e($p) . '</p>', $intro))
            . '<table cellpadding="0" cellspacing="0" style="width:100%;background:#f3f1ea;border-radius:12px;padding:10px 16px">';
        foreach ($rows as $label => $value) {
            $text .= "$label: $value\n";
            $html .= '<tr><td style="padding:6px 12px 6px 0;color:#6b6b60;vertical-align:top;white-space:nowrap">' . $e($label)
                . '</td><td style="padding:6px 0;font-weight:bold">' . $e($value) . '</td></tr>';
        }
        $html .= '</table>';
        if ($qr) {
            $html .= '<p style="text-align:center"><img alt="QR-kód az órára" width="240" height="240" src="data:image/png;base64,'
                . base64_encode(Qr::png($qr)) . '"></p>';
        }
        foreach ($outro as $p) {
            $text .= "\n$p\n";
            $html .= '<p>' . $e($p) . '</p>';
        }
        if ($button) {
            $text .= "\n{$button[0]}: {$button[1]}\n";
            $html .= '<p><a href="' . $e($button[1]) . '" style="display:inline-block;background:#4e7a60;color:#ffffff;text-decoration:none;padding:12px 22px;border-radius:22px">'
                . $e($button[0]) . '</a></p>';
        }
        $text .= "\nÜdvözlettel:\nBea, Énidőm Beával Pilates\n" . self::CONTACT . "\n";
        $html .= '<p>Üdvözlettel:<br>Bea, Énidőm Beával Pilates<br><span style="color:#6b6b60;font-size:14px">' . self::CONTACT . '</span></p>';
        return ['to' => $to, 'subject' => $subject, 'text' => $text,
            'html' => '<!DOCTYPE html><html lang="hu"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1"></head>'
                . '<body style="margin:0;padding:20px;font-family:Arial,sans-serif;font-size:16px;line-height:1.5;color:#2f332c"><div style="max-width:560px;margin:0 auto">'
                . $html . '</div></body></html>'];
    }

    public static function when(string $sql): string
    {
        return self::day($sql) . (new DateTimeImmutable($sql))->format(' H:i');
    }

    private static function day(string $sql): string
    {
        $t = new DateTimeImmutable($sql);
        return $t->format('Y. ') . self::MONTHS[(int) $t->format('n')] . $t->format(' j., ') . self::DAYS[(int) $t->format('N')];
    }

    private static function huf(mixed $v): string { return number_format((int) $v, 0, ',', ' ') . ' Ft'; }
}
