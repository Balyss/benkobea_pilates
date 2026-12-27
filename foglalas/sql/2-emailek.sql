-- Kimenő levelek várólistája. A meglévő adatokhoz nem nyúl, többször is futtatható.
-- A sikeresen elküldött levél sora törlődik; ami itt marad, az még nem ment ki.
CREATE TABLE IF NOT EXISTS emails (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  recipient VARCHAR(190) NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body_text MEDIUMTEXT NOT NULL,
  body_html MEDIUMTEXT NOT NULL,
  attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
  next_try_at DATETIME NOT NULL,
  last_error VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  KEY ix_due (next_try_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
