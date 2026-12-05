-- ============================================================================
-- Trailing cu „auto-update” pe băncile manuale (05.12.2026).
--
-- SE RULEAZĂ O SINGURĂ DATĂ (ALTER-ul nu se poate repeta), din cPanel →
-- phpMyAdmin → click pe marcelpa_autobot în stânga → Import, ÎNAINTEA
-- deploy-ului codului. Fără ea, salvarea TP/SL din pagină dă eroare.
--
-- trail_auto = 1: executorul (motor/manual.php) ține distanța trailing-ului la
-- cea sugerată (2,5 × cât se mișcă ZEC pe oră, rotunjit la 0,5%), cu vârful
-- păstrat. Dacă distanța nouă ar pune pragul peste prețul de acum, o păstrează pe
-- cea veche: auto-update nu vinde niciodată singur.
-- ============================================================================

SET NAMES utf8mb4;

USE marcelpa_autobot;

ALTER TABLE m_banci
  ADD COLUMN trail_auto TINYINT(1) NOT NULL DEFAULT 0 AFTER trail_varf;
