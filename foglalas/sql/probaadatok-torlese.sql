-- CSAK ÉLESÍTÉS ELŐTT! Minden foglalást, eladott bérletet, befizetést és vendéget
-- véglegesen töröl. Előtte: phpMyAdmin, Exportálás.
-- Megmarad: órák, heti órarend, helyszínek, bérletfajták.
START TRANSACTION;
DELETE FROM emails;
DELETE FROM checkouts;
DELETE FROM payments;
DELETE FROM pass_ledger;
DELETE FROM bookings;
DELETE FROM passes;
DELETE FROM customers;
COMMIT;
