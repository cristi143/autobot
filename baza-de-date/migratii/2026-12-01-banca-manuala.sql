-- ============================================================================
-- Banca manuală (tabul „Lucru"): 1000 USDC fictivi, ZEC cumpărat și vândut
-- de mână, din pagină. Prefix `m_`. Nu atinge nimic din băncile A–G (`b_*`)
-- și nici tabelele vechi `u_*`.
--
-- SE RULEAZĂ O SINGURĂ DATĂ, din cPanel → phpMyAdmin → click pe baza
-- marcelpa_autobot în stânga → tab SQL (sau Import), ÎNAINTEA deploy-ului
-- codului. Reimportul e sigur: tabelele sunt IF NOT EXISTS, iar banca se
-- inserează doar dacă nu există deja.
--
-- Convențiile bazei: timpul BIGINT ms UTC; banii și prețurile DECIMAL.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;


-- Soldurile băncii. Un singur rând deocamdată (id = 1).
CREATE TABLE IF NOT EXISTS m_banci (
  id               INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  nume             VARCHAR(64)    NOT NULL,
  usdc             DECIMAL(30,10) NOT NULL,
  zec              DECIMAL(30,10) NOT NULL DEFAULT 0,
  capital_initial  DECIMAL(30,10) NOT NULL,
  pornita_la       BIGINT         NOT NULL,
  actualizat_la    BIGINT         NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Fiecare cumpărare și vânzare, cu prețurile pieței din clipa ordinului.
-- Cumpărarea se face la ask, vânzarea la bid, comision 0,075% pe parte.
--   valoare  = cantitate × preț, înainte de comision
--   comision = în USDC
--   cerere   = ce a cerut utilizatorul („25%", „150 USDC"), pentru istoric
CREATE TABLE IF NOT EXISTS m_tranzactii (
  id          INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  banca_id    INT UNSIGNED   NOT NULL,
  moment      BIGINT         NOT NULL,
  parte       ENUM('buy','sell') NOT NULL,
  cantitate   DECIMAL(30,10) NOT NULL,
  pret        DECIMAL(20,8)  NOT NULL,
  valoare     DECIMAL(30,10) NOT NULL,
  comision    DECIMAL(30,10) NOT NULL,
  usdc_dupa   DECIMAL(30,10) NOT NULL,
  zec_dupa    DECIMAL(30,10) NOT NULL,
  bid         DECIMAL(20,8)  NOT NULL,
  ask         DECIMAL(20,8)  NOT NULL,
  cerere      VARCHAR(64)    NOT NULL,
  PRIMARY KEY (id),
  KEY k_banca_moment (banca_id, moment),
  CONSTRAINT fk_m_tranzactie_banca FOREIGN KEY (banca_id) REFERENCES m_banci (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- Banca de pornire: 1000 USDC, din clipa rulării migrației.
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la)
SELECT 1, 'Manuală', 1000, 0, 1000,
       CAST(UNIX_TIMESTAMP(NOW(3)) * 1000 AS UNSIGNED),
       CAST(UNIX_TIMESTAMP(NOW(3)) * 1000 AS UNSIGNED)
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 1);
