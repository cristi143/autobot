<?php
/**
 * Proba băncii manuale: calculele din public/api/_manual-calcul.php, față de
 * cifre socotite de mână. Rulează local:
 *
 *     php motor/probe/manual-matematica.php
 */

declare(strict_types=1);
require __DIR__ . '/../manual-calcul.php';

$caderi = 0; $n = 0;
function eq(string $ce, $a, $b, float $tol = 1e-9): void {
    global $caderi, $n; $n++;
    $ok = (is_float($a) || is_int($a)) && (is_float($b) || is_int($b)) ? abs($a - $b) <= $tol : $a === $b;
    if (!$ok) { $caderi++; }
    printf("  %-3s %-62s %s\n", $ok ? 'ok' : 'NU', $ce, $ok ? '' : var_export($a, true) . ' ≠ ' . var_export($b, true));
}

$f = 0.00075; $bid = 99.0; $ask = 100.0;

echo "Cumpărare\n";
$o = m_ordin('buy', 'procent', 100, 1000, 0, $bid, $ask, $f);
eq('100%: cantitate = 1000 / (100 × 1,00075)', $o['cantitate'], 1000 / 100.075);
eq('100%: USDC rămas exact 0', $o['usdc'], 0.0);
eq('100%: valoare + comision = 1000', $o['valoare'] + $o['comision'], 1000.0, 1e-9);
eq('100%: comision = valoare × 0,075%', $o['comision'], $o['valoare'] * $f, 1e-9);
eq('100%: prețul e ask-ul', $o['pret'], 100.0);
$o = m_ordin('buy', 'procent', 25, 1000, 0, $bid, $ask, $f);
eq('25%: cheltuiește 250, rămân 750', $o['usdc'], 750.0);
eq('25%: cerere scrisă „25%"', $o['cerere'], '25%');
$o = m_ordin('buy', 'suma', 150, 1000, 2, $bid, $ask, $f);
eq('150 USDC: rămân 850', $o['usdc'], 850.0);
eq('150 USDC: ZEC = 2 + 150/100,075', $o['zec'], 2 + 150 / 100.075);
eq('150 USDC: cerere „150,00 USDC"', $o['cerere'], '150,00 USDC');
$o = m_ordin('buy', 'suma', 1000.005, 1000, 0, $bid, $ask, $f);
eq('suma peste sold cu sub 1 ban: se rotunjește la tot', $o['usdc'], 0.0);
eq('suma peste sold cu mult: refuzată', m_ordin('buy', 'suma', 1001, 1000, 0, $bid, $ask, $f)['ok'], false);
eq('sub 1 USDC: refuzată', m_ordin('buy', 'suma', 0.5, 1000, 0, $bid, $ask, $f)['ok'], false);
eq('fără USDC: refuzată', m_ordin('buy', 'procent', 100, 0.2, 3, $bid, $ask, $f)['ok'], false);
eq('procent peste 100: refuzat', m_ordin('buy', 'procent', 150, 1000, 0, $bid, $ask, $f)['ok'], false);
eq('zero: refuzat', m_ordin('buy', 'suma', 0, 1000, 0, $bid, $ask, $f)['ok'], false);
eq('NaN: refuzat', m_ordin('buy', 'suma', NAN, 1000, 0, $bid, $ask, $f)['ok'], false);
eq('preț invalid (ask < bid): refuzat', m_ordin('buy', 'suma', 10, 1000, 0, 101, 100, $f)['ok'], false);
eq('parte necunoscută: refuzată', m_ordin('hold', 'suma', 10, 1000, 0, $bid, $ask, $f)['ok'], false);

echo "Vânzare\n";
$o = m_ordin('sell', 'procent', 100, 0, 10, $bid, $ask, $f);
eq('100%: tot ZEC-ul, rămâne exact 0', $o['zec'], 0.0);
eq('100%: USDC = 10 × 99 × (1 − 0,075%)', $o['usdc'], 990 * (1 - $f), 1e-9);
eq('100%: prețul e bid-ul', $o['pret'], 99.0);
$o = m_ordin('sell', 'procent', 50, 100, 10, $bid, $ask, $f);
eq('50%: rămân 5 ZEC', $o['zec'], 5.0);
eq('50%: USDC = 100 + 495 − 0,37125', $o['usdc'], 100 + 495 - 495 * $f, 1e-9);
$o = m_ordin('sell', 'suma', 198, 0, 10, $bid, $ask, $f);
eq('198 USDC: vinde 2 ZEC', $o['cantitate'], 2.0, 1e-12);
eq('198 USDC: rămân 8 ZEC', $o['zec'], 8.0, 1e-12);
$o = m_ordin('sell', 'suma', 990.005, 0, 10, $bid, $ask, $f);
eq('suma = toată poziția + sub 1 ban: vinde tot', $o['zec'], 0.0);
eq('suma peste poziție cu mult: refuzată', m_ordin('sell', 'suma', 1000, 0, 10, $bid, $ask, $f)['ok'], false);
eq('fără ZEC: refuzată', m_ordin('sell', 'procent', 100, 1000, 0, $bid, $ask, $f)['ok'], false);
$o = m_ordin('sell', 'procent', 100, 0, 0.005, $bid, $ask, $f);
eq('praf (0,49 USDC) se poate vinde dacă e tot', $o['ok'], true);
eq('praf parțial: refuzat', m_ordin('sell', 'procent', 50, 0, 0.005, $bid, $ask, $f)['ok'], false);

echo "Poziția (cost mediu)\n";
$tr = [
    ['parte' => 'buy',  'cantitate' => 1.0, 'valoare' => 100.0, 'comision' => 0.1],
    ['parte' => 'buy',  'cantitate' => 1.0, 'valoare' => 120.0, 'comision' => 0.1],
    ['parte' => 'sell', 'cantitate' => 1.0, 'valoare' => 130.0, 'comision' => 0.1],
];
$p = m_pozitie($tr);
eq('cost rămas = jumătate din 220,2', $p['cost'], 110.1, 1e-9);
eq('preț mediu = 110,1', $p['pret_mediu'], 110.1, 1e-9);
eq('rezultat vânzare = 129,9 − 110,1 = 19,8', $p['rezultate'][2], 19.8, 1e-9);
$tr[] = ['parte' => 'sell', 'cantitate' => 1.0, 'valoare' => 100.0, 'comision' => 0.1];
$p = m_pozitie($tr);
eq('după ieșirea completă: cost 0', $p['cost'], 0.0);
eq('după ieșirea completă: fără preț mediu', $p['pret_mediu'], null);
eq('realizat total = 19,8 + (99,9 − 110,1) = 9,6', $p['realizat'], 9.6, 1e-9);

echo "Drum complet: 1000 → 100% buy → 100% sell la același preț\n";
$o1 = m_ordin('buy', 'procent', 100, 1000, 0, 100, 100, $f);
$o2 = m_ordin('sell', 'procent', 100, $o1['usdc'], $o1['zec'], 100, 100, $f);
eq('pierderea = doar cele două comisioane', $o2['usdc'], 1000 / (1 + $f) * (1 - $f), 1e-9);


echo "Ordine automate (un minut)\n";
$poz = ['usdc' => 0.0, 'zec' => 10.0, 'tp' => 110.0, 'sl' => 90.0, 'ordin' => null];
$r = m_pasMinut($poz, ['t' => 1, 'o' => 100, 'h' => 105, 'l' => 95], $f);
eq('nimic atins: fără evenimente', count($r['evenimente']), 0);
$r = m_pasMinut($poz, ['t' => 1, 'o' => 100, 'h' => 111, 'l' => 95], $f);
eq('TP atins: vinde tot la 110', $r['evenimente'][0]['ordin']['pret'], 110.0);
eq('TP: USDC = 1100 × (1 − f)', $r['stare']['usdc'], 1100 * (1 - $f), 1e-9);
eq('TP: TP și SL șterse', [$r['stare']['tp'], $r['stare']['sl']], [null, null]);
$r = m_pasMinut($poz, ['t' => 1, 'o' => 112, 'h' => 115, 'l' => 111], $f);
eq('TP cu deschidere peste: la deschidere (112)', $r['evenimente'][0]['ordin']['pret'], 112.0);
$r = m_pasMinut($poz, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 89], $f);
eq('SL atins: la 90', $r['evenimente'][0]['ordin']['pret'], 90.0);
eq('SL: felul e sl', $r['evenimente'][0]['fel'], 'sl');
$r = m_pasMinut($poz, ['t' => 1, 'o' => 85, 'h' => 86, 'l' => 80], $f);
eq('SL cu deschidere sub: la deschidere (85), mai rău', $r['evenimente'][0]['ordin']['pret'], 85.0);
$r = m_pasMinut($poz, ['t' => 1, 'o' => 100, 'h' => 120, 'l' => 80], $f);
eq('TP și SL în același minut: câștigă SL', $r['evenimente'][0]['fel'], 'sl');
$r = m_pasMinut(['usdc' => 0.0, 'zec' => 0.0, 'tp' => 110.0, 'sl' => 90.0, 'ordin' => null],
                ['t' => 1, 'o' => 100, 'h' => 120, 'l' => 80], $f);
eq('fără ZEC, TP/SL nu fac nimic', count($r['evenimente']), 0);

$lim = ['usdc' => 1000.0, 'zec' => 0.0, 'tp' => null, 'sl' => null,
        'ordin' => ['tip' => 'limita', 'pret' => 95.0, 'mod' => 'procent', 'valoare' => 50, 'tp' => 105.0, 'sl' => 90.0]];
$r = m_pasMinut($lim, ['t' => 1, 'o' => 100, 'h' => 101, 'l' => 96], $f);
eq('limită neatinsă: ordinul rămâne', $r['stare']['ordin'] !== null, true);
$r = m_pasMinut($lim, ['t' => 1, 'o' => 100, 'h' => 101, 'l' => 94], $f);
eq('limită atinsă: cumpără la 95', $r['evenimente'][0]['ordin']['pret'], 95.0);
eq('limită 50%: rămân 500 USDC', $r['stare']['usdc'], 500.0, 1e-9);
eq('limită: TP/SL atașate devin ale poziției', [$r['stare']['tp'], $r['stare']['sl']], [105.0, 90.0]);
eq('limită: ordinul dispare', $r['stare']['ordin'], null);
$r = m_pasMinut($lim, ['t' => 1, 'o' => 93, 'h' => 94, 'l' => 92], $f);
eq('limită cu deschidere sub: la deschidere (93), mai bine', $r['evenimente'][0]['ordin']['pret'], 93.0);
$st = $lim; $st['ordin']['tip'] = 'stop'; $st['ordin']['pret'] = 105.0;
$r = m_pasMinut($st, ['t' => 1, 'o' => 100, 'h' => 106, 'l' => 99], $f);
eq('stop atins: cumpără la 105', $r['evenimente'][0]['ordin']['pret'], 105.0);
$r = m_pasMinut($st, ['t' => 1, 'o' => 107, 'h' => 108, 'l' => 106], $f);
eq('stop cu deschidere peste: la deschidere (107), mai rău', $r['evenimente'][0]['ordin']['pret'], 107.0);
$gol = $lim; $gol['usdc'] = 0.5;
$r = m_pasMinut($gol, ['t' => 1, 'o' => 100, 'h' => 101, 'l' => 90], $f);
eq('fără USDC la declanșare: ordin anulat', $r['evenimente'][0]['fel'], 'anulat');
eq('anulat: ordinul dispare', $r['stare']['ordin'], null);
$amb = $poz; $amb['usdc'] = 500.0; $amb['ordin'] = $lim['ordin'];
$r = m_pasMinut($amb, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 89], $f);
eq('SL și cumpărare în același minut: doar SL', count($r['evenimente']), 1);
eq('cumpărarea rămâne pentru minutul următor', $r['stare']['ordin'] !== null, true);

echo "Trailing\n";
$tp0 = ['usdc' => 0.0, 'zec' => 10.0, 'tp' => null, 'sl' => null, 'ordin' => null,
        'trail' => ['pct' => 5.0, 'activare' => null, 'varf' => 100.0]];
eq('pragul: 100 × 0,95 = 95', m_trailStop($tp0['trail']), 95.0, 1e-9);
$r = m_pasMinut($tp0, ['t' => 1, 'o' => 100, 'h' => 104, 'l' => 96], $f);
eq('peste prag: nu vinde', count($r['evenimente']), 0);
eq('vârful urcă la high (104)', $r['stare']['trail']['varf'], 104.0);
$r = m_pasMinut($r['stare'], ['t' => 2, 'o' => 103, 'h' => 103, 'l' => 98.5], $f);
eq('sub 104 × 0,95 = 98,8: vinde', $r['evenimente'][0]['fel'] ?? null, 'trailing');
eq('vinde la prag (98,8)', $r['evenimente'][0]['ordin']['pret'], 98.8, 1e-9);
eq('trailing: tot ZEC-ul vândut, trailing șters', [$r['stare']['zec'], $r['stare']['trail']], [0.0, null]);
$r = m_pasMinut($tp0, ['t' => 1, 'o' => 100, 'h' => 120, 'l' => 95.5], $f);
eq('high nou și low în același minut: judecat pe vârful vechi, nu vinde', count($r['evenimente']), 0);
eq('… iar vârful devine 120', $r['stare']['trail']['varf'], 120.0);
$r = m_pasMinut($tp0, ['t' => 1, 'o' => 90, 'h' => 91, 'l' => 89], $f);
eq('deschidere sub prag: vinde la deschidere (90), mai rău', $r['evenimente'][0]['ordin']['pret'], 90.0);
$cuSl = $tp0; $cuSl['sl'] = 97.0;
$r = m_pasMinut($cuSl, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 94], $f);
eq('SL 97 peste trailing 95: vinde SL-ul', [$r['evenimente'][0]['fel'], $r['evenimente'][0]['ordin']['pret']], ['sl', 97.0]);
$cuSl['sl'] = 90.0;
$r = m_pasMinut($cuSl, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 94], $f);
eq('trailing 95 peste SL 90: vinde trailing-ul la 95', [$r['evenimente'][0]['fel'], $r['evenimente'][0]['ordin']['pret']], ['trailing', 95.0]);
$cuTp = $tp0; $cuTp['tp'] = 110.0;
$r = m_pasMinut($cuTp, ['t' => 1, 'o' => 100, 'h' => 111, 'l' => 94], $f);
eq('trailing și TP în același minut: câștigă trailing-ul', $r['evenimente'][0]['fel'], 'trailing');
$act = $tp0; $act['trail'] = ['pct' => 3.0, 'activare' => 110.0, 'varf' => null];
eq('neactivat: fără prag', m_trailStop($act['trail']), null);
$r = m_pasMinut($act, ['t' => 1, 'o' => 100, 'h' => 108, 'l' => 50], $f);
eq('neactivat: nu vinde orice-ar fi', count($r['evenimente']), 0);
eq('sub activare: vârful rămâne gol', $r['stare']['trail']['varf'], null);
$r = m_pasMinut($act, ['t' => 1, 'o' => 108, 'h' => 112, 'l' => 105], $f);
eq('activare atinsă: vârful = 112, fără vânzare în minutul ăsta', [$r['stare']['trail']['varf'], count($r['evenimente'])], [112.0, 0]);
$r = m_pasMinut($r['stare'], ['t' => 2, 'o' => 110, 'h' => 110, 'l' => 108], $f);
eq('apoi 112 × 0,97 = 108,64: vinde', [$r['evenimente'][0]['fel'] ?? null, $r['evenimente'][0]['ordin']['pret'] ?? null], ['trailing', 108.64]);
$lt = ['usdc' => 1000.0, 'zec' => 0.0, 'tp' => null, 'sl' => null, 'trail' => null,
       'ordin' => ['tip' => 'limita', 'pret' => 95.0, 'mod' => 'procent', 'valoare' => 100, 'tp' => null, 'sl' => 90.0,
                   'trail_pct' => 4.0, 'trail_activare' => null]];
$r = m_pasMinut($lt, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 94], $f);
eq('cumpărare cu trailing atașat: pornește de la prețul cumpărării', $r['stare']['trail'], ['pct' => 4.0, 'activare' => null, 'varf' => 95.0]);
$lt['ordin']['trail_activare'] = 100.0;
$r = m_pasMinut($lt, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 94], $f);
eq('… cu activare peste cumpărare: așteaptă', $r['stare']['trail']['varf'], null);
eq('m_trailPornit: activare sub preț = pornit', m_trailPornit(2.0, 90.0, 100.0)['varf'], 100.0);
eq('verificare: 0% refuzat', m_verificaTrail(0.0, null) !== null, true);
eq('verificare: 60% refuzat', m_verificaTrail(60.0, null) !== null, true);
eq('verificare: activare fără distanță refuzată', m_verificaTrail(null, 100.0) !== null, true);
eq('verificare: 3% cu activare 110 e bun', m_verificaTrail(3.0, 110.0), null);
$fara = $tp0; $fara['zec'] = 0.0;
$r = m_pasMinut($fara, ['t' => 1, 'o' => 100, 'h' => 100, 'l' => 50], $f);
eq('fără ZEC, trailing-ul nu face nimic', count($r['evenimente']), 0);

echo "Trailing auto-update\n";
$c = [['h' => 100.0, 'l' => 100.0, 'c' => 100.0]];
for ($i = 0; $i < 24; $i++) $c[] = ['h' => 102.0, 'l' => 98.0, 'c' => 100.0];
eq('mișcare: 24 de ore cu 4 de sus până jos la 100 = 4%', m_miscarePeOra($c), 4.0);
eq('mișcare: sub 25 de lumânări = null', m_miscarePeOra(array_slice($c, 1)), null);
$g = $c; $g[24] = ['h' => 91.0, 'l' => 90.0, 'c' => 90.0];    // ultima: gol de 10 sub închiderea de 100
eq('mișcare: golul de la închiderea dinainte intră (true range)', m_miscarePeOra($g), (23 * 4 + 10) / 24 / 90 * 100);
eq('sugerat: 4% × 2,5 = 10%', m_trailSugerat(4.0), 10.0);
eq('sugerat: 5,53% × 2,5 = 13,8 → 14%', m_trailSugerat(5.53), 14.0);
eq('sugerat: 5,7% × 2,5 = 14,25 → 14,5%', m_trailSugerat(5.7), 14.5);
eq('sugerat: jumătatea urcă (5,5 × 2,5 = 13,75 → 14)', m_trailSugerat(5.5), 14.0);
eq('sugerat: minim 0,5%', m_trailSugerat(0.01), 0.5);
eq('sugerat: maxim 50%', m_trailSugerat(40.0), 50.0);
$t = ['pct' => 15.0, 'activare' => null, 'varf' => 840.0];
eq('auto: mai larg, vârful rămâne', m_trailAuto($t, 16.0, 800.0), ['pct' => 16.0, 'activare' => null, 'varf' => 840.0]);
eq('auto: mai strâns, prag 756 sub prețul 800: se schimbă', m_trailAuto($t, 10.0, 800.0)['pct'], 10.0);
eq('auto: mai strâns, prag 756 peste prețul 750: rămâne 15%', m_trailAuto($t, 10.0, 750.0), $t);
eq('auto: prag exact la preț: rămâne', m_trailAuto($t, 10.0, 756.0)['pct'], 15.0);
eq('auto: aceeași valoare: neschimbat', m_trailAuto($t, 15.0, 800.0), $t);
$a = ['pct' => 15.0, 'activare' => 1000.0, 'varf' => null];
eq('auto: trailing care așteaptă activarea se schimbă oricum', m_trailAuto($a, 5.0, 800.0)['pct'], 5.0);

echo "Verificări TP/SL\n";
eq('TP sub preț: refuzat', m_verificaTpSl(99.0, null, 100.0) !== null, true);
eq('SL peste preț: refuzat', m_verificaTpSl(null, 101.0, 100.0) !== null, true);
eq('TP 110 / SL 90 la 100: bune', m_verificaTpSl(110.0, 90.0, 100.0), null);
eq('fără TP/SL: bune', m_verificaTpSl(null, null, 100.0), null);
eq('atașate: TP sub cumpărare refuzat', m_verificaAtasate(90.0, null, 95.0) !== null, true);
eq('atașate: SL peste cumpărare refuzat', m_verificaAtasate(null, 96.0, 95.0) !== null, true);
eq('tip: sub ask = limită', m_tipCumparare(90.0, 100.0), 'limita');
eq('tip: peste ask = stop', m_tipCumparare(110.0, 100.0), 'stop');

echo "\nIntrarea automată\n";
// 15.07.2026 (vară): armarea 08:00 NY = 12:00 UTC
$zi = gmmktime(0, 0, 0, 7, 15, 2026) * 1000;
$t0 = x_momentArmare($zi, M_AUTO_ARMARE);
eq('armarea la ora New York-ului (vara: +4 h)', $t0, $zi + M_AUTO_ARMARE * 60000 + 4 * 3600000);
$atr = fn(int $t) => 10.0;
$a0 = ['activ' => true, 'procent' => 50.0, 'tp_pct' => 3.0, 'sl_pct' => 2.0, 'trail_pct' => null, 'de_la' => 0, 'armat' => null];
$s0 = ['usdc' => 1000.0, 'zec' => 0.0, 'tp' => null, 'sl' => null, 'trail' => null, 'ordin' => null];
$lum = fn(int $t, float $o, float $h, float $l) => ['t' => $t, 'o' => $o, 'h' => $h, 'l' => $l, 'c' => $o];
$k = (int)round(M_AUTO_FEREASTRA * X_ASTEPT / 100);
[$a, $s, $ev] = m_autoMinut($a0, $s0, $lum($t0, 200.0, 201.0, 199.0), $t0 - 60000, $f, $atr);
eq('armată la deschiderea minutului: p0 = 200', $a['armat']['p0'], 200.0);
eq('prag sus = p0 + 0,3 × ATR', $a['armat']['sus'], 203.0);
eq('prag jos = p0 − 0,3 × ATR', $a['armat']['jos'], 197.0);
eq('nimic cumpărat la armare', $s['zec'], 0.0);
eq('eveniment: armat', $ev[0]['fel'], 'auto_armat');
[$a2, $s2, $ev2] = m_autoMinut($a, $s, $lum($t0 + 5 * 60000, 202.0, 205.0, 201.0), $t0, $f, $atr);
eq('pragul atins înainte de așteptare: nimic', $a2['armat'] !== null && !$ev2 && $s2['zec'] === 0.0, true);
$tk = $t0 + $k * 60000;
[$a3, $s3, $ev3] = m_autoMinut($a, $s, $lum($tk, 202.0, 204.0, 201.5), $tk - 60000, $f, $atr);
eq('după așteptare, high ≥ prag: cumpără la prag', $ev3[0]['pret'] ?? null, 203.0);
eq('cumpără 50% din USDC', $s3['usdc'], 500.0, 1e-9);
eq('cantitate = 500 / (203 × 1,00075)', $s3['zec'], 500 / (203 * (1 + $f)), 1e-12);
eq('TP = intrare × 1,03', $s3['tp'], 203 * 1.03, 1e-9);
eq('SL = intrare × 0,98', $s3['sl'], 203 * 0.98, 1e-9);
eq('dezarmată după intrare', $a3['armat'], null);
[$a4, $s4, $ev4] = m_autoMinut($a, $s, $lum($tk, 204.0, 205.0, 203.5), $tk - 60000, $f, $atr);
eq('deschide peste prag: cumpără la deschidere', $ev4[0]['pret'] ?? null, 204.0);
[$a5, $s5, $ev5] = m_autoMinut($a, $s, $lum($tk, 200.0, 204.0, 196.0), $tk - 60000, $f, $atr);
eq('ambele praguri în același minut: renunță', [$ev5[0]['rezultat'] ?? null, $s5['zec']], ['renunt', 0.0]);
[$a6, $s6, $ev6] = m_autoMinut($a, $s, $lum($t0 + M_AUTO_FEREASTRA * 60000, 202.0, 210.0, 201.0), $tk, $f, $atr);
eq('fereastra s-a încheiat: nimic', [$ev6[0]['rezultat'] ?? null, $a6['armat']], ['nimic', null]);
$sZ = $s; $sZ['zec'] = 0.1;   // 20 USDC în ZEC
[$a7, $s7, $ev7] = m_autoMinut($a, $sZ, $lum($tk, 202.0, 204.0, 201.5), $tk - 60000, $f, $atr);
eq('banca are deja ZEC: sare ziua', [$ev7[0]['rezultat'] ?? null, $s7['usdc'], $a7['armat']], ['sarit', 1000.0, null]);
$sP = $s; $sP['zec'] = 0.001;   // praf: 0,2 USDC
[, $s8, $ev8] = m_autoMinut($a, $sP, $lum($tk, 202.0, 204.0, 201.5), $tk - 60000, $f, $atr);
eq('praful de ZEC nu oprește intrarea', $ev8[0]['fel'] ?? null, 'auto');
$aT = $a; $aT['tp_pct'] = null; $aT['sl_pct'] = null; $aT['trail_pct'] = 5.0;
[, $s9] = m_autoMinut($aT, $s, $lum($tk, 202.0, 204.0, 201.5), $tk - 60000, $f, $atr);
eq('trailing 5%: pornit la intrare, prag 203 × 0,95', m_trailStop($s9['trail']), 203 * 0.95, 1e-9);
eq('fără TP/SL cerute: fără TP/SL', [$s9['tp'], $s9['sl']], [null, null]);
[$aX, , $evX] = m_autoMinut(array_merge($a0, ['de_la' => $t0 + 1]), $s0, $lum($t0, 200.0, 201.0, 199.0), $t0 - 60000, $f, $atr);
eq('armarea de dinainte de pornire e sărită', [$aX['armat'], $evX], [null, []]);
[$aY, , $evY] = m_autoMinut(array_merge($a0, ['activ' => false]), $s0, $lum($t0, 200.0, 201.0, 199.0), $t0 - 60000, $f, $atr);
eq('oprită: nu armează', [$aY['armat'], $evY], [null, []]);
[$aZ, , $evZ] = m_autoMinut($a0, $s0, $lum($t0, 200.0, 201.0, 199.0), $t0 - 60000, $f, fn(int $t) => null);
eq('fără ATR: armarea sărită, notată', [$aZ['armat'], $evZ[0]['rezultat'] ?? null], [null, 'fara_atr']);
[$aW] = m_autoMinut($a0, $s0, $lum($t0 + 6 * 60000, 200.0, 201.0, 199.0), $t0 - 60000, $f, $atr);
eq('primul minut după armare la peste 5 min: nu armează', $aW['armat'], null);
$aI = array_merge($a, ['ore' => 34.0, 'stag_h' => 11.0, 'stag_x' => 0.5, 'tp_pct' => null, 'sl_pct' => null]);
[$aI2, $sI2, $evI] = m_autoMinut($aI, $s, $lum($tk, 202.0, 204.0, 201.5), $tk - 60000, $f, $atr);
eq('poziția automată: scadența la 34 h de la minutul intrării', $aI2['poz']['scad_timp'], $tk + 34 * 3600000);
eq('«nu merge» la 11 h, nivel = intrare + 0,5 ATR', [$aI2['poz']['scad_stag'], $aI2['poz']['nivel_stag']], [$tk + 11 * 3600000, 208.0]);
[$aJ, $sJ, $evJ] = m_autoIesire($aI2, $sI2, $lum($tk + 11 * 3600000 - 60000, 201.0, 201.0, 201.0), $f);
eq('înainte de 11 h: nimic', [$evJ, $aJ['poz'] !== null], [[], true]);
[$aJ, $sJ, $evJ] = m_autoIesire($aI2, $sI2, $lum($tk + 11 * 3600000, 207.0, 210.0, 206.0), $f);
eq('la 11 h sub nivel: vinde tot la deschidere', [$evJ[0]['ordin']['pret'] ?? null, $sJ['zec'], $aJ['poz']], [207.0, 0.0, null]);
eq('... și motivul', $evJ[0]['motiv'] ?? null, 'nu merge la 11 h');
[$aK, $sK, $evK] = m_autoIesire($aI2, $sI2, $lum($tk + 11 * 3600000, 209.0, 210.0, 206.0), $f);
eq('la 11 h peste nivel: rămâne, verificarea nu se mai face', [$evK, $aK['poz']['scad_stag']], [[], null]);
[$aL, $sL, $evL] = m_autoIesire($aK, $sK, $lum($tk + 34 * 3600000, 215.0, 216.0, 214.0), $f);
eq('la 34 h: vinde la deschidere', [$evL[0]['ordin']['pret'] ?? null, $evL[0]['motiv'] ?? null, $sL['zec']], [215.0, 'a expirat timpul (34 h)', 0.0]);
eq('vânzarea: USDC = 500 + q × 215 × (1 − f)', $sL['usdc'], 500 + $sI2['zec'] * 215 * (1 - $f), 1e-9);
$sM = $sK; $sM['zec'] = 0.0;
[$aM, , $evM] = m_autoIesire($aK, $sM, $lum($tk + 34 * 3600000, 215.0, 216.0, 214.0), $f);
eq('ZEC vândut între timp (TP/SL/de mână): poziția automată s-a încheiat', [$evM, $aM['poz']], [[], null]);
eq('verificare: «nu merge» după limită refuzat', m_verificaAuto(50, null, null, null, 10, 11, 0.5) !== null, true);
eq('verificare: 34 h + nu merge 11 h / 0,5', m_verificaAuto(100, null, null, null, 34, 11, 0.5), null);
eq('verificare: procent 0 refuzat', m_verificaAuto(0, null, null, null) !== null, true);
eq('verificare: SL 100% refuzat', m_verificaAuto(50, null, 100, null) !== null, true);
eq('verificare: setări bune', m_verificaAuto(50, 3, 2, 2.5), null);

printf("\n%d verificări, %d căderi\n", $n, $caderi);
exit($caderi ? 1 : 0);
