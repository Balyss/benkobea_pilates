-- A bérletek a kifizetéstől 1 évig érvényesek, és az elmaradó órák látszanak az órarendben. Egyszer kell futtatni.
SET NAMES utf8mb4;
-- hidden = se a vendég, se a heti rend nem számol vele (eddig ezek is "cancelled" sorok voltak).
ALTER TABLE class_sessions MODIFY status ENUM('open','cancelled','hidden') NOT NULL DEFAULT 'open';
UPDATE class_sessions s LEFT JOIN bookings b ON b.session_id = s.id SET s.status = 'hidden' WHERE s.status = 'cancelled' AND b.id IS NULL;
UPDATE pass_types SET validity_days = 365 WHERE validity_days IS NULL;
-- A már felvett próbabérletek is a fizetésüktől számított 1 évig érvényesek.
UPDATE passes p LEFT JOIN payments f ON f.pass_id = p.id
SET p.valid_until = IF(p.status = 'active', DATE(DATE_ADD(COALESCE(f.paid_at, p.created_at), INTERVAL 1 YEAR)), NULL), p.validity_days = 365
WHERE p.validity_days IS NULL AND p.valid_until IS NULL;
