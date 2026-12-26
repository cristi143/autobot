<?php
/**
 * Proba de echivalență pentru băncile I, J, K, L: regulile PHP (ijkl-reguli.php), cu execuția
 * simulării (lumânări de 1m + alunecare 0,05%), față de Sim13 pe aceleași minute ZECUSDC.
 *
 *     php motor/probe/ijkl-echivalenta.php <dosar>
 *
 * Dosarul îl scrie simularea (nu stă în git):
 *     python3 cercetare/gen_ijkl.py <dosar> [de_la] [pana_la]
 *   ijkl_minute.csv  minutele exact cum le-a citit Sim13 (cu încălzirea de 45 de zile)
 *   ijkl_ref.json    tranzacțiile Sim13, pe bancă și felie
 *
 * Trebuie să iasă aceleași tranzacții (minutul intrării și al ieșirii, motivul), aceleași prețuri
 * și același USDC după fiecare ieșire, la 1e-9 relativ. Tranzacția „final” a simulării (poziție
 * închisă forțat la capătul perioadei) nu există în bancă și se lasă deoparte.
 */

declare(strict_types=1);
require __DIR__ . '/../ijkl-reguli.php';

$dir = rtrim($argv[1] ?? '', '/');
if ($dir === '' || !is_dir($dir)) { fwrite(STDERR, "Dă dosarul cu datele de referință.\n"); exit(2); }
ini_set('memory_limit', '2G');

$min = ['t' => [], 'o' => [], 'h' => [], 'l' => [], 'c' => []];
$f = fopen("$dir/ijkl_minute.csv", 'r');
fgets($f);
while (($r = fgets($f)) !== false) {
    $p = explode(',', rtrim($r));
    $min['t'][] = (int)$p[0]; $min['o'][] = (float)$p[1]; $min['h'][] = (float)$p[2];
    $min['l'][] = (float)$p[3]; $min['c'][] = (float)$p[4];
}
fclose($f);
$ref = json_decode((string)file_get_contents("$dir/ijkl_ref.json"), true);

// lumânările zilnice, din aceleași minute (ca atr_series din Sim13)
$zile = []; $cur = null;
foreach ($min['t'] as $i => $t) {
    $s = intdiv($t, X_ZI_MS) * X_ZI_MS;
    if ($s !== $cur) { $cur = $s; $zile[] = ['t' => $s, 'h' => $min['h'][$i], 'l' => $min['l'][$i], 'c' => $min['c'][$i]]; }
    else {
        $z = &$zile[count($zile) - 1];
        if ($min['h'][$i] > $z['h']) $z['h'] = $min['h'][$i];
        if ($min['l'][$i] < $z['l']) $z['l'] = $min['l'][$i];
        $z['c'] = $min['c'][$i];
        unset($z);
    }
}
$atr = x_atrZilnic($zile);
printf("%d minute, %d zile, perioada %s → %s\n", count($min['t']), count($zile),
       gmdate('Y-m-d', intdiv($ref['de_la'], 1000)), gmdate('Y-m-d', intdiv($ref['pana_la'], 1000) - 1));

$rel = fn(float $a, float $b) => abs($a - $b) <= 1e-9 * max(1.0, abs($a), abs($b));
$caderi = 0; $tot = 0;
foreach (X_BANCI as $banca => $cfg) {
    if (!empty($cfg['comun'])) {                       // bani comuni: față de bani_comuni() din gen_ijkl.py
        $rc = $ref['comun'][$banca] ?? null;
        if ($rc === null) { echo "  NU  banca $banca lipsește din referință (regenerează cu gen_ijkl.py)\n"; $caderi++; continue; }
        $rez = x_simuleazaLumanari($banca, $min, $atr, $ref['de_la'], $ref['pana_la'], $ref['capital_felie']);
        $n = 0; $rau = 0; $prima = null;
        foreach ($rc['felii'] as $k => $lista) {
            $php = $rez[$k]['tranzactii']; $j = 0;
            foreach ($lista as $i => $t) {
                $b = $php[$j] ?? null; $s = $php[$j + 1] ?? null; $j += 2;
                $ok = $b !== null && $b['parte'] === 'buy' && $b['t'] === $t['intrare'] && $rel($b['cantitate'], $t['cantitate'])
                   && $rel($b['valoare'] / (1 - X_COMISION), $t['suma'])
                   && ($t['iesire'] === null ? $s === null : ($s !== null && $s['t'] === $t['iesire']));
                if ($t['iesire'] === null) $j--;
                $n++;
                if (!$ok) { $rau++; if ($prima === null) $prima = sprintf("felia %d, intrarea %d: PHP %s · ref %s", $k, $i, json_encode([$b['t'] ?? null, $b['cantitate'] ?? null, $s['t'] ?? null]), json_encode([$t['intrare'], $t['cantitate'], $t['iesire']])); }
            }
            if ($j < count($php)) { $rau++; if ($prima === null) $prima = "felia $k: PHP are tranzacții în plus"; }
        }
        $usdc = 0.0; foreach ($rez as $r) { $usdc += $r['felie']['stare'] === 'pozitie' ? 0 : x_valoare($r['felie'], $ref['pana_la'], 1.0); }
        $tot += $n; $caderi += $rau;
        printf("  %-3s banca %s (bani comuni 1/%d): %4d intrări cu bani (%d sărite în referință), %s%s\n", $rau ? 'NU' : 'ok', $banca, $cfg['comun'],
               $n, $rc['sarite'], $rau ? "$rau diferite" : 'toate identice', $prima ? "\n      prima diferență: $prima" : '');
        continue;
    }
    if (!isset($ref['banci'][$banca])) { echo "  NU  banca $banca lipsește din referință (regenerează cu gen_ijkl.py)\n"; $caderi++; continue; }
    $nf = count(x_felii($banca));
    $rez = x_simuleazaLumanari($banca, $min, $atr, $ref['de_la'], $ref['pana_la'], $ref['capital'][$banca] ?? $ref['capital_felie']);
    $nBanca = 0; $rauBanca = 0; $prima = null;
    foreach ($ref['banci'][$banca] as $k => $fr) {
        $fd = x_felii($banca)[$k];
        if ($fd['armare'] !== $fr['armare'] || $fd['fereastra'] !== $fr['fereastra']) { echo "ordinea feliilor diferă\n"; exit(1); }
        $sim = array_values(array_filter($fr['tranzactii'], fn($t) => $t['motiv'] !== 'final'));
        $php = $rez[$k]['tranzactii'];
        // perechi intrare/ieșire din PHP
        $per = [];
        for ($j = 0; $j + 1 < count($php); $j += 2) { $per[] = [$php[$j], $php[$j + 1]]; }
        $ok = count($per) === count($sim);
        for ($j = 0; $ok && $j < count($sim); $j++) {
            [$b, $s] = $per[$j]; $t = $sim[$j];
            $ok = $b['t'] === $t['intrare'] && $s['t'] === $t['iesire'] && $s['motiv'] === $t['motiv']
               && $rel($b['pret'], $t['pret_intrare']) && $rel($s['pret'], $t['pret_iesire']) && $rel($s['usdc_dupa'], $t['dupa']);
            if (!$ok && $prima === null) {
                $prima = sprintf("felia %s/%d, tranzacția %d: PHP %s→%s %s %.6f→%.6f după %.6f · Sim13 %s→%s %s %.6f→%.6f după %.6f",
                    x_hhmm($fd['armare']), $fd['fereastra'], $j, gmdate('m-d H:i', intdiv($b['t'], 1000)), gmdate('m-d H:i', intdiv($s['t'], 1000)),
                    $s['motiv'], $b['pret'], $s['pret'], $s['usdc_dupa'], gmdate('m-d H:i', intdiv($t['intrare'], 1000)),
                    gmdate('m-d H:i', intdiv($t['iesire'], 1000)), $t['motiv'], $t['pret_intrare'], $t['pret_iesire'], $t['dupa']);
            }
        }
        if (!$ok && $prima === null) { $prima = sprintf("felia %s/%d: PHP %d tranzacții, Sim13 %d", x_hhmm($fd['armare']), $fd['fereastra'], count($per), count($sim)); }
        $nBanca += count($sim); $rauBanca += $ok ? 0 : 1;
    }
    $tot += $nBanca; $caderi += $rauBanca;
    printf("  %-3s banca %s: %4d tranzacții, %2d/%d felii identice%s\n", $rauBanca ? 'NU' : 'ok', $banca, $nBanca, $nf - $rauBanca, $nf,
           $prima ? "\n      prima diferență: $prima" : '');
}
echo $caderi ? "PICAT: $caderi felii diferite\n" : "TOATE IDENTICE ($tot tranzacții)\n";
exit($caderi ? 1 : 0);
