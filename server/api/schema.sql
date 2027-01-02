-- Punch : schéma MySQL / MariaDB (utf8mb4)
-- Les clients et les entrées gardent l'identifiant créé sur le téléphone (synchro hors ligne).

CREATE TABLE IF NOT EXISTS companies (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name          VARCHAR(160) NOT NULL,
  addr          VARCHAR(255) NOT NULL DEFAULT '',
  phone         VARCHAR(60)  NOT NULL DEFAULT '',
  email         VARCHAR(160) NOT NULL DEFAULT '',
  show_rates    TINYINT(1)   NOT NULL DEFAULT 0,      -- les employés voient-ils taux et montants ?
  settings      JSON         NULL,                    -- réglages communs (zone, rappels…)
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  status        VARCHAR(12)  NOT NULL DEFAULT 'active',   -- pending (inscription à approuver), active, suspended, refused
  team_size     INT UNSIGNED NOT NULL DEFAULT 0,
  plan          VARCHAR(20)  NOT NULL DEFAULT '',
  lang          CHAR(2)      NOT NULL DEFAULT 'fr',
  signup_note   TEXT         NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS users (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  company_id    INT UNSIGNED NULL,
  email         VARCHAR(160) NOT NULL,
  name          VARCHAR(160) NOT NULL DEFAULT '',
  pass_hash     VARCHAR(255) NOT NULL,
  role          ENUM('owner','employee') NOT NULL DEFAULT 'employee',
  is_superadmin TINYINT(1)   NOT NULL DEFAULT 0,      -- administrateur de Punch (gestion des entreprises)
  active        TINYINT(1)   NOT NULL DEFAULT 1,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uq_email (email),
  KEY k_company (company_id),
  CONSTRAINT fk_user_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tokens (
  token_hash    CHAR(64)     NOT NULL PRIMARY KEY,
  user_id       INT UNSIGNED NOT NULL,
  device        VARCHAR(120) NOT NULL DEFAULT '',
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_used     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_user (user_id),
  CONSTRAINT fk_token_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS clients (
  id            VARCHAR(48)  NOT NULL,
  company_id    INT UNSIGNED NOT NULL,
  data          JSON         NOT NULL,
  deleted       TINYINT(1)   NOT NULL DEFAULT 0,
  ts            BIGINT       NOT NULL,                -- horodatage serveur (ms) pour la synchro
  PRIMARY KEY (company_id, id),
  KEY k_ts (company_id, ts),
  CONSTRAINT fk_client_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS entries (
  id            VARCHAR(48)  NOT NULL,
  company_id    INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  data          JSON         NOT NULL,
  deleted       TINYINT(1)   NOT NULL DEFAULT 0,
  ts            BIGINT       NOT NULL,
  PRIMARY KEY (company_id, id),
  KEY k_ts (company_id, ts),
  KEY k_user (company_id, user_id, ts),
  CONSTRAINT fk_entry_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Punch en cours de chaque utilisateur (pour que l'entreprise voie qui est en service)
CREATE TABLE IF NOT EXISTS actives (
  user_id       INT UNSIGNED NOT NULL PRIMARY KEY,
  company_id    INT UNSIGNED NOT NULL,
  data          JSON         NULL,
  ts            BIGINT       NOT NULL,
  KEY k_company (company_id),
  CONSTRAINT fk_active_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS photos (
  id            VARCHAR(64)  NOT NULL PRIMARY KEY,
  company_id    INT UNSIGNED NOT NULL,
  user_id       INT UNSIGNED NOT NULL,
  size          INT UNSIGNED NOT NULL,
  created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_company (company_id),
  CONSTRAINT fk_photo_company FOREIGN KEY (company_id) REFERENCES companies(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS login_attempts (
  id            INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ip            VARCHAR(64)  NOT NULL,
  email         VARCHAR(160) NOT NULL,
  at            DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_ip (ip, at),
  KEY k_email (email, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
