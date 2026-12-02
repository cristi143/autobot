-- ============================================================================
-- Trailing stop pe băncile manuale (02.12.2026).
--
-- SE RULEAZĂ O SINGURĂ DATĂ (ALTER-urile nu se pot repeta), din cPanel →
-- phpMyAdmin → click pe marcelpa_autobot în stânga → Import, ÎNAINTEA
-- deploy-ului codului. Cere migrația 2026-12-02-banci-10000.sql rulată înainte.
--
-- Trailing-ul e doar la ieșire: un stop la `trail_pct`% sub cel mai mare preț
-- de la pornire (`trail_varf`). Pornește imediat sau, dacă e pus
-- `trail_activare`, când prețul urcă până acolo. Se poate atașa și unei
-- cumpărări la preț.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;

ALTER TABLE m_banci
  ADD COLUMN trail_pct       DECIMAL(6,3)  NULL AFTER sl,
  ADD COLUMN trail_activare  DECIMAL(20,8) NULL AFTER trail_pct,
  ADD COLUMN trail_varf      DECIMAL(20,8) NULL AFTER trail_activare;

ALTER TABLE m_ordine
  ADD COLUMN trail_pct       DECIMAL(6,3)  NULL AFTER sl,
  ADD COLUMN trail_activare  DECIMAL(20,8) NULL AFTER trail_pct;

ALTER TABLE m_tranzactii
  MODIFY COLUMN sursa ENUM('manual','tp','sl','ordin','trailing') NOT NULL DEFAULT 'manual';
