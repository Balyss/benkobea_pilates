# Foglalás és bérletek

Első változat. **A `main` ágra kerülő kód azonnal élesedik** (FTP Deploy), ezért csak az alábbi beállítás után szabad beolvasztani.

## Mi van benne

- `sql/schema.sql`: táblák. `sql/seed.example.sql`: példaadatok a mostani oldalról, **egyeztetni kell őket**.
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

1. Rackhoston PHP 8.0 vagy újabb és egy MySQL adatbázis.
2. phpMyAdminban `schema.sql`, majd az átnézett `seed.example.sql`.
3. `config.example.php` másolata `config.php` néven, kitöltve, FTP-n feltöltve a `foglalas/` mappába.
4. Cron, naponta: `php foglalas/bin/generate-sessions.php 8` (nyolc hétre előre létrehozza az órákat).
5. Ellenőrizd, hogy a `/foglalas/README.md` a böngészőből nem nyílik meg.

## Teszt

Csak üres tesztadatbázison: `schema.sql` + `seed.example.sql` betöltése, majd
`TEST_DSN='mysql:host=...;dbname=...;charset=utf8mb4' TEST_USER=... TEST_PASSWORD=... php foglalas/tests/run.php`
