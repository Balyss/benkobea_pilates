-- Hogyan szeretné kifizetni a vendég a bérletet: cash = a helyszínen, card = online.
-- A meglévő adatokhoz nem nyúl. Egyszer kell futtatni; másodszorra "Duplicate column" hibát ad, ami nem baj.
ALTER TABLE passes ADD COLUMN method ENUM('cash','card') NOT NULL DEFAULT 'cash';
