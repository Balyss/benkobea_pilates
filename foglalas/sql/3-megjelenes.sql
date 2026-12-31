-- Mikor olvasta be az oktató a foglalást (megjött a vendég). NULL = még nem.
-- A meglévő adatokhoz nem nyúl. Egyszer kell futtatni; másodszorra "Duplicate column" hibát ad, ami nem baj.
ALTER TABLE bookings ADD COLUMN arrived_at DATETIME NULL;
