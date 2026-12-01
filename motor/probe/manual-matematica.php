<?php
/**
 * Proba băncii manuale: calculele din public/api/_manual-calcul.php, față de
 * cifre socotite de mână. Rulează local:
 *
 *     php motor/probe/manual-matematica.php
 */

declare(strict_types=1);
require __DIR__ . '/../../public/api/_manual-calcul.php';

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

printf("\n%d verificări, %d căderi\n", $n, $caderi);
exit($caderi ? 1 : 0);
