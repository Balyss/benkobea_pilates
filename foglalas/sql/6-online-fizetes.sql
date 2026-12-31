-- Online fizetés. A meglévő adatokhoz nem nyúl, többször is futtatható.
-- pending: online fizetésre váró foglalás, a helyet a fizetési idő végéig fogja.
ALTER TABLE bookings MODIFY status ENUM('confirmed','cancelled','pending') NOT NULL DEFAULT 'confirmed';
ALTER TABLE bookings MODIFY payment_status ENUM('unpaid','paid','refund_due','refunded') NOT NULL DEFAULT 'unpaid';

-- Egy megkezdett online fizetés. Pontosan az egyik van kitöltve: booking_id vagy pass_id.
CREATE TABLE IF NOT EXISTS checkouts (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  token CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE COMMENT 'a visszatérő oldal címében',
  booking_id INT UNSIGNED NULL UNIQUE,
  pass_id INT UNSIGNED NULL UNIQUE,
  amount_huf INT UNSIGNED NOT NULL,
  provider_ref VARCHAR(190) NULL UNIQUE COMMENT 'Stripe Checkout Session azonosító',
  url TEXT NULL,
  status ENUM('open','paid','closed') NOT NULL DEFAULT 'open',
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  next_check_at DATETIME NOT NULL,
  KEY ix_due (status, next_check_at),
  FOREIGN KEY (booking_id) REFERENCES bookings (id),
  FOREIGN KEY (pass_id) REFERENCES passes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
