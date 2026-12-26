<?php
/**
 * API-ul băncilor I, J, K, L, M și N (ZEC 08:00–10:00 New York, iterația din 26.12.2026) — DOAR CITIRE.
 * Le scrie executorul motor/ijkl.php, din cron, la fiecare minut. Planul: docs/plan-banci-ijkl.md.
 *
 *   GET -> băncile (valoare, randament, cea mai mare scădere, câte felii în poziție), feliile
 *          fiecăreia (28 la I–L, una la M), armările de azi, tranzacțiile, costul execuției față de simulare,
 *          starea executorului
 *
 * Tabele x_*, separate de băncile anterioare. Valoarea e socotită cu ultimul preț văzut de
 * executor (x_motor.pret, cel mult un minut în urmă).
 */

declare(strict_types=1);
require __DIR__ . '/_cont.php';
cont_cereApi();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { eroare('Băncile I–L nu primesc comenzi.', 405); }

$caleReguli = '/home/marcelpa/autobot-motor/ijkl-reguli.php';
if (!is_readable($caleReguli)) $caleReguli = __DIR__ . '/../../motor/ijkl-reguli.php';
if (!is_readable($caleReguli)) eroare('Regulile băncilor I–L lipsesc de pe server — a rulat deploy-ul motorului?', 500);
require $caleReguli;

$pdo = baza();
try {
    $motor = $pdo->query("SELECT * FROM x_motor WHERE id = 1")->fetch() ?: null;
} catch (PDOException $e) {
    eroare('Tabelele băncilor I–L lipsesc: rulează migrația 2026-12-26-banci-ijkl.sql.', 500);
}
$acum = acum_ms();
if ($motor === null) {
    raspunde(['ok' => true, 'pornit' => false, 'acum' => $acum, 'banci' => [], 'felii' => (object)[], 'tranzactii' => [],
              'armari_azi' => [], 'cost' => null, 'motor' => null]);
}
$pret = $motor['pret'] === null ? null : (float)$motor['pret'];

/* ---- feliile ---- */
$felii = []; $stari = [];
foreach ($pdo->query("SELECT banca, felie, date_felie FROM x_felii ORDER BY banca, felie") as $r) {
    $f = json_decode($r['date_felie'], true);
    $k = (int)$r['felie'];
    $fd = x_felii($r['banca'])[$k];
    $stari[$r['banca']][$k] = $f;
    $x = ['felie' => $k, 'armare' => x_hhmm($fd['armare']), 'fereastra' => $fd['fereastra'], 'stare' => $f['stare'],
          'valoare' => $pret === null ? null : x_valoare($f, $acum, $pret)];
    if ($f['stare'] === 'pozitie' && !empty($f['poz']['fantoma'])) {
        $x['stare'] = 'sarita';                    // banca N: semnal fără USDC liber; felia își urmează semnalul fără bani
        $x += ['intrat_la' => $f['poz']['t'], 'iese_la' => $f['poz']['scad_timp']];
    } elseif ($f['stare'] === 'pozitie') {
        $p = $f['poz'];
        $x += ['pret_intrare' => $p['pret'], 'usdc_tinut' => $f['usdc'], 'intrat_la' => $p['t'], 'iese_la' => $p['scad_timp'],
               'verificare_la' => $p['scad_stag'], 'nivel_verificare' => $p['scad_stag'] === null ? null : $p['nivel_stag'],
               'acum_fata_de_intrare' => $pret === null ? null : $pret / $p['pret'] - 1];
    } elseif ($f['stare'] === 'armat') {
        $a = $f['armat'];
        $x += ['p0' => $a['p0'], 'sus' => $a['sus'], 'jos' => $a['jos'], 'de_la' => $a['tk'], 'pana_la' => $a['tw']];
    }
    $felii[$r['banca']][] = $x;
}

/* ---- tranzacțiile ---- */
$f2 = (1 - X_COMISION) ** 2;
$tranz = []; $stat = [];
foreach ($pdo->query("SELECT * FROM x_tranzactii ORDER BY moment DESC, id DESC") as $t) {
    $b = $t['banca'];
    $stat[$b] = $stat[$b] ?? ['vanzari' => 0, 'suma' => 0.0, 'pozitive' => 0, 'dobanda' => 0.0, 'nu_merge' => 0];
    $net = null;
    if ($t['parte'] === 'sell' && $t['pret_intrare'] !== null) {
        $net = (float)$t['pret'] / (float)$t['pret_intrare'] * $f2 - 1;     // pe tranzacție, după comision
        $stat[$b]['vanzari']++; $stat[$b]['suma'] += $net; $stat[$b]['pozitive'] += $net > 0 ? 1 : 0;
        $stat[$b]['nu_merge'] += $t['motiv'] === 'nu merge' ? 1 : 0;
    }
    $stat[$b]['dobanda'] += (float)$t['dobanda'];
    if (count($tranz) < 400) {
        $tranz[] = ['banca' => $b, 'felie' => (int)$t['felie'], 'moment' => (int)$t['moment'], 'parte' => $t['parte'],
                    'motiv' => $t['motiv'], 'pret' => (float)$t['pret'],
                    'pret_simulare' => $t['pret_simulare'] === null ? null : (float)$t['pret_simulare'],
                    'valoare' => (float)$t['valoare'], 'net' => $net, 'scadenta' => $t['scadenta'] === null ? null : (int)$t['scadenta'],
                    'nota' => $t['nota']];
    }
}
// Costul execuției față de simulare (pozitiv = mai bine decât a presupus simularea, cu 0,05% alunecare).
$cost = $pdo->query("SELECT parte, COUNT(*) AS n,
                            AVG(CASE WHEN parte = 'buy' THEN 1 - pret / pret_simulare ELSE pret / pret_simulare - 1 END) AS medie
                     FROM x_tranzactii WHERE pret_simulare IS NOT NULL AND pret_simulare > 0 GROUP BY parte")->fetchAll();
$costO = [];
foreach ($cost as $c) { $costO[$c['parte']] = ['n' => (int)$c['n'], 'medie' => $c['medie'] === null ? null : (float)$c['medie']]; }

/* ---- băncile ---- */
$banci = [];
$pretPornire = null;
foreach ($pdo->query("SELECT * FROM x_banci ORDER BY banca") as $b) {
    $id = $b['banca'];
    $st = $pdo->prepare("SELECT valoare, pret FROM x_evolutie WHERE banca = ? ORDER BY ora");
    $st->execute([$id]);
    $varf = 0.0; $dd = 0.0; $pretPornireB = null;
    foreach ($st as $v) {
        $x = (float)$v['valoare'];
        if ($pretPornire === null) $pretPornire = (float)$v['pret'];
        if ($pretPornireB === null) $pretPornireB = (float)$v['pret'];
        $varf = max($varf, $x); if ($varf > 0) $dd = max($dd, 1 - $x / $varf);
    }
    $val = null; $inPoz = 0; $armate = 0; $sarite = 0; $inZec = 0.0;
    if ($pret !== null && isset($stari[$id])) {
        $val = 0.0;
        foreach ($stari[$id] as $f) {
            $val += x_valoare($f, $acum, $pret); $armate += $f['stare'] === 'armat' ? 1 : 0;
            if ($f['stare'] === 'pozitie') { if (!empty($f['poz']['fantoma'])) $sarite++; else { $inPoz++; $inZec += $f['zec'] * $pret; } }
        }
        $varf = max($varf, $val); if ($varf > 0) $dd = max($dd, 1 - $val / $varf);
    }
    $s = $stat[$id] ?? ['vanzari' => 0, 'suma' => 0.0, 'pozitive' => 0, 'dobanda' => 0.0, 'nu_merge' => 0];
    $banci[] = ['banca' => $id, 'ore' => X_BANCI[$id]['ore'], 'nu_merge' => X_BANCI[$id]['nu_merge'],
                'felii' => count(x_felii($id)), 'pret_pornire' => $pretPornireB, 'comun' => X_BANCI[$id]['comun'] ?? 0,
                'sarite_acum' => $sarite, 'in_zec' => $val === null ? null : $inZec,
                'capital' => (float)$b['capital'], 'pornita_la' => (int)$b['pornita_la'], 'valoare' => $val,
                'randament' => $val === null ? null : $val / (float)$b['capital'] - 1, 'scadere_max' => $dd,
                'in_pozitie' => $inPoz, 'armate' => $armate, 'vanzari' => $s['vanzari'], 'pozitive' => $s['pozitive'],
                'nu_merge_iesiri' => $s['nu_merge'], 'medie_pe_tranzactie' => $s['vanzari'] ? $s['suma'] / $s['vanzari'] : null,
                'dobanda' => $s['dobanda']];
}

/* ---- armările de azi (ziua UTC de acum) ---- */
$azi = [];
$st = $pdo->prepare("SELECT banca, rezultat, COUNT(*) AS n FROM x_armari WHERE t0 >= ? GROUP BY banca, rezultat");
$st->execute([x_ziUtc($acum)]);
foreach ($st as $r) { $azi[$r['banca']][$r['rezultat'] ?? 'in_fereastra'] = (int)$r['n']; }

raspunde([
    'ok'          => true,
    'pornit'      => true,
    'acum'        => $acum,
    'pret'        => $pret,
    'pret_la'     => $motor['pret_la'] === null ? null : (int)$motor['pret_la'],
    'pret_pornire'=> $pretPornire,
    'banci'       => $banci,
    'felii'       => $felii,
    'armari_azi'  => (object)$azi,
    'tranzactii'  => $tranz,
    'cost'        => $costO,
    'motor'       => ['ultima_rulare' => (int)$motor['ultima_rulare'], 'rezultat' => $motor['rezultat'],
                      'detaliu' => $motor['detaliu'], 'verificat_pana' => (int)$motor['verificat_pana']],
]);
