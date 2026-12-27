# Foglalás és bérletek

Első változat. **A `main` ágra kerülő kód azonnal élesedik** (FTP Deploy), ezért csak az alábbi beállítás után szabad beolvasztani.

## Mi van benne

- `sql/schema.sql`: táblák. `sql/seed.example.sql`: kezdőadatok a mostani oldalról.
- `src/Studio.php`: az összes szabály (órarend, foglalás, lemondás, bérlet, fizetettnek jelölés).
- `../api/orarend.php`, `../api/foglalas.php`: ezeket hívja a `script.js`.
- `../oktato/`: jelszavas oktatói oldal telefonra: ki foglalt, vendég felvétele és törlése, órák, heti órarend, helyszínek, bérletek módosítása. Nézete: `views/oktato.php`.

## Szabályok (munkafeltevések)

- Túlfoglalás: foglaláskor az óra sora zárolódik, így az egyszerre érkezők sorban kapnak helyet.
- Bérletnél a **foglalás** vonja le az alkalmat, fejenként egyet. A későbbi QR-olvasó ezért a már lefoglalt vendégnél csak jelenlétet rögzítsen, ne vonjon le újra.
- Lemondás 24 órával előtte: az alkalom visszajár. Később: elvész (ÁSZF 5. pont).
- Az érvényesség a fizetés napjától számít, és az óra napján kell érvényesnek lennie. Üres `validity_days` = nem jár le.
- Az online fizetés majd ugyanazt a `markPassPaid` / `markBookingPaid` lépést hívja.

- Heti óra módosításakor a foglalás nélküli órák követik a változást, a foglaltak a régi beállítással maradnak.
- Az áthelyezett óra eredeti helyén egy rejtett, `cancelled` sor marad, hogy a heti rend ne hozza újra létre.
- A `berlet.html` ára és szövege nem az adatbázisból jön, külön kell átírni.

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
3. phpMyAdmin, Importálás: `foglalas/sql/schema.sql`, utána `foglalas/sql/seed.example.sql`. Mindkettőt egyszer.
4. A saját gépen `foglalas/config.example.php` másolása `foglalas/config.php` néven, és kitöltése. Ez a fájl nem kerülhet a repóba.
5. FTP-vel a kicsomagolt tartalom feltöltése a weboldal mappáján belül egy új `proba` mappába.
6. `/proba/foglalas/README.md` megnyitása: hibát kell adnia. Ha megjelenik a szöveg, a `.htaccess` nem működik.
7. `/proba/oktato/`: belépés (ez nyolc hétre előre létrehozza az órákat), majd Beállítások, Új heti óra: Nyírpazony, hétfő 18:00. **Ez kitalált időpont, élesítés előtt az oktató ellenőrizze.**
8. `/proba/orarend.html`: próbafoglalás.

### Élesítés

1. Az `adatkezeles.html` `[EGYEZTETNI]` részeinek kitöltése. Amíg ilyen van benne, nem mehet a `main`-be.
2. Az oktató ellenőrzi az órarendet az oktatói oldalon.
3. phpMyAdmin, Exportálás: biztonsági mentés.
4. phpMyAdmin, Importálás: `sql/probaadatok-torlese.sql`. **Csak élesítés előtt, mert minden foglalást és bérletet töröl.** Az órarend, a helyszínek és a bérletfajták megmaradnak.
5. Az éles `index.html` mellett új `foglalas` mappa, bele a kitöltött `config.php`.
6. Az ág beolvasztása a `main`-be: a GitHub Actions feltölti az oldalt.
7. Ellenőrzés: `/foglalas/README.md` 403-at ad, `/oktato/` beenged, `/orarend.html` mutatja az órákat.
8. A `proba` mappa törlése a tárhelyről.

Visszaállítás: a beolvasztás visszavonása (revert) a `main`-en, ez a régi oldalt tölti vissza.

Az órákat minden belépés pótolja; napi cron is megteheti: `php foglalas/bin/generate-sessions.php 8`.

## Teszt

Csak üres tesztadatbázison: `schema.sql` + `seed.example.sql` betöltése, majd
`TEST_DSN='mysql:host=...;dbname=...;charset=utf8mb4' TEST_USER=... TEST_PASSWORD=... php foglalas/tests/run.php`
