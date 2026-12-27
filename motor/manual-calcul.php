<?php
/**
 * Băncile manuale (Cristi, Claude) — calculele, ca funcții pure (fără bază, fără rețea).
 *
 * Le folosesc două locuri: API-ul (`public/api/manual.php`, ordinele date din pagină)
 * și executorul din cron (`motor/manual.php`, TP / SL / cumpărare la preț). O singură
 * copie, ca cele două să nu se poată desincroniza. Verificate de mână în
 * motor/probe/manual-matematica.php.
 *
 * Execuția, ca la băncile automate: cumpărarea la ask, vânzarea la bid,
 * comisionul pe fiecare parte, în USDC. Fără levier: nu se cumpără cu mai mult
 * USDC decât există și nu se vinde mai mult ZEC decât există.
 */

declare(strict_types=1);

// Intrarea automată (27.12.2026) folosește regulile de armare ale băncilor I–N, din același dosar.
require_once __DIR__ . '/ijkl-reguli.php';

const M_ORDIN_MINIM = 1.0;    // USDC; sub atât, ordinul e praf
const M_TOLERANTA   = 0.01;   // USDC; diferențe de rotunjire între pagină și server

// Intrarea automată pe CR și AD: o singură combinație din grila ZEC 08–10, aleasă de Cristi.
const M_AUTO_ARMARE    = 480;   // 08:00 New York (aleasă de Cristi, 27.12.2026)
const M_AUTO_FEREASTRA = 160;   // minute

/**
 * Socotește un ordin. Nu scrie nimic.
 *
 * @param string $parte   'buy' | 'sell'
 * @param string $mod     'procent' (din USDC la buy, din ZEC la sell) | 'suma' (USDC)
 * @param float  $valoare procentul (0..100] sau suma în USDC
 * @param float  $f       comisionul pe parte, ca fracție (0.00075)
 * @return array ['ok'=>true, cantitate, pret, valoare, comision, usdc, zec, cerere]
 *             | ['ok'=>false, 'eroare'=>string]
 */
function m_ordin(string $parte, string $mod, float $valoare, float $usdc, float $zec,
                 float $bid, float $ask, float $f): array {
    $nu = fn(string $m) => ['ok' => false, 'eroare' => $m];

    if (!in_array($parte, ['buy', 'sell'], true)) return $nu('Ordinul trebuie să fie buy sau sell.');
    if (!in_array($mod, ['procent', 'suma'], true)) return $nu('Suma lipsește.');
    if (!is_finite($valoare) || $valoare <= 0)     return $nu('Introdu o sumă mai mare ca zero.');
    if ($mod === 'procent' && $valoare > 100)      return $nu('Procentul poate fi cel mult 100%.');
    if (!($bid > 0) || !($ask >= $bid))            return $nu('Prețul primit de la Binance nu e valid.');

    $tot = $mod === 'procent' && abs($valoare - 100) < 1e-9;

    if ($parte === 'buy') {
        if ($mod === 'procent') {
            $cheltuit = $tot ? $usdc : $usdc * $valoare / 100;
            $cerere = m_procentText($valoare);
        } else {
            $cheltuit = $valoare;
            $cerere = m_nr($valoare) . ' USDC';
            if ($cheltuit > $usdc) {
                if ($cheltuit - $usdc > M_TOLERANTA) {
                    return $nu('Ai doar ' . m_nr($usdc) . ' USDC disponibili.');
                }
                $cheltuit = $usdc; $tot = true;
            }
        }
        if ($cheltuit < M_ORDIN_MINIM) {
            return $nu($usdc < M_ORDIN_MINIM ? 'Nu mai ai USDC de cheltuit.'
                                             : 'Ordinul minim e ' . m_nr(M_ORDIN_MINIM) . ' USDC.');
        }
        // Din suma cheltuită se plătește și comisionul: cantitate × ask × (1 + f) = cheltuit
        $cant  = $cheltuit / ($ask * (1 + $f));
        $brut  = $cant * $ask;
        return ['ok' => true, 'parte' => 'buy', 'cantitate' => $cant, 'pret' => $ask,
                'valoare' => $brut, 'comision' => $cheltuit - $brut,
                'usdc' => $tot ? 0.0 : max(0.0, $usdc - $cheltuit), 'zec' => $zec + $cant,
                'cerere' => $cerere];
    }

    // sell
    if (!($zec > 0)) return $nu('Nu ai ZEC de vândut.');
    if ($mod === 'procent') {
        $cant = $tot ? $zec : $zec * $valoare / 100;
        $cerere = m_procentText($valoare);
    } else {
        $cant = $valoare / $bid;            // suma = valoarea vândută, înainte de comision
        $cerere = m_nr($valoare) . ' USDC';
        if ($cant >= $zec) {
            if (($cant - $zec) * $bid > M_TOLERANTA) {
                return $nu('Ai doar ' . m_nr($zec * $bid) . ' USDC în ZEC.');
            }
            $cant = $zec; $tot = true;
        }
    }
    $brut = $cant * $bid;
    // Ieșirea din toată poziția e permisă oricât de mică ar fi, ca să nu rămână praf.
    if (!$tot && $brut < M_ORDIN_MINIM) return $nu('Ordinul minim e ' . m_nr(M_ORDIN_MINIM) . ' USDC.');
    $com = $brut * $f;
    return ['ok' => true, 'parte' => 'sell', 'cantitate' => $cant, 'pret' => $bid,
            'valoare' => $brut, 'comision' => $com,
            'usdc' => $usdc + $brut - $com, 'zec' => $tot ? 0.0 : max(0.0, $zec - $cant),
            'cerere' => $cerere];
}

/**
 * Poziția din istoric, după costul mediu: cât a costat ZEC-ul ținut acum
 * (cu tot cu comisionul de cumpărare) și cât a adus fiecare vânzare.
 *
 * @param array $tr tranzacțiile în ordine cronologică (parte, cantitate, valoare, comision)
 * @return array ['cost', 'cantitate', 'pret_mediu', 'realizat', 'rezultate' => [index => profit net]]
 */
function m_pozitie(array $tr): array {
    $cost = 0.0; $q = 0.0; $realizat = 0.0; $rez = [];
    foreach ($tr as $i => $t) {
        $c = (float)$t['cantitate']; $v = (float)$t['valoare']; $com = (float)$t['comision'];
        if ($t['parte'] === 'buy') {
            $cost += $v + $com; $q += $c;
        } else {
            $parteCost = $q > 0 ? $cost * min(1.0, $c / $q) : 0.0;
            $r = ($v - $com) - $parteCost;
            $rez[$i] = $r; $realizat += $r;
            $cost -= $parteCost; $q = max(0.0, $q - $c);
            if ($q < 1e-12) { $q = 0.0; $cost = 0.0; }
        }
    }
    return ['cost' => $cost, 'cantitate' => $q, 'pret_mediu' => $q > 0 ? $cost / $q : null,
            'realizat' => $realizat, 'rezultate' => $rez];
}

function m_nr(float $x): string { return number_format($x, 2, ',', '.'); }
function m_scurt(float $x): string { return rtrim(rtrim(number_format($x, 2, ',', ''), '0'), ','); }
function m_procentText(float $p): string { return m_scurt($p) . '%'; }

/* ======================================================= ordinele automate */

/**
 * Felul unei cumpărări la preț: sub prețul de acum = „limită” (cumpără la scădere),
 * peste = „stop” (cumpără la spargere).
 */
function m_tipCumparare(float $pret, float $ask): string { return $pret < $ask ? 'limita' : 'stop'; }

/**
 * Verifică TP / SL pentru o poziție long, față de prețul de vânzare de acum.
 * null = nesetat. Întoarce mesajul de eroare sau null.
 */
function m_verificaTpSl(?float $tp, ?float $sl, float $bid): ?string {
    if ($tp !== null && !($tp > 0)) return 'Take profit trebuie să fie un preț pozitiv.';
    if ($sl !== null && !($sl > 0)) return 'Stop loss trebuie să fie un preț pozitiv.';
    if ($tp !== null && $tp <= $bid) return 'Take profit (' . m_nr($tp) . ') e sub prețul de acum (' . m_nr($bid) . '): s-ar vinde imediat.';
    if ($sl !== null && $sl >= $bid) return 'Stop loss (' . m_nr($sl) . ') e peste prețul de acum (' . m_nr($bid) . '): s-ar vinde imediat.';
    return null;
}

/** TP / SL atașate unei cumpărări la `$pret`: TP peste, SL sub. */
function m_verificaAtasate(?float $tp, ?float $sl, float $pret): ?string {
    if ($tp !== null && !($tp > $pret)) return 'Take profit trebuie să fie peste prețul de cumpărare.';
    if ($sl !== null && !($sl < $pret && $sl > 0)) return 'Stop loss trebuie să fie sub prețul de cumpărare.';
    return null;
}

/* ============================================================= trailing */

/**
 * Trailing-ul (doar la ieșire, pe poziția long): un stop care urcă după preț.
 *   $t = ['pct' => distanța în %, 'activare' => preț|null, 'varf' => preț|null]
 *   activare null = pornește imediat; altfel pornește când prețul urcă la activare
 *   varf null = încă nepornit; altfel cel mai mare preț de la pornire
 * Pragul de vânzare = varf × (1 − pct/100). Nu coboară niciodată.
 */
function m_trailStop(?array $t): ?float {
    if ($t === null || $t['varf'] === null) return null;
    return (float)$t['varf'] * (1 - (float)$t['pct'] / 100);
}

/** Vârful după un minut cu maximul $h. */
function m_trailUrca(array $t, float $h): array {
    if ($t['varf'] === null) {
        if ($t['activare'] === null || $h >= (float)$t['activare']) $t['varf'] = $h;
    } else {
        $t['varf'] = max((float)$t['varf'], $h);
    }
    return $t;
}

/** Trailing-ul pornit la prețul $pret (o cumpărare, sau prețul de când e pus). */
function m_trailPornit(float $pct, ?float $activare, float $pret): array {
    return ['pct' => $pct, 'activare' => $activare,
            'varf' => $activare === null || $pret >= $activare ? $pret : null];
}

/**
 * Cât se mișcă ZEC pe oră, în % din preț: media true range-ului pe ultimele 24 de
 * lumânări de 1h ÎNCHISE (ATR pe 24), raportată la ultima închidere. `$c` = [['h','l','c'], …],
 * cea mai veche întâi, cel puțin 25. Aceeași socoteală ca pagina (lucru.js, cereMiscarea).
 */
function m_miscarePeOra(array $c): ?float {
    $n = count($c);
    if ($n < 25) return null;
    $s = 0.0;
    for ($i = $n - 24; $i < $n; $i++) {
        $s += max($c[$i]['h'] - $c[$i]['l'], abs($c[$i]['h'] - $c[$i - 1]['c']), abs($c[$i]['l'] - $c[$i - 1]['c']));
    }
    $pct = $s / 24 / $c[$n - 1]['c'] * 100;
    return $pct > 0 ? $pct : null;
}

/** Trailing-ul sugerat: 2,5 × mișcarea pe oră, rotunjit la 0,5%, între 0,5% și 50%. */
function m_trailSugerat(float $miscare): float {
    return min(50.0, max(0.5, floor($miscare * 2.5 * 2 + 0.5) / 2));
}

/**
 * Auto-update: trailing-ul ia distanța sugerată, păstrându-și vârful. Dacă pragul nou
 * ar ajunge la prețul de acum sau peste (s-ar vinde pe loc), rămâne distanța veche:
 * auto-update nu vinde niciodată singur.
 */
function m_trailAuto(array $t, float $sugerat, float $pret): array {
    if (abs((float)$t['pct'] - $sugerat) < 1e-9) return $t;
    $n = $t; $n['pct'] = $sugerat;
    $prag = m_trailStop($n);
    return $prag !== null && $prag >= $pret ? $t : $n;
}

function m_verificaTrail(?float $pct, ?float $activare): ?string {
    if ($pct === null) return $activare !== null ? 'Activarea are nevoie și de distanța trailing-ului (%).' : null;
    if (!($pct >= 0.1 && $pct <= 50)) return 'Distanța trailing-ului trebuie să fie între 0,1% și 50%.';
    if ($activare !== null && !($activare > 0)) return 'Prețul de activare trebuie să fie pozitiv.';
    return null;
}

/**
 * Un minut de piață pentru o bancă. Pur: primește starea, întoarce starea nouă și ce s-a executat.
 *
 * $s = ['usdc', 'zec', 'tp'|null, 'sl'|null, 'trail' => null|vezi m_trailStop,
 *       'ordin' => null | ['tip','pret','mod','valoare','tp','sl','trail_pct'?,'trail_activare'?]]
 * $m = lumânarea de 1 minut ['t','o','h','l'] (prețuri de tranzacționare)
 *
 * Ordinea, conservatoare:
 *   1. poziția: SL înaintea TP când amândouă sunt atinse în același minut (nu se
 *      poate ști care a fost primul, iar presupunerea optimistă dă profituri false);
 *      SL se execută la SL sau mai rău, dacă minutul a deschis deja sub el; TP la TP
 *      sau mai bine, dacă a deschis peste.
 *      Trailing-ul e un al doilea SL: se vinde la cel mai sus dintre cele două.
 *      Se judecă pe vârful de dinaintea minutului, abia apoi vârful urcă după
 *      high: în același minut nu se știe dacă high-ul a venit înaintea low-ului,
 *      iar presupunerea că da ar vinde pe fitiluri care n-au fost.
 *   2. cumpărarea la preț — doar dacă în minutul ăsta nu s-a vândut nimic. Limita
 *      la preț sau mai bine, stopul la preț sau mai rău. TP / SL atașate devin ale
 *      poziției, verificate abia din minutul următor.
 *
 * @return array ['stare' => $s, 'evenimente' => [['fel' => 'tp'|'sl'|'trailing'|'cumparare'|'anulat', ...]]]
 */
function m_pasMinut(array $s, array $m, float $f): array {
    $ev = [];
    $tr = $s['trail'] ?? null;
    $s['trail'] = $tr;
    if ($s['zec'] > 0 && ($s['tp'] !== null || $s['sl'] !== null || $tr !== null)) {
        $fel = null; $pret = null; $prag = null;
        $jos = $s['sl']; $felJos = 'sl';
        $ts = m_trailStop($tr);
        if ($ts !== null && ($jos === null || $ts > $jos)) { $jos = $ts; $felJos = 'trailing'; }
        if ($jos !== null && $m['l'] <= $jos)              { $fel = $felJos; $prag = $jos; $pret = min($jos, $m['o']); }
        elseif ($s['tp'] !== null && $m['h'] >= $s['tp'])  { $fel = 'tp'; $prag = $s['tp']; $pret = max($s['tp'], $m['o']); }
        if ($fel) {
            $o = m_ordin('sell', 'procent', 100, $s['usdc'], $s['zec'], $pret, $pret, $f);
            $ev[] = ['fel' => $fel, 'prag' => $prag, 'ordin' => $o, 't' => $m['t'], 'trail' => $tr];
            $s['usdc'] = $o['usdc']; $s['zec'] = 0.0; $s['tp'] = null; $s['sl'] = null; $s['trail'] = null;
            return ['stare' => $s, 'evenimente' => $ev];
        }
        if ($tr !== null) $s['trail'] = m_trailUrca($tr, (float)$m['h']);
    }
    $c = $s['ordin'] ?? null;
    if ($c) {
        $pret = null;
        if ($c['tip'] === 'limita' && $m['l'] <= $c['pret']) $pret = min($c['pret'], $m['o']);
        if ($c['tip'] === 'stop'   && $m['h'] >= $c['pret']) $pret = max($c['pret'], $m['o']);
        if ($pret !== null) {
            $o = m_ordin('buy', $c['mod'], (float)$c['valoare'], $s['usdc'], $s['zec'], $pret, $pret, $f);
            $s['ordin'] = null;
            if (!$o['ok']) {
                $ev[] = ['fel' => 'anulat', 'motiv' => $o['eroare'], 't' => $m['t']];
            } else {
                $ev[] = ['fel' => 'cumparare', 'ordin' => $o, 't' => $m['t']];
                $s['usdc'] = $o['usdc']; $s['zec'] = $o['zec'];
                if ($c['tp'] !== null) $s['tp'] = (float)$c['tp'];
                if ($c['sl'] !== null) $s['sl'] = (float)$c['sl'];
                if (($c['trail_pct'] ?? null) !== null) {
                    $s['trail'] = m_trailPornit((float)$c['trail_pct'],
                                                $c['trail_activare'] === null ? null : (float)$c['trail_activare'], $pret);
                }
            }
        }
    }
    return ['stare' => $s, 'evenimente' => $ev];
}


/* ===================================================== intrarea automată */

/**
 * Intrarea automată a unei bănci manuale (CR, AD), pe un minut ÎNCHIS. Pură.
 *
 * Regula de intrare e a băncilor I–N, pe o singură combinație (M_AUTO_ARMARE, M_AUTO_FEREASTRA):
 * la ora armării (New York) ia prețul de referință p0 = deschiderea minutului; după X_ASTEPT% din
 * fereastră, dacă ZEC urcă la p0 + X_Y·ATR cumpără, dacă scade la p0 − X_X·ATR renunță pentru ziua
 * aceea; ambele în același minut = renunță (prudent); la sfârșitul ferestrei, nimic.
 * Execuția, ca la cumpărarea „stop” din pagină: la prag sau la deschidere, dacă a deschis peste.
 * Cumpără cu `procent` din USDC. Dacă banca are deja ZEC (≥ M_ORDIN_MINIM USDC), sare ziua.
 * Ieșirile, toate opționale: TP / SL / trailing, în % față de prețul de intrare, devin ale poziției
 * (se judecă din minutul următor, ca la orice cumpărare la preț); limita de timp și «nu merge» ca la
 * băncile I–N (m_autoIesire, la deschiderea minutului).
 *
 * $a = ['activ' => bool, 'procent' => float, 'tp_pct' => ?float, 'sl_pct' => ?float, 'trail_pct' => ?float,
 *       'ore' => ?float, 'stag_h' => ?float, 'stag_x' => ?float,
 *       'de_la' => int (armările de la acest moment), 'armat' => ?array, 'poz' => ?array]
 * $s = starea băncii, ca la m_pasMinut; $prev = deschiderea minutului judecat înainte
 * $atrLa = fn(int $t0): ?float — ATR-ul zilnic cunoscut la armare
 *
 * @return array [$a, $s, $evenimente]; evenimente: ['fel' => 'auto_armat', 'armat'] |
 *   ['fel' => 'auto', 'ordin', 'armat', 'pret'] | ['fel' => 'auto_rezultat', 'rezultat' =>
 *   'renunt'|'nimic'|'sarit'|'fara_atr'|'anulat', 't0', 'motiv'?]
 */
function m_autoMinut(array $a, array $s, array $m, int $prev, float $f, callable $atrLa): array {
    $ev = [];
    if (empty($a['activ'])) return [$a, $s, $ev];
    if ($a['armat'] === null) {
        $t0 = x_momentArmare(x_ziUtc($m['t']), M_AUTO_ARMARE);
        if ($prev < $t0 && $t0 <= $m['t'] && $m['t'] - $t0 <= X_FARA_DATE_MS && $t0 >= (int)$a['de_la']) {
            $atr = $atrLa($t0);
            if ($atr === null) {
                $ev[] = ['fel' => 'auto_rezultat', 'rezultat' => 'fara_atr', 't0' => $t0, 't' => $m['t']];
            } else {
                $a['armat'] = x_armeaza(['stare' => 'liber'], $t0, (float)$m['o'], $atr, M_AUTO_FEREASTRA)['armat'];
                $ev[] = ['fel' => 'auto_armat', 'armat' => $a['armat'], 't' => $m['t']];
            }
        }
    }
    if ($a['armat'] === null) return [$a, $s, $ev];
    $d = x_judecaLumanare($a['armat'], $m);
    if ($d === null) return [$a, $s, $ev];
    $t0 = $a['armat']['t0'];
    if ($d['fel'] !== 'intrare') {
        $ev[] = ['fel' => 'auto_rezultat', 'rezultat' => $d['fel'], 't0' => $t0, 't' => $m['t']];
    } else {
        $pret = (float)$d['pret'];
        if ($s['zec'] * $pret >= M_ORDIN_MINIM) {
            $ev[] = ['fel' => 'auto_rezultat', 'rezultat' => 'sarit', 't0' => $t0, 't' => $m['t'], 'pret' => $pret,
                     'motiv' => 'banca avea deja ZEC'];
        } else {
            $o = m_ordin('buy', 'procent', (float)$a['procent'], $s['usdc'], $s['zec'], $pret, $pret, $f);
            if (!$o['ok']) {
                $ev[] = ['fel' => 'auto_rezultat', 'rezultat' => 'anulat', 't0' => $t0, 't' => $m['t'], 'motiv' => $o['eroare']];
            } else {
                $s['usdc'] = $o['usdc']; $s['zec'] = $o['zec'];
                $s['tp'] = $a['tp_pct'] !== null ? $pret * (1 + $a['tp_pct'] / 100) : null;
                $s['sl'] = $a['sl_pct'] !== null ? $pret * (1 - $a['sl_pct'] / 100) : null;
                $s['trail'] = $a['trail_pct'] !== null ? m_trailPornit((float)$a['trail_pct'], null, $pret) : null;
                $ore = $a['ore'] ?? null; $sh = $a['stag_h'] ?? null;
                $a['poz'] = ['t' => $m['t'], 'pret' => $pret, 'atr' => $a['armat']['atr'],
                             'scad_timp' => $ore ? $m['t'] + (int)round($ore * X_ORA_MS) : null,
                             'scad_stag' => $sh ? $m['t'] + (int)round($sh * X_ORA_MS) : null,
                             'nivel_stag' => $pret + (float)($a['stag_x'] ?? 0) * $a['armat']['atr'],
                             'ore' => $ore, 'stag_h' => $sh, 'stag_x' => $a['stag_x'] ?? null];
                $ev[] = ['fel' => 'auto', 'ordin' => $o, 'armat' => $a['armat'], 'pret' => $pret, 't' => $m['t']];
            }
        }
    }
    $a['armat'] = null;
    return [$a, $s, $ev];
}

/**
 * Ieșirile automate ale poziției deschise de intrarea automată, la deschiderea minutului $m (ca la
 * băncile I–N și în Sim13): întâi limita de timp, apoi verificarea «nu merge» (o singură dată: dacă
 * prețul e sub intrare + stag_x·ATR, vinde; altfel nu se mai verifică). Vinde TOT ZEC-ul băncii, la
 * deschiderea minutului. Dacă banca nu mai are ZEC (TP, SL, trailing sau vânzare de mână), poziția
 * automată s-a încheiat. Pură.
 *
 * @return array [$a, $s, $evenimente]; eveniment: ['fel' => 'auto_iesire', 'ordin', 'motiv', 't']
 */
function m_autoIesire(array $a, array $s, array $m, float $f): array {
    $p = $a['poz'] ?? null;
    if ($p === null) return [$a, $s, []];
    if (!($s['zec'] > 0)) { $a['poz'] = null; return [$a, $s, []]; }
    $motiv = null;
    if ($p['scad_timp'] !== null && $m['t'] >= $p['scad_timp']) {
        $motiv = 'a expirat timpul (' . m_scurt((float)$p['ore']) . ' h)';
    } elseif ($p['scad_stag'] !== null && $m['t'] >= $p['scad_stag']) {
        if ((float)$m['o'] >= $p['nivel_stag']) { $a['poz']['scad_stag'] = null; return [$a, $s, []]; }
        $motiv = 'nu merge la ' . m_scurt((float)$p['stag_h']) . ' h';
    }
    if ($motiv === null) return [$a, $s, []];
    $o = m_ordin('sell', 'procent', 100, $s['usdc'], $s['zec'], (float)$m['o'], (float)$m['o'], $f);
    $s['usdc'] = $o['usdc']; $s['zec'] = 0.0; $s['tp'] = null; $s['sl'] = null; $s['trail'] = null;
    $a['poz'] = null;
    return [$a, $s, [['fel' => 'auto_iesire', 'ordin' => $o, 'motiv' => $motiv, 't' => $m['t']]]];
}

/** Verifică setările intrării automate. Întoarce mesajul de eroare sau null. */
function m_verificaAuto(float $procent, ?float $tp, ?float $sl, ?float $trail,
                        ?float $ore = null, ?float $stagH = null, ?float $stagX = null): ?string {
    if (!($procent >= 1 && $procent <= 100)) return 'Procentul din bancă trebuie să fie între 1% și 100%.';
    if ($ore !== null && !($ore >= 1 && $ore <= 720)) return 'Limita de timp: între 1 și 720 de ore.';
    if ($stagH !== null && !($stagH >= 1 && $stagH <= 720)) return '«Nu merge»: verificarea între 1 și 720 de ore.';
    if ($stagH !== null && $ore !== null && $stagH >= $ore) return '«Nu merge» trebuie verificat înaintea limitei de timp.';
    if ($stagX !== null && $stagH === null) return '«Nu merge» are nevoie și de ora verificării.';
    if ($stagX !== null && !($stagX >= -5 && $stagX <= 5)) return '«Nu merge»: pragul între −5 și +5 ATR.';
    if ($tp !== null && !($tp > 0 && $tp <= 1000)) return 'Take profit: între 0 și 1000% peste intrare.';
    if ($sl !== null && !($sl > 0 && $sl < 100)) return 'Stop loss: între 0 și 100% sub intrare.';
    if ($trail !== null && ($e = m_verificaTrail($trail, null))) return $e;
    return null;
}

/** „08:00 New York · fereastra 140′” */
function m_autoCombinatie(): string {
    return x_hhmm(M_AUTO_ARMARE) . ' New York · fereastra ' . M_AUTO_FEREASTRA . '′';
}
