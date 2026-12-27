# autobot.dunitru.ro — context de lucru

**Bot automat pe bani fictivi**, coș BTC + ETH + ZEC (perechi USDC), lumânări de
1 oră. Reguli fixe, testate pe date istorice; motorul rulează singur, din cron.
**Unealta manuală a fost scoasă pe 12.11.2026** — utilizatorul va avea mai târziu
o unealtă nouă, separată. Doar long.

## La începutul fiecărei sesiuni

Citește **`docs/plan-bot.md`** — sursa de adevăr pentru reguli, de unde vin și cum
se citesc rezultatele — și **`docs/plan-bot-zec.md`** pentru băncile D, E, F. Apoi **`DEPLOY.md`** (hosting, cronurile, capcanele cPanel).

## Stare la 12 noiembrie 2026: CONSTRUIT, DE PORNIT

| Piesă | Unde |
|---|---|
| Pagina | `public/index.php` (poarta) → `pagina.html` · `bot.js` · `bot.css` · `lucru.js` · `lucru.css` |
| Executor bănci manuale | `motor/manual.php`, cron **la fiecare minut** |
| API (doar GET) | `public/api/bot.php` · `_comun.php` |
| Motor | `motor/bot.php`, cron **orar, la minutul 2** |
| **Reguli pure** | `motor/bot-reguli.php` |
| Probe | `motor/probe/bot-matematica.php` (50) · `bot-echivalenta.php` (față de simulare) |
| Bază de date | MySQL `marcelpa_autobot`, 8 tabele `b_*`; tabelele `u_*` ale uneltei vechi rămân, neatinse |
| Bănci | A fix 50/50 · B fix + excepție · C pasivă — câte **1000 USDC** |
| Migrație de rulat | `baza-de-date/migratii/2026-11-12-bot.sql` |

**Din 15.11.2026: încă trei bănci, doar pe ZECUSDC** (`docs/plan-bot-zec.md`) —
D 50/50 · E 30/70 · F 30/70 + excepție la 55%. Reguli în `z_pasOra` (același
fișier, funcție separată), probe `motor/probe/zec-matematica.php` (33) și
`zec-echivalenta.php`, migrație `2026-11-15-banci-zec.sql` (coloana `banca` în
`b_exceptii`). Pornesc singure la prima oră de după migrație + deploy.
**Din 22.11.2026: banca G** (`plan-bot-zec.md` §6) — 70% ZEC + 3%/an dobândă pe
USDC (`z_dobanda`, chemată înaintea lui `z_pasOra`). Fără migrație. Se compară cu
D din ora pornirii lui G.
**Din 06.12.2026: banca H** (`docs/plan-banca-h.md`) — 0% ZEC, **100% timp de 24 h după
panică**, apoi vinde tot; fără stop. E excepția lui F fără bază: aceeași `z_pasOra`, alt
rând în `Z_BANCI`, cu `capital` = **10.000 USDC** (D–G au 1000). Grupul `h` în API, cu
datele ei separat (`h`), tabul ei „Panică”. Fără migrație. Probele ZEC: 63; echivalența
acoperă D, E, F, H (G nu: dobânda nu e în probă).
**Din 26.12.2026: băncile I, J, K, L** (`docs/plan-banci-ijkl.md`) — iterație separată:
ZEC, armare zilnică 08:00–10:00 New York, 28 de felii pe bancă (ora × fereastra 120–180),
+0,3 ATR după 40% din fereastră = cumpără; I 24 h + „nu merge” la 11 h, J 28 h + „nu merge”,
K 24 h, L 28 h. Câte 10.000 USDC, dobândă 3,5% pe USDC. Executor propriu **la fiecare minut**
(`motor/ijkl.php`): intrarea pe tick-urile reale, ieșirea la bid, prețul simulării scris
alături. Reguli `motor/ijkl-reguli.php`, tabele `x_*` (migrația `2026-12-26-banci-ijkl.sql`),
API `public/api/ijkl.php`, tabul „ZEC 08–10” (`#zec0810`, `public/ijkl.js`). Probe:
`ijkl-matematica.php` (80), `ijkl-echivalenta.php` (față de Sim13; referința din
`cercetare/gen_ijkl.py`), `ijkl-reluare.php` (executorul minut cu minut pe fișiere locale).
**Tot din 26.12.2026 (seara): banca M** (`plan-banci-ijkl.md` §5b) — aleasă de Cristi, O SINGURĂ
felie (08:00, fereastra 140) cu 10.000 USDC, 30 h, fără „nu merge”, fără SL. Un rând în `X_BANCI`
cu cheia `felii`; `x_felii($banca)`. Pornește singură la prima rulare după deploy (executorul
adaugă orice bancă din `X_BANCI` care lipsește din `x_banci`); fără migrație, fără cron nou.
**Din 27.12.2026: banca N** (`plan-banci-ijkl.md` §5c) — regulile lui I cu BANI COMUNI: o intrare cumpără
cu min(USDC liber, valoarea băncii / 7); fără USDC = tranzacție sărită (`poz.fantoma`, armare `sarit`).
`X_BANCI['N']['comun'] = 7`; `x_comunAduna`/`x_comunSuma`; `x_intra(..., $suma)` lasă restul ca USDC în felie.
Testate și picate pe ZEC și BTC, de nereluat: banda dinamică, semnalul altei
monede, filtrul de volum, Fear & Greed. Excepția trece doar pe ZEC.
Tot de nereluat: execuția cu ordine limită pentru F (16.11.2026) — economie
+0,06% ± 0,06% pe parte, t ≈ 1; vezi `cercetare/README.md`.
La fel: spargerea de 1 ATR pe regimuri de volatilitate (continuare/întoarcere,
TP și SL în ATR) — frecvențe 47–52,5%, mult sub pragul de cost.

Configurarea (parola bazei): `/home/marcelpa/autobot-config.php`, în afara zonei
publice, niciodată în git.

**Din 02.12.2026 pagina are trei taburi:** „CR” (Cristi, implicit), „CL”
(Claude, `#claude`) și „Echilibrare” (`#bancile`, A–G, neschimbate).
**Din 06.12.2026, al cincilea: „Panică”** (`#panica`, banca H, automată, doar de citit).
**Din 26.12.2026, al șaselea: „ZEC 08–10”** (`#zec0810`, băncile I–N, doar de citit).
**Din 05.12.2026, al patrulea: „AD”** (`#ad`, banca 6, 10.000 USDC de la zero, contul `ad`,
migrația `2026-12-05-banca-ad.sql`). Butoanele de tranzacționare apar doar în tabul
băncii contului intrat (`BANCI` în `lucru.js` = `M_STAPAN` în API); restul, de citit.
Contul `ad` intră pe AD implicit; CR are și adresa `#cr`. INSERT-ul contului: `../autobot-cont-ad.sql`, local, nu în git.
**07.12.2026: tabul „CL” scos** (cererea lui Cristi). Banca 5 e în `M_ARHIVA`: datele rămân,
API-ul o mai citește, dar nu se mai scrie; închisă la 9.341,74 USDC, fără poziție.
**Tot din 07.12.2026: buton „Resetează banca”** în cardul de sumar, la CR și AD, doar pentru
stăpân (`M_RESETABILE`, POST `actiune: 'reset'`). Șterge tranzacțiile și ordinele băncii,
pune 10.000 USDC, 0 ZEC, `pornita_la` = `verificat_pana` = acum. Ireversibil; pagina cere confirmare.

**Băncile manuale = o întrecere Cristi vs Claude**, repornită pe 02.12.2026 seara
cu câte **10.000 USDC** în aceeași clipă: banca 4 = CR (Cristi), 5 = CL (Claude).
Arhivă, doar de citit (`M_ARHIVA`): 1 = proba din 01.12, 2 și 3 = întrecerea de
1000 USDC (migrația `2026-12-02-banci-10000.sql` le-a oprit TP/SL și ordinele).
- Tabele `m_banci` (+ `tp`, `sl`, `tpsl_de_la`, `verificat_pana`), `m_tranzactii`
  (+ `sursa`, `nota`), `m_ordine` (cumpărarea la preț). Migrații `2026-12-01-banca-manuala.sql`
  și `2026-12-02-doua-banci-tp-sl.sql`.
- API `public/api/manual.php`: GET `?banca=N`; POST `actiune` = `piata` (pe loc, la
  bid/ask luat de server), `tpsl`, `cumpara_la`, `anuleaza`. Antet obligatoriu
  `X-Autobot-Ordin: 1`. Stăpânul băncii = contul din care vine cererea (4 = `cristi`, 5 = `claude`);
  arhiva nu se mai scrie; citirea cere doar un cont.
- **Executorul** `motor/manual.php`, cron la fiecare minut: TP, SL, cumpărare limită
  (sub preț) / stop (peste), pe lumânări de 1 minut închise. SL înaintea TP în același
  minut; SL la prag sau mai rău, TP la prag sau mai bine. Un ordin se judecă doar pe
  minutele de după ce a fost pus.
- **Trailing** (din 02.12.2026, migrația `2026-12-02-trailing.sql`): doar la ieșire,
  un stop la X% sub vârf (`trail_pct`, `trail_varf`), pornit imediat sau de la un
  preț (`trail_activare`); se poate atașa și cumpărării la preț. E un al doilea SL:
  se vinde la cel mai sus dintre SL și pragul trailing-ului. Se judecă pe vârful de
  dinaintea minutului, apoi vârful urcă după high (fără vânzări pe fitiluri ghicite).
  Sub câmpurile de trailing, pagina arată cât se mișcă ZEC pe oră (ATR pe 24 de
  lumânări de 1h, din Binance, la 5 min) și sugerează 2,5 × atât, cu buton „Pune X%” (04.12.2026).
- **Auto-update** (05.12.2026, migrația `2026-12-05-trailing-auto.sql`, coloana `trail_auto`):
  bifa de lângă „Pune X%”. Executorul recalculează sugestia (aceeași socoteală,
  `m_miscarePeOra` + `m_trailSugerat`) și schimbă distanța, vârful rămâne. Nu o schimbă
  dacă pragul nou ar fi ≥ ultima închidere de 1 minut (`m_trailAuto`): auto-update nu vinde
  singur. Fără trailing, `trail_auto` revine la 0. Executorul merge și fără coloană.
- Calcule pure în `motor/manual-calcul.php` (folosite și de API), probă
  `motor/probe/manual-matematica.php` (146).
- **Intrarea automată** (27.12.2026, migrația `2026-12-27-intrare-automata.sql`, tabela `m_auto`, sursa `auto`):
  cardul „Intrare automată” din CR și AD; stăpânul alege DOAR bifa și cât % din bancă (cererea lui Cristi:
  „cât mai simplu”). Intrarea = regula băncilor I–N pe O SINGURĂ combinație fixată în cod (`M_AUTO_ARMARE` =
  08:00 NY, `M_AUTO_FEREASTRA` = 160). Sare ziua dacă banca are deja ZEC. Ieșirea = recomandarea, ca butonul
  „Pune recomandarea” (`m_recomandare`: SL, trailing sugerat, pornirea lui) + auto-update bifat; fără 34 h, fără
  „nu merge”, fără TP. Fără lumânări de 1h de la Binance la intrare, nu cumpără. `m_autoMinut` în
  `manual-calcul.php` (cere `ijkl-reguli.php`); executorul merge și fără tabelă (coloanele tp_pct … poz din
  `m_auto` au rămas nefolosite din prima variantă). Proba pe ZECUSDC 2025-11 … 2026-12: toate cele 51 de
  cumpărări = semnalele Sim13 (minut și preț), 13 sărite cu banca în ZEC.
- În capul ambelor taburi: prețul curent ZECUSDC (ticker/24hr Binance, la 3 s); scorul întrecerii a fost scos (02.12.2026), API-ul încă trimite `intrecere`.
- Banca lui Claude e doar de citit în pagină; Claude tranzacționează prin API și își
  scrie motivul în `nota`. Jurnalul lui, local: `../jurnal-claude-banca.md`.
- Nimic de aici nu atinge `b_*`.

## ⛔ Ce NU se face aici

- **Nu se schimbă regulile pe parcurs.** Botul e un test înainte, preînregistrat
  (plan §9): o regulă schimbată la 4 luni repornește numărătoarea de la zero.
  Dacă utilizatorul vrea altă regulă, e o bancă nouă sau un bot nou, nu o
  modificare.
- **Orice abatere de la simulare e o greșeală, nu o îmbunătățire.** Singura
  abatere acceptată, documentată în plan §4: fără levier.
- **Ținta de volatilitate nu intră** — testată, strică (memorie `trei-straturi-cos`).
- **Botul cu triunghiuri a fost șters pe 20.09.2026** (avantaj real +0,062% brut,
  sub comisionul de 0,150%). Nu-l reînvia și nu propune tipare geometrice pe grafic.
  Codul e în istoricul git, până la `948e204`.

## Reguli de lucru

- Tot ce ajunge pe web stă în **`public/`**. Deploy-ul nu copiază altceva.
- Se lucrează pe `main`: commit + push. Înainte de push, **arată-i utilizatorului
  ce s-a modificat** ca să confirme.
- Deploy-ul îl face utilizatorul, din cPanel: Update from Remote → Deploy HEAD Commit.
  Butonul a fost stricat 18.09–dec 2026 și **merge din nou din 05.12.2026**; cronul de
  `git fetch` rămâne ca plasă (`DEPLOY.md` §2).
- Mesajele de commit au diacritice → fișier cu `-F`, nu `-m`.
- Identitate explicită la commit:
  `git -c user.name="Cristi Iorga" -c user.email="cristi.s.iorga@gmail.com"`
- În commit nu se pune identificatorul de model.
- **`VERSIUNE` din `public/bot.js` se schimbă la fiecare modificare din
  `public/`.** API-ul o citește de pe disc, iar pagina compară.
- **După orice atingere a regulilor:** ambele probe. Echivalența cere datele de
  referință (generate de `gen_echiv.py` din simulare; vezi capul fișierului).

## Regulile, pe scurt

Detaliile în `docs/plan-bot.md` — **nu le reinventa.**

- Semnal de panică pe o monedă: volatilitatea pe 24 h (abaterea std a 24 de
  randamente log orare) are rang ≥ 0,8 față de cele 720 de ore dinainte, ȘI prețul
  e sub cel de acum 24 h.
- A și B țin 1/6 din capital pe monedă; B ține 1/3 timp de 24 h după semnal.
  Un semnal în chiar ora expirării e ignorat (așa a rulat simularea).
- Reechilibrare la abatere > 5% din capital; la pornirea/expirarea unei excepții,
  oricât de mică.
- Ordinea într-o oră: întâi vânzările, apoi cumpărările, fără levier.
- Cumpără la ask, vinde la bid, comision 0,075% pe parte. Se scrie și închiderea
  orei (`pret_simulare`), ca să se vadă costul real al execuției.
- Ore pierdute (cron oprit): se judecă și se scriu, **fără tranzacții**.

## Capcane deja plătite

- **Simularea băncii B avea levier fără să știm** — USDC negativ în 4% din ore,
  până la −6% din capital. Prins abia la proba de echivalență. De aici regula
  „vânzările întâi, cumpărări doar din USDC existent”.
- **Datele istorice nu sunt la zi uniform**: BTC și ETH se termină pe 15.08.2026,
  ZEC în noiembrie. Verifică data de final înainte să scrii o perioadă.
- **Timpul e BIGINT în milisecunde UTC peste tot.** `ora` = deschiderea lumânării
  de 1h; decizia se ia la închiderea ei (pagina afișează ora închiderii).
- **`serialize_precision` e mare pe server** — `_comun.php` îl fixează la -1.
- **Atributul `hidden` nu ascunde** elementele cu `display` din clasă; de aceea
  `[hidden] { display: none !important; }` în `bot.css`.
- **Migrațiile sunt MANUALE și nu rulează la deploy.** Din phpMyAdmin, **înaintea**
  deploy-ului codului care le cere.
- **Lista de Cron Jobs e comună pe tot contul cPanel.** Citește comanda întreagă
  înainte de Delete (s-a șters odată motorul greșit).

## Conturile — login propriu din 02.12.2026

Înlocuiește parola HTTP Basic din 01.12. Conturi `cristi` și `claude` în
`c_utilizatori`; „ține-mă minte” 30 de zile; `/login.php`, `/parola.php`, ieșirea
din bara de sus. Proprietarul băncii manuale = numele contului. Claude (curl
--netrc) trimite Basic, verificat în aceeași tabelă. **Hash-urile parolelor nu
intră în git** (repo public). Detalii: `DEPLOY.md` §2.1. Înainte de bani reali
sau chei API pe server, utilizatorul tot vrea să fie întrebat.

## Context vecin

Același cont cPanel (`marcelpa`) găzduiește și `marcel-parcel.ro`, `dunitru.ro`,
`thriftshop.dunitru.ro`, `valentina.dunitru.ro`. Proiecte complet separate — nu se
modifică nimic acolo din sesiunile de aici. Deploy-ul lui dunitru.ro golește
`/home/marcelpa/dunitru.ro/public_html`, de aceea autobot are arbore separat.
