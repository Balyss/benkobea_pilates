-- A Stripe próba módjában (a próbaoldalon) indított fizetések végleges törlése:
-- a velük fizetett foglalások és bérletek, és az ilyen bérletből foglalt órák.
-- Valódi (stripe) és helyben (manual) fizetéshez nem nyúl. Előtte: phpMyAdmin, Exportálás.
-- Akkor futtasd, amikor a próbaoldalon már senki nem próbál fizetni.
CREATE TEMPORARY TABLE proba_berlet AS
  SELECT pass_id AS id FROM payments WHERE source = 'stripe-proba' AND pass_id IS NOT NULL
  UNION SELECT pass_id FROM checkouts WHERE provider_ref LIKE 'cs\_test\_%' AND pass_id IS NOT NULL;
CREATE TEMPORARY TABLE proba_foglalas AS
  SELECT booking_id AS id FROM payments WHERE source = 'stripe-proba' AND booking_id IS NOT NULL
  UNION SELECT booking_id FROM checkouts WHERE provider_ref LIKE 'cs\_test\_%' AND booking_id IS NOT NULL;
INSERT INTO proba_foglalas SELECT id FROM bookings WHERE pass_id IN (SELECT id FROM proba_berlet);

START TRANSACTION;
DELETE FROM checkouts   WHERE booking_id IN (SELECT id FROM proba_foglalas);
DELETE FROM checkouts   WHERE pass_id    IN (SELECT id FROM proba_berlet);
DELETE FROM payments    WHERE booking_id IN (SELECT id FROM proba_foglalas);
DELETE FROM payments    WHERE pass_id    IN (SELECT id FROM proba_berlet);
DELETE FROM payments    WHERE source = 'stripe-proba';
DELETE FROM pass_ledger WHERE booking_id IN (SELECT id FROM proba_foglalas);
DELETE FROM pass_ledger WHERE pass_id    IN (SELECT id FROM proba_berlet);
DELETE FROM bookings    WHERE id         IN (SELECT id FROM proba_foglalas);
DELETE FROM passes      WHERE id         IN (SELECT id FROM proba_berlet);
COMMIT;
