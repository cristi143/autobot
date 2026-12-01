-- ============================================================================
-- Două bănci manuale separate (Cristi și Claude) + TP / SL + cumpărare la preț.
--
-- SE RULEAZĂ O SINGURĂ DATĂ (ALTER-urile nu se pot repeta), din cPanel →
-- phpMyAdmin → click pe marcelpa_autobot în stânga → Import, ÎNAINTEA
-- deploy-ului codului. Cere migrația din 2026-12-01 rulată înainte.
--
-- Banca 1 (proba din 01.12.2026) rămâne în bază, dar nu mai apare în pagină.
-- Băncile 2 (Cristi) și 3 (Claude) pornesc cu câte 1000 USDC, în aceeași clipă.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;


-- TP și SL ale poziției deschise (NULL = nesetat), de când sunt active, și
-- ultimul minut verificat de executor. Un ordin se judecă doar pe minutele care
-- încep DUPĂ ce a fost pus — altfel l-ar declanșa trecutul.
ALTER TABLE m_banci
  ADD COLUMN tp              DECIMAL(20,8) NULL AFTER zec,
  ADD COLUMN sl              DECIMAL(20,8) NULL AFTER tp,
  ADD COLUMN tpsl_de_la      BIGINT        NULL AFTER sl,
  ADD COLUMN verificat_pana  BIGINT        NULL AFTER tpsl_de_la;

-- De unde vine fiecare tranzacție și, opțional, de ce (Claude își scrie motivul).
ALTER TABLE m_tranzactii
  ADD COLUMN sursa  ENUM('manual','tp','sl','ordin') NOT NULL DEFAULT 'manual' AFTER parte,
  ADD COLUMN nota   VARCHAR(500) NULL AFTER cerere;


-- Cumpărarea la preț: cel mult una activă pe bancă.
--   tip 'limita' = cumpără dacă prețul SCADE la `pret` (pus sub prețul de atunci)
--   tip 'stop'   = cumpără dacă prețul URCĂ la `pret` (pus peste)
--   mod/valoare  = cât: procent din USDC-ul de la declanșare, sau sumă în USDC
--   tp/sl        = devin TP/SL ale poziției după cumpărare (opționale)
CREATE TABLE IF NOT EXISTS m_ordine (
  id             INT UNSIGNED   NOT NULL AUTO_INCREMENT,
  banca_id       INT UNSIGNED   NOT NULL,
  stare          ENUM('activ','executat','anulat') NOT NULL DEFAULT 'activ',
  tip            ENUM('limita','stop') NOT NULL,
  pret           DECIMAL(20,8)  NOT NULL,
  mod_suma       ENUM('procent','suma') NOT NULL,
  valoare        DECIMAL(30,10) NOT NULL,
  tp             DECIMAL(20,8)  NULL,
  sl             DECIMAL(20,8)  NULL,
  nota           VARCHAR(500)   NULL,
  creat_la       BIGINT         NOT NULL,
  incheiat_la    BIGINT         NULL,
  motiv          VARCHAR(255)   NULL,
  tranzactie_id  INT UNSIGNED   NULL,
  PRIMARY KEY (id),
  KEY k_banca_stare (banca_id, stare),
  CONSTRAINT fk_m_ordin_banca FOREIGN KEY (banca_id) REFERENCES m_banci (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


UPDATE m_banci SET nume = 'Probă' WHERE id = 1;

-- Cele două bănci ale întrecerii, pornite în aceeași clipă.
SET @acum = CAST(UNIX_TIMESTAMP(NOW(3)) * 1000 AS UNSIGNED);
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la, verificat_pana)
SELECT 2, 'Cristi', 1000, 0, 1000, @acum, @acum, @acum FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 2);
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la, verificat_pana)
SELECT 3, 'Claude', 1000, 0, 1000, @acum, @acum, @acum FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 3);
