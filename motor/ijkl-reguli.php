<?php
/**
 * Băncile I, J, K, L — ZEC, armare zilnică 08:00–10:00 New York (iterația din 26.12.2026).
 * Regulile, ca funcții pure: fără bază, fără rețea. Sursa de adevăr: docs/plan-banci-ijkl.md.
 * Simularea din spate: historical_data/Simulator/Sim13.py (proba: motor/probe/ijkl-echivalenta.php).
 *
 * Fiecare bancă = 10.000 USDC împărțiți egal în 28 de FELII, câte una pe combinație
 * (ora armării × fereastra). O felie trăiește singură, exact ca o simulare Sim13:
 *
 *   - la ora armării (New York, cu ora de vară) ia prețul de referință p0 = deschiderea
 *     minutului și ATR15 pe zile închise; sus = p0 + 0,3 ATR, jos = p0 − 0,3 ATR;
 *   - așteaptă 40% din fereastră, apoi, până la sfârșitul ferestrei, primul prag atins decide:
 *     sus → cumpără ZEC cu tot USDC-ul feliei; jos → renunță pentru azi;
 *   - iese după 24 h (I, K) sau 28 h (L, J) de la minutul intrării; I și J ies și la 11 h
 *     dacă prețul nu e cel puțin la intrare + 0,5 ATR (o singură verificare);
 *   - cât e în poziție, nu se armează (sare zilele); USDC-ul liber primește 3,5%/an.
 *
 * Banca M (adăugată pe 26.12.2026 seara, aleasă de Cristi): aceleași reguli, dar O SINGURĂ felie
 * (armare 08:00, fereastra 140) cu toți cei 10.000 USDC; ține 30 h, fără «nu merge», fără SL.
 *
 * Banca N (27.12.2026, preînregistrat în historical_data/Simulator/rezultate/2026-12-27_bani_comuni/):
 * regulile lui I, dar BANI COMUNI între felii. La o intrare, tot USDC-ul băncii se adună în felia care
 * intră; ea cumpără cu min(USDC, valoarea băncii / 7) și ține restul ca USDC (cu dobândă). Fără USDC,
 * tranzacția e „sărită”: felia își urmează semnalul fără bani (poz.fantoma), până la ieșirea ei.
 *
 * Execuția o alege cine cheamă funcțiile: proba de echivalență dă prețurile simulării
 * (lumânări de 1m + alunecare), executorul live dă prețurile reale (tick-uri, bid).
 */

declare(strict_types=1);

const X_MIN_MS  = 60000;
const X_ORA_MS  = 3600000;
const X_ZI_MS   = 86400000;
const X_AN_MS   = 365.25 * 86400000;            // ca în Sim13 (YEAR_MS)
const X_ARMARI  = [480, 500, 520, 540, 560, 580, 600];   // minute după miezul nopții, ora New York-ului
const X_FERESTRE = [120, 140, 160, 180];          // minute
const X_ASTEPT  = 40;                             // % din fereastră
const X_Y       = 0.3;                            // intrare la p0 + Y·ATR
const X_X       = 0.3;                            // renunțare la p0 − X·ATR
const X_ATR_N   = 15;                             // ATR Wilder pe lumânări de 1 zi (UTC)
const X_STAG_H  = 11;                             // «nu merge»: verificarea, la atâtea ore de la intrare
const X_STAG_X  = 0.5;                            // ... iese dacă prețul < intrare + atâția ATR
const X_COMISION = 0.00075;                       // pe parte
const X_DOBANDA = 0.035;                          // pe an, pe USDC-ul din afara poziției
const X_CAPITAL = 10000.0;                        // pe bancă
const X_ALUNECARE_SIM = 0.0005;                   // doar pentru „prețul simulatorului”, scris alături
const X_FARA_DATE_MS = 5 * 60000;                 // ca în Sim13: armarea cere un minut în 5 min de la oră

/** Băncile: ore de ținut, dacă au verificarea «nu merge» și, opțional, feliile lor (implicit cele 28). */
const X_BANCI = [
    'I' => ['ore' => 24, 'nu_merge' => true],
    'J' => ['ore' => 28, 'nu_merge' => true],
    'K' => ['ore' => 24, 'nu_merge' => false],
    'L' => ['ore' => 28, 'nu_merge' => false],
    'M' => ['ore' => 30, 'nu_merge' => false, 'felii' => [['armare' => 480, 'fereastra' => 140]]],
    'N' => ['ore' => 24, 'nu_merge' => true, 'comun' => 7],
];
const X_COMUN_MIN = 1e-6;                         // sub atât din valoarea băncii, intrarea e sărită

/** Feliile unei bănci; implicit cele 28, în ordinea grilei Sim13 (armarea, apoi fereastra). */
function x_felii(string $banca = 'I'): array {
    if (isset(X_BANCI[$banca]['felii'])) return X_BANCI[$banca]['felii'];
    $o = [];
    foreach (X_ARMARI as $a) {
        foreach (X_FERESTRE as $w) { $o[] = ['armare' => $a, 'fereastra' => $w]; }
    }
    return $o;
}

function x_hhmm(int $min): string { return sprintf('%02d:%02d', intdiv($min, 60), $min % 60); }

/* ------------------------------------------------------------------ timpul */

/** Ora de vară în SUA, după data (ca us_dst din Sim13): a doua duminică din martie … prima din noiembrie. */
function x_oraVara(int $y, int $m, int $d): bool {
    $zi = gmmktime(0, 0, 0, $m, $d, $y);
    $m1 = gmmktime(0, 0, 0, 3, 1, $y);
    $s2 = $m1 + ((7 - (int)gmdate('w', $m1)) % 7 + 7) * 86400;    // a doua duminică din martie
    $n1 = gmmktime(0, 0, 0, 11, 1, $y);
    $s1 = $n1 + ((7 - (int)gmdate('w', $n1)) % 7) * 86400;        // prima duminică din noiembrie
    return $s2 <= $zi && $zi < $s1;
}

/** Miezul nopții UTC al zilei în care cade momentul $t. */
function x_ziUtc(int $t): int { return intdiv($t, X_ZI_MS) * X_ZI_MS; }

/** Momentul armării (ms UTC) în ziua UTC $zi, la $armare minute după miezul nopții la New York. */
function x_momentArmare(int $zi, int $armare): int {
    [$y, $m, $d] = array_map('intval', explode('-', gmdate('Y-n-j', intdiv($zi, 1000))));
    return $zi + $armare * X_MIN_MS + (x_oraVara($y, $m, $d) ? 4 : 5) * X_ORA_MS;
}

/* ------------------------------------------------------------------ ATR */

/**
 * ATR Wilder (perioada X_ATR_N) pe lumânări de 1 zi, ca atr_series din Sim13: primul TR = H − L,
 * pornire cu media simplă a primelor N, apoi (a·(N−1) + TR)/N.
 *
 * @param array $zile [['t' => deschiderea (ms), 'h', 'l', 'c'], ...] în ordine
 * @return array ['t' => [...], 'atr' => [... float|null]]  aliniate cu $zile
 */
function x_atrZilnic(array $zile): array {
    $bt = []; $atr = []; $trs = []; $a = null; $cPrev = null;
    foreach ($zile as $k => $z) {
        $h = (float)$z['h']; $l = (float)$z['l'];
        $tr = $cPrev === null ? $h - $l : max($h - $l, abs($h - $cPrev), abs($l - $cPrev));
        $v = null;
        if ($a === null) {
            $trs[] = $tr;
            if (count($trs) === X_ATR_N) { $a = array_sum($trs) / X_ATR_N; $v = $a; }
        } else {
            $a = ($a * (X_ATR_N - 1) + $tr) / X_ATR_N;
            $v = $a;
        }
        $bt[] = (int)$z['t']; $atr[] = $v; $cPrev = (float)$z['c'];
    }
    return ['t' => $bt, 'atr' => $atr];
}

/** ATR-ul cunoscut la momentul $t0: al ultimei zile ÎNCHEIATE înainte de $t0 (atr_at din Sim13). */
function x_atrLa(array $serie, int $t0): ?float {
    $bt = $serie['t'];
    $lo = 0; $hi = count($bt);                         // ultimul k cu bt[k] <= t0 − 1 zi
    while ($lo < $hi) { $mid = intdiv($lo + $hi, 2); if ($bt[$mid] <= $t0 - X_ZI_MS) { $lo = $mid + 1; } else { $hi = $mid; } }
    $k = $lo - 1;
    if ($k < 0 || $serie['atr'][$k] === null) return null;
    if ($t0 - $bt[$k] > 3 * X_ZI_MS) return null;     // gaură în date
    return $serie['atr'][$k];
}

/* ------------------------------------------------------------------ o felie */

/**
 * Starea unei felii. stare: 'liber' | 'armat' | 'pozitie'.
 *   ultim_t  — de când curge dobânda pe USDC (pornirea sau ultima ieșire)
 *   iesire_t — momentul ultimei ieșiri (o armare la sau înaintea lui e sărită)
 */
function x_felieNoua(float $usdc, int $t): array {
    return ['usdc' => $usdc, 'zec' => 0.0, 'stare' => 'liber', 'ultim_t' => $t, 'iesire_t' => null,
            'armat' => null, 'poz' => null];
}

/** Se poate arma la $t0? Doar fără poziție, și nu în minutul (sau înaintea) unei ieșiri. */
function x_poateArma(array $f, int $t0): bool {
    return $f['stare'] !== 'pozitie' && ($f['iesire_t'] === null || $f['iesire_t'] < $t0);
}

/** Armează: pragurile și ferestrele de timp (K = rotunjit(W · 40%) minute, ca în Sim13). */
function x_armeaza(array $f, int $t0, float $p0, float $atr, int $fereastra): array {
    $k = (int)round($fereastra * X_ASTEPT / 100.0);
    $f['stare'] = 'armat';
    $f['armat'] = ['t0' => $t0, 'p0' => $p0, 'atr' => $atr, 'sus' => $p0 + X_Y * $atr, 'jos' => $p0 - X_X * $atr,
                   'tk' => $t0 + $k * X_MIN_MS, 'tw' => $t0 + $fereastra * X_MIN_MS];
    return $f;
}

/**
 * Judecă un minut închis pentru o felie armată, pe lumânare (ca strat_scan din Sim13).
 * @return array|null null = nimic în minutul ăsta;
 *   ['fel' => 'intrare', 'pret' => prețul de bază, fără alunecare] |
 *   ['fel' => 'renunt'] | ['fel' => 'nimic'] (fereastra s-a încheiat fără prag)
 */
function x_judecaLumanare(array $a, array $m): ?array {
    if ($m['t'] >= $a['tw']) return ['fel' => 'nimic'];
    if ($m['t'] < $a['tk']) return null;
    if ($m['o'] >= $a['sus']) return ['fel' => 'intrare', 'pret' => (float)$m['o']];
    if ($m['o'] <= $a['jos']) return ['fel' => 'renunt'];
    if ($m['l'] <= $a['jos']) return ['fel' => 'renunt'];          // ambele în același minut: renunțare (prudent)
    if ($m['h'] >= $a['sus']) return ['fel' => 'intrare', 'pret' => $a['sus']];
    return null;
}

/** Minutul ăsta poate decide ceva pentru felia armată? (atunci executorul cere tick-urile lui) */
function x_atingeUnPrag(array $a, array $m): bool {
    return $m['t'] >= $a['tk'] && $m['t'] < $a['tw'] && ($m['h'] >= $a['sus'] || $m['l'] <= $a['jos']);
}

/**
 * Prima decizie din tick-urile unui minut (în ordine): primul trade ≥ sus = intrare, primul ≤ jos =
 * renunțare. Ordinul stop de cumpărare se declanșează la primul trade ≥ sus și se umple la ask:
 * prețul = primul trade cumpărat la piață (m = false, cumpărătorul a luat) de la declanșare încolo
 * din același minut; dacă tick-urile nu spun cine a luat, prețul tradeului de declanșare.
 *
 * @param array $ticks [['t' => ms, 'p' => float, 'm' => ?bool], ...]
 * @return array|null ['fel' => 'intrare', 'pret', 't', 'declansare'] | ['fel' => 'renunt', 't'] | null
 */
function x_judecaTicks(array $a, array $ticks): ?array {
    $n = count($ticks);
    for ($i = 0; $i < $n; $i++) {
        $p = (float)$ticks[$i]['p'];
        if ($p >= $a['sus']) {
            $pret = $p; $t = (int)$ticks[$i]['t'];
            if (array_key_exists('m', $ticks[$i]) && $ticks[$i]['m'] !== null) {
                for ($j = $i; $j < $n; $j++) {
                    if ($ticks[$j]['m'] === false) { $pret = (float)$ticks[$j]['p']; $t = (int)$ticks[$j]['t']; break; }
                }
            }
            return ['fel' => 'intrare', 'pret' => $pret, 't' => $t, 'declansare' => $p];
        }
        if ($p <= $a['jos']) return ['fel' => 'renunt', 't' => (int)$ticks[$i]['t']];
    }
    return null;
}

/** Dobânda pe USDC de la ultim_t până la $t (compusă, ca grow din Sim13). */
function x_crestere(int $deLa, int $panaLa): float {
    return $panaLa > $deLa ? (1 + X_DOBANDA) ** (($panaLa - $deLa) / X_AN_MS) : 1.0;
}

/**
 * Intră: dobânda până la minutul intrării, apoi tot USDC-ul în ZEC la $pret (cu comision).
 * $tMin = deschiderea minutului intrării (de aici se socotesc ieșirile), $tExec = momentul execuției.
 * @return array [felia nouă, tranzacția]
 */
function x_intra(array $f, string $banca, int $tMin, int $tExec, float $pret, ?float $suma = null): array {
    $cfg = X_BANCI[$banca];
    $atr = $f['armat']['atr'];
    $usdc = $f['usdc'] * x_crestere($f['ultim_t'], $tMin);
    $dob = $usdc - $f['usdc'];
    $inv = $suma === null ? $usdc : min($suma, $usdc);      // bani comuni: doar suma cerută, restul rămâne USDC
    $q = $inv * (1 - X_COMISION) / $pret;
    $tr = ['parte' => 'buy', 't' => $tExec, 'pret' => $pret, 'cantitate' => $q, 'valoare' => $q * $pret,
           'comision' => $inv * X_COMISION, 'usdc_dupa' => $usdc - $inv, 'dobanda' => $dob, 'motiv' => 'intrare'];
    $f['usdc'] = $usdc - $inv; $f['ultim_t'] = $tMin; $f['zec'] = $q; $f['stare'] = 'pozitie';
    $f['poz'] = ['t' => $tExec, 'min' => $tMin, 'pret' => $pret, 'atr' => $atr,
                 'scad_timp' => $tMin + $cfg['ore'] * X_ORA_MS,
                 'scad_stag' => $cfg['nu_merge'] ? $tMin + X_STAG_H * X_ORA_MS : null,
                 'nivel_stag' => $pret + X_STAG_X * $atr,
                 't0' => $f['armat']['t0'], 'p0' => $f['armat']['p0'], 'sus' => $f['armat']['sus']];
    if ($suma !== null && $q <= 0.0) $f['poz']['fantoma'] = true;
    $f['armat'] = null;
    return [$f, $tr];
}

/**
 * Ce ieșire e scadentă la momentul $t pentru o felie în poziție (ca do_exit din Sim13: întâi
 * limita de timp, apoi verificarea «nu merge»).
 * @return string|null 'timp' | 'verifica' | null
 */
function x_scadenta(array $f, int $t): ?string {
    if ($f['stare'] !== 'pozitie') return null;
    if ($t >= $f['poz']['scad_timp']) return 'timp';
    if ($f['poz']['scad_stag'] !== null && $t >= $f['poz']['scad_stag']) return 'verifica';
    return null;
}

/** «Nu merge»: prețul de acum e sub intrare + 0,5 ATR? (verificarea se face o singură dată) */
function x_nuMerge(array $f, float $pret): bool { return $pret < $f['poz']['nivel_stag']; }

/** După verificarea «nu merge» trecută: nu se mai verifică. */
function x_treceVerificarea(array $f): array { $f['poz']['scad_stag'] = null; return $f; }

/**
 * Iese: vinde tot ZEC-ul feliei la $pret (cu comision), la momentul $t.
 * @return array [felia nouă, tranzacția]
 */
function x_iese(array $f, int $t, float $pret, string $motiv): array {
    $q = $f['zec'];
    $brut = $q * $pret;
    $rest = $f['usdc'] * x_crestere($f['ultim_t'], $t);       // USDC ținut de felie în poziție (bani comuni); altfel 0
    $usdc = $rest + $brut * (1 - X_COMISION);
    $tr = ['parte' => 'sell', 't' => $t, 'pret' => $pret, 'cantitate' => $q, 'valoare' => $brut,
           'comision' => $brut * X_COMISION, 'usdc_dupa' => $usdc, 'dobanda' => $rest - $f['usdc'], 'motiv' => $motiv,
           'pret_intrare' => $f['poz']['pret']];
    $f['usdc'] = $usdc; $f['zec'] = 0.0; $f['stare'] = 'liber'; $f['poz'] = null;
    $f['ultim_t'] = $t; $f['iesire_t'] = $t;
    return [$f, $tr];
}

/** Valoarea unei felii la momentul $t, cu prețul ZEC $pret (dobânda neîncasată inclusă). */
function x_valoare(array $f, int $t, float $pret): float {
    return $f['stare'] === 'pozitie' ? $f['zec'] * $pret + $f['usdc'] * x_crestere($f['ultim_t'], $t)
                                     : $f['usdc'] * x_crestere($f['ultim_t'], $t);
}

/* ------------------------------------------------------------------ bani comuni (banca N) */

/** Valoarea băncii (toate feliile) la $t, cu prețul $pret. */
function x_valoareBanca(array $fl, int $t, float $pret): float {
    $v = 0.0;
    foreach ($fl as $f) { $v += x_valoare($f, $t, $pret); }
    return $v;
}

/**
 * Adună tot USDC-ul băncii, cu dobânda până la $t, în felia $kIntra. Întoarce dobânda adunată pe drum.
 * (Valoarea băncii nu se schimbă; banii doar se mută.)
 */
function x_comunAduna(array &$fl, int $kIntra, int $t): float {
    $tot = 0.0; $dob = 0.0;
    foreach ($fl as $k => $f) {
        $u = $f['usdc'] * x_crestere($f['ultim_t'], $t);
        $dob += $u - $f['usdc'];
        $tot += $u;
        $fl[$k]['usdc'] = 0.0; $fl[$k]['ultim_t'] = $t;
    }
    $fl[$kIntra]['usdc'] = $tot;
    return $dob;
}

/** Cât cumpără felia care intră (după x_comunAduna): min(USDC, valoarea băncii / k); 0 = sărită. */
function x_comunSuma(array $fl, int $kIntra, int $t, float $pretMarcare, int $kDiv): float {
    $v = x_valoareBanca($fl, $t, $pretMarcare);
    $s = min($fl[$kIntra]['usdc'], $v / $kDiv);
    return $s > X_COMUN_MIN * $v ? $s : 0.0;
}

/* ------------------------------------------------------------------ armarea la un minut */

/**
 * Armările care cad în minutul $m (prima lumânare cu t ≥ momentul armării), știind că minutul
 * procesat înainte a fost $prev. Ca în Sim13: dacă primul minut vine la peste 5 min de oră, ziua
 * se sare („fără date”).
 * @return array [armare (min NY) => t0]
 */
function x_armariInMinut(int $tMinut, int $prev): array {
    $o = [];
    $zi = x_ziUtc($tMinut);
    foreach (X_ARMARI as $a) {
        $t0 = x_momentArmare($zi, $a);
        if ($prev < $t0 && $t0 <= $tMinut && $tMinut - $t0 <= X_FARA_DATE_MS) { $o[$a] = $t0; }
    }
    return $o;
}

/* ------------------------------------------------------------------ simularea pe lumânări */

/**
 * O bancă întreagă pe lumânări de 1m, cu execuția simulării (proba de echivalență):
 * intrarea la pragul (sau deschiderea) minutului × (1 + 0,05%), ieșirile la deschiderea
 * minutului × (1 − 0,05%), verificarea «nu merge» pe deschiderea minutului.
 *
 * @param array $min   ['t' => [...], 'o' => [...], 'h' => [...], 'l' => [...], 'c' => [...]]
 * @param array $atr   x_atrZilnic(...)
 * @return array [felie index => ['felie' => starea finală, 'tranzactii' => [...]]]
 */
function x_simuleazaLumanari(string $banca, array $min, array $atr, int $deLa, int $panaLa, float $capitalFelie): array {
    $felii = x_felii($banca);
    $comun = X_BANCI[$banca]['comun'] ?? 0;
    $T = $min['t']; $n = count($T);
    $i = 0; while ($i < $n && $T[$i] < $deLa) { $i++; }
    if ($i >= $n) return [];
    $st = []; $tr = [];
    foreach ($felii as $k => $_) { $st[$k] = x_felieNoua($capitalFelie, $T[$i]); $tr[$k] = []; }
    $prev = $T[$i] - 1;
    for (; $i < $n && $T[$i] < $panaLa; $i++) {
        $m = ['t' => $T[$i], 'o' => $min['o'][$i], 'h' => $min['h'][$i], 'l' => $min['l'][$i], 'c' => $min['c'][$i]];
        // 1. ieșirile, la deschiderea minutului
        foreach ($st as $k => $f) {
            $s = x_scadenta($f, $m['t']);
            if ($s === null) continue;
            if ($s === 'verifica') {
                if (!x_nuMerge($f, $m['o'])) { $st[$k] = x_treceVerificarea($f); continue; }
                $s = 'nu merge';
            }
            $fantoma = !empty($f['poz']['fantoma']);
            [$st[$k], $x] = x_iese($f, $m['t'], $m['o'] * (1 - X_ALUNECARE_SIM), $s);
            if (!$fantoma) $tr[$k][] = $x;
        }
        // 2. armările care cad în minutul ăsta
        $arm = x_armariInMinut($m['t'], $prev);
        foreach ($felii as $k => $fd) {
            if (isset($arm[$fd['armare']]) && x_poateArma($st[$k], $arm[$fd['armare']])) {
                $t0 = $arm[$fd['armare']];
                // armare cu iesire_t ≥ t0 nu se face; fereastra trebuie să încapă în perioadă
                if ($t0 < $deLa || $t0 + $fd['fereastra'] * X_MIN_MS > $panaLa) continue;
                $a = x_atrLa($atr, $t0);
                if ($a !== null) { $st[$k] = x_armeaza($st[$k], $t0, $m['o'], $a, $fd['fereastra']); }
            }
        }
        // 3. feliile armate: pragurile
        foreach ($st as $k => $f) {
            if ($f['stare'] !== 'armat') continue;
            $d = x_judecaLumanare($f['armat'], $m);
            if ($d === null) continue;
            if ($d['fel'] === 'intrare' && $comun) {
                $dob = x_comunAduna($st, $k, $m['t']);
                $suma = x_comunSuma($st, $k, $m['t'], $m['o'], $comun);
                [$st[$k], $x] = x_intra($st[$k], $banca, $m['t'], $m['t'], $d['pret'] * (1 + X_ALUNECARE_SIM), $suma);
                $x['dobanda'] += $dob;
                if ($suma > 0) $tr[$k][] = $x;
            } elseif ($d['fel'] === 'intrare') {
                [$st[$k], $x] = x_intra($f, $banca, $m['t'], $m['t'], $d['pret'] * (1 + X_ALUNECARE_SIM));
                $tr[$k][] = $x;
            } else {
                $st[$k]['stare'] = 'liber'; $st[$k]['armat'] = null;
            }
        }
        $prev = $m['t'];
    }
    $o = [];
    foreach ($st as $k => $f) { $o[$k] = ['felie' => $f, 'tranzactii' => $tr[$k]]; }
    return $o;
}
