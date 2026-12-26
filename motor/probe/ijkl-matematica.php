<?php
/**
 * Proba de matematică a regulilor băncilor I, J, K, L (motor/ijkl-reguli.php), pe cazuri făcute de mână.
 *
 *     php motor/probe/ijkl-matematica.php
 */

declare(strict_types=1);
require __DIR__ . '/../ijkl-reguli.php';

$ok = 0; $rau = 0;
function e(string $nume, bool $c): void {
    global $ok, $rau;
    if ($c) { $ok++; } else { $rau++; echo "PICĂ: $nume\n"; }
}
function apr(float $a, float $b, float $tol = 1e-9): bool { return abs($a - $b) <= $tol * max(1.0, abs($b)); }
function ms(string $s): int { return strtotime($s . ' UTC') * 1000; }

/* ---- feliile ---- */
$f = x_felii();
e('28 de felii', count($f) === 28);
e('I–L au aceleași 28 de felii', x_felii('L') === $f && x_felii('I') === $f);
e('M: o singură felie, 08:00 / 140', x_felii('M') === [['armare' => 480, 'fereastra' => 140]]);
e('prima felie 08:00 / 120', $f[0]['armare'] === 480 && $f[0]['fereastra'] === 120);
e('ultima felie 10:00 / 180', $f[27]['armare'] === 600 && $f[27]['fereastra'] === 180);
e('hhmm', x_hhmm(500) === '08:20');

/* ---- ora de vară în SUA ---- */
e('2026-03-07 iarnă', !x_oraVara(2026, 3, 7));
e('2026-03-08 vară (a doua duminică din martie)', x_oraVara(2026, 3, 8));
e('2026-10-31 vară', x_oraVara(2026, 10, 31));
e('2026-11-01 iarnă (prima duminică din noiembrie)', !x_oraVara(2026, 11, 1));
e('2027-03-14 vară', x_oraVara(2027, 3, 14) && !x_oraVara(2027, 3, 13));
e('08:00 NY iarna = 13:00 UTC', x_momentArmare(ms('2026-12-28'), 480) === ms('2026-12-28 13:00'));
e('08:00 NY vara = 12:00 UTC', x_momentArmare(ms('2026-07-01'), 480) === ms('2026-07-01 12:00'));
e('10:00 NY iarna = 15:00 UTC', x_momentArmare(ms('2026-12-28'), 600) === ms('2026-12-28 15:00'));

/* ---- armarea într-un minut ---- */
$t0 = ms('2026-12-28 13:00');
e('armare în minutul exact', x_armariInMinut($t0, $t0 - X_MIN_MS) === [480 => $t0]);
e('armare prinsă 3 minute mai târziu (gol în lumânări)', x_armariInMinut($t0 + 3 * X_MIN_MS, $t0 - X_MIN_MS) === [480 => $t0]);
e('armare sărită după 6 minute fără date', x_armariInMinut($t0 + 6 * X_MIN_MS, $t0 - X_MIN_MS) === []);
e('armarea nu se repetă', x_armariInMinut($t0 + X_MIN_MS, $t0) === []);
e('08:20 prinsă la minutul ei', x_armariInMinut($t0 + 20 * X_MIN_MS, $t0 + 19 * X_MIN_MS) === [500 => $t0 + 20 * X_MIN_MS]);

/* ---- ATR ---- */
$zile = [];
for ($i = 0; $i < 20; $i++) { $zile[] = ['t' => ms('2026-12-01') + $i * X_ZI_MS, 'h' => 110.0, 'l' => 100.0, 'c' => 105.0]; }
$s = x_atrZilnic($zile);
e('ATR nul înainte de 15 zile', $s['atr'][13] === null);
e('ATR = 10 la a 15-a zi', apr($s['atr'][14], 10.0));
e('ATR la armare = ziua încheiată dinainte', apr(x_atrLa($s, ms('2026-12-16 13:00')), 10.0));
e('ATR lipsă când ziua de dinainte n-are încă 15', x_atrLa($s, ms('2026-12-15 13:00')) === null);
e('ATR lipsă după gaură de peste 3 zile', x_atrLa($s, ms('2026-12-25 13:00')) === null);
$z2 = $zile; $z2[15]['h'] = 125.0;                     // TR 25 în ziua 16
$s2 = x_atrZilnic($z2);
e('ATR Wilder: (10·14 + 25)/15', apr($s2['atr'][15], (10 * 14 + 25) / 15));

/* ---- pragurile ---- */
$fl = x_felieNoua(1000.0, $t0);
$fl = x_armeaza($fl, $t0, 200.0, 10.0, 120);
$a = $fl['armat'];
e('prag sus = p0 + 0,3 ATR', apr($a['sus'], 203.0));
e('prag jos = p0 − 0,3 ATR', apr($a['jos'], 197.0));
e('așteptarea = 40% din 120 = 48 min', $a['tk'] === $t0 + 48 * X_MIN_MS && $a['tw'] === $t0 + 120 * X_MIN_MS);
e('așteptarea la 140 = 56 min', x_armeaza($fl, $t0, 200.0, 10.0, 140)['armat']['tk'] === $t0 + 56 * X_MIN_MS);
$m = fn(int $k, float $o, float $h, float $l) => ['t' => $t0 + $k * X_MIN_MS, 'o' => $o, 'h' => $h, 'l' => $l, 'c' => $o];
e('înainte de așteptare: nimic', x_judecaLumanare($a, $m(47, 205, 206, 204)) === null);
e('deschidere peste prag: intrare la deschidere', x_judecaLumanare($a, $m(48, 205, 206, 204)) === ['fel' => 'intrare', 'pret' => 205.0]);
e('atins în minut: intrare la prag', x_judecaLumanare($a, $m(50, 201, 204, 200)) === ['fel' => 'intrare', 'pret' => 203.0]);
e('ambele praguri în minut: renunțare', x_judecaLumanare($a, $m(50, 200, 204, 196))['fel'] === 'renunt');
e('fereastra încheiată', x_judecaLumanare($a, $m(120, 205, 206, 204))['fel'] === 'nimic');
e('atinge prag: da', x_atingeUnPrag($a, $m(50, 201, 204, 200)));
e('atinge prag: nu în așteptare', !x_atingeUnPrag($a, $m(10, 201, 204, 200)));
e('atinge prag: nu fără atingere', !x_atingeUnPrag($a, $m(50, 201, 202, 198)));

/* ---- tick-urile ---- */
$tk = fn(array $l) => array_map(fn($x) => ['t' => $t0 + $x[0], 'p' => $x[1], 'm' => $x[2] ?? null], $l);
e('tick: renunțare înaintea pragului de sus', x_judecaTicks($a, $tk([[1, 201], [2, 196.9], [3, 204]]))['fel'] === 'renunt');
$r = x_judecaTicks($a, $tk([[1, 201], [2, 203.1, true], [3, 203.0, true], [4, 203.4, false]]));
e('tick: declanșat la 203,1, umplut la primul cumpărat la piață (203,4)', $r['fel'] === 'intrare' && apr($r['pret'], 203.4) && $r['t'] === $t0 + 4 && apr($r['declansare'], 203.1));
$r = x_judecaTicks($a, $tk([[1, 203.2, false]]));
e('tick: declanșarea e chiar un cumpărat la piață', apr($r['pret'], 203.2));
$r = x_judecaTicks($a, $tk([[1, 203.2, true], [2, 203.1, true]]));
e('tick: niciun cumpărat la piață după declanșare: prețul declanșării', apr($r['pret'], 203.2));
e('tick: fără niciun prag', x_judecaTicks($a, $tk([[1, 202.9], [2, 197.1]])) === null);
$r = x_judecaTicks($a, $tk([[1, 203.5]]));
e('tick fără m (fișierele locale): prețul declanșării', apr($r['pret'], 203.5));

/* ---- intrarea, dobânda, ieșirile ---- */
e('dobânda pe un an = 3,5%', apr(x_crestere(0, (int)X_AN_MS), 1.035));
e('dobânda pe zero timp', x_crestere(5, 5) === 1.0);
$fl0 = x_felieNoua(1000.0, $t0 - (int)(X_AN_MS / 2));
$fl0 = x_armeaza($fl0, $t0, 200.0, 10.0, 120);
$tm = $t0 + 50 * X_MIN_MS;
[$fi, $tr] = x_intra($fl0, 'I', $tm, $tm + 7000, 203.0);
$u = 1000 * 1.035 ** (($tm - ($t0 - (int)(X_AN_MS / 2))) / X_AN_MS);
e('intrare: dobânda încasată până la minutul intrării', apr($tr['dobanda'], $u - 1000));
e('intrare: cantitatea după comision', apr($fi['zec'], $u * (1 - X_COMISION) / 203.0));
e('intrare: comisionul', apr($tr['comision'], $u * X_COMISION));
e('intrare: USDC zero, în poziție', $fi['usdc'] === 0.0 && $fi['stare'] === 'pozitie');
e('I: scadență la 24 h de la minutul intrării', $fi['poz']['scad_timp'] === $tm + 24 * X_ORA_MS);
e('I: verificarea la 11 h', $fi['poz']['scad_stag'] === $tm + 11 * X_ORA_MS);
e('I: nivelul verificării = intrare + 0,5 ATR', apr($fi['poz']['nivel_stag'], 208.0));
[$fj] = x_intra($fl0, 'J', $tm, $tm, 203.0);
[$fk] = x_intra($fl0, 'K', $tm, $tm, 203.0);
[$fL] = x_intra($fl0, 'L', $tm, $tm, 203.0);
e('J: 28 h, cu verificare', $fj['poz']['scad_timp'] === $tm + 28 * X_ORA_MS && $fj['poz']['scad_stag'] !== null);
e('K: 24 h, fără verificare', $fk['poz']['scad_timp'] === $tm + 24 * X_ORA_MS && $fk['poz']['scad_stag'] === null);
e('L: 28 h, fără verificare', $fL['poz']['scad_timp'] === $tm + 28 * X_ORA_MS && $fL['poz']['scad_stag'] === null);
[$fM] = x_intra($fl0, 'M', $tm, $tm, 203.0);
e('M: 30 h, fără verificare', $fM['poz']['scad_timp'] === $tm + 30 * X_ORA_MS && $fM['poz']['scad_stag'] === null);
e('M: nimic la 11 h și la 28 h, timpul la 30 h', x_scadenta($fM, $tm + 11 * X_ORA_MS) === null && x_scadenta($fM, $tm + 30 * X_ORA_MS - 1) === null && x_scadenta($fM, $tm + 30 * X_ORA_MS) === 'timp');
e('scadență: nimic înainte de 11 h', x_scadenta($fi, $tm + 11 * X_ORA_MS - 1) === null);
e('scadență: verificarea la 11 h', x_scadenta($fi, $tm + 11 * X_ORA_MS) === 'verifica');
e('scadență: timpul la 24 h, înaintea verificării', x_scadenta($fi, $tm + 24 * X_ORA_MS) === 'timp');
e('K: nimic la 11 h', x_scadenta($fk, $tm + 11 * X_ORA_MS) === null);
e('nu merge sub nivel', x_nuMerge($fi, 207.99) && !x_nuMerge($fi, 208.0));
$fv = x_treceVerificarea($fi);
e('verificare trecută: nu se mai cere', x_scadenta($fv, $tm + 12 * X_ORA_MS) === null && x_scadenta($fv, $tm + 24 * X_ORA_MS) === 'timp');
$te = $tm + 24 * X_ORA_MS + 3000;
[$fo, $tr2] = x_iese($fi, $te, 210.0, 'timp');
e('ieșire: USDC după comision', apr($fo['usdc'], $fi['zec'] * 210.0 * (1 - X_COMISION)));
e('ieșire: liberă, dobânda curge de la ieșire', $fo['stare'] === 'liber' && $fo['ultim_t'] === $te && $fo['iesire_t'] === $te);
e('ieșire: tranzacția ține minte intrarea', apr($tr2['pret_intrare'], 203.0));
e('nu armează în poziție', !x_poateArma($fi, $te));
e('nu armează la o armare de dinaintea ieșirii', !x_poateArma($fo, $te - 1));
e('armează după ieșire', x_poateArma($fo, $te + 1));
e('valoarea în poziție = ZEC × preț', apr(x_valoare($fi, $te, 210.0), $fi['zec'] * 210.0));
e('valoarea liberă cu dobânda neîncasată', apr(x_valoare($fo, $te + (int)X_AN_MS, 1.0), $fo['usdc'] * 1.035));
e('dus-întors la același preț pierde exact 2 comisioane', apr(x_iese($fi, $te, 203.0, 'timp')[0]['usdc'], $u * (1 - X_COMISION) ** 2));

// bani comuni (banca N)
e('N: 28 de felii, bani comuni 1/7', count(x_felii('N')) === 28 && X_BANCI['N']['comun'] === 7);
$fl = [];
for ($k = 0; $k < 4; $k++) { $fl[$k] = x_felieNoua(100.0, $t0); }
$fl[1] = x_armeaza($fl[1], $t0, 200.0, 10.0, 120);
$tz = $t0 + (int)(X_AN_MS / 4);
$dob = x_comunAduna($fl, 1, $tz);
e('adună: tot USDC-ul în felia care intră, cu dobânda', apr($fl[1]['usdc'], 400 * 1.035 ** 0.25) && $fl[0]['usdc'] === 0.0 && apr($dob, 400 * (1.035 ** 0.25 - 1)));
$suma = x_comunSuma($fl, 1, $tz, 200.0, 7);
e('suma = valoarea / 7', apr($suma, 400 * 1.035 ** 0.25 / 7));
[$fN, $trN] = x_intra($fl[1], 'N', $tz, $tz, 202.0, $suma);
e('intră doar cu suma, restul rămâne USDC', apr($fN['usdc'], 400 * 1.035 ** 0.25 - $suma) && apr($fN['zec'], $suma * (1 - X_COMISION) / 202.0) && empty($fN['poz']['fantoma']));
e('valoarea în poziție include USDC-ul ținut', apr(x_valoare($fN, $tz, 210.0), $fN['zec'] * 210.0 + $fN['usdc']));
[$fO, $trO] = x_iese($fN, $tz + 24 * X_ORA_MS, 210.0, 'timp');
e('ieșire: restul cu dobândă + vânzarea', apr($fO['usdc'], $fN['usdc'] * x_crestere($tz, $tz + 24 * X_ORA_MS) + $fN['zec'] * 210.0 * (1 - X_COMISION)));
$fl2 = $fl; $fl2[1]['usdc'] = 0.0;
e('fără USDC: suma 0 (sărită)', x_comunSuma($fl2, 1, $tz, 200.0, 7) === 0.0);
[$fF] = x_intra($fl2[1], 'N', $tz, $tz, 202.0, 0.0);
e('sărită: poziție-fantomă, fără ZEC, ieșirea tot la 24 h', !empty($fF['poz']['fantoma']) && $fF['zec'] === 0.0 && x_scadenta($fF, $tz + 24 * X_ORA_MS) === 'timp');

echo "$ok trec, $rau picate\n";
exit($rau ? 1 : 0);
