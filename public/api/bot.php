<?php
/**
 * API-ul botului automat — DOAR CITIRE.
 *
 *   GET -> băncile, deținerile, semnalul pe fiecare monedă, excepțiile, deciziile,
 *          starea motorului
 *
 * Două grupuri de bănci: „cos” (A, B, C — BTC+ETH+ZEC, docs/plan-bot.md) și
 * „zec” (D, E, F, G — doar ZEC, docs/plan-bot-zec.md). Excepții au B și F.
 * G are și dobândă pe USDC; `dobanda` = cât a adus până acum.
 * Banca H (docs/plan-banca-h.md) e grupul „h” și are tabul ei: deciziile și
 * intrările ei vin separat, în `h`, ca listele tabului „Echilibrare” să rămână ale lui A–G.
 *
 * Nu există nicio scriere: botul nu primește ordine de la pagină, altfel n-ar
 * mai fi testul unei reguli fixe (docs/plan-bot.md §7). Tot ce se schimbă,
 * schimbă motorul, din cron.
 */

declare(strict_types=1);
require __DIR__ . '/_cont.php';
cont_cereApi();

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { eroare('Botul nu primește comenzi.', 405); }

const MONEDE = ['BTCUSDC', 'ETHUSDC', 'ZECUSDC'];
$pdo = baza();

/* ---- ultima oră judecată și închiderile ei ---- */
$ultimaOra = $pdo->query("SELECT MAX(ora) FROM b_evaluari WHERE pierduta = 0")->fetchColumn();
$ultimaOra = $ultimaOra ? (int)$ultimaOra : null;

$semnal = [];
$inchidere = [];
if ($ultimaOra) {
    $st = $pdo->prepare("SELECT * FROM b_evaluari WHERE ora = ?");
    $st->execute([$ultimaOra]);
    foreach ($st as $e) {
        $inchidere[$e['simbol']] = (float)$e['inchidere'];
        $semnal[$e['simbol']] = [
            'pret'   => (float)$e['inchidere'],
            'vol'    => (float)$e['vol'],
            'rang'   => (float)$e['rang'],
            'r24'    => (float)$e['r24'],
            'semnal' => (bool)$e['semnal'],
        ];
    }
}

/* ---- excepțiile ---- */
function exceptie(array $e): array {
    $x = [
        'banca'   => $e['banca'],
        'simbol'  => $e['simbol'],
        'pornita' => (int)$e['pornita_ora'],
        'expira'  => (int)$e['expira_ora'],
        'inchisa' => $e['inchisa_ora'] === null ? null : (int)$e['inchisa_ora'],
        'pret_pornire'   => (float)$e['pret_pornire'],
        'pret_inchidere' => $e['pret_inchidere'] === null ? null : (float)$e['pret_inchidere'],
    ];
    if ($x['inchisa'] !== null) { $x['rezultat_brut'] = $x['pret_inchidere'] / $x['pret_pornire'] - 1; }
    return $x;
}
$active = []; $inchise = [];
foreach ($pdo->query("SELECT * FROM b_exceptii WHERE banca <> 'H' ORDER BY pornita_ora DESC, id DESC LIMIT 300") as $e) {
    $x = exceptie($e);
    if ($x['inchisa'] === null) {
        $active[] = $x;
        // `exceptie_pana` rămâne a băncii B, ca până acum; a băncii F e în lista `active`
        if ($x['banca'] === 'B' && isset($semnal[$x['simbol']])) { $semnal[$x['simbol']]['exceptie_pana'] = $x['expira']; }
    } else {
        $inchise[] = $x;
    }
}
// Banca H: fiecare „excepție” e o intrare întreagă (24 h în ZEC). Toate, pentru tabul ei.
$hActiva = null; $hInchise = [];
foreach ($pdo->query("SELECT * FROM b_exceptii WHERE banca = 'H' ORDER BY pornita_ora DESC, id DESC LIMIT 2000") as $e) {
    $x = exceptie($e);
    if ($x['inchisa'] === null) { $hActiva = $hActiva ?? $x; } else { $hInchise[] = $x; }
}
// Citirea preînregistrată (plan-banca-h.md §8): media brută pe intrare și marja ei.
$hStat = ['numar' => count($hInchise), 'medie' => null, 'abatere' => null, 't' => null, 'pozitive' => 0];
if ($hInchise) {
    $r = array_column($hInchise, 'rezultat_brut');
    $n = count($r);
    $hStat['medie'] = array_sum($r) / $n;
    $hStat['pozitive'] = count(array_filter($r, fn($v) => $v > 0));
    if ($n >= 2) {
        $sd = sqrt(array_sum(array_map(fn($v) => ($v - $hStat['medie']) ** 2, $r)) / ($n - 1));
        $hStat['abatere'] = $sd;
        $hStat['t'] = $sd > 0 ? $hStat['medie'] / ($sd / sqrt($n)) : null;
    }
}
$stat = [];
foreach ($pdo->query("SELECT banca, COUNT(*) AS n, AVG(pret_inchidere / pret_pornire - 1) AS medie
                      FROM b_exceptii WHERE inchisa_ora IS NOT NULL GROUP BY banca") as $r) {
    $stat[$r['banca']] = ['numar' => (int)$r['n'], 'medie_bruta' => $r['medie'] === null ? null : (float)$r['medie']];
}

/* ---- băncile ---- */
$banci = [];
foreach ($pdo->query("SELECT * FROM b_banci ORDER BY banca") as $b) {
    $id = $b['banca'];
    $det = [];
    $st = $pdo->prepare("SELECT simbol, cantitate FROM b_detineri WHERE banca = ?");
    $st->execute([$id]);
    foreach ($st as $d) { $det[$d['simbol']] = (float)$d['cantitate']; }

    // valoarea și cea mai mare scădere, din evoluția orară
    $st = $pdo->prepare("SELECT ora, valoare FROM b_evolutie WHERE banca = ? ORDER BY ora");
    $st->execute([$id]);
    $varf = 0.0; $dd = 0.0; $valoare = null; $ora = null; $n = 0;
    foreach ($st as $v) {
        $x = (float)$v['valoare'];
        $varf = max($varf, $x);
        if ($varf > 0) { $dd = max($dd, 1 - $x / $varf); }
        $valoare = $x; $ora = (int)$v['ora']; $n++;
    }
    $usdc = (float)$b['usdc'];
    $parti = ['USDC' => $usdc];
    foreach (MONEDE as $m) {
        $parti[$m] = ($det[$m] ?? 0) * ($inchidere[$m] ?? 0);
    }
    $total = array_sum($parti);
    // Dobânda nu are tabel al ei: e ce a crescut USDC-ul peste ce explică tranzacțiile.
    // USDC = inițial − Σ(cantitate × preț + comision) + dobândă
    $dobanda = null;
    if ($id === 'G') {
        $st = $pdo->prepare("SELECT COALESCE(SUM(cantitate * pret + comision), 0) FROM b_tranzactii WHERE banca = ?");
        $st->execute([$id]);
        $dobanda = $usdc - (float)$b['capital_initial'] + (float)$st->fetchColumn();
    }
    $banci[] = [
        'banca'      => $id,
        'grup'       => in_array($id, ['D', 'E', 'F', 'G'], true) ? 'zec' : ($id === 'H' ? 'h' : 'cos'),
        'initial'    => (float)$b['capital_initial'],
        'pornita'    => (int)$b['pornita_la'],
        'valoare'    => $valoare,
        'ora'        => $ora,
        'ore'        => $n,
        'scadere_max'=> $dd,
        'usdc'       => $usdc,
        'detineri'   => $det,
        'ponderi'    => $total > 0 ? array_map(fn($x) => $x / $total, $parti) : null,
        'dobanda'    => $dobanda,
    ];
}

/* ---- deciziile ---- */
function tranzactii(PDO $pdo, string $unde, int $cate): array {
    $tranz = [];
    foreach ($pdo->query("SELECT * FROM b_tranzactii WHERE $unde ORDER BY id DESC LIMIT $cate") as $t) {
        $q = (float)$t['cantitate'];
        $tranz[] = [
            'banca'     => $t['banca'],
            'ora'       => (int)$t['ora'],
            'simbol'    => $t['simbol'],
            'cantitate' => $q,
            'pret'      => (float)$t['pret'],
            'pret_simulare' => (float)$t['pret_simulare'],
            'valoare'   => abs($q) * (float)$t['pret'],
            'comision'  => (float)$t['comision'],
            'motiv'     => $t['motiv'],
        ];
    }
    return $tranz;
}
// Cât a costat, în medie, să execuți la prețul de acum în loc de închiderea orei.
// Pozitiv = mai prost decât simularea (cumpărat mai scump / vândut mai ieftin).
function costExecutie(PDO $pdo, string $unde): array {
    $c = $pdo->query("SELECT COUNT(*) AS n,
                             AVG(CASE WHEN cantitate > 0 THEN pret / pret_simulare - 1
                                      ELSE 1 - pret / pret_simulare END) AS medie
                      FROM b_tranzactii WHERE $unde")->fetch();
    return ['n' => (int)$c['n'], 'medie' => $c['medie'] === null ? null : (float)$c['medie']];
}
$tranz = tranzactii($pdo, "banca <> 'H'", 80);

/* ---- motorul ---- */
$motor = null;
if ($j = $pdo->query("SELECT * FROM b_jurnal ORDER BY id DESC LIMIT 1")->fetch()) {
    $motor = [
        'ultima'    => (int)$j['pornit_la'],
        'rezultat'  => $j['rezultat'],
        'detaliu'   => $j['detaliu'],
        'ora'       => $j['ora_judecata'] === null ? null : (int)$j['ora_judecata'],
    ];
}
$pierdute = (int)$pdo->query("SELECT COUNT(DISTINCT ora) FROM b_evaluari WHERE pierduta = 1")->fetchColumn();

/* ---- versiunea codului din pagină ---- */
$versiune = null;
$js = __DIR__ . '/../bot.js';
if (is_readable($js) && preg_match('/VERSIUNE\s*=\s*"([^"]+)"/', (string)file_get_contents($js, false, null, 0, 4000), $m)) {
    $versiune = $m[1];
}

raspunde([
    'ok'         => true,
    'versiune'   => $versiune,
    'comision'   => (float)(config()['reguli']['comision_o_parte'] ?? 0.075),
    'ultima_ora' => $ultimaOra,
    'banci'      => $banci,
    'semnal'     => $semnal,
    'exceptii'   => ['active' => $active, 'inchise' => array_slice($inchise, 0, 40), 'pe_banca' => $stat],
    'tranzactii' => $tranz,
    'cost_executie' => costExecutie($pdo, "banca <> 'H'"),
    'h'          => [
        'activa'        => $hActiva,
        'inchise'       => $hInchise,
        'statistica'    => $hStat,
        'tranzactii'    => tranzactii($pdo, "banca = 'H'", 300),
        'cost_executie' => costExecutie($pdo, "banca = 'H'"),
    ],
    'motor'      => $motor,
    'ore_pierdute' => $pierdute,
]);
