-- ============================================================================
-- Banca AD (id 6): a treia bancă manuală, 10.000 USDC, fără nicio tranzacție
-- (05.12.2026). Stăpân: contul `ad` (public/api/manual.php, M_STAPAN).
--
-- SE RULEAZĂ O SINGURĂ DATĂ, din cPanel → phpMyAdmin → click pe
-- marcelpa_autobot în stânga → Import, ÎNAINTEA deploy-ului codului.
-- Se poate repeta fără efect (WHERE NOT EXISTS).
--
-- Contul `ad` NU se face de aici: repo-ul e public, iar hash-ul parolei nu are
-- ce căuta în el. Se adaugă separat, cu un fișier SQL care nu intră în git.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;

SET @acum = CAST(UNIX_TIMESTAMP(NOW(3)) * 1000 AS UNSIGNED);

-- verificat_pana = acum: executorul o păzește de aici înainte, nu din trecut
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la, verificat_pana)
SELECT 6, 'AD', 10000, 0, 10000, @acum, @acum, @acum FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 6);
