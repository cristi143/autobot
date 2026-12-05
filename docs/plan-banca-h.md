# Plan — banca H: intră singură la panică, iese după 24 h

Scris pe 05.12.2026, la cererea lui Cristi: „un bot care să meargă singur”, cu
intrare și ieșire. **Stare: APROBAT pe 05.12.2026 (§7), codat pe 06.12.2026 (§9).**
Continuă `plan-bot-zec.md`, care rămâne sursa de adevăr pentru D–G.

## 1. Ce e

O bancă nouă, **H**, doar pe ZECUSDC, **10.000 USDC** fictivi, în tabul ei, **„Panică”**
(după „Echilibrare”, adresa `#panica`):

- în mod normal: **0% ZEC**, totul pe USDC;
- la semnalul de panică: **100% ZEC timp de 24 h**, apoi vinde tot.

E excepția băncii F, fără bază și la scară întreagă: F ține 30% și urcă la 55% după
panică, H stă pe 0% și urcă la 100%. Aceeași funcție, alte ținte:
`'H' => ['baza' => 0.00, 'exc' => 1.00, 'dobanda' => null]` în `Z_BANCI`.

## 2. De ce intrarea asta și nu alta

E singura intrare din proiect care a trecut un test preînregistrat
(`cercetare/PREINREGISTRARE_vol_cadere.md`, 12.11.2026). Toate celelalte intrări
încercate pe ZEC au ieșit la nivelul intrărilor la întâmplare sau sub el: structura
HH→HL, LL spart, a treia atingere a suportului, ieșirea din cutie, spargerea de ATR,
divergențele RSI, EMA, Țestoasele.

Volatilitatea și volumul se pot prezice, direcția nu. Panica e singurul loc unde
volatilitatea vine cu direcție. Recalculat pe 05.12.2026 în randamente log, fără
comision (`cercetare/vol_mica_log.py`): pe cele 20 de monede nevăzute +0,66% pe 24 h
peste media anului (t 5,6), pe 2023–26 tot +0,51% (t 3,8); pe ZEC +0,69% (t 2,0).
Tot atunci: „mai puțin ZEC când e calm” nu ține pe ZEC (t −0,9) — nu intră aici.

## 3. Regulile, exact

Aceleași ca la F (`plan-bot-zec.md` §3), cu alte ținte:

- lumânări de 1 h închise, ZECUSDC; decizia la închiderea orei (motorul, la minutul 2);
- semnalul: `b_evalueaza`, neschimbat — abaterea std a 24 de randamente log orare,
  rang ≥ 0,8 față de cele 720 de ore dinainte, ȘI preț sub cel de acum 24 h;
- ținta: 0,00 fără excepție, 1,00 cât e activă excepția (24 h de la semnal);
- un semnal în timpul excepției sau în chiar ora expirării e ignorat, ca la F: la
  expirare vinde tot; dacă panica ține, cumpără din nou la ora următoare;
- **fără stop, fără TP, fără trailing**: ieșirea e doar la 24 h (§5);
- fără levier; cumpără la ask, vinde la bid, comision 0,075% pe parte; se scrie și
  închiderea orei;
- ore pierdute: se judecă și se scriu, fără tranzacții; o expirare pierdută se
  vinde la prima oră rulată;
- USDC fără dobândă (dobânda se măsoară separat, în G).

## 4. Ce arată istoria

Simulare `cercetare/banca_h.py` (date: `zec_singur_date.py`): ZECUSDT 1 h,
08.2019 – 05.12.2026, cost 0,125% pe parte (mai prudent decât 0,075%), aceeași
mecanică ca simularea lui D–G. Randament pe an / cea mai mare cădere:

| Perioada | ZEC ținut | D 50/50 | **H 100%** | H 50% |
|---|---|---|---|---|
| 2019-08 – 2022 | −15,8% / 91% | +12,7% / 60% | **+24,9% / 57%** | +20,9% / 30% |
| 2023 – 05.12.2026 | +120,3% / 73% | +73,8% / 44% | **+87,6% / 63%** | +44,3% / 37% |
| tot | +40,8% / 96% | +42,1% / 69% | **+55,2% / 63%** | +32,9% / 37% |

Pe ani calendaristici (H 100%): 2019 −14% · 2020 −20% · 2021 +169% · 2022 +15% ·
2023 +29% · 2024 +134% · 2025 +337% · **2026 −9%** (până la 05.12).
ZEC ținut în aceiași ani: −59% · +133% · +127% · −75% · −28% · +107% · +801% · +62%.

**Față de întâmplare** (aceleași intrări puse la ore aleatoare, 200 de rulări):
H e peste 98% din ele pe 2019–22, peste 100% pe 2023–26, dar **doar peste 48% pe 2026**.

**Pe tranzacție** (brut, log, 24 h): 2019–22 +0,56% (t 1,1) · 2023–26 +1,14% (t 2,6) ·
**2026 +0,25% (t 0,2)**. Abaterea ~8% (10% în 2026), ~55% pe plus, ~70 pe an.
Cea mai proastă: **−40% într-o zi**, în 2026. H stă în ZEC ~20% din timp.

Aceleași intrări în **randamente simple**, cum le socotește pagina (`cercetare/banca_h.py`,
06.12.2026): 2019–22 +0,91% (t 1,7) · 2023–26 +1,44% (t 3,1) · **2026 +0,73% (t 0,6)** ·
tot +1,20%, abatere 8,1%, t 3,4. Simplul iese cu ~0,3 pp peste log (abaterea²/2): media
live se compară cu +1,2%, nu cu +0,9%.

Ce înseamnă:
- pe 7 ani, momentul intrării valorează ceva: H bate clar intrările la întâmplare;
- **pe 2026 avantajul a dispărut**, iar cea mai mare cădere (63%) e chiar din 2026;
- față de ZEC ținut, H câștigă în anii proști (2022, 2023) și pierde mult în
  raliurile lungi fără panici (2020, 2025, 2026), când stă pe USDC.

## 5. De ce fără stop și fără trailing

Testat pe 12.11.2026 (ZECUSDT 1m 2019–2026): stopul nu schimbă media (la 1; 1,5; 2;
3 σ sau fără), iar la 1 σ se declanșează în 25% din cazuri — vinde chiar fundul
panicii. Ieșirea după ATR (50 de reguli SL/TP/limită) nu bate ieșirea simplă la 24 h,
iar cea mai bună alegere se schimbă de la o perioadă la alta. Trailing-ul pe intrări
de panică n-a fost testat: dacă îl vrem, e altă bancă, după un test.

Prețul lui „fără stop”: o zi proastă ia 40% din bancă (cu H la 100%).

## 6. Ce aduce și ce nu aduce

- **Aduce** un bot care intră și iese singur, pe server, fără om, cu fiecare
  tranzacție vizibilă.
- **Nu aduce o dovadă nouă.** Semnalul e același cu al lui F, deci F față de E
  măsoară deja efectul, la un sfert din scară. H îl arată întreg.
- **Un an nu poate confirma.** ~70 de tranzacții pe an cu abatere 8–10% dau o marjă
  de ±1–1,2% pe media unei tranzacții, față de un efect așteptat de +0,3…+1%. Poate
  doar infirma.
- Aceeași regulă pe un coș de 10–20 de monede ar răspunde mai repede (t ≈ 2 pe an la
  puterea istorică), dar și acolo efectul a slăbit în 2025-T4 – 2026-T2, iar
  semnalele simultane pe mai multe monede cer cod nou. Nu-l propun acum.

## 7. Hotărât de Cristi (05.12.2026)

1. **Mărimea: 100%** — regula pură (50% ar fi dat cădere 37% în loc de 63%).
2. **Stop: fără**, ca în test.
3. **Locul: tab propriu, după „Echilibrare”, cu 10.000 USDC** — cât băncile manuale
   CR, AD, CL, ca procentele să se compare direct. Motorul, regulile și tabelele
   rămân cele ale lui A–G; doar capitalul și pagina diferă.

## 8. Cum se citesc rezultatele (preînregistrat acum)

- la **3 luni**: doar mecanica — echivalența cu simularea, costul execuției, orele
  pierdute;
- la **12 luni**, din ora pornirii lui H: H față de D și față de ZEC ținut; media
  brută pe tranzacție (randamente simple, ca pe pagină) cu marja ei; H față de aceleași
  intrări la ore aleatoare. Se raportează oricum ar ieși;
- **infirmare**: media brută simplă pe tranzacție sub 0 cu t < −2, sau H sub mediana
  intrărilor aleatoare;
- regulile nu se schimbă pe parcurs. Altă regulă = altă bancă.

## 9. Implementare (06.12.2026)

- `Z_BANCI['H'] = ['baza' => 0.00, 'exc' => 1.00, 'dobanda' => null, 'capital' => 10000.0]`
  în `motor/bot-reguli.php`; `z_pasOra` neschimbată. Cumpărarea e plafonată la USDC-ul
  existent, deci „100%” = tot USDC-ul minus comisionul; USDC rămâne ~0.
- `motor/bot.php`: capitalul de pornire din `Z_BANCI` (`capital`, altfel `CAPITAL` =
  1000); la H, motivul tranzacțiilor e spus pe limba ei („semnal de panică: tot USDC-ul
  în ZEC, pentru 24 h” / „au trecut 24 h de la semnal: vinde tot ZEC-ul”).
- Probe: `zec-echivalenta.php` — H egal cu simularea la a șasea zecimală pe ambele
  perioade (referința: `zec_singur.py … --echiv`, care scrie acum și H); D, E, F
  neschimbate. `zec-matematica.php`: 63 (16 noi, pentru H).
- API `public/api/bot.php`: H e grupul `h`; deciziile, intrările și costul execuției
  ei vin în `h` (cu media, abaterea și t pe intrare); listele lui „Echilibrare” o exclud.
- Pagina: tabul „Panică” (`#panica`) în `pagina.html`, desenat de `bot.js` (`deseneazaH`).
- **Fără migrație**: `banca` e `CHAR(1)` peste tot. H pornește singură la prima oră de
  după deploy; dacă semnalul e activ atunci, intră pe loc.
- Probat local cap-coadă (motor + API + pagină pe sqlite, 06.12.2026 00:03): H a pornit
  lângă D–G existente, a intrat pe semnalul activ, Echilibrare a rămas neschimbat.

## 10. Ce nu se face

- Nu se schimbă D, E, F, G.
- Nu intră: ținta de volatilitate, banda dinamică, BTC ca semnal, filtrul de volum,
  Fear & Greed, „mai puțin ZEC când e calm”. Testate, picate.
- Fără chei API și ordine reale.
