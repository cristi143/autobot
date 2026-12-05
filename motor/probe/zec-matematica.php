<?php
/**
 * Probele băncilor pe ZEC (D, E, F, G, H). Fără bază de date, fără rețea:
 *
 *     php motor/probe/zec-matematica.php
 *
 * Cazuri mici, socotite de mână. Echivalența cu simularea e proba separată,
 * zec-echivalenta.php.
 */

declare(strict_types=1);
require __DIR__ . '/../bot-reguli.php';

$treceri = 0; $caderi = 0;
function verifica(string $ce, $obtinut, $asteptat, float $toleranta = 1e-9): void {
    global $treceri, $caderi;
    $exact = is_bool($asteptat) || is_string($asteptat) || $asteptat === null || is_int($asteptat);
    $ok = $exact ? ($obtinut === $asteptat) : (abs($obtinut - $asteptat) < $toleranta);
    $ok ? $treceri++ : $caderi++;
    $text = is_bool($obtinut) ? ($obtinut ? 'true' : 'false')
          : ($obtinut === null ? 'null' : (is_string($obtinut) || is_int($obtinut) ? (string)$obtinut
          : rtrim(rtrim(sprintf('%.6f', $obtinut), '0'), '.')));
    printf("  %-3s %-62s obținut %s\n", $ok ? 'ok' : 'NU', $ce, $text);
}
function pret(float $x, ?float $cump = null, ?float $vinde = null): array {
    return ['eval' => $x, 'cump' => $cump ?? $x, 'vinde' => $vinde ?? $x];
}
const C = 0.00075;

echo "=== 1. pornirea: prima oră cumpără până la țintă ===\n";
[$d, $t] = z_pasOra('D', z_stareNoua(1000), 10, false, pret(100), C);
verifica('D: o tranzacție', count($t), 1);
verifica('D: 5 ZEC (500 USDC la 100)', $d['q'], 5.0);
verifica('D: USDC = 1000 − 500 − 0,375 comision', $d['usdc'], 499.625);
[$e, $t] = z_pasOra('E', z_stareNoua(1000), 10, false, pret(100), C);
verifica('E: 3 ZEC', $e['q'], 3.0);
verifica('E: ținta scrisă 0,30', $t[0]['tinta'], 0.30);
[$f, $t] = z_pasOra('F', z_stareNoua(1000), 10, false, pret(100), C);
verifica('F fără semnal: tot 3 ZEC', $f['q'], 3.0);

echo "\n=== 2. banda de 5 pp ===\n";
// D: 5 ZEC + 500 USDC. La 120: ZEC 600, capital 1100, țintă 550, abatere 50 < 55 -> nimic
$s = ['usdc' => 500.0, 'q' => 5.0, 'exc' => ['expira' => null, 'activa' => false]];
[$s2, $t] = z_pasOra('D', $s, 11, false, pret(120), C);
verifica('abatere 50 din 1100 (4,5%) -> nimic', count($t), 0);
// La 125: ZEC 625, capital 1125, țintă 562,5, abatere 62,5 > 56,25 -> vinde 0,5 ZEC
[$s2, $t] = z_pasOra('D', $s, 11, false, pret(125), C);
verifica('abatere 62,5 din 1125 (5,6%) -> vinde', count($t), 1);
verifica('… 0,5 ZEC', $t[0]['cantitate'], -0.5);
verifica('… USDC = 500 + 62,5 − 0,046875', $s2['usdc'], 562.453125);
// La 80: ZEC 400, capital 900, țintă 450, abatere 50 > 45 -> cumpără 0,625 ZEC
[$s2, $t] = z_pasOra('D', $s, 11, false, pret(80), C);
verifica('la scădere cumpără 0,625 ZEC', $t[0]['cantitate'], 0.625);

echo "\n=== 3. D și E ignoră semnalul ===\n";
[$s2, $t] = z_pasOra('D', $s, 11, true, pret(100), C);
verifica('D cu semnal: nimic', count($t), 0);
verifica('D: nicio excepție', $s2['exc']['activa'], false);
$sE = ['usdc' => 700.0, 'q' => 3.0, 'exc' => ['expira' => null, 'activa' => false]];
[$s2, $t] = z_pasOra('E', $sE, 11, true, pret(100), C);
verifica('E cu semnal: nimic', count($t), 0);

echo "\n=== 4. excepția băncii F ===\n";
[$f1, $t] = z_pasOra('F', $sE, 100, true, pret(100), C);
verifica('semnal -> excepție activă', $f1['exc']['activa'], true);
verifica('… expiră la ora 124', $f1['exc']['expira'], 124);
verifica('… ținta 0,55', $t[0]['tinta'], 0.55);
verifica('… cumpără 2,5 ZEC (de la 300 la 550)', $t[0]['cantitate'], 2.5);
verifica('… USDC = 700 − 250 − 0,1875', $f1['usdc'], 449.8125);
[$f2, $t] = z_pasOra('F', $f1, 110, true, pret(100), C);
verifica('semnal în timpul excepției: ignorat', count($t), 0);
verifica('… expirarea rămâne 124', $f2['exc']['expira'], 124);
[$f3, $t] = z_pasOra('F', $f1, 124, true, pret(100), C);
verifica('ora expirării, cu semnal: se închide, nu repornește', $f3['exc']['activa'], false);
verifica('… vinde înapoi la 30%', $t[0]['cantitate'] < 0 && abs($t[0]['tinta'] - 0.30) < 1e-12, true);
[$f4, $t] = z_pasOra('F', $f3, 125, true, pret(100), C);
verifica('ora de după, cu semnal: excepție nouă', $f4['exc']['activa'], true);
verifica('… expiră la 149', $f4['exc']['expira'], 149);

echo "\n=== 5. la eveniment se tranzacționează oricât de puțin ===\n";
// F la expirare, cu abatere mică față de 30%: tot tranzacționează
$sF = ['usdc' => 690.0, 'q' => 3.1, 'exc' => ['expira' => 50, 'activa' => true]];
[$s2, $t] = z_pasOra('F', $sF, 50, false, pret(100), C);
verifica('abatere de 1% la expirare -> tranzacție', count($t), 1);
$sF['exc'] = ['expira' => 50, 'activa' => false];
[$s2, $t] = z_pasOra('F', $sF, 60, false, pret(100), C);
verifica('aceeași abatere fără eveniment -> nimic', count($t), 0);

echo "\n=== 6. fără levier, bid/ask ===\n";
// 10 USDC, ținta 55% = 0,055 ZEC; la un ask de 300 ar costa 16,5 -> se oprește la cât are
$sS = ['usdc' => 10.0, 'q' => 0.0, 'exc' => ['expira' => null, 'activa' => false]];
[$s2, $t] = z_pasOra('F', $sS, 100, true, pret(100, 300, 100), C);
verifica('cumpărarea se oprește la USDC disponibil', $s2['usdc'] >= -1e-12 && $s2['usdc'] < 1e-9, true);
verifica('… motivul o spune', str_contains($t[0]['motiv'], 'limitată'), true);
[$s2, $t] = z_pasOra('D', z_stareNoua(1000), 10, false, pret(100, 101, 99), C);
verifica('cumpără la ask (101)', $t[0]['pret'], 101.0);
verifica('… cantitatea socotită la prețul de evaluare: 5 ZEC', $t[0]['cantitate'], 5.0);
[$s2, $t] = z_pasOra('D', $s, 11, false, pret(125, 126, 124), C);
verifica('vinde la bid (124)', $t[0]['pret'], 124.0);
try { z_pasOra('A', z_stareNoua(1000), 1, false, pret(100), C); verifica('bancă necunoscută -> refuz', false, true); }
catch (InvalidArgumentException $e) { verifica('bancă necunoscută -> refuz', true, true); }

echo "\n=== 7. banca G: 70% ZEC ===\n";
[$g, $t] = z_pasOra('G', z_stareNoua(1000), 10, false, pret(100), C);
verifica('G: 7 ZEC (700 USDC la 100)', $g['q'], 7.0);
verifica('G: USDC = 1000 − 700 − 0,525 comision', $g['usdc'], 299.475);
$sG = ['usdc' => 300.0, 'q' => 7.0, 'exc' => ['expira' => null, 'activa' => false]];
// la 110: ZEC 770, capital 1070, țintă 749, abatere 21 < 53,5 -> nimic
[$s2, $t] = z_pasOra('G', $sG, 11, false, pret(110), C);
verifica('G: abatere 21 din 1070 -> nimic', count($t), 0);
// la 130: ZEC 910, capital 1210, țintă 847, abatere 63 > 60,5 -> vinde 63/130 ZEC
[$s2, $t] = z_pasOra('G', $sG, 11, false, pret(130), C);
verifica('G: abatere 63 din 1210 -> vinde 63/130 ZEC', $t[0]['cantitate'], -63 / 130);
[$s2, $t] = z_pasOra('G', $sG, 11, true, pret(100), C);
verifica('G cu semnal: nimic, nicio excepție', count($t) === 0 && $s2['exc']['activa'] === false, true);

echo "\n=== 8. dobânda (doar G) ===\n";
[$s2, $d] = z_dobanda('G', ['usdc' => 1000.0, 'q' => 0.0, 'exc' => []], Z_ORE_AN);
verifica('un an pe 1000 USDC -> 30', $d, 30.0, 1e-9);
verifica('… USDC devine 1030', $s2['usdc'], 1030.0, 1e-9);
[$a1] = z_dobanda('G', ['usdc' => 1000.0, 'q' => 0.0, 'exc' => []], Z_ORE_AN / 2);
[$a2] = z_dobanda('G', $a1, Z_ORE_AN / 2);
verifica('două jumătăți de an = un an (compus)', $a2['usdc'], 1030.0, 1e-9);
$x = ['usdc' => 1000.0, 'q' => 0.0, 'exc' => []];
for ($i = 0; $i < 24; $i++) { [$x] = z_dobanda('G', $x, 1); }
[$y] = z_dobanda('G', ['usdc' => 1000.0, 'q' => 0.0, 'exc' => []], 24);
verifica('24 de ore una câte una = 24 de ore deodată', $x['usdc'], $y['usdc'], 1e-9);
[$s2, $d] = z_dobanda('G', ['usdc' => 0.0, 'q' => 7.0, 'exc' => []], 100);
verifica('fără USDC: nicio dobândă', $d, 0.0);
[$s2, $d] = z_dobanda('G', ['usdc' => 500.0, 'q' => 0.0, 'exc' => []], 0);
verifica('zero ore: nicio dobândă', $d, 0.0);
foreach (['D', 'E', 'F'] as $b) {
    [$s2, $d] = z_dobanda($b, ['usdc' => 500.0, 'q' => 0.0, 'exc' => []], 1000);
    verifica("banca $b: nicio dobândă", $d === 0.0 && $s2['usdc'] === 500.0, true);
}

echo "\n=== 9. banca H: 0% ZEC, 100% timp de 24 h după panică ===\n";
verifica('H pornește cu 10.000 USDC (D–G: cei 1000 ai motorului)', Z_BANCI['H']['capital'], 10000.0);
verifica('… D nu are capital propriu', isset(Z_BANCI['D']['capital']), false);
[$h0, $t] = z_pasOra('H', z_stareNoua(10000), 10, false, pret(100), C);
verifica('fără semnal: nimic', count($t) === 0 && $h0['q'] === 0.0 && $h0['usdc'] === 10000.0, true);
[$h1, $t] = z_pasOra('H', $h0, 10, true, pret(100), C);
verifica('semnal -> o cumpărare, ținta 1,00', count($t) === 1 && $t[0]['tinta'] === 1.0, true);
verifica('… tot USDC-ul: 10000 / (100 · 1,00075) ZEC', $h1['q'], 10000 / 100.075);
verifica('… USDC rămas ~0', abs($h1['usdc']) < 1e-9, true);
verifica('… expiră la ora 34', $h1['exc']['expira'], 34);
[$h2, $t] = z_pasOra('H', $h1, 20, true, pret(150), C);
verifica('ZEC +50% și semnal în timpul celor 24 h: nimic', count($t), 0);
verifica('… expirarea rămâne 34', $h2['exc']['expira'], 34);
[$h3, $t] = z_pasOra('H', $h2, 34, true, pret(120, 121, 119), C);
verifica('ora 34: vinde tot, la bid', count($t) === 1 && $t[0]['pret'] === 119.0 && abs($h3['q']) < 1e-12, true);
verifica('… USDC = q · 119 · (1 − 0,00075)', $h3['usdc'], (10000 / 100.075) * 119 * (1 - C), 1e-6);
verifica('… cu semnal în ora ieșirii: nu reintră', $h3['exc']['activa'], false);
[$h4, $t] = z_pasOra('H', $h3, 35, true, pret(120), C);
verifica('ora de după, cu semnal: reintră, expiră la 59', $h4['exc']['activa'] && $h4['exc']['expira'] === 59 && count($t) === 1, true);
[$h5, $t] = z_pasOra('H', $h0, 10, true, pret(100, 101, 99), C);
verifica('cumpără la ask: 10000 / (101 · 1,00075) ZEC', $h5['q'], 10000 / (101 * 1.00075));
verifica('… USDC niciodată sub zero', $h5['usdc'] > -1e-9, true);
[$s2, $d] = z_dobanda('H', ['usdc' => 10000.0, 'q' => 0.0, 'exc' => []], 1000);
verifica('H: nicio dobândă', $d === 0.0 && $s2['usdc'] === 10000.0, true);

printf("\n%d probe: %d trecute, %d picate\n", $treceri + $caderi, $treceri, $caderi);
exit($caderi === 0 ? 0 : 1);
