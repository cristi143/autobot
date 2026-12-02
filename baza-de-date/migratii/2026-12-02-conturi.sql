-- ============================================================================
-- Conturile site-ului: login propriu în locul parolei HTTP Basic din cPanel.
--
-- SE RULEAZĂ O SINGURĂ DATĂ, din cPanel → phpMyAdmin → marcelpa_autobot →
-- Import, ÎNAINTEA deploy-ului codului care o cere.
--
-- Utilizatorii NU se pun de aici: repo-ul e public, iar hash-urile parolelor nu
-- au ce căuta în el. Se adaugă separat, cu un fișier SQL care nu intră în git.
-- ============================================================================

SET NAMES utf8mb4;
USE marcelpa_autobot;

-- Parola: password_hash() din PHP (bcrypt). Numele, cu litere mici.
CREATE TABLE IF NOT EXISTS c_utilizatori (
  id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  nume            VARCHAR(40)   NOT NULL,
  parola_hash     VARCHAR(255)  NOT NULL,
  creat_la        BIGINT        NOT NULL,
  ultima_intrare  BIGINT        NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_nume (nume)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- „Ține-mă minte”: cookie-ul e „selector:validator”; aici stă doar sha256(validator).
CREATE TABLE IF NOT EXISTS c_tine_minte (
  id              INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  utilizator_id   INT UNSIGNED  NOT NULL,
  selector        CHAR(24)      NOT NULL,
  validator_hash  CHAR(64)      NOT NULL,
  creat_la        BIGINT        NOT NULL,
  folosit_la      BIGINT        NOT NULL,
  expira_la       BIGINT        NOT NULL,
  agent           VARCHAR(255)  NULL,
  PRIMARY KEY (id),
  UNIQUE KEY u_selector (selector),
  KEY k_utilizator (utilizator_id),
  CONSTRAINT fk_c_tine_utilizator FOREIGN KEY (utilizator_id) REFERENCES c_utilizatori (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Încercările greșite, pe IP (10 în 15 minute = pauză). Se curăță singure după o zi.
CREATE TABLE IF NOT EXISTS c_incercari (
  id      INT UNSIGNED  NOT NULL AUTO_INCREMENT,
  ip      VARCHAR(45)   NOT NULL,
  nume    VARCHAR(40)   NULL,
  moment  BIGINT        NOT NULL,
  PRIMARY KEY (id),
  KEY k_ip_moment (ip, moment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
