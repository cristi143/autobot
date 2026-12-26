<?php
/**
 * Proba cap-coadă a executorului I, J, K, L pe date istorice ZECUSDC: rulează motor/ijkl.php minut
 * cu minut (ca cronul), pe sqlite, cu datele din fișiere în loc de Binance, apoi compară cu aceeași
 * bancă simulată pe lumânări (x_simuleazaLumanari) din același moment.
 *
 *     php motor/probe/ijkl-reluare.php <dosar ZECUSDC din historical_data> <de_la AAAA-LL-ZZ> <zile> [goluri]
 *
 * goluri = „1” pune două pene de cron (3 h și 20 h) ca să se vadă recuperarea.
 * Ce trebuie să iasă:
 *   - aceleași intrări (felie, minut) ca simularea, cu excepția celor în care tick-urile decid altfel
 *     decât lumânarea (rar: pragul atins doar de un fitil pe care tick-urile îl arată altfel);
 *   - ieșirile la minutul scadent (fără pene), la ultimul trade de dinainte (în probă ține loc de bid);
 *   - cu pene: intrările tot recuperate, ieșirile întârziate notate.
 */

declare(strict_types=1);
require __DIR__ . '/../ijkl-reguli.php';

[$_, $ist, $deLaZi, $zile] = $argv + [null, null, null, null];
$goluri = ($argv[4] ?? '0') === '1';
if (!$ist || !is_dir("$ist/trades") || !$deLaZi || !$zile) { fwrite(STDERR, "Folosire: ist de_la zile [goluri]\n"); exit(2); }

$tmp = sys_get_temp_dir() . '/ijkl-reluare-' . getmypid();
@mkdir($tmp);
$db = "$tmp/bd.sqlite";
$pdo = new PDO("sqlite:$db", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
// aceleași tabele ca migrația 2026-12-26-banci-ijkl.sql, pe limba lui sqlite
$pdo->exec("
CREATE TABLE x_banci (banca TEXT PRIMARY KEY, capital REAL, pornita_la INTEGER);
CREATE TABLE x_felii (banca TEXT, felie INTEGER, armare INTEGER, fereastra INTEGER, stare TEXT, usdc REAL, zec REAL, date_felie TEXT, PRIMARY KEY (banca, felie));
CREATE TABLE x_armari (id INTEGER PRIMARY KEY AUTOINCREMENT, banca TEXT, felie INTEGER, t0 INTEGER, p0 REAL, atr REAL, sus REAL, jos REAL, rezultat TEXT, t_rezultat INTEGER, UNIQUE (banca, felie, t0));
CREATE TABLE x_tranzactii (id INTEGER PRIMARY KEY AUTOINCREMENT, banca TEXT, felie INTEGER, moment INTEGER, parte TEXT, motiv TEXT, cantitate REAL, pret REAL, pret_simulare REAL, valoare REAL, comision REAL, usdc_dupa REAL, dobanda REAL, pret_intrare REAL, scadenta INTEGER, armare_t0 INTEGER, nota TEXT);
CREATE TABLE x_evolutie (banca TEXT, ora INTEGER, valoare REAL, pret REAL, in_pozitie INTEGER, PRIMARY KEY (banca, ora));
CREATE TABLE x_motor (id INTEGER PRIMARY KEY, verificat_pana INTEGER, ultima_rulare INTEGER, rezultat TEXT, detaliu TEXT, pret REAL, pret_la INTEGER, ora_evolutie INTEGER);
");
file_put_contents("$tmp/config.php", "<?php return ['db' => ['dsn' => 'sqlite:$db']];");

$start = strtotime("$deLaZi UTC") * 1000;
$final = $start + (int)$zile * X_ZI_MS;
$pene = $goluri ? [[$start + X_ZI_MS + 14 * X_ORA_MS, 3 * X_ORA_MS], [$start + 2 * X_ZI_MS + 10 * X_ORA_MS, 20 * X_ORA_MS]] : [];
$exe = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/../ijkl.php');
$n = 0; $erori = 0; $t1 = microtime(true);
for ($t = $start + 3000; $t < $final; $t += X_MIN_MS) {
    foreach ($pene as [$a, $d]) { if ($t >= $a && $t < $a + $d) continue 2; }
    $cmd = "AUTOBOT_CONFIG=" . escapeshellarg("$tmp/config.php") . " AUTOBOT_ISTORIC=" . escapeshellarg($ist)
         . " AUTOBOT_ACUM=$t $exe 2>&1";
    exec($cmd, $out, $cod);
    if ($cod !== 0) { $erori++; if ($erori < 5) echo "eroare la ", gmdate('m-d H:i', intdiv($t, 1000)), ": ", implode(' | ', array_slice($out, -2)), "\n"; }
    $out = [];
    $n++;
}
printf("%d rulări în %.0f s, %d erori\n", $n, microtime(true) - $t1, $erori);

/* ---- simularea pe lumânări din același moment ---- */
$min = ['t' => [], 'o' => [], 'h' => [], 'l' => [], 'c' => []];
for ($zi = $start - 50 * X_ZI_MS; $zi <= $final; $zi += X_ZI_MS) {
    $fis = "$ist/candles_1m/" . gmdate('Y-m-d', intdiv($zi, 1000)) . '_candles_1m.csv';
    if (!is_readable($fis)) continue;
    $f = fopen($fis, 'r'); fgets($f);
    while (($r = fgets($f)) !== false) {
        $p = explode(',', $r); $tt = (int)$p[0];
        if ($min['t'] && $tt <= end($min['t'])) continue;
        $min['t'][] = $tt; $min['o'][] = (float)$p[1]; $min['h'][] = (float)$p[2]; $min['l'][] = (float)$p[3]; $min['c'][] = (float)$p[4];
    }
    fclose($f);
}
// ATR-ul din toate zilele disponibile (ca executorul, care vede tot istoricul Binance)
$zileT = json_decode((string)file_get_contents(sys_get_temp_dir() . '/ijkl-zile-' . md5($ist) . '.json'), true);
$atr = x_atrZilnic($zileT);
$pornB = $pdo->query("SELECT banca, pornita_la FROM x_banci")->fetchAll(PDO::FETCH_KEY_PAIR);

$tot = ['intrari_live' => 0, 'intrari_sim' => 0, 'comune' => 0, 'doar_live' => 0, 'doar_sim' => 0, 'iesiri' => 0, 'iesiri_la_minut' => 0];
$difPret = [];
foreach (X_BANCI as $b => $_) {
    $porn = (int)$pornB[$b];
    $sim = x_simuleazaLumanari($b, $min, $atr, intdiv($porn, X_MIN_MS) * X_MIN_MS + X_MIN_MS, $final, X_CAPITAL / count(x_felii($b)));
    $st = $pdo->prepare("SELECT * FROM x_tranzactii WHERE banca = ? ORDER BY id"); $st->execute([$b]);
    $live = $st->fetchAll();
    $li = []; foreach ($live as $x) { if ($x['parte'] === 'buy') $li[$x['felie'] . '|' . intdiv((int)$x['moment'], X_MIN_MS)] = $x; }
    $si = [];
    foreach ($sim as $k => $r) { foreach ($r['tranzactii'] as $x) { if ($x['parte'] === 'buy') $si["$k|" . intdiv($x['t'], X_MIN_MS)] = $x; } }
    $tot['intrari_live'] += count($li); $tot['intrari_sim'] += count($si);
    foreach ($li as $key => $x) {
        if (isset($si[$key])) { $tot['comune']++; $difPret[] = (float)$x['pret'] / $si[$key]['pret'] - 1; }
        else { $tot['doar_live']++; if (!$goluri) echo "  doar live: $b $key ", gmdate('m-d H:i:s', intdiv((int)$x['moment'], 1000)), " ", $x['pret'], "\n"; }
    }
    foreach ($si as $key => $x) { if (!isset($li[$key])) { $tot['doar_sim']++; if (!$goluri) echo "  doar simulare: $b $key ", gmdate('m-d H:i', intdiv($x['t'], 1000)), "\n"; } }
    foreach ($live as $x) {
        if ($x['parte'] !== 'sell') continue;
        $tot['iesiri']++;
        if ((int)$x['moment'] - (int)$x['scadenta'] < X_MIN_MS) $tot['iesiri_la_minut']++;
    }
}
sort($difPret);
$m = $difPret ? array_sum($difPret) / count($difPret) : 0;
print_r($tot);
printf("intrări comune: prețul live față de simulare (cu 0,05%% alunecare): medie %+.4f%%, mediană %+.4f%%\n",
       100 * $m, $difPret ? 100 * $difPret[intdiv(count($difPret), 2)] : 0);
foreach ($pdo->query("SELECT banca, COUNT(*) n, SUM(parte='sell') v FROM x_tranzactii GROUP BY banca") as $r) { echo "  banca {$r['banca']}: {$r['n']} tranzacții, {$r['v']} vânzări\n"; }
foreach ($pdo->query("SELECT nota, COUNT(*) n FROM x_tranzactii WHERE nota IS NOT NULL GROUP BY nota ORDER BY n DESC LIMIT 8") as $r) { echo "  notă: {$r['nota']} × {$r['n']}\n"; }
echo "x_motor: ", json_encode($pdo->query("SELECT * FROM x_motor")->fetch()), "\n";
echo "baza: $db\n";
