# Foglalás és bérletek

Első változat. **A `main` ágra kerülő kód azonnal élesedik** (FTP Deploy), ezért csak az alábbi beállítás után szabad beolvasztani.

## Mi van benne

- `sql/schema.sql`: táblák. `sql/seed.example.sql`: kezdőadatok a mostani oldalról.
- `src/Studio.php`: az összes szabály (órarend, foglalás, lemondás, bérlet, fizetettnek jelölés). A vendégek a `VISIBLE_DAYS` napon belüli órákat látják (14). Az oktató egy hónapra előre, a későbbi heti órák lenyitható sorban vannak; a későbbi egyedi, módosított, elmaradó vagy foglalt óra mindig a fő listában látszik.
- `../api/orarend.php`, `../api/foglalas.php`: ezeket hívja a `script.js`.
- `src/Letters.php`: a vendégeknek szóló levelek szövege (**tervezet**). `src/Outbox.php`: várólista (`emails` tábla). `lib/PHPMailer`: levélküldő könyvtár, 7.5.0 (LGPL 2.1).
- `../lemondas/`: a visszaigazoló levél lemondó linkje ide visz.
- `../elallas/`: elállás a weboldalon rendelt bérlettől. Az oldal gazdájának és a vendégnek levelet küld, a bérletet nem módosítja.
- `../oktato/`: jelszavas oktatói oldal telefonra: ki foglalt, vendég felvétele és törlése, órák, heti órarend, helyszínek, bérletek módosítása. Nézete: `views/oktato.php`.

## Szabályok (munkafeltevések)

- Egy foglalás egy főre szól, a weboldalon és az oktatói oldalon is. A több fős régi foglalások továbbra is működnek.
- Túlfoglalás: foglaláskor az óra sora zárolódik, így az egyszerre érkezők sorban kapnak helyet.
- Bérletnél a **foglalás** vonja le az alkalmat, fejenként egyet. A QR-kód beolvasásakor ezért a már lefoglalt vendégnél nincs mit levonni.
- Lemondás 24 órával előtte: az alkalom visszajár. Később: elvész (ÁSZF 5. pont).
- Az érvényesség a fizetés napjától számít, és az óra napján kell érvényesnek lennie. A `validity_days` 365: 1 naptári év (365 többszöröse mindig egész évet jelent). Üresen nem jár le. A lejárt bérletre visszakerült alkalomhoz (pl. elmaradt óra) az oktató kézzel hosszabbíthat.
- Fizetési mód: `method` (cash = helyben, card = online) azt mondja meg, mit választott a vendég. Hogy mivel fizetett, azt a `payments.source` mutatja: `manual` = helyben, az oktató jelölte; minden más (pl. `stripe`) = online.
- Online fizetés: lásd lent. A weboldalon csak akkor választható, ha a `config.php`-ban van Stripe-kulcs.
- Bérlet a `berlet.html` oldalon rendelhető (`../api/berlet.php`). Fizetésig nem használható.

- Megőrzés: `Studio::purge()` az óra után egy évvel véglegesen törli a foglalást, az elfogyott, lejárt vagy ki nem fizetett bérletet egy évvel az utolsó mozgása után. Az órarend és az oktatói oldal megnyitásakor fut. A használható bérlet nem törlődik. Az `adatkezeles.html` ugyanezt írja, a kettőt együtt kell módosítani.
- Heti óra módosításakor a foglalás nélküli órák követik a változást, a foglaltak a régi beállítással maradnak.
- Az elmaradó óra (`cancelled`) pirossal látszik a vendégeknek, foglalni nem lehet rá. Az oktató visszaállíthatja vagy leveheti az órarendről (`hidden`).
- Heti óra törlésekor a jövőbeli órái is eltűnnek, kivéve, amelyikre van érvényes foglalás; ezeket az oktató egyenként jelöli elmaradónak.
- Az áthelyezett óra eredeti helyén egy rejtett, `hidden` sor marad, hogy a heti rend ne hozza újra létre.
- A `berlet.html` ára, szövege és érvényessége (és az `aszf.html` 4. pontja) nem az adatbázisból jön, külön kell átírni.

## QR-kódos bérlet

- A bérlet levelében lévő QR-kód az `/oktato/?berlet=KÓD` címet tartalmazza. Az oktató a telefonja kamerájával olvassa be, és a belépés után a név, az egyenleg és az érvényesség látszik. A megnyitás semmit nem von le, csak a Levonás gomb.
- Ha a vendég aznap a bérletéből foglalt, az oldal kiírja, hogy az alkalom már le van vonva. Ha helyszíni fizetéssel foglalt, a gomb azt a foglalást fizeti ki a bérletből. Foglalás nélkül a kiválasztott mai órára veszi fel, betelt órára is.
- A lap tetején színes jelzés mutatja, érvényes-e a bérlet. Az elfogyott, lejárt vagy kifizetetlen bérlet piros, és nem lehet róla levonni. Ha viszont a vendégnek van mai, kifizetett foglalása, az üres bérlet is zöld, mert az alkalmat a foglaláskor már levontuk.
- Az űrlap elküldi a képernyőn látott egyenleget. Ha közben megváltozott, nem von le, így a dupla koppintás sem von le kétszer.
- Tévedés javítása: az Órák lapon a foglalás törlése (az alkalom visszajár), óra nélküli levonásnál a Bérletek lapon a bérlet módosítása.
- Belépéskor választható, hogy az eszköz 30 napig belépve maradjon. Az `admin_password` cseréje minden eszközt kiléptet.
- A foglalás visszaigazoló levelében is van QR-kód: `/oktato/?foglalas=KÓD`. Beolvasás után a Megjött gomb rögzíti az érkezést (`bookings.arrived_at`), helyszíni fizetésnél egyben a fizetést is. Egy foglalás csak egyszer és csak az óra napján használható fel; tévedésnél visszavonható. Ugyanez a gomb QR-kód nélkül az Órák lapon is ott van.
- `src/Qr.php` készíti a képet (zlib kell hozzá, GD nem), `lib/qrcode`: QRCode for PHP, Kazuhiko Arase, MIT licenc.

## Online fizetés (Stripe)

- Bekapcsolás: `config.php`, `stripe`, `secret_key`. Üresen a vendégek csak a helyben fizetést látják. Próbakulccsal (`sk_test_`, `rk_test_`) az élő oldalon nem kapcsol be, csak a `proba` mappában.
- A vendég a Stripe oldalán fizet, a kártyaadat hozzánk nem jut el. Fizetésig a foglalás `pending`, és 35 percig fogja a helyet. Levél csak fizetés után megy.
- `src/Payments.php` beszél a Stripe-pal, `src/Stripe.php` a hívó, a `checkouts` tábla a megkezdett fizetések. Más szolgáltatóhoz ezt a két fájlt kell cserélni.
- Azt, hogy fizetett-e, mindig a Stripe-tól kérdezzük meg: a visszatéréskor (`../fizetes/`), a Stripe értesítésekor (`../api/fizetes.php`), és 2 percenként, amikor valaki megnyitja az órarendet vagy az oktatói oldalt. A Stripe felületén a webhook címe `https://enidombeaval.hu/api/fizetes.php`, eseményei `checkout.session.completed` és `checkout.session.expired`. Webhook nélkül is működik, csak lassabban veszi észre, ha a vendég fizetés után becsukta az ablakot.
- Visszajáró óradíj: az Órák lapon, a lemondott vendégnél gomb küldi vissza a kártyára. Bérlet árát (elállás) a Stripe felületén kell visszaküldeni, utána a bérlet egyenlegét 0-ra állítani.
- `payments.source`: `stripe` = valódi, `stripe-proba` = próbafizetés, nem jött pénz.
- A próba és az élő oldal közös adatbázist használ: a próbafizetéssel vett bérlet és foglalás az élő oldalon is látszik, ezért próba után törölni kell: `sql/probafizetesek-torlese.sql`.

## Levelek

Levél megy: foglaláskor, lemondáskor (a vendégnek és a `notify` címre), ha az oktató foglalást töröl, órát áthelyez vagy elmaradtnak jelöl, és ha egy bérlet fizetett lesz. Az óra árának vagy férőhelyének változásáról nem.

- A levél a foglalással egy tranzakcióban kerül a várólistára, és csak utána megy ki. Küldési hiba a foglalást nem érinti.
- A sikertelen levél 10 perc múlva újra sorra kerül (legfeljebb 6 próba), amikor valaki foglal, lemond vagy az oktatói oldalt nézi. Az oktatói oldal kiírja, mi nem ment ki és miért.
- Magától nem megy ki újra az a levél, amelynek a küldése közben megszakadt (lehet, hogy már megérkezett), és az egy napnál régebbi sem. Ezek az oktatói oldalon látszanak, és onnan lehet őket újraküldeni vagy törölni.
- Elküldés után a levél sora törlődik az adatbázisból.
- Beállítás: a `config.php` `mail` része. Amíg a `user` vagy a `password` üres, nem készül levél. A küldő cím cseréjéhez csak ezt a részt kell átírni (`user`, `password`, `host`).
- A küldő egy rackhostos postafiók: `smtp.rackhost.hu`, 465. A domainnél be kell kapcsolni a DKIM-et (Emailek, Részletek, Beállítások, Haladó), különben a Gmail visszautasíthatja a leveleket. A küldést az oktatói oldalon a Beállítások, Próbalevél küldése gomb ellenőrzi.
- Gmailről csak a `smtp.gmail.com` címen, alkalmazásjelszóval lehet küldeni. Nem ellenőrzött, hogy a tárhelyről elérhető-e.
- Egy email címmel naponta legfeljebb 20 foglalás küldhető az űrlapról.
- A weboldalon leadott foglalásról, bérletrendelésről, lemondásról és elállásról a `notify` cím is kap értesítőt. Az oktató által felvett vendégről nem.

## Adatbázis: MySQL vagy Supabase

| | Rackhost MySQL | Supabase |
|---|---|---|
| Ár | a tárhelyben benne van | ingyenes csomag, vagy 25 USD/hó-tól |
| Leállás | nincs ilyen szabály | az ingyenes csomag 7 nap alacsony forgalom után szünetel |
| Mentés | saját mentést kell időzíteni | az ingyenesben nincs automatikus mentés |
| Kapcsolat | ugyanott, PHP-ból közvetlenül | külön szolgáltató, hálózaton át |

Munkafeltevés: **MySQL**. A túlfoglalás elleni védelem mindkettővel ugyanolyan biztos.
Forrás: supabase.com/pricing, supabase.com/docs (project pausing), 2026-12-27.

## Beállítás

Próba az élő oldal módosítása nélkül: minden egy külön `proba` mappába kerül a tárhelyen.

1. PHP 8.0 vagy újabb a Rackhoston.
2. GitHubon a `foglalas-alapok` ág letöltése ZIP-ben, kicsomagolás.
3. phpMyAdmin, Importálás: `foglalas/sql/schema.sql`, utána `foglalas/sql/seed.example.sql`, mindkettőt egyszer, végül `2-emailek.sql`, `3-megjelenes.sql`, `4-fizetesi-mod.sql`, `5-berlet-lejarat.sql` és `6-online-fizetes.sql`.
4. A saját gépen `foglalas/config.example.php` másolása `foglalas/config.php` néven, és kitöltése. Ez a fájl nem kerülhet a repóba.
5. FTP-vel a kicsomagolt tartalom feltöltése a weboldal mappáján belül egy új `proba` mappába.
6. `/proba/foglalas/README.md` megnyitása: hibát kell adnia. Ha megjelenik a szöveg, a `.htaccess` nem működik.
7. `/proba/oktato/`: belépés (ez nyolc hétre előre létrehozza az órákat), majd Beállítások, Új heti óra: Nyírpazony, hétfő 18:00. **Ez kitalált időpont, élesítés előtt az oktató ellenőrizze.**
8. `/proba/orarend.html`: próbafoglalás.

### Új fájlok a próbaoldalra

A `.github/workflows/proba.yml` feltölti az ágat a `proba` mappába, ha egy `claude/` ágon változik a `.github/proba-feltoltes.txt`. Feltöltéshez elég ebbe egy új sort írni. A `config.php`-hoz és az élő oldalhoz nem nyúl. A `proba` mappába kézzel ne kerüljön fájl, mert a feltöltő csak a saját előző feltöltéséhez képest nézi, mi változott. Az új SQL-fájlokat továbbra is kézzel kell importálni, a feltöltés előtt.

### Élesítés

1. Az `adatkezeles.html` és az `aszf.html` `[EGYEZTETNI]` részeinek kitöltése. Amíg ilyen van benne, nem mehet a `main`-be.
2. Az oktató ellenőrzi az órarendet az oktatói oldalon, és jóváhagyja a levelek szövegét. A `mail` részben a végleges küldő cím szerepel.
3. phpMyAdmin, Exportálás: biztonsági mentés.
4. phpMyAdmin, Importálás: `sql/probaadatok-torlese.sql`. **Csak élesítés előtt, mert minden foglalást és bérletet töröl.** Az órarend, a helyszínek és a bérletfajták megmaradnak.
5. Az éles `index.html` mellett új `foglalas` mappa, bele a kitöltött `config.php`.
6. Az ág beolvasztása a `main`-be: a GitHub Actions feltölti az oldalt.
7. Ellenőrzés: `/foglalas/README.md` 403-at ad, `/oktato/` beenged, `/orarend.html` mutatja az órákat.
8. A `proba` mappa törlése a tárhelyről.

Visszaállítás: a beolvasztás visszavonása (revert) a `main`-en, ez a régi oldalt tölti vissza.

Az órákat minden belépés pótolja; napi cron is megteheti: `php foglalas/bin/generate-sessions.php 8`.

## Teszt

Csak üres tesztadatbázison: `schema.sql` + `seed.example.sql` + `2-emailek.sql` + `3-megjelenes.sql` + `4-fizetesi-mod.sql` + `5-berlet-lejarat.sql` + `6-online-fizetes.sql` betöltése, majd
`TEST_DSN='mysql:host=...;dbname=...;charset=utf8mb4' TEST_USER=... TEST_PASSWORD=... php foglalas/tests/run.php`
