-- Foglalás + bérlet adatmodell (MySQL / MariaDB, InnoDB).
-- Minden időpont magyar helyi idő (Europe/Budapest); a "most" értéket a PHP adja.
SET NAMES utf8mb4;

CREATE TABLE locations (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  address VARCHAR(200) NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Heti ismétlődő órák; ebből készülnek a konkrét alkalmak.
CREATE TABLE schedule_rules (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  location_id INT UNSIGNED NOT NULL,
  weekday TINYINT UNSIGNED NOT NULL COMMENT '1 = hétfő ... 7 = vasárnap',
  start_time TIME NOT NULL,
  duration_min SMALLINT UNSIGNED NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  price_huf INT UNSIGNED NOT NULL,
  active TINYINT(1) NOT NULL DEFAULT 1,
  UNIQUE KEY uq_rule (location_id, weekday, start_time),
  FOREIGN KEY (location_id) REFERENCES locations (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Egy konkrét, foglalható óra. Egyedileg is átírható (férőhely, ár, elmarad).
CREATE TABLE class_sessions (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  location_id INT UNSIGNED NOT NULL,
  starts_at DATETIME NOT NULL,
  duration_min SMALLINT UNSIGNED NOT NULL,
  capacity SMALLINT UNSIGNED NOT NULL,
  price_huf INT UNSIGNED NOT NULL,
  status ENUM('open','cancelled') NOT NULL DEFAULT 'open',
  UNIQUE KEY uq_session (location_id, starts_at),
  KEY ix_start (starts_at),
  FOREIGN KEY (location_id) REFERENCES locations (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE customers (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  email VARCHAR(190) NOT NULL UNIQUE,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(40) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE pass_types (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(100) NOT NULL UNIQUE,
  credits SMALLINT UNSIGNED NOT NULL,
  price_huf INT UNSIGNED NOT NULL,
  validity_days SMALLINT UNSIGNED NULL COMMENT 'NULL = nem jár le',
  active TINYINT(1) NOT NULL DEFAULT 1
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Az eladáskori feltételeket átmásoljuk, így a típus későbbi módosítása nem érinti.
CREATE TABLE passes (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id INT UNSIGNED NOT NULL,
  pass_type_id INT UNSIGNED NOT NULL,
  token CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE COMMENT 'titkos kód, később ez lesz a QR-ben',
  credits SMALLINT UNSIGNED NOT NULL,
  price_huf INT UNSIGNED NOT NULL,
  validity_days SMALLINT UNSIGNED NULL,
  status ENUM('pending','active') NOT NULL DEFAULT 'pending',
  valid_until DATE NULL,
  created_at DATETIME NOT NULL,
  FOREIGN KEY (customer_id) REFERENCES customers (id),
  FOREIGN KEY (pass_type_id) REFERENCES pass_types (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE bookings (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  session_id INT UNSIGNED NOT NULL,
  customer_id INT UNSIGNED NOT NULL,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(40) NULL,
  seats TINYINT UNSIGNED NOT NULL,
  method ENUM('cash','pass','card') NOT NULL,
  pass_id INT UNSIGNED NULL,
  price_huf INT UNSIGNED NOT NULL,
  payment_status ENUM('unpaid','paid','refund_due') NOT NULL DEFAULT 'unpaid',
  status ENUM('confirmed','cancelled') NOT NULL DEFAULT 'confirmed',
  request_key CHAR(36) CHARACTER SET ascii NOT NULL UNIQUE COMMENT 'dupla kattintás ellen',
  cancel_token CHAR(32) CHARACTER SET ascii NOT NULL UNIQUE,
  note VARCHAR(500) NULL,
  created_at DATETIME NOT NULL,
  cancelled_at DATETIME NULL,
  KEY ix_session (session_id, status),
  FOREIGN KEY (session_id) REFERENCES class_sessions (id),
  FOREIGN KEY (customer_id) REFERENCES customers (id),
  FOREIGN KEY (pass_id) REFERENCES passes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Bérletmozgások. Az egyenleg mindig SUM(delta), nincs külön tárolt szám.
CREATE TABLE pass_ledger (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  pass_id INT UNSIGNED NOT NULL,
  booking_id INT UNSIGNED NULL,
  delta SMALLINT NOT NULL,
  reason ENUM('purchase','booking','cancel_refund','manual') NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uq_once (booking_id, reason),
  FOREIGN KEY (pass_id) REFERENCES passes (id),
  FOREIGN KEY (booking_id) REFERENCES bookings (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Pontosan az egyik van kitöltve: booking_id vagy pass_id.
CREATE TABLE payments (
  id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  booking_id INT UNSIGNED NULL UNIQUE,
  pass_id INT UNSIGNED NULL UNIQUE,
  amount_huf INT UNSIGNED NOT NULL,
  source VARCHAR(20) NOT NULL COMMENT 'manual, később stripe / simplepay',
  provider_ref VARCHAR(190) NULL,
  paid_at DATETIME NOT NULL,
  UNIQUE KEY uq_ref (source, provider_ref),
  FOREIGN KEY (booking_id) REFERENCES bookings (id),
  FOREIGN KEY (pass_id) REFERENCES passes (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
