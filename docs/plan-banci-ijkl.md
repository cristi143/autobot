# Plan — băncile I, J, K, L: ZEC, armare zilnică 08:00–10:00 New York

Scris pe 26.12.2026, la cererea lui Cristi, după testele pas cu pas ale ieșirilor
(`historical_data/Simulator/rezultate/2026-12-26_iesiri_pas_cu_pas/JURNAL.md`).
**Stare: APROBAT pe 26.12.2026 („da, pornește construcția așa”), codat aceeași zi.**
E o **iterație separată**: tabele `x_*`, executor, API și tab proprii. Nu atinge
nimic din băncile A–H și din cele manuale.

## 1. Ce e

Patru bănci de câte **10.000 USDC** fictivi, doar pe **ZECUSDC**, fără om, în tabul
**„ZEC 08–10”** (după „Panică”, adresa `#zec0810`). Fiecare bancă e împărțită în
**28 de felii egale** (357,14 USDC), câte una pe combinație:

- ora armării, la New York: 08:00, 08:20, 08:40, 09:00, 09:20, 09:40, 10:00;
- fereastra: 120, 140, 160, 180 de minute.

Feliile nu se reechilibrează între ele: fiecare își duce banii singură. Așa a fost
testată „banca împărțită în 28” (+1573% față de mediana +1353% a unei felii singure,
și cu cădere mai mică: 35% față de 42%), iar combinațiile nu se pot alege dinainte
(corelația rangurilor între jumătățile istoriei: −0,14).

## 2. Regulile, exact (Sim13)

În fiecare zi, pentru fiecare felie:

1. **Armarea** la ora feliei (New York; ora de vară SUA după data UTC: a doua duminică
   din martie … prima din noiembrie). Prețul de referință **p0 = deschiderea minutului
   armării**. ATR = ATR15 Wilder pe lumânări zilnice UTC, al ultimei zile încheiate.
   Fără ATR (gaură > 3 zile) sau fără lumânare în 5 minute de la oră: ziua se sare.
   O felie în poziție nu armează; nici dacă ultima ei ieșire a fost la sau după armare.
2. **Așteptarea**: primele 40% din fereastră (48, 56, 64, 72 de minute) nu contează.
3. Apoi, până la capătul ferestrei: ZEC ≥ **p0 + 0,3 ATR** → cumpără cu tot USDC-ul
   feliei; ZEC ≤ **p0 − 0,3 ATR** → renunță pentru ziua aceea. Niciunul → nimic.
4. **Ieșirea** — singura diferență între bănci, socotită de la minutul intrării:

| Banca | Ține cel mult | „Nu merge”: o singură verificare la 11 h, iese dacă ZEC < intrare + 0,5 ATR |
|---|---|---|
| **I** | 24 h | da |
| **J** | 28 h | da |
| **K** | 24 h | nu |
| **L** | 28 h | nu |

Comision 0,075% pe parte, fără levier, fără stop, fără TP, fără trailing. USDC-ul
din afara poziției primește **3,5% pe an** (compus, încasat la intrare).

De ce perechea asta de câte două: I față de K măsoară „nu merge” pe date noi (singura
ieșire care a trecut testul pe ambele jumătăți), I față de J și K față de L măsoară
24 h față de 28 h (platoul de la testul 1 era 20–28 h).

## 3. Execuția: cât mai aproape de o bursă reală

Executorul `motor/ijkl.php` rulează **la fiecare minut** din cron:

- **Intrarea** e judecată pe **tick-urile reale** (aggTrades Binance) ale minutului în
  care lumânarea de 1 m atinge un prag, ca un ordin stop pus pe bursă: primul trade
  ≥ prag îl declanșează, iar prețul e al primului trade cumpărat la piață (la ask) de
  acolo încolo, în același minut. Primul trade ≤ pragul de jos = renunțare.
- **Ieșirile** sunt ordine la piață: la rularea din minutul scadent, la **bid-ul** din
  cartea de ordine (bookTicker). Verificarea „nu merge” se face tot pe bid.
- Pentru fiecare tranzacție se scrie și **prețul simulării** (Sim13: lumânare de 1 m
  + 0,05% alunecare presupusă), ca să se vadă cât greșește simulatorul.
- Cron oprit: intrările se recuperează după fapt (un ordin stop de pe bursă s-ar fi
  executat și cu serverul oprit), ieșirile se fac la prima rulare, la prețul de
  atunci, cu întârzierea notată. Până la 1000 de minute pe rulare.
- Cereri la Binance: o cerere de lumânări pe minut, cea zilnică doar la armări,
  tick-uri doar la minutele cu prag atins, bid doar la ieșiri — sub 1% din limită.

Singurele abateri față de simulare: execuția reală (de măsurat, e chiar scopul) și
pornirea de la zero în ziua deploy-ului.

## 4. Ce arată istoria

Sim13, ZECUSDT 1 m, 07.2019 – 20.12.2026, fiecare bancă împărțită în 28 de felii
(`cercetare/gen_ijkl.py` pentru referința de echivalență; cifrele de mai jos, cu
scriptul `ansamblu.py` din dosarul testelor, pentru toate patru):

| Banca | Total | Pe an | Cădere max. | 2019 | 2020 | 2021 | 2022 | 2023 | 2024 | 2025 | 2026 |
|---|---|---|---|---|---|---|---|---|---|---|---|
| I | +1573% | 46% | 35% | +12 | +53 | +30 | +73 | −10 | +49 | +41 | +131 |
| J | +2620% | 56% | 33% | +13 | +47 | +13 | +78 | −11 | +63 | +99 | +179 |
| K | +1661% | 47% | 43% | +14 | +82 | +30 | +27 | −24 | +45 | +104 | +128 |
| L | +2023% | 51% | 42% | +17 | +67 | −3 | +20 | −25 | +54 | +197 | +169 |
| ZEC ținut | +540% | — | 95% | | | | | | | | |

O felie face ~54 de tranzacții pe an (I, J) sau ~47 (K, L); o bancă, ~1.300–1.500,
dar feliile intră în aceleași zile, deci independente sunt cam zilele cu intrări.

Atenție la ce **nu** spun cifrele: testele de ieșire au fost alese pe aceleași date
(28 de felii × 11 teste), iar 2025–2026 au fost ani de creștere puternică a ZEC.
Partea „după armare urcă 0,3 ATR → continuă” e momentum slab la orice oră
(memoria `armare-sua-confirmare-atr`): ora New York-ului nu e specială.

## 5. Cum se citește rezultatul (fixat dinainte)

- **La 3 luni (~26.03.2027): doar mecanica.** Prețul real față de cel al simulării,
  separat la cumpărare și la vânzare (pagina îl arată). Dacă execuția costă mai mult
  de 0,05% pe parte față de simulare, simularea a fost prea optimistă și asta se
  scrie aici. Câte ieșiri întârziate și de ce. Fără concluzii despre randament.
- **La 12 luni (~26.12.2027):**
  1. I față de K: ajută „nu merge” pe date noi? Criteriu: căderea maximă a lui I
     mai mică decât a lui K și randamentul nu mai prost cu mai mult de 5 pp.
  2. I față de J și K față de L: 24 h sau 28 h.
  3. Toate față de ZEC ținut din aceeași clipă și față de USDC la 3,5%.
  4. Câștigul mediu pe tranzacție, cu marja lui, pe zile (nu pe tranzacții: feliile
     aceleiași zile se mișcă împreună), comparat cu +0,76%/tranz al simulării.
- Regulile nu se schimbă pe parcurs. Altă regulă = altă bancă.

## 6. Unde stă

| Piesă | Fișier |
|---|---|
| Reguli pure | `motor/ijkl-reguli.php` |
| Executor (cron la minut) | `motor/ijkl.php` |
| Migrație | `baza-de-date/migratii/2026-12-26-banci-ijkl.sql` (6 tabele `x_*`) |
| API (doar GET) | `public/api/ijkl.php` |
| Tab | `public/pagina.html` (`tab-ijkl`) · `public/ijkl.js` · stiluri în `bot.css` |
| Probe | `motor/probe/ijkl-matematica.php` (68) · `ijkl-echivalenta.php` (față de Sim13, pe ZECUSDC 2026: 5.934 de tranzacții identice) · `ijkl-reluare.php` (executorul minut cu minut, pe fișiere) |
| Referința echivalenței | `cercetare/gen_ijkl.py` → dosar în afara git |

Proba de reluare (26.12.2026): 4 zile din martie 2026, 5.760 de rulări — aceleași 156
de intrări ca simularea, toate ieșirile la minutul scadent; cu două pene de cron (3 h
și 20 h) pe 5 zile din iunie — toate intrările recuperate, ieșirile întârziate notate.
Pe fișierele locale (fără bid), intrarea pe tick-uri a ieșit în medie cu 0,04% mai
bună decât a presupus simularea.
