-- ============================================================================
-- Intrarea automată pe băncile manuale CR (4) și AD (6) — 27.12.2026.
--
-- SE RULEAZĂ O SINGURĂ DATĂ (ALTER-ul nu se poate repeta), din cPanel →
-- phpMyAdmin → click pe marcelpa_autobot în stânga → Import, ÎNAINTEA
-- deploy-ului codului. Fără ea, pagina nu arată intrarea automată, iar
-- executorul merge mai departe ca până acum.
--
-- O bancă are cel mult un rând. Regula de intrare e cea a băncilor I–N, pe o
-- singură combinație fixată în cod (motor/manual-calcul.php, M_AUTO_*); stăpânul
-- băncii o pornește / oprește din pagină și alege cât cumpără și ce TP / SL /
-- trailing primește poziția, în % față de prețul de intrare.
--   ore, stag_h, stag_x = ieșirile ca la băncile I–N: limita de timp și «nu merge»
--            (la stag_h ore, vinde dacă prețul e sub intrare + stag_x ATR); NULL = fără
--   de_la  = armările de la acest moment (pornirea din pagină)
--   armat  = armarea de azi, încă în fereastră (JSON), sau NULL
--   poz    = poziția deschisă de intrarea automată, cu scadențele ei (JSON), sau NULL
--   ultima = ultimul rezultat (JSON: armat / intrare / renunt / nimic / sarit / ...)
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;

CREATE TABLE IF NOT EXISTS m_auto (
  banca_id       INT UNSIGNED  NOT NULL,
  activ          TINYINT(1)    NOT NULL DEFAULT 0,
  procent        DECIMAL(6,2)  NOT NULL DEFAULT 100,
  tp_pct         DECIMAL(8,3)  NULL,
  sl_pct         DECIMAL(8,3)  NULL,
  trail_pct      DECIMAL(6,3)  NULL,
  ore            DECIMAL(7,2)  NULL,
  stag_h         DECIMAL(7,2)  NULL,
  stag_x         DECIMAL(6,3)  NULL,
  de_la          BIGINT        NOT NULL DEFAULT 0,
  armat          TEXT          NULL,
  poz            TEXT          NULL,
  ultima         TEXT          NULL,
  actualizat_la  BIGINT        NOT NULL DEFAULT 0,
  PRIMARY KEY (banca_id),
  CONSTRAINT fk_m_auto_banca FOREIGN KEY (banca_id) REFERENCES m_banci (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

ALTER TABLE m_tranzactii
  MODIFY COLUMN sursa ENUM('manual','tp','sl','ordin','trailing','auto') NOT NULL DEFAULT 'manual';
