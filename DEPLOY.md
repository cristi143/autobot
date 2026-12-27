# autobot.dunitru.ro — ghid de deploy

Sistem identic cu `dunitru.ro` și `marcel-parcel.ro`: GitHub → cPanel Git Version
Control → Deploy. Domeniul găzduiește **un singur lucru**: botul automat pe bani
fictivi, la rădăcină (unealta manuală a fost scoasă pe 12.11.2026).

---

## 1. Unde trăiește

- **Cod sursă:** GitHub `cristi143/autobot`
- **Producție:** ClausWeb, cont cPanel `marcelpa` (autobot.dunitru.ro e **subdomeniu**)
  - document root: `/home/marcelpa/autobot.dunitru.ro/`, sau
    `.../public_html/` — **deploy-ul îl detectează singur**
  - clona Git a serverului: `/home/marcelpa/repositories/autobot`
  - motorul, în afara webului: `/home/marcelpa/autobot-motor/`
  - configurarea, cu un nivel deasupra a tot: `/home/marcelpa/autobot-config.php`

### ⚠ De ce document root separat

Deploy-ul lui `dunitru.ro` **golește complet** `/home/marcelpa/dunitru.ro/public_html`.
Dacă subdomeniul ar avea document root-ul înăuntru (ce propune cPanel implicit),
s-ar șterge la fiecare deploy de dunitru.ro. De aceea arborele separat.

---

## 2. Flux de lucru

1. Modificare → commit + push pe `main`
2. cPanel → Git™ Version Control → `autobot` → Manage → **Deploy HEAD Commit**
3. Verifici https://autobot.dunitru.ro (Ctrl+F5)

Log: `/home/marcelpa/deploy-autobot.log`

### „Update from Remote": stricat 18.09.2026, merge din nou din 05.12.2026

**05.12.2026:** butonul aduce iar codul (constatat de utilizator). Fluxul e deci
Update from Remote → **Deploy HEAD Commit**, fără să aștepți cronul. Cronul de
`git fetch` de mai jos rămâne: nu strică nimic și acoperă cazul în care defectul revine.
Ce urmează e istoricul.

Butonul **răspunde „The repository is up-to-date" fără să tragă nimic** — clona
rămâne pe commitul vechi, iar „Deploy HEAD Commit" publică liniștit versiunea
veche. Descoperit pe `marcel-parcel`, **același cont cPanel**.

Nu e greșeală de configurare: s-au verificat `.git/config`, fișierele `.lock`,
ștergerea și recrearea repo-ului, tokenul GitHub, cheia SSH și rețeaua spre
github.com — toate în regulă. Povestea completă:
`../../02_Marcel/marcel-parcel/DEPLOY.md`, secțiunea 4.1.

**Verificarea care nu minte:** în *Basic Information*, **HEAD Commit** trebuie să
arate ce ai împins tu. Sau, din File Manager, data lui
`/home/marcelpa/repositories/autobot/.git/FETCH_HEAD` — git o rescrie doar după
un fetch reușit.

**Ocolirea, deja făcută:** un Cron Job la 5 minute care rulează ce refuză butonul.
Deploy-ul rămâne manual; cronul aduce doar codul.

### Cele patru cronuri

| Cron | Ce face | Cât de des | Setarea în cPanel |
|---|---|---|---|
| `bot.php` | motorul botului | o dată pe oră, la minutul 2 | Minute `2`, restul `*` |
| `manual.php` | executorul băncilor manuale (TP, SL, cumpărare la preț, intrarea automată) | la fiecare minut | toate `*` |
| `ijkl.php` | executorul băncilor I–N (din 26.12.2026, `docs/plan-banci-ijkl.md`) | la fiecare minut | toate `*` |
| `git fetch` | aduce codul de pe GitHub | la 5 minute | |

```
/opt/cpanel/ea-php83/root/usr/bin/php /home/marcelpa/autobot-motor/manual.php >/dev/null 2>&1
```

Executorul nu pierde minute: dacă n-a rulat o vreme, la pornire judecă după fapt
minutele sărite (până la 1000 pe rulare). Pagina avertizează dacă n-a mai verificat
piața de peste 4 minute cât timp are ceva de păzit.

```
/opt/cpanel/ea-php83/root/usr/bin/php /home/marcelpa/autobot-motor/bot.php >/dev/null 2>&1
```

Minutul 2, nu 0: lumânarea orei se închide la Binance la :00, iar motorul cere
doar lumânări închise. La :00 fix ar putea prinde încă ora veche.

```
/opt/cpanel/ea-php83/root/usr/bin/php /home/marcelpa/autobot-motor/ijkl.php >/dev/null 2>&1
```

Băncile I–L pornesc singure, cu câte 10.000 USDC, la **prima rulare** a lui `ijkl.php`
după migrația `2026-12-26-banci-ijkl.sql` (fără ea, scriptul se oprește cu eroare
și nu atinge nimic). Ordinea: migrația, deploy-ul, apoi cronul. O bancă nouă adăugată în
`X_BANCI` (așa au venit M și N) pornește singură la prima rulare de după deploy: fără migrație, fără cron nou. Și el recuperează
după fapt până la 1000 de minute; pagina avertizează dacă n-a rulat de peste 4 minute.

**Cronul vechi al uneltei manuale** (`…/autobot-motor/unealta.php`, la un minut)
**se șterge** — fișierul nu mai există după deploy-ul din 12.11.2026.
```
cd /home/marcelpa/repositories/autobot; { date; git fetch origin; git merge --ff-only origin/main; } > /home/marcelpa/git-pull-autobot.log 2>&1
```

> **⚠** Lista de Cron Jobs e comună pe tot contul, deci acolo stau și cronurile
> altor site-uri. Pe 19.09.2026 s-a șters din greșeală un motor în loc de
> altceva și a stat 11 ore oprit, fără ca nimic să se plângă în afară de banda
> din pagină. **Citește comanda întreagă înainte de a apăsa Delete.**

---

## 2.1 Conturile — login propriu din 02.12.2026

Pe 01.12.2026 s-a pus parolă HTTP Basic (cPanel → Directory Privacy). A doua zi a
fost înlocuită, la cererea utilizatorului, cu un login propriu: fereastra
browserului cerea parola des și nu ținea minte nimic.

- **Poarta:** `public/index.php` dă `pagina.html` doar cuiva intrat în cont, altfel
  trimite la `/login.php`. `pagina.html` și `api/_*.php` sunt interzise direct din
  `.htaccess`. API-urile (`bot.php`, `manual.php`) răspund 401, iar pagina trimite
  atunci la login.
- **Cod:** `public/api/_cont.php` (sesiune, „ține-mă minte”, verificarea parolei,
  limita de încercări). Pagini: `login.php`, `parola.php` (schimbarea parolei).
  Ieșirea: `POST /api/cont.php` cu antetul `X-Autobot-Ordin: 1`.
- **Ține-mă minte = 30 de zile**, prelungit la fiecare folosire. Cookie
  `autobot_tine` = „selector:validator”; în baza de date stă doar sha256 al
  validatorului. Schimbarea parolei scoate toate celelalte dispozitive.
- **10 parole greșite în 15 minute de pe un IP** = pauză până trec 15 minute.
- **Scripturile** (curl-ul lui Claude) trimit nume + parolă în antetul
  `Authorization: Basic`, verificat în aceeași tabelă. Serverul nu cere niciodată
  Basic, deci browserul nu mai deschide fereastra. `.htaccess` trece antetul spre PHP.
- **Tabele:** `c_utilizatori`, `c_tine_minte`, `c_incercari` (migrația
  `2026-12-02-conturi.sql`). **Utilizatorii nu sunt în git** — repo-ul e public;
  se adaugă cu un `INSERT` rulat o dată din phpMyAdmin, cu hash-ul `password_hash()`.
  Un utilizator nou: același `INSERT`, cu un hash generat local
  (`php -r 'echo password_hash("parola", PASSWORD_DEFAULT);'`).
- **Paza din `.cpanel.yml`:** golirea document root-ului se oprește dacă găsește
  `index.php` fără marcajul `.autobot` — înainte, orice `index.php` o oprea.
- Fișierul vechi de parole din cPanel
  (`/home/marcelpa/.htpasswds/autobot.dunitru.ro/passwd`) nu mai e folosit.

---

## 3. Capcane cPanel (aflate pe pielea noastră)

- **Câmpul „Document Root" e RELATIV la home.** Dacă scrii `/home/marcelpa/x`,
  cPanel îl transformă în `/home/marcelpa/marcelpa/x`. Scrie doar `x`.
- **cPanel adaugă uneori un `public_html` înăuntru, alteori nu.** De aceea
  `.cpanel.yml` își detectează singur document root-ul.
- **Golirea document root-ului păstrează fișierele cPanel-ului:** `.well-known`,
  `cgi-bin`, `.user.ini`, `php.ini`. `.well-known` e critic — acolo pune AutoSSL
  dovada de validare. **Nu scoate excepțiile din `.cpanel.yml`.**
- **cPanel oprește deploy-ul la prima comandă cu exit ≠ 0.**
- **Fiecare task din `.cpanel.yml` rulează în shell separat** — variabilele nu
  supraviețuiesc de la un rând la altul.
- **Deploy-ul copiază motorul, nu golește folderul lui.** De aceea `.cpanel.yml`
  șterge explicit fișierele rămase din versiuni vechi.

---

## 4. Structura repo-ului

```
autobot/
├── .cpanel.yml          rețeta de deploy
├── CLAUDE.md · DEPLOY.md · README.md
├── docs/
│   ├── plan-bot.md          sursa de adevăr pentru reguli (A, B, C)
│   ├── plan-bot-zec.md      băncile pe ZEC singur (D, E, F)
│   └── plan-unealta.md      unealta manuală, retrasă (istoric)
├── baza-de-date/
│   ├── migratii/2026-11-12-bot.sql       cele 8 tabele b_*
│   ├── migratii/2026-11-15-banci-zec.sql coloana `banca` în b_exceptii (pentru D, E, F)
│   ├── migratii/2026-12-01-banca-manuala.sql m_banci + m_tranzactii
│   ├── migratii/2026-12-02-doua-banci-tp-sl.sql băncile 2 (Cristi) și 3 (Claude), TP/SL, m_ordine
│   ├── migratii/2026-12-26-banci-ijkl.sql tabelele x_* (băncile I, J, K, L)
│   ├── migratii/2026-12-27-intrare-automata.sql tabela m_auto (intrarea automată pe CR și AD)
│   ├── migratii/2026-09-19-unealta.sql   tabelele u_* (unealta retrasă, rămân în bază)
│   ├── config.exemplu.php
│   └── README.md            cum se pregătește baza
├── cercetare/           simularea din spatele regulilor (fără date)
├── motor/               → /home/marcelpa/autobot-motor/ (ÎN AFARA webului)
│   ├── bot.php              motorul, din cron o dată pe oră
│   ├── bot-reguli.php       regulile: funcții pure (b_* pentru A, B, C · z_* pentru D, E, F)
│   ├── manual.php           executorul băncilor manuale, din cron la fiecare minut
│   ├── manual-calcul.php    calculele băncilor manuale (și pentru API)
│   ├── ijkl.php             executorul băncilor I–N, din cron la fiecare minut
│   ├── ijkl-reguli.php      regulile lor: funcții pure x_* (și pentru API)
│   └── probe/               bot-matematica.php · bot-echivalenta.php · zec-matematica.php · zec-echivalenta.php
│                            ijkl-matematica.php · ijkl-echivalenta.php · ijkl-reluare.php
└── public/              → document root
    ├── index.php            poarta: pagina.html doar după login
    ├── pagina.html · bot.js · bot.css · lucru.js · lucru.css (taburile + băncile manuale) · ijkl.js (tabul „ZEC 08–10”)
    ├── login.php · parola.php · cont.css   intrarea în cont, schimbarea parolei
    ├── api/             _comun.php · _cont.php (conturile) · bot.php (doar citire) · manual.php (băncile manuale) · ijkl.php (I–N, doar citire) · cont.php (ieșirea)
    └── favicon.svg, robots.txt, .htaccess
```

**Motorul nu ajunge în document root.** Deploy-ul îl copiază separat, unde nu e
accesibil prin web. Cronul îl cheamă de acolo.

---

## 5. Migrațiile

**Sunt manuale și nu rulează la deploy.** Se scriu în `baza-de-date/migratii/`,
se rulează din cPanel → phpMyAdmin (selectează întâi baza în panoul din stânga,
altfel dă `#1046 - No database selected`), **înaintea** deploy-ului codului care
le cere. Altfel motorul pică la prima rulare, pe o coloană care nu există.
