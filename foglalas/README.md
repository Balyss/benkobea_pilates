# Foglalás és bérletek

Első változat. **A `main` ágra kerülő kód azonnal élesedik** (FTP Deploy), ezért csak az alábbi beállítás után szabad beolvasztani.

## Mi van benne

- `sql/schema.sql`: táblák. `sql/seed.example.sql`: kezdőadatok a mostani oldalról.
- `src/Studio.php`: az összes szabály (órarend, foglalás, lemondás, bérlet, fizetettnek jelölés).
- `../api/orarend.php`, `../api/foglalas.php`: ezeket hívja a `script.js`.
- `../oktato/`: jelszavas oktatói oldal: foglalások, bérlet felvétele, fizetettnek jelölés.

## Szabályok (munkafeltevések)

- Túlfoglalás: foglaláskor az óra sora zárolódik, így az egyszerre érkezők sorban kapnak helyet.
- Bérletnél a **foglalás** vonja le az alkalmat, fejenként egyet. A későbbi QR-olvasó ezért a már lefoglalt vendégnél csak jelenlétet rögzítsen, ne vonjon le újra.
- Lemondás 24 órával előtte: az alkalom visszajár. Később: elvész (ÁSZF 5. pont).
- Az érvényesség a fizetés napjától számít, és az óra napján kell érvényesnek lennie. Üres `validity_days` = nem jár le.
- Az online fizetés majd ugyanazt a `markPassPaid` / `markBookingPaid` lépést hívja.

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
7. `/proba/oktato/`: belépés, majd "Órák létrehozása".
8. `/proba/orarend.html`: próbafoglalás.

Élesítés: próbaadatok törlése, `config.php` feltöltése az éles `foglalas/` mappába, az ág beolvasztása a `main`-be, a `proba` mappa törlése.
Az órákat a gomb helyett napi cron is létrehozhatja: `php foglalas/bin/generate-sessions.php 8`.

## Teszt

Csak üres tesztadatbázison: `schema.sql` + `seed.example.sql` betöltése, majd
`TEST_DSN='mysql:host=...;dbname=...;charset=utf8mb4' TEST_USER=... TEST_PASSWORD=... php foglalas/tests/run.php`
