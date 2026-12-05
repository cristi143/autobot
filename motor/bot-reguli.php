<?php
/**
 * Regulile botului automat — funcții pure, fără bază de date și fără rețea.
 *
 * Sursa de adevăr: ../docs/plan-bot.md. Regulile REPRODUC simularea din
 * 12.11.2026 (testul preînregistrat „vol mare după cădere” și testul „trei
 * straturi”). Orice abatere de la simulare e o greșeală, nu o îmbunătățire:
 * botul există ca rezultatele lui să se poată pune lângă cele istorice.
 *
 * DE CE STAU SINGURE, ca la unealta manuală: le folosesc motorul, probele și
 * proba de echivalență cu simularea. Scrise de mai multe ori, s-ar
 * desincroniza tăcut.
 *
 * Unități: timpul în ORE UNIX (ms / 3 600 000), prețurile în USDC.
 */

declare(strict_types=1);

const B_MONEDE         = ['BTCUSDC', 'ETHUSDC', 'ZECUSDC'];   // și ordinea de execuție
const B_FEREASTRA_VOL  = 24;     // randamente orare din care se socotește volatilitatea
const B_FEREASTRA_RANG = 720;    // ore anterioare față de care se socotește rangul
const B_PRAG_RANG      = 0.8;    // cincimea de sus
const B_DURATA_EXC     = 24;     // ore
const B_BANDA          = 0.05;   // abaterea care declanșează reechilibrarea, din capital
const B_PROPORTIE      = 0.5;    // partea crypto în băncile A și B (decizia utilizatorului)
const B_PONDERE_EXC    = 1 / 3;  // ponderea unei monede în timpul excepției (banca B)
const B_PRAG_ZERO      = 1e-9;   // sub atât, o diferență nu e tranzacție

/** Câte închideri orare sunt necesare ca să se poată judeca semnalul. */
const B_INCHIDERI_NECESARE = B_FEREASTRA_RANG + B_FEREASTRA_VOL + 1;   // 745

/* ============================ semnalul =================================== */

/**
 * Volatilitatea: abaterea standard (pe populație, împărțit la 24) a celor 24 de
 * randamente log dintre 25 de închideri consecutive. Socotită în două treceri —
 * întâi media, apoi abaterile — ca să nu depindă de istoric.
 */
function b_volatilitate(array $inchideri): float {
    $n = count($inchideri);
    if ($n !== B_FEREASTRA_VOL + 1) {
        throw new InvalidArgumentException("b_volatilitate cere " . (B_FEREASTRA_VOL + 1) . " închideri, a primit $n");
    }
    $r = [];
    for ($i = 1; $i < $n; $i++) { $r[] = log($inchideri[$i] / $inchideri[$i - 1]); }
    $m = 0.0;
    foreach ($r as $x) { $m += $x; }
    $m /= B_FEREASTRA_VOL;
    $v = 0.0;
    foreach ($r as $x) { $v += ($x - $m) * ($x - $m); }
    return sqrt($v / B_FEREASTRA_VOL);
}

/**
 * Rangul: ce parte din volatilitățile anterioare e STRICT mai mică decât cea de
 * acum (0 = cea mai liniștită oră din fereastră, aproape 1 = cea mai agitată).
 * Egalitățile nu se numără, exact ca bisect_left din simulare.
 */
function b_rang(float $vol, array $anterioare): float {
    $n = count($anterioare);
    if ($n === 0) { throw new InvalidArgumentException('b_rang fără valori anterioare'); }
    $sub = 0;
    foreach ($anterioare as $x) { if ($x < $vol) { $sub++; } }
    return $sub / $n;
}

/** Semnalul de panică: agitație în cincimea de sus ȘI preț mai mic decât acum 24 h. */
function b_semnal(float $rang, float $pretAcum, float $pret24): bool {
    return $rang >= B_PRAG_RANG && $pretAcum < $pret24;
}

/**
 * Tot semnalul, din șirul de închideri orare (cea mai veche prima, ultima = ora
 * judecată). Cere cel puțin B_INCHIDERI_NECESARE valori, consecutive, fără găuri.
 */
function b_evalueaza(array $inchideri): array {
    $n = count($inchideri);
    if ($n < B_INCHIDERI_NECESARE) {
        throw new InvalidArgumentException("b_evalueaza cere " . B_INCHIDERI_NECESARE . " închideri, a primit $n");
    }
    $c = array_slice($inchideri, $n - B_INCHIDERI_NECESARE);   // 745 de valori
    $vol = [];
    for ($i = B_FEREASTRA_VOL; $i < B_INCHIDERI_NECESARE; $i++) {
        $vol[] = b_volatilitate(array_slice($c, $i - B_FEREASTRA_VOL, B_FEREASTRA_VOL + 1));
    }
    $acum = array_pop($vol);                       // ultimele 720 rămân „anterioare”
    $rang = b_rang($acum, $vol);
    $pret = $c[B_INCHIDERI_NECESARE - 1];
    $p24  = $c[B_INCHIDERI_NECESARE - 1 - 24];
    return [
        'vol'    => $acum,
        'rang'   => $rang,
        'r24'    => $pret / $p24 - 1,
        'semnal' => b_semnal($rang, $pret, $p24),
    ];
}

/* ============================ băncile ==================================== */

/**
 * Starea unei bănci: ['usdc' => float, 'q' => [moneda => cantitate],
 *                      'exc' => [moneda => ['expira' => ?int ora, 'activa' => bool]]]
 */
function b_stareNoua(float $usdc): array {
    $s = ['usdc' => $usdc, 'q' => [], 'exc' => []];
    foreach (B_MONEDE as $m) {
        $s['q'][$m] = 0.0;
        $s['exc'][$m] = ['expira' => null, 'activa' => false];
    }
    return $s;
}

/** Ponderea-țintă a unei monede: A și B pornesc de la aceeași bază. */
function b_tinta(string $banca, bool $exceptieActiva): float {
    $baza = B_PROPORTIE / count(B_MONEDE);
    if ($banca === 'B' && $exceptieActiva) { return max($baza, B_PONDERE_EXC); }
    return $baza;
}

/** Valoarea băncii la prețurile date. */
function b_valoare(array $s, array $pret): float {
    $v = $s['usdc'];
    foreach (B_MONEDE as $m) { $v += $s['q'][$m] * $pret[$m]; }
    return $v;
}

/**
 * Se tranzacționează? La un eveniment (pornirea sau expirarea unei excepții),
 * da, până la țintă. Altfel doar dacă abaterea depășește banda.
 */
function b_trebuie(float $diferenta, float $capital, bool $eveniment): bool {
    if (abs($diferenta) > B_BANDA * $capital) { return true; }
    return $eveniment && abs($diferenta) > B_PRAG_ZERO;
}

/**
 * O oră din viața unei bănci A sau B. Funcția pe care o rulează motorul.
 *
 *  $ora      ora unix judecată
 *  $semnale  [moneda => bool]  — semnalul de panică al orei (doar B îl folosește)
 *  $pret     [moneda => ['eval' => preț de evaluare, 'cump' => ask, 'vinde' => bid]]
 *            (în simulare toate trei sunt close-ul orei)
 *  $comision pe o parte, ca fracție (0.00075)
 *  $farLevier true = cum rulează motorul: întâi vânzările, apoi cumpărările, iar o
 *            cumpărare nu cheltuie mai mult USDC decât există. false = exact ca
 *            simularea (BTC, ETH, ZEC în ordine, USDC poate coborî sub zero) —
 *            folosit DOAR de proba de echivalență. Simularea băncii B a avut
 *            așa, fără intenție, USDC negativ în 4% din ore (până la −6% din
 *            capital): un levier mic pe care o bursă spot nu-l permite.
 *
 * Întoarce [starea nouă, lista tranzacțiilor]. O tranzacție:
 *  ['moneda','cantitate' (+ cumpărare / − vânzare),'pret','comision','motiv','tinta']
 */
function b_pasOra(string $banca, array $s, int $ora, array $semnale, array $pret, float $comision,
                  bool $farLevier = true): array {
    $eval = [];
    foreach (B_MONEDE as $m) { $eval[$m] = $pret[$m]['eval']; }
    $capital = b_valoare($s, $eval);       // capitalul de la începutul orei
    $tranz = [];

    // 1. excepțiile: întâi expirarea, apoi pornirea — un semnal în chiar ora
    //    expirării e ignorat, ca în simulare (expira < ora, strict).
    $eveniment = [];
    $motivEv = [];
    foreach (B_MONEDE as $m) {
        $eveniment[$m] = false;
        if ($banca !== 'B') { continue; }
        $e = &$s['exc'][$m];
        if ($e['activa'] && $e['expira'] <= $ora) {
            $e['activa'] = false;
            $eveniment[$m] = true;
            $motivEv[$m] = 'excepția a expirat, înapoi la bază';
        }
        if (!$e['activa'] && ($e['expira'] === null || $e['expira'] < $ora) && !empty($semnale[$m])) {
            $e['activa'] = true;
            $e['expira'] = $ora + B_DURATA_EXC;
            $eveniment[$m] = true;
            $motivEv[$m] = 'semnal de panică, excepție pe ' . B_DURATA_EXC . ' h';
        }
        unset($e);
    }

    // 2. ținte; ce trebuie tranzacționat se hotărăște pe capitalul de la începutul orei
    $deFacut = [];
    foreach (B_MONEDE as $m) {
        $activa = $banca === 'B' && $s['exc'][$m]['activa'];
        $tinta = b_tinta($banca, $activa);
        $dif = $tinta * $capital - $s['q'][$m] * $eval[$m];
        if (b_trebuie($dif, $capital, $eveniment[$m])) { $deFacut[] = [$m, $tinta, $dif]; }
    }
    // fără levier: vânzările întâi, ca banii lor să poată fi folosiți la cumpărări
    if ($farLevier) {
        usort($deFacut, fn($a, $b) => ($a[2] > 0) <=> ($b[2] > 0));
    }

    // 3. execuția
    foreach ($deFacut as [$m, $tinta, $dif]) {
        $dq = $dif / $eval[$m];
        $limitat = false;
        if ($farLevier && $dq > 0) {
            $max = max(0.0, $s['usdc']) / ($pret[$m]['cump'] * (1 + $comision));
            if ($dq > $max) { $dq = $max; $limitat = true; }
            if ($dq * $eval[$m] <= B_PRAG_ZERO) { continue; }
        }
        if ($dq > 0) {
            $px = $pret[$m]['cump'];
            $fee = $dq * $px * $comision;
            $s['usdc'] -= $dq * $px + $fee;
        } else {
            $px = $pret[$m]['vinde'];
            $fee = -$dq * $px * $comision;
            $s['usdc'] += -$dq * $px - $fee;
        }
        $s['q'][$m] += $dq;
        $tranz[] = [
            'moneda'    => $m,
            'cantitate' => $dq,
            'pret'      => $px,
            'comision'  => $fee,
            'tinta'     => $tinta,
            'motiv'     => ($motivEv[$m] ?? 'reechilibrare: abatere peste ' . (B_BANDA * 100) . '% din capital')
                         . ($limitat ? ' (limitată la USDC disponibil)' : ''),
        ];
    }
    return [$s, $tranz];
}

/**
 * Banca C, pasivă: cumpără 1/3 din fiecare monedă o singură dată, apoi nimic.
 * Aceeași socoteală a comisionului ca la celelalte.
 */
function b_pornestePasiv(float $usdc, array $pret, float $comision, bool $farLevier = true): array {
    $s = b_stareNoua($usdc);
    $tranz = [];
    // fără levier, comisionul iese din aceeași treime; simularea îl punea peste
    $parte = $usdc / count(B_MONEDE) / ($farLevier ? 1 + $comision : 1);
    foreach (B_MONEDE as $m) {
        $px = $pret[$m]['cump'];
        // fără levier, cantitatea se socotește la prețul plătit (ask), ca USDC să
        // ajungă fix la zero; simularea o socotea la prețul de evaluare
        $dq = $parte / ($farLevier ? $px : $pret[$m]['eval']);
        $fee = $dq * $px * $comision;
        $s['usdc'] -= $dq * $px + $fee;
        $s['q'][$m] = $dq;
        $tranz[] = ['moneda' => $m, 'cantitate' => $dq, 'pret' => $px, 'comision' => $fee,
                    'tinta' => 1 / count(B_MONEDE), 'motiv' => 'pornire: o treime în fiecare monedă'];
    }
    return [$s, $tranz];
}

/* ==================== băncile pe o singură monedă (D, E, F, G, H) ========
 *
 * Sursa de adevăr: ../docs/plan-bot-zec.md. D, E, F reproduc simularea din
 * 15.11.2026 (cercetare/zec_singur.py). Stau SEPARAT de b_pasOra, intenționat:
 * băncile A, B, C sunt un test preînregistrat în curs, iar regulile lor nu se
 * ating. Semnalul e același (b_evalueaza); diferă doar coșul și ponderile.
 *
 * G (adăugată 22.11.2026) e varianta mai agresivă: 70% ZEC, plus dobândă pe
 * USDC-ul nefolosit, cum ar da un produs de economisire flexibil. Dobânda nu
 * schimbă z_pasOra: se adaugă separat, cu z_dobanda, înaintea orei.
 *
 * H (adăugată 05.12.2026, ../docs/plan-banca-h.md) e excepția lui F, fără bază și
 * la scară întreagă: 0% ZEC, 100% timp de 24 h după panică, apoi vinde tot. Fără
 * stop. Aceeași funcție, alte ținte; are capitalul ei (10.000 USDC) și tabul ei.
 */

const Z_MONEDA = 'ZECUSDC';
const Z_ORE_AN = 8766;   // 365,25 zile
/**
 * Ponderea de bază în ZEC, ponderea din timpul excepției (unde există) și
 * dobânda anuală pe USDC (unde există). `capital` = USDC-ul de pornire, unde
 * diferă de cei 1000 ai motorului (CAPITAL din bot.php); z_pasOra nu-l folosește.
 */
const Z_BANCI = [
    'D' => ['baza' => 0.50, 'exc' => null, 'dobanda' => null],
    'E' => ['baza' => 0.30, 'exc' => null, 'dobanda' => null],
    'F' => ['baza' => 0.30, 'exc' => 0.55, 'dobanda' => null],
    'G' => ['baza' => 0.70, 'exc' => null, 'dobanda' => 0.03],
    'H' => ['baza' => 0.00, 'exc' => 1.00, 'dobanda' => null, 'capital' => 10000.0],
];

/**
 * Dobânda pe USDC pentru $ore ore scurse (inclusiv orele pierdute de cron: un
 * depozit real câștigă și când motorul nu rulează). Compusă orar, doar pe sold
 * pozitiv. Întoarce [starea nouă, dobânda adăugată]. La băncile fără dobândă
 * nu schimbă nimic.
 */
function z_dobanda(string $banca, array $s, int $ore): array {
    if (!isset(Z_BANCI[$banca])) { throw new InvalidArgumentException("z_dobanda: bancă necunoscută $banca"); }
    $r = Z_BANCI[$banca]['dobanda'];
    if ($r === null || $ore <= 0 || $s['usdc'] <= 0) { return [$s, 0.0]; }
    $d = $s['usdc'] * ((1 + $r) ** ($ore / Z_ORE_AN) - 1);
    $s['usdc'] += $d;
    return [$s, $d];
}

/** Starea: ['usdc' => float, 'q' => float (ZEC), 'exc' => ['expira' => ?int ora, 'activa' => bool]] */
function z_stareNoua(float $usdc): array {
    return ['usdc' => $usdc, 'q' => 0.0, 'exc' => ['expira' => null, 'activa' => false]];
}

function z_valoare(array $s, float $pret): float {
    return $s['usdc'] + $s['q'] * $pret;
}

/**
 * O oră din viața unei bănci D, E, F, G sau H (dobânda lui G se adaugă înainte, cu z_dobanda).
 *
 *  $ora     ora unix judecată
 *  $semnal  semnalul de panică al orei pe ZEC (doar F și H îl folosesc)
 *  $pret    ['eval' => preț de evaluare, 'cump' => ask, 'vinde' => bid]
 *           (în simulare toate trei sunt close-ul orei)
 *  $comision pe o parte, ca fracție
 *
 * Fără levier: o cumpărare nu cheltuie mai mult USDC decât există.
 * Întoarce [starea nouă, lista tranzacțiilor] — aceeași formă ca la b_pasOra.
 */
function z_pasOra(string $banca, array $s, int $ora, bool $semnal, array $pret, float $comision): array {
    if (!isset(Z_BANCI[$banca])) { throw new InvalidArgumentException("z_pasOra: bancă necunoscută $banca"); }
    $r = Z_BANCI[$banca];
    $capital = z_valoare($s, $pret['eval']);      // capitalul de la începutul orei

    // excepția: întâi expirarea, apoi pornirea — un semnal în chiar ora expirării
    // e ignorat, ca în simulare (expira < ora, strict)
    $eveniment = false; $motivEv = null;
    if ($r['exc'] !== null) {
        if ($s['exc']['activa'] && $s['exc']['expira'] <= $ora) {
            $s['exc']['activa'] = false;
            $eveniment = true;
            $motivEv = 'excepția a expirat, înapoi la bază';
        }
        if (!$s['exc']['activa'] && ($s['exc']['expira'] === null || $s['exc']['expira'] < $ora) && $semnal) {
            $s['exc']['activa'] = true;
            $s['exc']['expira'] = $ora + B_DURATA_EXC;
            $eveniment = true;
            $motivEv = 'semnal de panică, excepție pe ' . B_DURATA_EXC . ' h';
        }
    }

    $tinta = ($r['exc'] !== null && $s['exc']['activa']) ? $r['exc'] : $r['baza'];
    $dif = $tinta * $capital - $s['q'] * $pret['eval'];
    if (!b_trebuie($dif, $capital, $eveniment)) { return [$s, []]; }

    $dq = $dif / $pret['eval'];
    $limitat = false;
    if ($dq > 0) {
        $max = max(0.0, $s['usdc']) / ($pret['cump'] * (1 + $comision));
        if ($dq > $max) { $dq = $max; $limitat = true; }
        if ($dq * $pret['eval'] <= B_PRAG_ZERO) { return [$s, []]; }
        $px = $pret['cump'];
        $fee = $dq * $px * $comision;
        $s['usdc'] -= $dq * $px + $fee;
    } else {
        $px = $pret['vinde'];
        $fee = -$dq * $px * $comision;
        $s['usdc'] += -$dq * $px - $fee;
    }
    $s['q'] += $dq;
    return [$s, [[
        'moneda'    => Z_MONEDA,
        'cantitate' => $dq,
        'pret'      => $px,
        'comision'  => $fee,
        'tinta'     => $tinta,
        'motiv'     => ($motivEv ?? 'reechilibrare: abatere peste ' . (B_BANDA * 100) . '% din capital')
                     . ($limitat ? ' (limitată la USDC disponibil)' : ''),
    ]]];
}
