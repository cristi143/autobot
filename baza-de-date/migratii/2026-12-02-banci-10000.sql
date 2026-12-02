-- ============================================================================
-- Întrecerea Cristi vs Claude repornește cu câte 10.000 USDC (02.12.2026).
--
-- SE RULEAZĂ O SINGURĂ DATĂ, din cPanel → phpMyAdmin → click pe marcelpa_autobot
-- în stânga → Import, ÎNAINTEA deploy-ului codului.
--
-- Băncile noi: 4 = CR (Cristi), 5 = CL (Claude), pornite în aceeași clipă.
-- Băncile 2 și 3 (întrecerea de 1000 USDC) rămân în bază ca arhivă: soldurile și
-- istoricul nu se ating, dar TP/SL și ordinele active se opresc, ca executorul să
-- nu mai tranzacționeze în ele. Nu se șterge nimic.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;

SET @acum = CAST(UNIX_TIMESTAMP(NOW(3)) * 1000 AS UNSIGNED);

-- arhiva: nimic nu se mai execută singur în 2 și 3
UPDATE m_banci SET tp = NULL, sl = NULL, tpsl_de_la = NULL, actualizat_la = @acum WHERE id IN (2, 3);
UPDATE m_ordine SET stare = 'anulat', incheiat_la = @acum, motiv = 'arhivată: întrecerea a repornit cu 10.000 USDC'
 WHERE banca_id IN (2, 3) AND stare = 'activ';
UPDATE m_banci SET nume = 'Cristi (1000, arhivă)' WHERE id = 2;
UPDATE m_banci SET nume = 'Claude (1000, arhivă)' WHERE id = 3;

-- cele două bănci noi
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la, verificat_pana)
SELECT 4, 'CR', 10000, 0, 10000, @acum, @acum, @acum FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 4);
INSERT INTO m_banci (id, nume, usdc, zec, capital_initial, pornita_la, actualizat_la, verificat_pana)
SELECT 5, 'CL', 10000, 0, 10000, @acum, @acum, @acum FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM m_banci WHERE id = 5);
