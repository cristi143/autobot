-- ============================================================================
-- Băncile I, J, K, L — ZEC, armare 08:00–10:00 New York (iterația din 26.12.2026).
-- docs/plan-banci-ijkl.md · executorul: motor/ijkl.php (cron la fiecare minut).
--
-- SE RULEAZĂ O SINGURĂ DATĂ, din cPanel → phpMyAdmin → click pe
-- marcelpa_autobot în stânga → Import, ÎNAINTEA deploy-ului codului.
-- Se poate repeta fără efect (CREATE TABLE IF NOT EXISTS).
--
-- Tabele noi, cu prefixul x_, separate de tot ce există (b_*, m_*): iterația de azi
-- nu se amestecă cu băncile anterioare. Băncile pornesc singure la prima rulare a
-- executorului (rândul din x_motor îl scrie el).
-- Timpul e BIGINT, milisecunde UTC, peste tot.
-- ============================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';

USE marcelpa_autobot;

-- cele patru bănci
CREATE TABLE IF NOT EXISTS x_banci (
  banca       CHAR(1)        NOT NULL,
  capital     DECIMAL(20,2)  NOT NULL,
  pornita_la  BIGINT         NOT NULL,
  PRIMARY KEY (banca)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 28 de felii pe bancă (ora armării × fereastra); date_felie = starea întreagă, JSON
CREATE TABLE IF NOT EXISTS x_felii (
  banca       CHAR(1)          NOT NULL,
  felie       TINYINT UNSIGNED NOT NULL,
  armare      SMALLINT         NOT NULL,   -- minute după miezul nopții, New York (480 = 08:00)
  fereastra   SMALLINT         NOT NULL,   -- minute
  stare       VARCHAR(8)       NOT NULL,   -- liber | armat | pozitie
  usdc        DECIMAL(30,10)   NOT NULL,
  zec         DECIMAL(30,12)   NOT NULL,
  date_felie  TEXT             NOT NULL,
  PRIMARY KEY (banca, felie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- fiecare armare și cum s-a încheiat
CREATE TABLE IF NOT EXISTS x_armari (
  id          BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  banca       CHAR(1)          NOT NULL,
  felie       TINYINT UNSIGNED NOT NULL,
  t0          BIGINT           NOT NULL,   -- momentul armării
  p0          DECIMAL(20,8)    NOT NULL,   -- prețul de referință (deschiderea minutului)
  atr         DECIMAL(20,8)    NOT NULL,
  sus         DECIMAL(20,8)    NOT NULL,
  jos         DECIMAL(20,8)    NOT NULL,
  rezultat    VARCHAR(8)       NULL,       -- intrare | renunt | nimic; NULL = încă în fereastră
  t_rezultat  BIGINT           NULL,
  PRIMARY KEY (id),
  UNIQUE KEY x_armari_unic (banca, felie, t0),
  KEY x_armari_t0 (t0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- tranzacțiile; pret_simulare = ce ar fi folosit Sim13 (lumânări de 1m + 0,05% alunecare)
CREATE TABLE IF NOT EXISTS x_tranzactii (
  id            BIGINT UNSIGNED  NOT NULL AUTO_INCREMENT,
  banca         CHAR(1)          NOT NULL,
  felie         TINYINT UNSIGNED NOT NULL,
  moment        BIGINT           NOT NULL,
  parte         VARCHAR(4)       NOT NULL,   -- buy | sell
  motiv         VARCHAR(12)      NOT NULL,   -- intrare | timp | nu merge
  cantitate     DECIMAL(30,12)   NOT NULL,
  pret          DECIMAL(20,8)    NOT NULL,
  pret_simulare DECIMAL(20,8)    NULL,
  valoare       DECIMAL(24,8)    NOT NULL,
  comision      DECIMAL(24,8)    NOT NULL,
  usdc_dupa     DECIMAL(24,8)    NOT NULL,
  dobanda       DECIMAL(24,8)    NOT NULL,   -- dobânda încasată la intrare
  pret_intrare  DECIMAL(20,8)    NULL,       -- la vânzare: prețul cu care s-a intrat
  scadenta      BIGINT           NULL,       -- la vânzare: când trebuia să iasă
  armare_t0     BIGINT           NULL,
  nota          VARCHAR(200)     NULL,
  PRIMARY KEY (id),
  KEY x_tranzactii_banca (banca, moment)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- valoarea fiecărei bănci, o dată pe oră
CREATE TABLE IF NOT EXISTS x_evolutie (
  banca       CHAR(1)          NOT NULL,
  ora         BIGINT           NOT NULL,
  valoare     DECIMAL(24,8)    NOT NULL,
  pret        DECIMAL(20,8)    NOT NULL,
  in_pozitie  TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (banca, ora)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- starea executorului: un singur rând (id = 1), scris de executor la prima rulare
CREATE TABLE IF NOT EXISTS x_motor (
  id              TINYINT UNSIGNED NOT NULL,
  verificat_pana  BIGINT           NOT NULL,   -- ultimul minut închis judecat
  ultima_rulare   BIGINT           NOT NULL,
  rezultat        VARCHAR(10)      NOT NULL,
  detaliu         VARCHAR(500)     NULL,
  pret            DECIMAL(20,8)    NULL,       -- ultimul preț ZEC văzut
  pret_la         BIGINT           NULL,
  ora_evolutie    BIGINT           NULL,       -- ultima oră scrisă în x_evolutie
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
